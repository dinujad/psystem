<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ProductionJobStage extends Model
{
    public $timestamps = false;
    protected $table = 'production_job_stages';

    protected $fillable = [
        'job_id', 'stage', 'notes', 'moved_by', 'started_at', 'completed_at',
        'task_started_at', 'task_ended_at',
        'stage_rate', 'stage_rate_notes',
        'quality_rating', 'quality_comment',
        'incoming_rating', 'incoming_comment', 'rated_by', 'is_rework',
    ];

    protected $casts = [
        'started_at'      => 'datetime',
        'completed_at'    => 'datetime',
        'task_started_at' => 'datetime',
        'task_ended_at'   => 'datetime',
        'stage_rate'      => 'float',
    ];

    public function getTaskDurationAttribute(): ?int
    {
        if (! $this->task_started_at) {
            return null;
        }
        if ($this->sessions->isNotEmpty()) {
            return (int) $this->sessions->sum(fn ($s) => $s->minutes());
        }

        // Work done before pauses were recorded.
        return $this->task_ended_at ? (int) $this->task_started_at->diffInMinutes($this->task_ended_at) : null;
    }

    public static function duration(?int $minutes): string
    {
        $minutes = (int) $minutes;

        return $minutes >= 60 ? intdiv($minutes, 60).'h '.($minutes % 60).'m' : $minutes.'m';
    }

    public function sessions()
    {
        return $this->hasMany(ProductionWorkSession::class, 'stage_id')->orderBy('started_at');
    }

    /** new, progress, paused or ready */
    public function workStatus(): string
    {
        if (! $this->task_started_at) {
            return 'new';
        }
        if ($this->task_ended_at) {
            return 'ready';
        }

        return $this->sessions->whereNull('ended_at')->isNotEmpty() ? 'progress' : 'paused';
    }

    public function job()
    {
        return $this->belongsTo(ProductionJob::class, 'job_id');
    }

    public function movedBy()
    {
        return $this->belongsTo(User::class, 'moved_by');
    }

    public function ratedBy()
    {
        return $this->belongsTo(User::class, 'rated_by');
    }
}
