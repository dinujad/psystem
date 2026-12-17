<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** "I need help", "Material is over" or "The machine broke", from somebody at work. */
class HelpRequest extends Model
{
    public const KINDS = ['help' => 'Need help', 'material' => 'Material is over', 'machine' => 'Machine broke down'];

    protected $guarded = ['id'];

    protected $casts = ['paused' => 'array', 'handled_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function handler()
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function job()
    {
        return $this->belongsTo(ProductionJob::class, 'job_id');
    }

    public function machine()
    {
        return $this->belongsTo(ProductionMachine::class, 'machine_id');
    }
}
