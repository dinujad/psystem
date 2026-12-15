<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * A cheque we issued that does not belong to a purchase in the system.
 *
 *  pending           -> cleared   the bank paid it
 *  pending / cleared -> returned  the bank returned it, the money is still owed
 *  returned          -> pending   the payee banks it again, or gets a new cheque
 *  any               -> settled   paid another way (cash, transfer, card)
 *  any               -> void      entered by mistake / nothing is owed
 */
class IssuedCheque extends Model
{
    public const PENDING = 'pending';
    public const CLEARED = 'cleared';
    public const RETURNED = 'returned';
    public const SETTLED = 'settled';
    public const VOID = 'void';

    public const PURPOSE_OLD_BILL = 'old_bill';
    public const PURPOSE_SUPPLIER_BALANCE = 'supplier_balance';
    public const PURPOSE_ACCOUNT = 'account';

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'float',
        'cheque_date' => 'date',
        'issue_date' => 'date',
        'settled_on' => 'date',
        'returned_on' => 'date',
    ];

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
