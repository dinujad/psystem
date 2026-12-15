<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** One person working on one job, from Start or Continue until Pause or End. */
class ProductionWorkSession extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'auto_ended' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function stageRecord()
    {
        return $this->belongsTo(ProductionJobStage::class, 'stage_id');
    }

    public function minutes(): int
    {
        return (int) $this->started_at->diffInMinutes($this->ended_at ?: now());
    }
}
