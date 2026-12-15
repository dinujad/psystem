<?php

namespace App\Utils;

use App\AccountTransaction;
use App\BusinessLocation;
use App\InventoryPurchase;
use App\InventoryPurchasePayment;
use App\Transaction;
use App\TransactionPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RawMaterialAccounting
{
    public static function backfill(int $businessId): void
    {
        if (! Schema::hasColumn('inventory_purchases', 'transaction_id')) {
            return;
        }

        $purchases = InventoryPurchase::where('business_id', $businessId)
            ->whereNull('transaction_id')
            ->with('payments')
            ->limit(100)
            ->get();

        foreach ($purchases as $purchase) {
            self::syncPurchase($purchase);
            $purchase->refresh();
            foreach ($purchase->payments as $payment) {
                self::syncPayment($purchase, $payment);
            }
        }

        if (! Schema::hasColumn('inventory_purchase_payments', 'transaction_payment_id')) {
            return;
        }

        $hasCleared = Schema::hasColumn('inventory_purchase_payments', 'cheque_cleared_at');

        $payments = InventoryPurchasePayment::whereNull('transaction_payment_id')
            ->when($hasCleared, function ($query) {
                // Pending cheques are not money out yet, so they are not posted.
                $query->where(function ($q) {
                    $q->where('method', '!=', 'cheque')->orWhereNotNull('cheque_cleared_at');
                });
            })
            ->whereHas('purchase', function ($query) use ($businessId) {
                $query->where('business_id', $businessId)->whereNotNull('transaction_id');
            })
            ->with('purchase')
            ->limit(100)
            ->get();

        foreach ($payments as $payment) {
            self::syncPayment($payment->purchase, $payment);
        }

        if (! $hasCleared) {
            return;
        }

        // Older code posted some pending cheques (and kept reopened ones posted): take them back out.
        $wronglyPosted = InventoryPurchasePayment::whereNotNull('transaction_payment_id')
            ->where('method', 'cheque')
            ->whereNull('cheque_cleared_at')
            ->whereHas('purchase', function ($query) use ($businessId) {
                $query->where('business_id', $businessId);
            })
            ->with('purchase')
            ->limit(100)
            ->get();

        foreach ($wronglyPosted as $payment) {
            DB::transaction(function () use ($payment) {
                self::unsyncPayment($payment->purchase, $payment);
            });
        }
    }

    /**
     * Remove a payment from the accounts (bank account entry, ledger posting and the
     * linked purchase payment). Used when a cheque goes back to pending or is cancelled.
     */
    public static function unsyncPayment(InventoryPurchase $purchase, InventoryPurchasePayment $payment): void
    {
        if (
            ! Schema::hasColumn('inventory_purchase_payments', 'transaction_payment_id')
            || empty($payment->transaction_payment_id)
        ) {
            return;
        }

        $transactionPayment = TransactionPayment::where('business_id', $purchase->business_id)
            ->where('id', $payment->transaction_payment_id)
            ->first();

        $payment->transaction_payment_id = null;
        $payment->save();

        if (! $transactionPayment) {
            return;
        }

        AccountTransaction::where('transaction_payment_id', $transactionPayment->id)->delete();

        if (Transaction::where('id', $transactionPayment->transaction_id)->exists()) {
            // Same path as deleting a payment by hand: logs it and clears the ledger posting.
            TransactionPayment::deletePayment($transactionPayment);
        } else {
            $transactionPayment->delete();
        }

        if (! empty($purchase->transaction_id)) {
            Transaction::where('id', $purchase->transaction_id)->update([
                'payment_status' => $purchase->payment_status ?: 'due',
            ]);
        }
    }

    public static function syncPurchase(InventoryPurchase $purchase, array $chosenAccounts = []): void
    {
        if (! Schema::hasColumn('inventory_purchases', 'transaction_id')) {
            return;
        }

        $existing = $purchase->transaction_id
            ? Transaction::where('business_id', $purchase->business_id)->where('id', $purchase->transaction_id)->first()
            : null;

        $locationId = $existing
            ? $existing->location_id
            : BusinessLocation::where('business_id', $purchase->business_id)->orderBy('id')->value('id');

        if (empty($locationId)) {
            return;
        }

        $totalBeforeTax = $purchase->total_before_tax !== null
            ? (float) $purchase->total_before_tax
            : (float) $purchase->total_amount;

        $payload = [
            'business_id' => $purchase->business_id,
            'location_id' => $locationId,
            'type' => 'purchase',
            'sub_type' => 'raw_material',
            'status' => $purchase->status === 'ordered' ? 'ordered' : 'received',
            'payment_status' => $purchase->payment_status ?: 'due',
            'contact_id' => $purchase->contact_id,
            'ref_no' => $purchase->ref_no,
            'transaction_date' => $purchase->purchase_date ? $purchase->purchase_date->format('Y-m-d').' 00:00:00' : now(),
            'total_before_tax' => $totalBeforeTax,
            'discount_type' => $purchase->discount_type,
            'discount_amount' => (float) ($purchase->discount_amount ?? 0),
            'tax_id' => $purchase->tax_id,
            'tax_amount' => (float) ($purchase->tax_amount ?? 0),
            'final_total' => $purchase->total_amount,
            'pay_term_number' => $purchase->pay_term_number,
            'pay_term_type' => $purchase->pay_term_type,
            'exchange_rate' => 1,
            'additional_notes' => 'Raw material purchase',
            'created_by' => $purchase->created_by,
        ];

        if ($existing) {
            $existing->update($payload);
            $transaction = $existing;
        } else {
            $transaction = Transaction::create($payload);
            $purchase->transaction_id = $transaction->id;
            $purchase->save();
        }

        self::applyDefaultMap(
            'purchase',
            (int) $transaction->id,
            (int) $purchase->business_id,
            (int) (auth()->id() ?: $purchase->created_by),
            (int) $locationId,
            $chosenAccounts
        );
    }

    public static function syncPayment(InventoryPurchase $purchase, InventoryPurchasePayment $payment): void
    {
        if (! Schema::hasColumn('inventory_purchase_payments', 'transaction_payment_id')) {
            return;
        }

        $tracksCheques = Schema::hasColumn('inventory_purchase_payments', 'cheque_cleared_at');
        if ($tracksCheques && ! $payment->isChequeCleared()) {
            self::unsyncPayment($purchase, $payment);

            return;
        }

        // A cheque leaves the bank on the day it clears, not the day it was written.
        $paidOn = $tracksCheques && $payment->method === 'cheque' ? $payment->cheque_cleared_at : $payment->paid_on;

        if (empty($purchase->transaction_id)) {
            self::syncPurchase($purchase);
            $purchase->refresh();
        }

        if (empty($purchase->transaction_id)) {
            return;
        }

        $method = $payment->method === 'bank' ? 'bank_transfer' : $payment->method;
        if (! in_array($method, ['cash', 'card', 'cheque', 'bank_transfer', 'advance', 'other'], true)) {
            $method = 'other';
        }

        $payload = [
            'transaction_id' => $purchase->transaction_id,
            'business_id' => $purchase->business_id,
            'amount' => $payment->amount,
            'method' => $method,
            'paid_on' => $paidOn ? $paidOn->format('Y-m-d').' 00:00:00' : now(),
            'created_by' => $payment->created_by,
            'payment_for' => $purchase->contact_id,
            'note' => $payment->note,
            'payment_ref_no' => (Schema::hasColumn('inventory_purchase_payments', 'reference_no') && ! empty($payment->reference_no))
                ? $payment->reference_no
                : ('RMP-PAY-'.$payment->id),
        ];
        // Bill payments that use supplier advance must keep is_advance=0 (deposits use 1).
        if (Schema::hasColumn('transaction_payments', 'is_advance')) {
            $payload['is_advance'] = 0;
        }
        if (Schema::hasColumn('inventory_purchase_payments', 'cheque_number')) {
            $payload['cheque_number'] = $payment->cheque_number;
        }
        if (Schema::hasColumn('inventory_purchase_payments', 'account_id') && $method !== 'advance') {
            $payload['account_id'] = $payment->account_id;
        }

        $existing = $payment->transaction_payment_id
            ? TransactionPayment::where('business_id', $purchase->business_id)->where('id', $payment->transaction_payment_id)->first()
            : null;

        if ($existing) {
            $existing->update($payload);
            $transactionPayment = $existing;
        } else {
            $transactionPayment = TransactionPayment::create($payload);
            $payment->transaction_payment_id = $transactionPayment->id;
            $payment->save();
        }

        Transaction::where('id', $purchase->transaction_id)->update([
            'payment_status' => $purchase->payment_status ?: 'due',
        ]);

        if (
            $method !== 'advance'
            && ! empty($transactionPayment->account_id)
            && class_exists(AccountTransaction::class)
        ) {
            $existingAt = AccountTransaction::where('transaction_payment_id', $transactionPayment->id)->first();
            if ($existingAt) {
                AccountTransaction::updateAccountTransaction($transactionPayment, 'purchase');
            } else {
                AccountTransaction::createAccountTransaction([
                    'amount' => $transactionPayment->amount,
                    'account_id' => $transactionPayment->account_id,
                    'type' => 'debit',
                    'operation_date' => $transactionPayment->paid_on,
                    'created_by' => $transactionPayment->created_by,
                    'transaction_id' => $purchase->transaction_id,
                    'transaction_payment_id' => $transactionPayment->id,
                ]);
            }
        }

        $locationId = Transaction::where('id', $purchase->transaction_id)->value('location_id');
        if (empty($locationId)) {
            return;
        }

        self::applyDefaultMap(
            'purchase_payment',
            (int) $transactionPayment->id,
            (int) $purchase->business_id,
            (int) (auth()->id() ?: $payment->created_by),
            (int) $locationId
        );
    }

    private static function applyDefaultMap(string $type, int $id, int $businessId, int $userId, int $locationId, array $chosenAccounts = []): void
    {
        if (! class_exists(\Modules\Accounting\Utils\AccountingUtil::class)) {
            return;
        }

        $depositTo = $chosenAccounts['deposit_to'] ?? null;
        $paymentAccount = $chosenAccounts['payment_account'] ?? null;
        if (empty($depositTo) || empty($paymentAccount)) {
            $location = BusinessLocation::find($locationId);
            if (! $location || empty($location->accounting_default_map)) {
                return;
            }

            $map = json_decode($location->accounting_default_map, true);
            if (! is_array($map)) {
                return;
            }

            $key = $type === 'purchase_payment' ? 'purchase_payment' : 'purchases';
            $depositTo = $map[$key]['deposit_to'] ?? null;
            $paymentAccount = $map[$key]['payment_account'] ?? null;
        }
        if (empty($depositTo) || empty($paymentAccount)) {
            return;
        }

        try {
            (new \Modules\Accounting\Utils\AccountingUtil())->saveMap($type, $id, $userId, $businessId, $depositTo, $paymentAccount);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
