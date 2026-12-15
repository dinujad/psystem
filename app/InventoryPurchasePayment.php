<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class InventoryPurchasePayment extends Model
{
    protected $table = 'inventory_purchase_payments';

    protected $fillable = [
        'inventory_purchase_id',
        'amount',
        'paid_on',
        'method',
        'account_id',
        'cheque_number',
        'cheque_date',
        'cheque_cleared_at',
        'cheque_cancelled_at',
        'cheque_return_reason',
        'reference_no',
        'attachment',
        'note',
        'created_by',
        'transaction_payment_id',
    ];

    protected $casts = [
        'amount' => 'float',
        'paid_on' => 'date',
        'cheque_date' => 'date',
        'cheque_cleared_at' => 'datetime',
        'cheque_cancelled_at' => 'datetime',
    ];

    public function purchase()
    {
        return $this->belongsTo(InventoryPurchase::class, 'inventory_purchase_id');
    }

    public function isChequePending(): bool
    {
        return $this->method === 'cheque' && empty($this->cheque_cleared_at) && empty($this->cheque_cancelled_at);
    }

    /** Returned or cancelled: it pays nothing and the purchase amount is open again. */
    public function isChequeCancelled(): bool
    {
        return $this->method === 'cheque' && ! empty($this->cheque_cancelled_at);
    }

    /** False until the cheque returns migration has run. */
    public static function tracksReturns(): bool
    {
        return \Schema::hasColumn('inventory_purchase_payments', 'cheque_cancelled_at');
    }

    /** Issued, not paid by the bank yet, and not cancelled. */
    public function scopePendingCheques($query)
    {
        $query->where('inventory_purchase_payments.method', 'cheque')
            ->whereNull('inventory_purchase_payments.cheque_cleared_at');

        return self::tracksReturns() ? $query->whereNull('inventory_purchase_payments.cheque_cancelled_at') : $query;
    }

    /** "cheque (pending)" / "cheque (returned)" for lists; otherwise just the method. */
    public function methodLabel(): string
    {
        if ($this->isChequePending()) {
            return 'cheque (pending)';
        }

        return $this->isChequeCancelled() ? 'cheque (returned)' : (string) $this->method;
    }

    /**
     * Closed by the cheque-tracking migration (cleared at exactly midnight), not by a person.
     */
    public function wasAutoCleared(): bool
    {
        return $this->method === 'cheque'
            && ! empty($this->cheque_cleared_at)
            && $this->cheque_cleared_at->format('H:i:s') === '00:00:00';
    }

    public function isChequeCleared(): bool
    {
        return $this->method !== 'cheque' || ! empty($this->cheque_cleared_at);
    }
}
