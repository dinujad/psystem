<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Services\Posting\AutoPostingService;
use Modules\Accounting\Utils\TransactionAccountMap;

/**
 * Checks a business's ledger and repairs data written by older code:
 *
 *  1. Opening balances were posted one-sided, always as a credit and without a
 *     location. They are re-posted from each account's saved opening balance,
 *     on the account's normal side, against Opening Balance Equity.
 *  2. Sales / purchases / expenses were posted one-sided (only the sales or
 *     expense line) and payments were never posted. Every posted or mapped
 *     transaction is re-posted by AutoPostingService as a balanced entry.
 *     Purchase orders are removed from the ledger.
 *  3. Any other journal that still does not balance gets a balancing line in
 *     "Suspense (needs review)" so the books balance and the amount is visible.
 *  4. Lines without a location get the business's first location.
 */
class LedgerRepairService
{
    private $ledger;
    private $accounts;
    private $poster;
    private $autoPosting;
    private $map;

    public function __construct(LedgerService $ledger, AccountProvisioner $accounts, JournalPoster $poster,
        AutoPostingService $autoPosting, TransactionAccountMap $map)
    {
        $this->ledger = $ledger;
        $this->accounts = $accounts;
        $this->poster = $poster;
        $this->autoPosting = $autoPosting;
        $this->map = $map;
    }

    /** Health figures shown on the Accounting settings page. */
    public function check(int $businessId): array
    {
        $unbalanced = $this->ledger->unbalancedTransactions($businessId);
        $totals = $this->ledger->entries($businessId)
            ->selectRaw('COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit')
            ->first();

        $legacy = $this->ledger->entries($businessId)
            ->where('je.transaction_type', 'like', 'map\_%')
            ->count();

        $openingMismatch = 0;
        foreach (ChartOfAccount::where('business_id', $businessId)->get(['id', 'account_type', 'opening_balance']) as $account) {
            if (abs($this->postedOpening($businessId, $account) - (float) $account->opening_balance) > 0.005) {
                $openingMismatch++;
            }
        }

        $difference = round((float) $totals->debit - (float) $totals->credit, 2);

        return [
            'total_debit' => round((float) $totals->debit, 2),
            'total_credit' => round((float) $totals->credit, 2),
            'difference' => $difference,
            'unbalanced_count' => $unbalanced->count(),
            'legacy_count' => $legacy,
            'opening_mismatch' => $openingMismatch,
            'healthy' => abs($difference) < 0.01 && $unbalanced->isEmpty() && $legacy === 0 && $openingMismatch === 0,
        ];
    }

    public function repair(int $businessId, ?callable $progress = null): array
    {
        $result = ['opening_balances' => 0, 'transactions' => 0, 'removed_legacy' => 0, 'suspense' => 0, 'locations' => 0];
        $currencyId = (int) DB::table('business')->where('id', $businessId)->value('currency_id');
        $locationId = DB::table('business_locations')->where('business_id', $businessId)->orderBy('id')->value('id');
        if (empty($locationId)) {
            return $result;
        }

        $result['locations'] = $this->fillLocations($businessId, (int) $locationId);
        $result['opening_balances'] = $this->repostOpeningBalances($businessId, $currencyId, (int) $locationId);

        $result['transactions'] = $this->repostTransactions($businessId, $progress);
        $result['removed_legacy'] = $this->removeLeftoverLegacy($businessId);
        $result['suspense'] = $this->balanceRemaining($businessId, $currencyId, (int) $locationId);

        return $result;
    }

