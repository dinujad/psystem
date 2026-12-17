<?php

namespace App\Services;

use App\Transaction;
use App\TransactionPayment;
use App\TransactionSellLine;
use App\Variation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Actions the owner wants to know about: deleting sales and payments, refunds, stock adjustments,
 * price changes, discounts, closing the cash register and logins. Each is written with who, when,
 * and the old and new value. Deletes and refunds are sent to the managers at once.
 */
class SensitiveActions
{
    public const KINDS = [
        'sale_delete' => 'Sale deleted', 'delete' => 'Deleted', 'payment_delete' => 'Payment deleted', 'refund' => 'Refund / sell return',
        'stock' => 'Stock adjusted', 'price' => 'Price changed', 'discount' => 'Discount given', 'register' => 'Cash register closed', 'login' => 'Logged in',
    ];

    /** Sent to the managers as soon as they happen. */
    private const AT_ONCE = ['sale_delete', 'payment_delete', 'refund', 'stock', 'delete'];

    private static ?bool $ready = null;

    private static array $pending = [];

    private static array $seen = [];

    public static function ready(): bool
    {
        return self::$ready ?? (self::$ready = Schema::hasTable('sensitive_actions'));
    }

    /** Listens to the models. Called once when the app starts. */
    public static function listen(): void
    {
        Transaction::deleted(fn ($t) => self::safe(fn () => self::deletedTransaction($t)));
        Transaction::created(fn ($t) => self::safe(fn () => self::newTransaction($t)));
        Transaction::updated(fn ($t) => self::safe(fn () => self::changedTransaction($t)));
        TransactionSellLine::created(fn ($line) => self::safe(fn () => self::lineDiscount($line)));
        TransactionPayment::deleted(fn ($p) => self::safe(fn () => self::record('payment_delete', 'Payment of '.self::money($p->amount).' deleted'
            .($p->transaction_id ? ' from '.self::ref(Transaction::find($p->transaction_id)) : ''), $p->payment_ref_no, null, null, (float) $p->amount)));
        Variation::updated(fn ($v) => self::safe(fn () => self::priceChange($v)));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, fn ($e) => self::safe(fn () => self::record('login', 'Logged in from '.request()->ip(), null, null, null, null, $e->user)));
    }

    private static function safe(callable $do): void
    {
        try {
            if (self::ready()) {
                $do();
            }
        } catch (\Throwable $e) {
            \Log::warning('Sensitive action not saved: '.$e->getMessage());
        }
    }

    private static function deletedTransaction(Transaction $t): void
    {
        if (in_array($t->type, ['sell', 'sales_order'], true)) {
            self::record('sale_delete', ($t->type === 'sell' ? 'Sale ' : 'Sales order ').self::ref($t).' deleted, '.self::money($t->final_total).($t->status === 'draft' ? ' (draft)' : ''), $t->invoice_no, null, null, (float) $t->final_total);
        } elseif (in_array($t->type, ['purchase', 'expense', 'sell_return', 'purchase_return', 'stock_adjustment'], true)) {
            self::record('delete', ucfirst(str_replace('_', ' ', $t->type)).' '.self::ref($t).' deleted, '.self::money($t->final_total), $t->ref_no ?: $t->invoice_no, null, null, (float) $t->final_total);
        }
    }

    private static function newTransaction(Transaction $t): void
    {
        if ($t->type === 'sell_return') {
            $parent = $t->return_parent_id ? Transaction::find($t->return_parent_id) : null;
            self::record('refund', 'Return '.self::ref($t).($parent ? ' of '.self::ref($parent) : '').', '.self::money($t->final_total), $t->invoice_no, null, null, (float) $t->final_total);
        } elseif ($t->type === 'stock_adjustment') {
            self::record('stock', 'Stock adjustment '.self::ref($t).', '.self::money($t->final_total).($t->additional_notes ? ': '.mb_substr($t->additional_notes, 0, 120) : ''), $t->ref_no, null, null, (float) $t->final_total);
        } elseif ($t->type === 'sell' && (float) $t->discount_amount > 0) {
            self::discount($t, null);
        }
    }

    private static function changedTransaction(Transaction $t): void
    {
        if ($t->type === 'sell' && $t->wasChanged('discount_amount') && (float) $t->discount_amount > (float) $t->getOriginal('discount_amount')) {
            self::discount($t, self::discountText($t->getOriginal('discount_type'), $t->getOriginal('discount_amount')));
        }
    }

    private static function discount(Transaction $t, ?string $old): void
    {
        if (isset(self::$seen['d'.$t->id])) {
            return;
        }
        self::$seen['d'.$t->id] = true;
        $amount = $t->discount_type === 'percentage' ? (float) $t->total_before_tax * (float) $t->discount_amount / 100 : (float) $t->discount_amount;
        self::record('discount', 'Discount on '.self::ref($t).': '.self::discountText($t->discount_type, $t->discount_amount).' of '.self::money($t->total_before_tax), $t->invoice_no, $old, self::discountText($t->discount_type, $t->discount_amount), $amount);
    }

    private static function lineDiscount(TransactionSellLine $line): void
    {
        if ((float) $line->line_discount_amount <= 0 || isset(self::$seen['l'.$line->transaction_id])) {
            return;
        }
        self::$seen['l'.$line->transaction_id] = true;
        app()->terminating(function () use ($line) {
            self::safe(function () use ($line) {
                $t = Transaction::find($line->transaction_id);
                if (! $t || $t->type !== 'sell') {
                    return;
                }
                $total = 0.0;
                foreach (TransactionSellLine::where('transaction_id', $t->id)->where('line_discount_amount', '>', 0)->get() as $row) {
                    $one = $row->line_discount_type === 'percentage' ? (float) $row->unit_price_before_discount * (float) $row->line_discount_amount / 100 : (float) $row->line_discount_amount;
                    $total += $one * (float) $row->quantity;
                }
                self::record('discount', 'Item discounts on '.self::ref($t).': '.self::money($total), $t->invoice_no, null, null, $total, null, (int) ($t->created_by ?: 0) ?: null);
            });
        });
    }

    private static function priceChange(Variation $v): void
    {
        foreach (['sell_price_inc_tax' => 'Selling price', 'default_purchase_price' => 'Buying price'] as $field => $name) {
            if ($v->wasChanged($field) && round((float) $v->getOriginal($field), 2) !== round((float) $v->{$field}, 2)) {
                $product = DB::table('products')->where('id', $v->product_id)->value('name');
                $label = $name.' of '.$product.($v->name && $v->name !== 'DUMMY' ? ' ('.$v->name.')' : '');
                self::record('price', $label, $v->sub_sku, self::money($v->getOriginal($field)), self::money($v->{$field}), (float) $v->{$field} - (float) $v->getOriginal($field));
            }
        }
    }

    /** Written by the activity middleware for actions without a model event. */
    public static function fromRequest(\Illuminate\Http\Request $request): void
    {
        if ($request->isMethod('post') && preg_match('#cash-register/close-register#', $request->path())) {
            self::safe(fn () => self::record('register', 'Cash register closed with '.self::money((float) str_replace(',', '', (string) $request->input('closing_amount'))), null, null, null, (float) str_replace(',', '', (string) $request->input('closing_amount'))));
        }
    }

    public static function record(string $kind, string $label, ?string $ref, ?string $old, ?string $new, ?float $amount, $user = null, ?int $userId = null): void
    {
        $user = $user ?: auth()->user();
        $userId = $userId ?: ($user ? (int) $user->id : null);
        $businessId = (int) (session('user.business_id') ?: ($user->business_id ?? 0));
        if (! $businessId) {
            return;
        }
        $row = [
            'business_id' => $businessId, 'user_id' => $userId, 'at' => now()->toDateTimeString(), 'kind' => $kind, 'label' => mb_substr($label, 0, 300),
            'ref' => $ref ? mb_substr($ref, 0, 100) : null, 'old_value' => $old ? mb_substr($old, 0, 191) : null, 'new_value' => $new ? mb_substr($new, 0, 191) : null,
            'amount' => $amount, 'ip' => app()->runningInConsole() ? null : request()->ip(), 'url' => app()->runningInConsole() ? null : mb_substr(request()->fullUrl(), 0, 500),
        ];
        DB::table('sensitive_actions')->insert($row);
        if (in_array($kind, self::AT_ONCE, true)) {
            self::tellLater($row);
        }
    }

    /** One message to the managers for everything done in one request. */
    private static function tellLater(array $row): void
    {
        if (! (ProductionFlow::settings()['alert_sensitive'] ?? false)) {
            return;
        }
        if (! self::$pending) {
            app()->terminating(function () {
                $rows = self::$pending;
                self::$pending = [];
                try {
                    $name = $rows[0]['user_id'] ? EmployeeTodoNotifier::name((int) $rows[0]['user_id']) : 'The system';
                    $lines = ['⚠️ *'.$name.'*', ''];
                    foreach (array_slice($rows, 0, 15) as $r) {
                        $lines[] = '• '.$r['label'].($r['old_value'] && $r['new_value'] ? ' ('.$r['old_value'].' → '.$r['new_value'].')' : '');
                    }
                    if (count($rows) > 15) {
                        $lines[] = 'and '.(count($rows) - 15).' more';
                    }
                    $lines[] = '';
                    $lines[] = now()->format('d M, h:i A').'. '.route('production.performance', ['tab' => 'watch']);
                    app(ProductionNotifier::class)->tellManagers(implode("\n", $lines));
                } catch (\Throwable $e) {
                    \Log::warning('Sensitive action message failed: '.$e->getMessage());
                }
            });
        }
        self::$pending[] = $row;
    }

    private static function ref(?Transaction $t): string
    {
        return $t ? ($t->invoice_no ?: $t->ref_no ?: '#'.$t->id) : '';
    }

    private static function money($amount): string
    {
        return 'Rs. '.number_format((float) $amount, 2);
    }

    private static function discountText(?string $type, $amount): string
    {
        return $type === 'percentage' ? rtrim(rtrim(number_format((float) $amount, 2), '0'), '.').'%' : self::money($amount);
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    public function list(int $businessId, string $from, string $to, ?string $kind = null, ?int $userId = null)
    {
        return DB::table('sensitive_actions')->where('business_id', $businessId)->whereBetween('at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($kind, fn ($q) => $q->where('kind', $kind))->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->orderByDesc('at')->orderByDesc('id')->limit(500)->get();
    }

    /** Per kind and person: how many and how much. */
    public function totals(int $businessId, string $from, string $to): array
    {
        $out = [];
        foreach (DB::table('sensitive_actions')->where('business_id', $businessId)->whereBetween('at', [$from.' 00:00:00', $to.' 23:59:59'])->where('kind', '!=', 'login')
            ->get(['user_id', 'kind', 'amount']) as $row) {
            $cell = $out[(int) $row->user_id][$row->kind] ?? ['n' => 0, 'total' => 0.0];
            $out[(int) $row->user_id][$row->kind] = ['n' => $cell['n'] + 1, 'total' => $cell['total'] + abs((float) $row->amount)];
        }

        return $out;
    }

    /**
     * Things that look wrong: logins and work late at night, the same login on two computers,
     * many discounts, deletes or refunds by one person in one day.
     *
     * @return array of [day, user_id, kind, text, ref]
     */
    public function suspicious(int $businessId, string $from, string $to): array
    {
        $out = [];
        $settings = ProductionFlow::settings();
        $nightFrom = (int) ($settings['night_from'] ?? 22);
        $nightTo = (int) ($settings['night_to'] ?? 6);
        $isNight = fn ($ts) => (int) date('G', $ts) >= $nightFrom || (int) date('G', $ts) < $nightTo;
        $range = [$from.' 00:00:00', $to.' 23:59:59'];

        $logins = DB::table('sensitive_actions')->where('business_id', $businessId)->where('kind', 'login')->whereBetween('at', $range)->orderBy('at')->get()->groupBy('user_id');
        foreach ($logins as $userId => $rows) {
            $last = null;
            foreach ($rows as $row) {
                $ts = strtotime($row->at);
                if ($isNight($ts)) {
                    $out[] = [date('Y-m-d', $ts), (int) $userId, 'night', 'Logged in at night, '.date('h:i A', $ts).' from '.$row->ip, 'night-login-'.$row->id];
                }
                if ($last && $last->ip !== $row->ip && $ts - strtotime($last->at) <= 30 * 60) {
                    $out[] = [date('Y-m-d', $ts), (int) $userId, 'two', 'Logged in on two computers within 30 minutes ('.$last->ip.' and '.$row->ip.')', 'two-'.$row->id];
                }
                $last = $row;
            }
        }
        if (SystemActivity::ready()) {
            $night = DB::table('user_activity_logs')->where('business_id', $businessId)->whereBetween('at', $range)->where('kind', 'action')->orderBy('at')->get()
                ->filter(fn ($r) => $isNight(strtotime($r->at)))->groupBy(fn ($r) => $r->user_id.'|'.substr($r->at, 0, 10));
            foreach ($night as $key => $rows) {
                [$userId, $day] = explode('|', $key);
                $out[] = [$day, (int) $userId, 'night', count($rows).' things saved at night ('.date('h:i A', strtotime($rows->first()->at)).'): '.$rows->take(3)->pluck('label')->implode(', '), 'night-work-'.$key];
            }
        }
        $limits = ['discount' => (int) ($settings['many_discounts'] ?? 10), 'sale_delete' => 3, 'payment_delete' => 3, 'refund' => 3, 'price' => 20];
        $words = ['discount' => 'discounts', 'sale_delete' => 'sales deleted', 'payment_delete' => 'payments deleted', 'refund' => 'refunds', 'price' => 'prices changed'];
        $groups = [];
        foreach (DB::table('sensitive_actions')->where('business_id', $businessId)->whereBetween('at', $range)->whereIn('kind', array_keys($limits))->get(['user_id', 'kind', 'at', 'amount']) as $row) {
            $key = (int) $row->user_id.'|'.$row->kind.'|'.substr($row->at, 0, 10);
            $groups[$key] = ['n' => ($groups[$key]['n'] ?? 0) + 1, 'total' => ($groups[$key]['total'] ?? 0) + abs((float) $row->amount)];
        }
        foreach ($groups as $key => $g) {
            [$userId, $kind, $day] = explode('|', $key);
            if ($limits[$kind] > 0 && $g['n'] >= $limits[$kind]) {
                $out[] = [$day, (int) $userId, 'many', $g['n'].' '.$words[$kind].' in one day'.($g['total'] > 0 ? ', '.self::money($g['total']) : ''), 'many-'.$kind.'-'.$userId.'-'.$day];
            }
        }
        usort($out, fn ($a, $b) => strcmp($b[0], $a[0]));

        return $out;
    }
}
