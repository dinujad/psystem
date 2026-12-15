<?php

namespace App\Http\Controllers;

use App\Account;
use App\Events\TransactionPaymentUpdated;
use App\InventoryPurchasePayment;
use App\Services\CashBook;
use App\Services\CashDays;
use App\TransactionPayment;
use App\Utils\ChequeRegister;
use App\Utils\RawMaterialAccounting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\CashbookPoster;

/** Start day, end day, and the day report. */
class CashbookDayController extends Controller
{
    /** Sri Lankan notes; coins are entered as one amount. */
    public const NOTES = [5000, 2000, 1000, 500, 100, 50, 20];

    private $poster;

    public function __construct(CashbookPoster $poster)
    {
        $this->poster = $poster;
    }

    public function show(?string $date = null)
    {
        $this->checkAccess();
        $this->backfill();
        $days = $this->days();
        $open = $days->openDay();
        $date = $date ? CashBook::period('day', $date, null, null)['from'] : ($open->date ?? date('Y-m-d'));
        $day = $days->find($date);
        $lines = $days->lines($date, $day);
        $accounts = $days->accounts();

        return view('cashbook.day', [
            'book' => 'day',
            'date' => $date,
            'day' => $day,
            'status' => $day->status ?? 'none',
            'lines' => $lines,
            'totals' => CashDays::totals($lines),
            'accounts' => $accounts,
            'hasCash' => (bool) array_filter(array_column($accounts, 'is_cash')),
            'blocked' => $day ? null : $days->cannotStart($date),
            'openDay' => $open,
            'isFirst' => ! $days->latest($date),
            'problems' => $days->problems($date),
            'bills' => (new CashBook($this->businessId()))->bills($date, $date),
            'chequesDue' => ChequeRegister::count($this->businessId(), 'overdue'),
            'people' => $day ? $days->people([$day]) : [],
            'history' => $day ? json_decode((string) $day->history, true) ?: [] : [],
            'isLatest' => $day && $days->latest()->id === $day->id,
            'canReopen' => auth()->user()->can('business_settings.access'),
            'notes' => self::NOTES,
        ]);
    }

    public function report(Request $request)
    {
        $this->checkAccess();
        $this->backfill();
        $text = function (string $key) use ($request): string {
            $value = $request->query($key);

            return is_string($value) ? $value : '';
        };
        $period = CashBook::period($text('period') ?: 'month', $text('date'), $text('from'), $text('to'));
        $all = $this->days()->report($period['from'], $period['to']);
        $show = in_array($text('show'), ['problem', 'closed', 'open', 'missing'], true) ? $text('show') : 'all';
        $rows = array_values(array_filter($all, function ($row) use ($show) {
            return $show === 'all' || ($show === 'problem' ? ! $row->ok && $row->status !== 'open' : $row->status === $show);
        }));

        if ($text('export') === 'csv') {
            return $this->csv($rows, $period);
        }

        return view('cashbook.report', [
            'book' => 'report',
            'period' => $period,
            'show' => $show,
            'rows' => $rows,
            'counts' => [
                'all' => count($all),
                'problem' => count(array_filter($all, function ($row) {
                    return ! $row->ok && $row->status !== 'open';
                })),
                'closed' => count(array_keys(array_column($all, 'status'), 'closed')),
                'open' => count(array_keys(array_column($all, 'status'), 'open')),
                'missing' => count(array_keys(array_column($all, 'status'), 'missing')),
            ],
            'short' => round(array_sum(array_column($all, 'short')), 2),
            'over' => round(array_sum(array_column($all, 'over')), 2),
            'balanced' => count(array_filter(array_column($all, 'ok'))),
        ]);
    }

    /** Which accounts hold cash that is counted by hand. */
    public function setCashAccounts(Request $request)
    {
        $this->checkAccess();
        $businessId = $this->businessId();
        $data = $request->validate([
            'accounts' => ['nullable', 'array'],
            'accounts.*' => ['integer', Rule::exists('accounts', 'id')->where('business_id', $businessId)],
            'name' => ['nullable', 'string', 'max:100'],
        ]);
        if (empty($data['accounts']) && empty($data['name'])) {
            throw ValidationException::withMessages(['accounts' => 'Tick the account that holds cash, or type a name for a new one.']);
        }

        DB::transaction(function () use ($data, $businessId) {
            Account::where('business_id', $businessId)->update(['is_cash_in_hand' => 0]);
            Account::where('business_id', $businessId)->whereIn('id', $data['accounts'] ?? [])->update(['is_cash_in_hand' => 1]);
            if (! empty($data['name'])) {
                $account = Account::create(['business_id' => $businessId, 'name' => $data['name'], 'account_number' => 'CASH', 'created_by' => auth()->id()]);
                Account::where('id', $account->id)->update(['is_cash_in_hand' => 1]);
            }
        });

        return back()->with('status', ['success' => 1, 'msg' => 'Cash accounts saved.']);
    }

