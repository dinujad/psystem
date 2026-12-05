<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ledger data fixes that are safe to apply automatically:
 *
 * 1. Reversals: the reversed original lines were already excluded from balances
 *    (reversed = 1), but their reversal lines were still counted, so reversed
 *    journals affected balances twice in the opposite direction. Reversal lines
 *    are now marked reversed as well, so original + reversal cancel out.
 *    A reversal line shares its original's payment_detail_id but has a different
 *    transaction_number.
 *
 * 2. Transfers: the "Transfer from" account was debited and "Transfer to"
 *    credited, i.e. money moved the wrong way. Lines that contradict the saved
 *    transfer record are swapped. The amount column is widened to decimal.
 */
return new class extends Migration
{
    public function up()
    {
        if (Schema::hasTable('journal_entries')) {
            $originals = DB::table('journal_entries')
                ->where('reversed', 1)
                ->whereNotNull('payment_detail_id')
                ->select('payment_detail_id', 'transaction_number')
                ->distinct()
                ->get();

            foreach ($originals as $original) {
                DB::table('journal_entries')
                    ->where('payment_detail_id', $original->payment_detail_id)
                    ->where('transaction_number', '!=', $original->transaction_number)
                    ->where('reversed', 0)
                    ->update(['reversed' => 1, 'reversible' => 0]);
            }
        }

        if (Schema::hasTable('transfers')) {
            try {
                DB::statement('ALTER TABLE transfers MODIFY amount DECIMAL(22,4) NOT NULL DEFAULT 0');
            } catch (\Throwable $e) {
                // Non-MySQL drivers: leave the column as is.
            }

            $transfers = DB::table('transfers')->get(['journal_transaction_number', 'transfer_from_id', 'transfer_to_id']);
            foreach ($transfers as $transfer) {
                $fromDebited = DB::table('journal_entries')
                    ->where('transaction_number', $transfer->journal_transaction_number)
                    ->where('chart_of_account_id', $transfer->transfer_from_id)
                    ->where('debit', '>', 0)
                    ->exists();

                if (! $fromDebited || (int) $transfer->transfer_from_id === (int) $transfer->transfer_to_id) {
                    continue;
                }

                // Swap row by row (MySQL applies SET a=b, b=a left to right).
                $lines = DB::table('journal_entries')
                    ->where('transaction_number', $transfer->journal_transaction_number)
                    ->whereIn('chart_of_account_id', [$transfer->transfer_from_id, $transfer->transfer_to_id])
                    ->get(['id', 'debit', 'credit']);
                foreach ($lines as $line) {
                    DB::table('journal_entries')->where('id', $line->id)->update([
                        'debit' => $line->credit,
                        'credit' => $line->debit,
                    ]);
                }
            }
        }
    }

    public function down()
    {
        // Data corrections are not reversed.
    }
};
