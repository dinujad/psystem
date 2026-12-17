<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** A job or to-do somebody went home without finishing, with what they said about it and what the manager did. */
class WorkLeftover extends Model
{
    public const CHOICES = [
        'continue' => 'I will continue tomorrow',
        'give' => 'Give it to somebody else',
        'blocked' => 'Blocked, cannot go on',
        'none' => 'Went home without saying',
    ];

    public const OUTCOMES = [
        'continued' => 'Continued', 'reassigned' => 'Given to another person', 'kept' => 'Kept for the same person',
        'extended' => 'Due date moved', 'finished' => 'Finished',
    ];

    protected $guarded = ['id'];

    protected $casts = ['day' => 'date', 'handled_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function toUser()
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function handler()
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function job()
    {
        return $this->belongsTo(ProductionJob::class, 'job_id');
    }

    public function item()
    {
        return $this->belongsTo(EmployeeWeeklyPlanItem::class, 'item_id');
    }
}
