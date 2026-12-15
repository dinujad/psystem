<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** Tea, lunch or another break of one person. */
class WorkBreak extends Model
{
    public const KINDS = ['tea' => 'Tea', 'lunch' => 'Lunch', 'other' => 'Other'];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime', 'auto_ended' => 'boolean', 'paused' => 'array'];

    public function label(): string
    {
        return (self::KINDS[$this->kind] ?? 'Other').' break';
    }
}
