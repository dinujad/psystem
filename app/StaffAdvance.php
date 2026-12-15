<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class StaffAdvance extends Model
{
    public const GIVEN = 'given';
    public const RETURNED = 'returned';
    public const SALARY = 'salary';

    protected $guarded = ['id'];

    protected $casts = [
        'date' => 'date',
        'amount' => 'float',
    ];

    public function employee()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** What this person still has to pay back. */
    public static function outstanding(int $businessId, int $userId): float
    {
        $rows = self::where('business_id', $businessId)->where('user_id', $userId)->get(['type', 'amount']);

        return round($rows->sum(function ($row) {
            return $row->type === self::GIVEN ? $row->amount : -$row->amount;
        }), 2);
    }
}
