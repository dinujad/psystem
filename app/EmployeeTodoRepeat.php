<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** A to-do or a whole template that comes back every week by itself. */
class EmployeeTodoRepeat extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['days' => 'array', 'needs_check' => 'boolean'];

    public function template()
    {
        return $this->belongsTo(WeeklyPlanTemplate::class, 'template_id');
    }

    public function label(): string
    {
        if ($this->template_id) {
            return 'Template: '.($this->template ? $this->template->name : 'removed');
        }

        return $this->title;
    }

    public function when(): string
    {
        $days = $this->days ?: [];
        if ($this->template_id) {
            return 'Every week';
        }
        if (count($days) === 7) {
            return 'Every day';
        }

        return 'Every '.implode(', ', array_map(fn ($d) => EmployeeWeeklyPlan::dayShortLabels()[$d] ?? '', $days));
    }
}
