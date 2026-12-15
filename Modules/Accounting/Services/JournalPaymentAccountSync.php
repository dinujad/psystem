<?php

namespace Modules\Accounting\Services;

use App\Account;
use App\AccountTransaction;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Entities\JournalEntry;

class JournalPaymentAccountSync
{
    /**
     * Journal transaction types whose bank/cash lines also move Payment Account balances.
     * Loan, cheque and staff advance types are posted by LoanService / ChequePoster / CashbookPoster through JournalPoster.
     */
    public const SYNCABLE_TYPES = ['manual_entry', 'transfer_entry', 'loan_disbursement', 'loan_repayment',
        'cheque_payment', 'cheque_bank_charge', 'staff_advance', 'cash_difference'];

    /**
     * Sync a single journal line to Payment Accounts when the COA matches a payment account.
     * Only SYNCABLE_TYPES (and their reversals, which keep the same transaction_type) are synced.
     */
    public function syncEntry(JournalEntry $entry): ?AccountTransaction
    {
        if (! $this->canSync()) {
            return null;
        }

        if (! $this->isSyncableType($entry)) {
            return null;
        }

        $amount = $this->lineAmount($entry);
        if ($amount <= 0) {
            $this->removeEntry($entry);

            return null;
        }

        $paymentAccountId = $this->resolvePaymentAccountId($entry);
        if (! $paymentAccountId) {
            $this->removeEntry($entry);

            return null;
        }

        $type = $this->paymentAccountType($entry);
        if (! $type) {
            return null;
        }

        $payload = [
            'amount' => $amount,
            'account_id' => $paymentAccountId,
            'type' => $type,
            'sub_type' => 'journal_manual_entry',
            'operation_date' => $entry->date ?: now(),
            'created_by' => $entry->created_by_id ?: (auth()->id() ?: 1),
            'note' => $this->buildNote($entry),
            'journal_entry_id' => $entry->id,
        ];

        $existing = AccountTransaction::withTrashed()
            ->where('journal_entry_id', $entry->id)
            ->first();

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $existing->fill($payload);
            $existing->save();

            return $existing;
        }

        return AccountTransaction::create($payload);
    }

    public function removeEntry(JournalEntry $entry): void
    {
        if (! $this->canSync() || empty($entry->id)) {
            return;
        }

        AccountTransaction::where('journal_entry_id', $entry->id)->delete();
    }

    /**
     * Sync many entries; returns [synced, skipped, errors].
     */
    public function syncMany($entries, bool $dryRun = false): array
    {
        $synced = 0;
        $skipped = 0;
        $errors = 0;

        foreach ($entries as $entry) {
            try {
                if (! $this->isSyncableType($entry)) {
                    $skipped++;
                    continue;
                }
                if ($this->lineAmount($entry) <= 0) {
                    $skipped++;
                    continue;
                }
                if (! $this->resolvePaymentAccountId($entry)) {
                    $skipped++;
                    continue;
                }

                $already = AccountTransaction::withTrashed()
                    ->where('journal_entry_id', $entry->id)
                    ->whereNull('deleted_at')
                    ->exists();
                if ($already) {
                    $skipped++;
                    continue;
                }

                if (! $dryRun) {
                    $this->syncEntry($entry);
                }
                $synced++;
            } catch (\Throwable $e) {
                $errors++;
                Log::warning('JournalPaymentAccountSync failed', [
                    'journal_entry_id' => $entry->id ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return compact('synced', 'skipped', 'errors');
    }

    public function normalizeName(string $name): string
    {
        $name = strtolower(trim($name));
        $name = preg_replace('/\s+/', ' ', $name) ?? $name;

        return $name;
    }

    protected function isSyncableType(JournalEntry $entry): bool
    {
        return in_array($entry->transaction_type ?? '', self::SYNCABLE_TYPES, true);
    }

    protected function canSync(): bool
    {
        return Schema::hasColumn('account_transactions', 'journal_entry_id')
            && Schema::hasTable('accounts');
    }

    protected function lineAmount(JournalEntry $entry): float
    {
        $debit = (float) ($entry->debit ?? 0);
        $credit = (float) ($entry->credit ?? 0);

        return round(max($debit, $credit), 4);
    }

    /**
     * Journal credit (asset out) → payment debit (balance ↓)
     * Journal debit (asset in) → payment credit (balance ↑)
     */
    protected function paymentAccountType(JournalEntry $entry): ?string
    {
        $debit = (float) ($entry->debit ?? 0);
        $credit = (float) ($entry->credit ?? 0);

        if ($credit > 0.00009) {
            return 'debit';
        }
        if ($debit > 0.00009) {
            return 'credit';
        }

        return null;
    }

    protected function resolvePaymentAccountId(JournalEntry $entry): ?int
    {
        $coa = $entry->relationLoaded('chart_of_account')
            ? $entry->chart_of_account
            : ChartOfAccount::find($entry->chart_of_account_id);

        if (! $coa || empty($coa->id)) {
            return null;
        }

        if (! empty($coa->payment_account_id)) {
            $linked = Account::where('id', $coa->payment_account_id)
                ->where('is_closed', 0)
                ->first();

            return $linked ? (int) $linked->id : null;
        }

        $businessId = $coa->business_id;
        if (empty($businessId) && ! empty($entry->location_id)) {
            $businessId = \DB::table('business_locations')
                ->where('id', $entry->location_id)
                ->value('business_id');
        }

        if (empty($businessId)) {
            return null;
        }

        $needle = $this->normalizeName((string) $coa->name);
        if ($needle === '') {
            return null;
        }

        $accounts = Account::where('business_id', $businessId)
            ->where('is_closed', 0)
            ->get(['id', 'name']);

        $matches = $accounts->filter(function ($account) use ($needle) {
            return $this->normalizeName((string) $account->name) === $needle;
        })->values();

        if ($matches->isEmpty()) {
            return null;
        }

        if ($matches->count() > 1) {
            Log::warning('JournalPaymentAccountSync: duplicate payment account names', [
                'coa' => $coa->name,
                'matches' => $matches->pluck('id')->all(),
            ]);
        }

        return (int) $matches->first()->id;
    }

    protected function buildNote(JournalEntry $entry): string
    {
        $parts = ['Journal '.$entry->transaction_number];
        if (! empty($entry->notes)) {
            $parts[] = trim((string) $entry->notes);
        }

        return implode(' — ', $parts);
    }
}