    private function fillLocations(int $businessId, int $locationId): int
    {
        return DB::table('journal_entries as je')
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'je.chart_of_account_id')
            ->where('coa.business_id', $businessId)
            ->whereNull('je.location_id')
            ->update(['je.location_id' => $locationId]);
    }

    /** Opening balance as currently posted for an account (normal side). */
    private function postedOpening(int $businessId, $account): float
    {
        $row = $this->ledger->entries($businessId)
            ->where('je.chart_of_account_id', $account->id)
            ->where('je.transaction_type', 'opening_balance_entry')
            ->selectRaw('COALESCE(SUM(je.debit),0) as debit, COALESCE(SUM(je.credit),0) as credit')
            ->first();

        return LedgerService::normalBalance((string) $account->account_type, (float) $row->debit, (float) $row->credit);
    }

    private function repostOpeningBalances(int $businessId, int $currencyId, int $locationId): int
    {
        $count = 0;
        $accounts = ChartOfAccount::where('business_id', $businessId)->get();

        foreach ($accounts as $account) {
            $amount = round((float) $account->opening_balance, 4);
            $posted = $this->postedOpening($businessId, $account);
            $balancedAlready = $this->openingIsBalanced($account->id);

            if (abs($posted - $amount) <= 0.005 && $balancedAlready) {
                continue;
            }

            DB::transaction(function () use ($account, $amount, $currencyId, $locationId, $businessId) {
                $this->postOpeningBalance($account, $amount, $currencyId, $locationId, $businessId);
            });
            $count++;
        }

        return $count;
    }

    private function openingIsBalanced(int $accountId): bool
    {
        $numbers = JournalEntry::where('chart_of_account_id', $accountId)
            ->where('transaction_type', 'opening_balance_entry')
            ->pluck('transaction_number')
            ->unique();

        foreach ($numbers as $number) {
            $row = JournalEntry::where('transaction_number', $number)->where('reversed', 0)
                ->selectRaw('COALESCE(SUM(debit),0) as debit, COALESCE(SUM(credit),0) as credit')
                ->first();
            if (abs((float) $row->debit - (float) $row->credit) > 0.005) {
                return false;
            }
        }

        return true;
    }

    /**
     * Replace an account's opening balance journal with a balanced one
     * (account on its normal side, Opening Balance Equity on the other).
     * Also used by the Chart of Accounts screens.
     */
    public function postOpeningBalance(ChartOfAccount $account, float $amount, int $currencyId, int $locationId, int $businessId, ?string $date = null): void
    {
        $numbers = JournalEntry::where('chart_of_account_id', $account->id)
            ->where('transaction_type', 'opening_balance_entry')
            ->pluck('transaction_number')
            ->unique()
            ->filter();
        foreach ($numbers as $number) {
            $this->poster->delete($number, $businessId);
            // Old lines without a location are not found by the location-scoped delete.
            JournalEntry::where('transaction_number', $number)->delete();
        }

        if (abs($amount) < 0.00001) {
            return;
        }

        $equity = $this->accounts->system($businessId, $currencyId, AccountProvisioner::OPENING_BALANCE_EQUITY);
        if ((int) $equity->id === (int) $account->id) {
            return;
        }

        $accountSide = LedgerService::isDebitNormal((string) $account->account_type) ? 'debit' : 'credit';
        if ($amount < 0) {
            $accountSide = $accountSide === 'debit' ? 'credit' : 'debit';
            $amount = abs($amount);
        }
        $equitySide = $accountSide === 'debit' ? 'credit' : 'debit';

        $this->poster->post([
            'location_id' => $locationId,
            'currency_id' => $currencyId,
            'date' => $date ?: optional($account->created_at)->format('Y-m-d') ?: date('Y-m-d'),
            'transaction_type' => 'opening_balance_entry',
            'reference' => 'Opening balance',
            'notes' => 'Opening balance — '.$account->name,
        ], [
            ['account_id' => $account->id, $accountSide => $amount],
            ['account_id' => $equity->id, $equitySide => $amount],
        ]);
    }

    private function repostTransactions(int $businessId, ?callable $progress): int
    {
        $types = [];
        foreach (['sale', 'purchase', 'expense'] as $category) {
            if ($this->map->defaultFor($businessId, $category)) {
                $types = array_merge($types, $this->autoPosting->typesForCategory($category));
            }
        }

        $count = 0;
        DB::table('transactions')
            ->where('business_id', $businessId)
            ->where(function ($q) use ($types) {
                $q->whereNotNull('journal_entry_id');
                if (! empty($types)) {
                    $q->orWhereIn('type', $types);
                }
            })
            ->whereIn('type', array_keys(AutoPostingService::TYPES))
            ->orderBy('id')
            ->select('id')
            ->chunkById(200, function ($rows) use (&$count, $progress) {
                foreach ($rows as $row) {
                    try {
                        $this->autoPosting->syncTransaction((int) $row->id);
                        $count++;
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
                if ($progress) {
                    $progress($count);
                }
            });

        // Purchase orders must not be in the ledger.
        DB::table('transactions')
            ->where('business_id', $businessId)
            ->where('type', 'purchase_order')
            ->whereNotNull('journal_entry_id')
            ->update(['journal_entry_id' => null]);

        return $count;
    }

    /** Old one-sided postings no transaction points to any more (e.g. purchase orders). */
    private function removeLeftoverLegacy(int $businessId): int
    {
        $numbers = $this->ledger->entries($businessId)
            ->where('je.transaction_type', 'like', 'map\_%')
            ->pluck('je.transaction_number')
            ->unique()
            ->filter();

        $removed = 0;
        foreach ($numbers as $number) {
            $linked = DB::table('transactions')
                ->whereIn('journal_entry_id', JournalEntry::where('transaction_number', $number)->pluck('id'))
                ->exists();
            if ($linked) {
                continue;
            }
            $removed += JournalEntry::where('transaction_number', $number)->delete();
        }

        return $removed;
    }

    /** Add a Suspense line to every journal that still does not balance. */
    private function balanceRemaining(int $businessId, int $currencyId, int $locationId): int
    {
        $count = 0;

        foreach ($this->ledger->unbalancedTransactions($businessId) as $row) {
            DB::transaction(function () use ($row, $businessId, $currencyId, $locationId, &$count) {
                // Old reconcile code wrote negative debits; store them as positive credits.
                $lines = JournalEntry::where('transaction_number', $row->transaction_number)->where('reversed', 0)->get();
                foreach ($lines as $line) {
                    if ((float) $line->debit < 0) {
                        $line->credit = abs((float) $line->debit) + (float) $line->credit;
                        $line->debit = null;
                        $line->save();
                    } elseif ((float) $line->credit < 0) {
                        $line->debit = abs((float) $line->credit) + (float) $line->debit;
                        $line->credit = null;
                        $line->save();
                    }
                }

                $debit = (float) $lines->sum('debit');
                $credit = (float) $lines->sum('credit');
                $diff = round($debit - $credit, 4);
                if (abs($diff) <= 0.005) {
                    return;
                }

                $suspense = $this->accounts->system($businessId, $currencyId, AccountProvisioner::SUSPENSE);
                $first = $lines->first();

                $entry = new JournalEntry();
                $entry->created_by_id = $first->created_by_id;
                $entry->transaction_number = $row->transaction_number;
                $entry->payment_detail_id = $first->payment_detail_id;
                $entry->location_id = $first->location_id ?: $locationId;
                $entry->currency_id = $first->currency_id ?: $currencyId;
                $entry->chart_of_account_id = $suspense->id;
                $entry->transaction_type = $first->transaction_type;
                $entry->transaction_sub_type = $first->transaction_sub_type;
                $entry->name = 'suspense';
                $entry->date = $first->date;
                $entry->month = $first->month;
                $entry->year = $first->year;
                $entry->reference = $first->reference;
                $entry->debit = $diff < 0 ? abs($diff) : null;
                $entry->credit = $diff > 0 ? $diff : null;
                $entry->manual_entry = 0;
                $entry->reversed = 0;
                $entry->reversible = 0;
                $entry->notes = 'Balancing line added by ledger repair — this journal was one-sided. Move it to the right account.';
                $entry->save();
                $count++;
            });
        }

        return $count;
    }
}
