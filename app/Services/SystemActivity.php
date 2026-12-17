<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What each person does in the system: the page open now, what they saved, and the time they really used it. */
class SystemActivity
{
    /** No mouse or keys for this long: idle. */
    public const IDLE_SECONDS = 180;

    /** No sign from the browser for this long: not in the system. */
    public const AWAY_SECONDS = 150;

    /** Gaps shorter than this are joined into one span of use. */
    private const JOIN_SECONDS = 150;

    private const KEEP_DAYS = 90;

    /** First part of the address => what it is. */
    private const AREAS = [
        '' => 'Dashboard', 'home' => 'Dashboard', 'sells' => 'Sales', 'pos' => 'POS', 'products' => 'Products', 'purchases' => 'Purchases',
        'contacts' => 'Contacts', 'reports' => 'Reports', 'production' => 'Production', 'employee-todos' => 'To-do', 'delivery' => 'Delivery',
        'cashbook' => 'Cashbook', 'expenses' => 'Expenses', 'payments' => 'Payments', 'whatsapp' => 'WhatsApp', 'hrm' => 'HRM',
        'stock-transfers' => 'Stock transfers', 'stock-adjustments' => 'Stock adjustments', 'quote' => 'Quotations', 'cheques' => 'Cheques',
        'users' => 'Users', 'roles' => 'Roles', 'business' => 'Business settings', 'cash-register' => 'Cash register', 'sell-return' => 'Sales returns',
        'purchase-return' => 'Purchase returns', 'materials' => 'Materials', 'labels' => 'Labels', 'account' => 'Accounts', 'expense-categories' => 'Expense categories',
        'opening-stock' => 'Opening stock', 'import-products' => 'Import products', 'barcodes' => 'Barcodes', 'brands' => 'Brands', 'units' => 'Units',
        'taxonomies' => 'Categories', 'customer-group' => 'Customer groups', 'selling-price-group' => 'Price groups', 'notification-templates' => 'Notifications',
        'bookings' => 'Bookings', 'invoice' => 'Invoices', 'petty' => 'Petty cash', 'staff-advances' => 'Staff advances', 'day' => 'Start / end of day',
        'work' => 'Work', 'jobs' => 'Jobs', 'start-job' => 'New production job', 'orders' => 'Orders', 'sms-campaigns' => 'SMS',
    ];

    /** Last word of the route => what was done. */
    private const DONE = [
        'store' => 'Added', 'update' => 'Changed', 'destroy' => 'Deleted', 'delete' => 'Deleted', 'import' => 'Imported', 'approve' => 'Approved',
        'reject' => 'Rejected', 'send' => 'Sent', 'print' => 'Printed', 'start' => 'Started', 'end' => 'Ended', 'pause' => 'Paused',
    ];

    private static ?bool $ready = null;

    /** False until the migration has run, so nothing breaks before it. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Schema::hasTable('user_presences');
            } catch (\Throwable $e) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }

    // ── Recording ────────────────────────────────────────────────────────────

    /** Called after every request of a staff member. Lists loaded in the background are left out. */
    public function record(Request $request, int $status): void
    {
        $user = $request->user();
        if (! $user || $user->user_type !== 'user' || $status >= 400 || $request->is('work/ping') || ! self::ready()) {
            return;
        }
        $get = in_array($request->method(), ['GET', 'HEAD'], true);
        $background = $request->ajax() || $request->wantsJson();
        if ($get && $background) {
            return;
        }
        $businessId = (int) ($user->business_id ?: session('user.business_id'));
        $now = now();
        $url = mb_substr($request->fullUrl(), 0, 500);

        if ($get) {
            $label = self::pageLabel($request);
            $before = DB::table('user_presences')->where('user_id', $user->id)->first();
            $same = $before && $before->page === $label && $before->last_seen_at && $now->getTimestamp() - strtotime($before->last_seen_at) < self::AWAY_SECONDS;
            $this->presence((int) $user->id, $businessId, ['page' => $label, 'url' => $url] + ($same ? [] : ['page_at' => $now]));
            if (! $same) {
                $this->log((int) $user->id, $businessId, 'page', $label, $url);
            }
        } else {
            $label = self::actionLabel($request);
            $this->presence((int) $user->id, $businessId, ['last_action' => $label, 'last_action_at' => $now]);
            $this->log((int) $user->id, $businessId, 'action', $label, $url);
        }
        $this->used((int) $user->id, $businessId, 60);
    }