    public function start(Request $request)
    {
        $this->checkAccess();
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'counted' => ['required', 'array'],
            'counted.*' => ['required', 'numeric', 'min:0'],
            'match' => ['nullable', 'array'],
            'note' => ['nullable', 'string', 'max:190'],
        ], ['counted.*.required' => 'Count the cash and type the amount.']);

        $days = $this->days();
        $date = $data['date'];
        if ($reason = $days->cannotStart($date)) {
            return $this->refuse($reason);
        }

        $lines = $days->lines($date, null);
        $different = false;
        foreach ($lines as $id => $line) {
            if ($line->is_cash) {
                if (! isset($data['counted'][$id])) {
                    return $this->refuse('Count the cash in '.$line->name.'.');
                }
                $line->opening = round((float) $data['counted'][$id], 2);
                $different = $different || abs($line->opening - $line->opening_expected) > 0.005;
            }
        }
        $isFirst = ! $days->latest();
        if ($different && ! $isFirst && empty($data['note'])) {
            throw ValidationException::withMessages(['note' => 'The cash is not the same as at the last close. Write why in the note.']);
        }

        DB::transaction(function () use ($date, $data, $lines, $isFirst) {
            $dayId = DB::table('cashbook_days')->insertGetId([
                'business_id' => $this->businessId(), 'date' => $date, 'status' => 'open',
                'opened_by' => auth()->id(), 'opened_at' => now(), 'opening_note' => $data['note'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($lines as $id => $line) {
                $txn = $line->is_cash && ! empty($data['match'][$id])
                    ? $this->poster->cashDifference($this->businessId(), (int) $id, $line->opening - $line->system, $date, $isFirst) : null;
                DB::table('cashbook_day_lines')->insert([
                    'day_id' => $dayId, 'account_id' => $id, 'name' => $line->name, 'is_cash' => $line->is_cash,
                    'opening_expected' => $line->opening_expected, 'opening' => $line->opening, 'opening_txn' => $txn,
                ]);
            }
        });

        return $this->toDay($date, 'Day started.');
    }

    public function end(Request $request, int $id)
    {
        $this->checkAccess();
        $data = $request->validate([
            'counted' => ['required', 'array'],
            'counted.*' => ['nullable', 'numeric'],
            'reason' => ['nullable', 'array'],
            'reason.*' => ['nullable', 'string', 'max:190'],
            'notes' => ['nullable', 'array'],
            'match' => ['nullable', 'array'],
            'note' => ['nullable', 'string', 'max:190'],
        ]);

        $date = DB::transaction(function () use ($id, $data) {
            $day = $this->lockDay($id, 'open');
            $days = $this->days();
            $lines = $days->lines($day->date, $day);
            $next = date('Y-m-d', strtotime($day->date.' +1 day'));
            $balances = (new CashBook($this->businessId()))->balances($next);

            $errors = [];
            foreach ($lines as $accountId => $line) {
                $counted = $data['counted'][$accountId] ?? null;
                if ($line->is_cash && ($counted === null || $counted < 0)) {
                    $errors['counted.'.$accountId] = 'Count the cash in '.$line->name.' and type the amount.';
                    continue;
                }
                $line->closing = $counted === null ? null : round((float) $counted, 2);
                $diff = $line->closing === null ? 0 : round($line->closing - $line->expected, 2);
                if ($diff != 0 && trim((string) ($data['reason'][$accountId] ?? '')) === '') {
                    $errors['reason.'.$accountId] = $line->name.' is '.($diff < 0 ? 'short' : 'over').' by Rs. '
                        .number_format(abs($diff), 2).'. Write the reason.';
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($lines as $accountId => $line) {
                $txn = $line->is_cash && ! empty($data['match'][$accountId])
                    ? $this->poster->cashDifference($this->businessId(), (int) $accountId, $line->closing - ($balances[$accountId] ?? 0), $day->date, false) : null;
                $values = [
                    'name' => $line->name, 'is_cash' => $line->is_cash,
                    'opening_expected' => $line->opening_expected, 'opening' => $line->opening,
                    'money_in' => $line->in, 'money_out' => $line->out, 'closing_expected' => $line->expected, 'closing' => $line->closing,
                    'reason' => $data['reason'][$accountId] ?? null, 'closing_txn' => $txn,
                    'notes_count' => $this->noteCounts($data['notes'][$accountId] ?? null),
                ];
                DB::table('cashbook_day_lines')->updateOrInsert(['day_id' => $day->id, 'account_id' => $accountId], $values);
            }
            DB::table('cashbook_days')->where('id', $day->id)->update([
                'status' => 'closed', 'closed_by' => auth()->id(), 'closed_at' => now(),
                'closing_note' => $data['note'] ?? null, 'updated_at' => now(),
            ]);

            return $day->date;
        });

        return $this->toDay($date, 'Day ended.');
    }

    /** Only the last day, and only by someone who may change settings. The reason is kept. */
    public function reopen(Request $request, int $id)
    {
        $this->checkReopen();
        $data = $request->validate(['reason' => ['required', 'string', 'max:190']], ['reason.required' => 'Write why the day is reopened.']);

        $date = DB::transaction(function () use ($id, $data) {
            $day = $this->lockDay($id, 'closed');
            if ((int) $this->days()->latest()->id !== (int) $day->id) {
                throw ValidationException::withMessages(['reason' => 'Only the last day can be reopened.']);
            }
            $this->removeJournals($day->id, 'closing_txn');
            DB::table('cashbook_day_lines')->where('day_id', $day->id)->update([
                'money_in' => null, 'money_out' => null, 'closing_expected' => null, 'closing' => null,
                'reason' => null, 'notes_count' => null, 'closing_txn' => null,
            ]);
            $history = json_decode((string) $day->history, true) ?: [];
            $history[] = ['by' => auth()->id(), 'at' => now()->format('Y-m-d H:i:s'), 'reason' => $data['reason'],
                'closed_by' => $day->closed_by, 'closed_at' => $day->closed_at];
            DB::table('cashbook_days')->where('id', $day->id)->update([
                'status' => 'open', 'closed_by' => null, 'closed_at' => null, 'closing_note' => null,
                'history' => json_encode($history, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
            ]);

            return $day->date;
        });

        return $this->toDay($date, 'Day reopened.');
    }

    /** Started by mistake or with a wrong count: take the start back. */
    public function cancelStart(int $id)
    {
        $this->checkReopen();
        $date = DB::transaction(function () use ($id) {
            $day = $this->lockDay($id, 'open');
            if ($day->history) {
                throw ValidationException::withMessages(['day' => 'This day was already closed once, so its start cannot be taken back.']);
            }
            $this->removeJournals($day->id, 'opening_txn');
            DB::table('cashbook_days')->where('id', $day->id)->delete();

            return $day->date;
        });

        return $this->toDay($date, 'Start taken back. Count again and start the day.');
    }

    /** Put a payment of the day in the right account. */
    public function assignAccount(Request $request, int $paymentId)
    {
        $this->checkAccess();
        $data = $request->validate([
            'account_id' => ['required', 'integer', $this->accountRule()],
        ], ['account_id.required' => 'Pick the account.']);
        $payment = TransactionPayment::with('transaction')->where('business_id', $this->businessId())
            ->whereNull('parent_id')->where('method', '!=', 'advance')->findOrFail($paymentId);
        $date = substr((string) ($payment->paid_on ?: $payment->created_at), 0, 10);
        if ($this->days()->isClosed($date)) {
            return $this->refuse('This day is ended. Reopen it to change its payments.');
        }

        $this->moveToAccount($payment, $date, (int) $data['account_id']);

        return $this->toDay($date, 'Payment moved to the account.');
    }

    /** Payments saved without an account, linked many at a time from a cashbook. */
    public function assignMany(Request $request)
    {
        $this->checkAccess();
        $data = $request->validate([
            'account_id' => ['required', 'integer', $this->accountRule()],
            'payments' => ['required', 'array', 'max:2000'],
            'payments.*' => ['integer'],
        ], ['account_id.required' => 'Pick the account.', 'payments.required' => 'Tick at least one payment.']);
        $payments = TransactionPayment::with('transaction')->where('business_id', $this->businessId())
            ->whereNull('parent_id')->whereNull('account_id')->where('method', '!=', 'advance')
            ->whereIn('id', $data['payments'])->get();

        $closed = [];
        $linked = $skipped = 0;
        foreach ($payments as $payment) {
            $date = substr((string) ($payment->paid_on ?: $payment->created_at), 0, 10);
            $closed[$date] = $closed[$date] ?? $this->days()->isClosed($date);
            if ($closed[$date]) {
                $skipped++;
                continue;
            }
            $this->moveToAccount($payment, $date, (int) $data['account_id']);
            $linked++;
        }

        $message = $linked.' payments linked to the account.';
        if ($skipped) {
            $message .= ' '.$skipped.' were left out because their day is ended. Reopen the day to change them.';
        }

        return back()->with('status', ['success' => $linked > 0 ? 1 : 0, 'msg' => $message]);
    }

    private function moveToAccount(TransactionPayment $payment, string $date, int $accountId): void
    {
        // Customer and supplier payments have no sale or purchase of their own; their direction decides.
        $type = $payment->transaction->type ?? null;
        if (! $type || $type === 'opening_balance') {
            $row = collect((new CashBook($this->businessId()))->rows('daily', $date, $date))->first(function ($row) use ($payment) {
                return $row->source === 'payment' && $row->id === (int) $payment->id;
            });
            $type = $row && $row->out > 0 ? 'purchase' : 'sell';
        }

        DB::transaction(function () use ($payment, $accountId, $type) {
            $payment->account_id = $accountId;
            $payment->save();
            // Raw material payments keep their own copy, which is written back on every change.
            InventoryPurchasePayment::where('transaction_payment_id', $payment->id)->update(['account_id' => $payment->account_id]);
            event(new TransactionPaymentUpdated($payment, $type));
        });
    }

    /** For example the day's cash taken to the bank. */
    public function transfer(Request $request)
    {
        $this->checkAccess();
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'from_account' => ['required', 'integer', $this->accountRule()],
            'to_account' => ['required', 'integer', 'different:from_account', $this->accountRule()],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'note' => ['nullable', 'string', 'max:150'],
        ], ['to_account.different' => 'Pick two different accounts.']);
        if ($this->days()->isClosed($data['date'])) {
            return $this->refuse('This day is ended. Reopen it first.');
        }

        DB::transaction(function () use ($data) {
            $this->poster->transfer($this->businessId(), (int) $data['from_account'], (int) $data['to_account'],
                round((float) $data['amount'], 2), $data['date'], 'Cash transfer', $data['note'] ?? null);
        });

        return $this->toDay($data['date'], 'Money moved.');
    }

    private function csv(array $rows, array $period)
    {
        $labels = ['closed' => 'Closed', 'open' => 'Open', 'missing' => 'Not started'];

        return response()->streamDownload(function () use ($rows, $labels) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['Date', 'Status', 'Started by', 'Started at', 'Ended by', 'Ended at', 'Cash opening', 'Cash in', 'Cash out',
                'Cash should be', 'Cash counted', 'Short', 'Over', 'Bank balances', 'Payments without account', 'Accounts changed after end', 'Reasons']);
            foreach ($rows as $row) {
                $reasons = implode('; ', $row->reasons);
                fputcsv($file, [$row->date, $labels[$row->status], $row->opened_by, $row->opened_at, $row->closed_by, $row->closed_at,
                    $row->opening, $row->in, $row->out, $row->expected, $row->status === 'closed' ? $row->counted : '',
                    $row->short, $row->over, $row->bank, $row->no_account, $row->changed,
                    preg_match('/^[=+\-@]/', $reasons) ? "'".$reasons : $reasons]);
            }
            fclose($file);
        }, 'cashbook-days-'.$period['from'].'-to-'.$period['to'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function noteCounts($notes): ?string
    {
        $result = [];
        foreach (array_merge(self::NOTES, ['coins']) as $note) {
            $count = is_array($notes) ? $notes[$note] ?? null : null;
            if (is_numeric($count) && $count > 0) {
                $result[$note] = $note === 'coins' ? round((float) $count, 2) : (int) $count;
            }
        }

        return $result ? json_encode($result) : null;
    }

    private function removeJournals(int $dayId, string $column): void
    {
        foreach (DB::table('cashbook_day_lines')->where('day_id', $dayId)->whereNotNull($column)->pluck($column) as $number) {
            $this->poster->remove($this->businessId(), $number);
        }
    }

    private function lockDay(int $id, string $status): object
    {
        $day = DB::table('cashbook_days')->where('business_id', $this->businessId())->where('id', $id)->lockForUpdate()->first();
        abort_unless($day, 404);
        if ($day->status !== $status) {
            throw ValidationException::withMessages(['day' => $status === 'open' ? 'This day is already ended.' : 'This day is already open.']);
        }

        return $day;
    }

    private function backfill(): void
    {
        try {
            RawMaterialAccounting::backfill($this->businessId());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function accountRule()
    {
        return Rule::exists('accounts', 'id')->where('business_id', $this->businessId())->where('is_closed', 0)->whereNull('deleted_at');
    }

    private function refuse(string $message)
    {
        return back()->withInput()->with('status', ['success' => 0, 'msg' => $message]);
    }

    private function toDay(string $date, string $message)
    {
        return redirect()->route('cashbook.day', $date)->with('status', ['success' => 1, 'msg' => $message]);
    }

    /** A day covers every account, so it is not for users limited to some locations. */
    private function checkAccess(): void
    {
        $user = auth()->user();
        abort_unless($user->can('account.access') && $user->permitted_locations() === 'all', 403, 'Unauthorized action.');
    }

    private function checkReopen(): void
    {
        $this->checkAccess();
        abort_unless(auth()->user()->can('business_settings.access'), 403, 'Unauthorized action.');
    }

    private function days(): CashDays
    {
        return new CashDays($this->businessId(), new CashBook($this->businessId()));
    }

    private function businessId(): int
    {
        return (int) session('user.business_id');
    }
}
