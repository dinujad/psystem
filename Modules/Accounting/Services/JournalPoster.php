<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\PaymentDetail;

/**
 * Posts one balanced, multi-line journal transaction (all lines share one
 * transaction_number) and keeps Payment Accounts in step via
 * JournalPaymentAccountSync.
 *
 * Callers must wrap calls in their own DB transaction.
 */
class JournalPoster
{
    private const EPSILON = 0.005;

    /** @var JournalPaymentAccountSync */
    private $paymentSync;

    public function __construct(JournalPaymentAccountSync $paymentSync)
    {
        $this->paymentSync = $paymentSync;
    }

    /**
     * @param  array  $header  location_id, currency_id, date (Y-m-d), transaction_type,
     *                         transaction_sub_type?, reference?, notes?, payment_type_id?, created_by?,
     *                         reversible? (true = may be reversed from Journal Entries)
     * @param  array  $lines  each: account_id, debit?, credit?, notes?, tag? (stored in journal_entries.name)
     * @return string the transaction number
     */
    public function post(array $header, array $lines): string
    {
        $lines = array_values(array_filter($lines, function ($line) {
            return round((float) ($line['debit'] ?? 0), 4) > 0 || round((float) ($line['credit'] ?? 0), 4) > 0;
        }));

        if (count($lines) < 2) {
            throw new InvalidArgumentException('A journal needs at least one debit and one credit line.');
        }

        $totalDebit = 0.0;
        $totalCredit = 0.0;
        foreach ($lines as $line) {
            if (empty($line['account_id'])) {
                throw new InvalidArgumentException('Every journal line needs an account.');
            }
            $totalDebit += round((float) ($line['debit'] ?? 0), 4);
            $totalCredit += round((float) ($line['credit'] ?? 0), 4);
        }

        if (abs($totalDebit - $totalCredit) > self::EPSILON) {
            throw new InvalidArgumentException(sprintf(
                'Journal is not balanced (debit %.2f, credit %.2f).',
                $totalDebit,
                $totalCredit
            ));
        }

        $transactionNumber = get_uniqid();
        [$year, $month] = explode('-', $header['date']);

        $createdBy = Auth::id() ?: ($header['created_by'] ?? null);

        $paymentDetail = new PaymentDetail();
        $paymentDetail->created_by_id = $createdBy;
        $paymentDetail->payment_type_id = $header['payment_type_id'] ?? null;
        $paymentDetail->transaction_type = 'journal_'.$header['transaction_type'];
        $paymentDetail->save();

        foreach ($lines as $line) {
            $entry = new JournalEntry();
            $entry->created_by_id = $createdBy;
            $entry->name = $line['tag'] ?? null;
            $entry->transaction_number = $transactionNumber;
            $entry->payment_detail_id = $paymentDetail->id;
            $entry->location_id = $header['location_id'];
            $entry->currency_id = $header['currency_id'];
            $entry->chart_of_account_id = $line['account_id'];
            $entry->transaction_type = $header['transaction_type'];
            $entry->transaction_sub_type = $header['transaction_sub_type'] ?? null;
            $entry->reference = $header['reference'] ?? null;
            $entry->date = $header['date'];
            $entry->year = $year;
            $entry->month = $month;
            $entry->debit = round((float) ($line['debit'] ?? 0), 4) ?: null;
            $entry->credit = round((float) ($line['credit'] ?? 0), 4) ?: null;
            // Posted by a module screen: edit/reverse/delete happen there, not
            // from the generic journal screens.
            $entry->manual_entry = 0;
            $entry->reversed = 0;
            $entry->reversible = empty($header['reversible']) ? 0 : 1;
            $entry->notes = $line['notes'] ?? ($header['notes'] ?? null);
            $entry->save();

            $this->paymentSync->syncEntry($entry);
        }

        return $transactionNumber;
    }

    /**
     * Remove a transaction posted by post(), including its Payment Account rows.
     */
    public function delete(?string $transactionNumber, int $businessId): void
    {
        if (empty($transactionNumber)) {
            return;
        }

        $entries = JournalEntry::query()
            ->join('business_locations', 'business_locations.id', '=', 'journal_entries.location_id')
            ->where('journal_entries.transaction_number', $transactionNumber)
            ->where('business_locations.business_id', $businessId)
            ->select('journal_entries.*')
            ->get();

        foreach ($entries as $entry) {
            $this->paymentSync->removeEntry($entry);
        }

        $paymentDetailIds = $entries->pluck('payment_detail_id')->filter()->unique();

        JournalEntry::whereIn('id', $entries->pluck('id'))->delete();

        if ($paymentDetailIds->isNotEmpty()) {
            PaymentDetail::whereIn('id', $paymentDetailIds)->delete();
        }
    }
}