    /** The browser says it is still open, once a minute. $active: mouse or keys in the last minute. */
    public function ping(int $userId, int $businessId, bool $active): void
    {
        if (! self::ready()) {
            return;
        }
        $this->presence($userId, $businessId, [], $active);
        if ($active) {
            $this->used($userId, $businessId, 60);
        }
    }

    private function presence(int $userId, int $businessId, array $values, bool $input = true): void
    {
        $now = now()->toDateTimeString();
        DB::table('user_presences')->updateOrInsert(
            ['user_id' => $userId],
            $values + ['business_id' => $businessId, 'last_seen_at' => $now] + ($input ? ['last_input_at' => $now] : [])
        );
    }

    private function log(int $userId, int $businessId, string $kind, string $label, string $url): void
    {
        DB::table('user_activity_logs')->insert([
            'business_id' => $businessId, 'user_id' => $userId, 'at' => now()->toDateTimeString(), 'kind' => $kind, 'label' => mb_substr($label, 0, 200), 'url' => $url,
        ]);
    }

    /** Adds the last $seconds to the time of use, joined to the span before it when the gap is short. */
    private function used(int $userId, int $businessId, int $seconds): void
    {
        $now = now();
        $last = DB::table('user_activity_spans')->where('user_id', $userId)->orderByDesc('id')->first();
        if ($last && $now->getTimestamp() - strtotime($last->ended_at) <= self::JOIN_SECONDS && substr($last->ended_at, 0, 10) === $now->toDateString()) {
            DB::table('user_activity_spans')->where('id', $last->id)->update(['ended_at' => $now->toDateTimeString()]);

            return;
        }
        $start = $now->copy()->subSeconds($seconds);
        if ($start->toDateString() !== $now->toDateString()) {
            $start = $now->copy()->startOfDay();
        }
        DB::table('user_activity_spans')->insert(['business_id' => $businessId, 'user_id' => $userId, 'started_at' => $start->toDateTimeString(), 'ended_at' => $now->toDateTimeString()]);
    }

    /** Old rows are removed once a day. */
    public static function prune(): void
    {
        if (self::ready()) {
            $before = now()->subDays(self::KEEP_DAYS)->toDateTimeString();
            DB::table('user_activity_logs')->where('at', '<', $before)->delete();
            DB::table('user_activity_spans')->where('started_at', '<', $before)->delete();
        }
    }

    // ── Names ────────────────────────────────────────────────────────────────

    public static function pageLabel(Request $request): string
    {
        $parts = array_values(array_filter(explode('/', trim($request->path(), '/')), 'strlen'));
        $area = self::area($parts);
        $name = (string) optional($request->route())->getName();
        $last = end($parts) ?: '';
        if ($area === 'POS' || ($parts[0] ?? '') === 'pos') {
            return $last === 'create' || $last === 'pos' ? 'POS: making a sale' : 'POS'.self::subject($request);
        }
        if ($last === 'create' || str_ends_with($name, '.create')) {
            return $area.': new';
        }
        if ($last === 'edit' || str_ends_with($name, '.edit')) {
            return $area.': editing'.self::subject($request);
        }
        if (str_ends_with($name, '.show') || ctype_digit($last)) {
            return $area.': viewing'.self::subject($request);
        }
        $rest = array_filter(array_slice($parts, 1), fn ($p) => ! ctype_digit($p));

        return $area.($rest ? ': '.self::words(implode(' ', $rest)) : '');
    }

    public static function actionLabel(Request $request): string
    {
        $parts = array_values(array_filter(explode('/', trim($request->path(), '/')), 'strlen'));
        $route = $request->route();
        $word = $route ? (string) $route->getActionMethod() : '';
        $word = $word && $word !== 'Closure' ? $word : (string) end($parts);
        $snake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $word));
        $done = self::DONE[$snake] ?? (self::DONE[$request->method() === 'DELETE' ? 'destroy' : ''] ?? null);

        return self::area($parts).': '.($done ? strtolower($done) : self::words($snake)).self::subject($request);
    }

    private static function area(array $parts): string
    {
        $first = $parts[0] ?? '';

        return self::AREAS[$first] ?? self::words($first);
    }

    /** The number or name of the thing on the page, such as PRN-2026-0012 or INV-0045. */
    private static function subject(Request $request): string
    {
        foreach ((array) optional($request->route())->parameters() as $value) {
            if ($value instanceof Model) {
                foreach (['job_number', 'invoice_no', 'ref_no', 'name', 'title'] as $field) {
                    if (! empty($value->{$field})) {
                        return ' '.mb_substr((string) $value->{$field}, 0, 60);
                    }
                }

                return ' #'.$value->getKey();
            }
            if (is_scalar($value) && ctype_digit((string) $value)) {
                return ' #'.$value;
            }
        }

        return '';
    }

    private static function words(string $text): string
    {
        return ucfirst(trim(preg_replace('/[-_\s]+/', ' ', $text)));
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    /** @return array user id => state (active, idle, away), page, since, seen, action */
    public function now(array $userIds): array
    {
        if (! self::ready() || ! $userIds) {
            return [];
        }
        $now = now()->getTimestamp();
        $out = [];
        foreach (DB::table('user_presences')->whereIn('user_id', $userIds)->get() as $row) {
            $seen = $row->last_seen_at ? strtotime($row->last_seen_at) : 0;
            $input = $row->last_input_at ? strtotime($row->last_input_at) : 0;
            $state = $now - $seen > self::AWAY_SECONDS ? 'away' : ($now - $input > self::IDLE_SECONDS ? 'idle' : 'active');
            $out[(int) $row->user_id] = [
                'state' => $state, 'page' => $row->page, 'url' => $row->url, 'seen' => $seen, 'input' => $input,
                'page_since' => $row->page_at ? strtotime($row->page_at) : null,
                'action' => $row->last_action, 'action_at' => $row->last_action_at ? strtotime($row->last_action_at) : null,
                'today' => $seen && date('Y-m-d', $seen) === date('Y-m-d', $now),
            ];
        }

        return $out;
    }

    /** Spans of use between two moments, per person, as [start, end]. */
    public function spans(array $userIds, int $from, int $to): array
    {
        if (! self::ready() || ! $userIds) {
            return [];
        }
        $out = [];
        $rows = DB::table('user_activity_spans')->whereIn('user_id', $userIds)->where('started_at', '<', date('Y-m-d H:i:s', $to))
            ->where('ended_at', '>', date('Y-m-d H:i:s', $from))->orderBy('started_at')->get();
        foreach ($rows as $row) {
            $out[(int) $row->user_id][] = [max($from, strtotime($row->started_at)), min($to, strtotime($row->ended_at))];
        }

        return $out;
    }

    /** Per person between two days: minutes of use, pages, things saved, first and last time, most used parts. */
    public function summary(array $userIds, Carbon $from, Carbon $to): array
    {
        $start = strtotime($from->toDateString());
        $end = strtotime($to->toDateString().' +1 day');
        $out = [];
        foreach ($userIds as $id) {
            $out[$id] = ['minutes' => 0, 'pages' => 0, 'actions' => 0, 'first' => null, 'last' => null, 'days' => [], 'areas' => []];
        }
        foreach ($this->spans($userIds, $start, $end) as $id => $list) {
            foreach ($list as [$s, $e]) {
                $out[$id]['minutes'] += intdiv($e - $s, 60);
                $out[$id]['days'][date('Y-m-d', $s)] = ($out[$id]['days'][date('Y-m-d', $s)] ?? 0) + intdiv($e - $s, 60);
            }
        }
        if (! self::ready() || ! $userIds) {
            return $out;
        }
        $rows = DB::table('user_activity_logs')->whereIn('user_id', $userIds)
            ->where('at', '>=', date('Y-m-d H:i:s', $start))->where('at', '<', date('Y-m-d H:i:s', $end))
            ->select('user_id', 'kind', 'label', 'at')->orderBy('at')->get();
        foreach ($rows as $row) {
            $person = &$out[(int) $row->user_id];
            $person[$row->kind === 'page' ? 'pages' : 'actions']++;
            $person['first'] = $person['first'] ?? strtotime($row->at);
            $person['last'] = strtotime($row->at);
            $area = explode(':', $row->label)[0];
            $person['areas'][$area] = ($person['areas'][$area] ?? 0) + 1;
            unset($person);
        }
        foreach ($out as $id => $person) {
            arsort($out[$id]['areas']);
            $out[$id]['areas'] = array_slice($out[$id]['areas'], 0, 4, true);
        }

        return $out;
    }

    /** Everything one person did on one day, the newest first. */
    public function timeline(int $userId, string $date): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table('user_activity_logs')->where('user_id', $userId)->where('at', '>=', $date.' 00:00:00')->where('at', '<=', $date.' 23:59:59')
            ->orderByDesc('at')->orderByDesc('id')->limit(1000)->get()->map(fn ($row) => [
                'at' => strtotime($row->at), 'kind' => $row->kind, 'label' => $row->label, 'url' => $row->url,
            ])->all();
    }
}
