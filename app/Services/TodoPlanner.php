<?php

namespace App\Services;

use App\EmployeeTodoRepeat;
use App\EmployeeWeeklyPlan;
use App\EmployeeWeeklyPlanItem;
use App\User;
use Illuminate\Support\Facades\Cache;

/** Keeps the plans of this week ready: open to-dos of earlier weeks come along, repeating ones are added. */
class TodoPlanner
{
    private const CARRY_DAYS = 56;

    /** Runs once a day, by the first page or the scheduler that needs it. */
    public static function prepare(int $businessId): void
    {
        $key = 'todo_plans_ready_'.$businessId.'_'.now()->toDateString();
        if (! Cache::add($key, 1, 86400)) {
            return;
        }
        try {
            $planner = new self;
            $planner->carry($businessId);
            foreach (EmployeeTodoRepeat::where('business_id', $businessId)->get() as $repeat) {
                $planner->repeat($repeat);
            }
        } catch (\Throwable $e) {
            Cache::forget($key);
            \Log::warning('To-do plans of the week not prepared: '.$e->getMessage());
        }
    }

    public static function plan(int $businessId, int $employeeId, string $week, int $createdBy): EmployeeWeeklyPlan
    {
        return EmployeeWeeklyPlan::firstOrCreate(
            ['business_id' => $businessId, 'employee_id' => $employeeId, 'week_start_date' => $week],
            ['created_by' => $createdBy]
        );
    }

    /** Moves what is not finished into this week. The real day stays on it, so it is late only once. */
    public function carry(int $businessId): int
    {
        $week = EmployeeWeeklyPlan::normalizeWeekStart();
        $active = User::where('business_id', $businessId)->where('status', 'active')->pluck('id')->all();
        $plans = EmployeeWeeklyPlan::where('business_id', $businessId)->whereIn('employee_id', $active)
            ->where('week_start_date', '<', $week->toDateString())
            ->where('week_start_date', '>=', $week->copy()->subDays(self::CARRY_DAYS)->toDateString())->get()->keyBy('id');
        // A missed daily job is not done twice the next day, so repeating to-dos stay in their week.
        $items = EmployeeWeeklyPlanItem::whereIn('employee_weekly_plan_id', $plans->keys()->all())
            ->where('is_completed', 0)->where('source', '!=', 'recurring')->orderBy('id')->get();
        foreach ($items as $item) {
            $old = $plans->get($item->employee_weekly_plan_id);
            $plan = self::plan($businessId, (int) $old->employee_id, $week->toDateString(), (int) $old->created_by);
            $item->update([
                'carried_due' => EmployeeTodoPerformance::plannedDate($item, $old),
                'employee_weekly_plan_id' => $plan->id,
                'day_of_week' => now()->dayOfWeekIso,
            ]);
        }

        return $items->count();
    }

    /** Adds a repeating to-do or template to this week, once. Days that are over are left out. */
    public function repeat(EmployeeTodoRepeat $repeat): int
    {
        $week = EmployeeWeeklyPlan::normalizeWeekStart();
        $weekDate = $week->toDateString();
        if ($repeat->last_week && substr($repeat->last_week, 0, 10) >= $weekDate) {
            return 0;
        }
        if (! User::where('id', $repeat->employee_id)->where('status', 'active')->exists()) {
            return 0;
        }
        $lines = [];
        if ($repeat->template_id) {
            foreach ($repeat->template ? $repeat->template->items : [] as $line) {
                $lines[] = [
                    'category_id' => $line->category_id, 'day_of_week' => (int) $line->day_of_week, 'title' => $line->title, 'description' => $line->description,
                    'task_time' => $line->task_time, 'checklist_count' => $line->checklist_count, 'allocated_minutes' => max(1, (int) ($line->allocated_minutes ?: 60)), 'sort_order' => $line->sort_order,
                ];
            }
        } else {
            foreach ($repeat->days ?: [] as $day) {
                $lines[] = [
                    'category_id' => $repeat->category_id, 'day_of_week' => (int) $day, 'title' => $repeat->title, 'description' => $repeat->description,
                    'task_time' => $repeat->task_time, 'checklist_count' => 1, 'allocated_minutes' => (int) $repeat->allocated_minutes, 'sort_order' => 50,
                ];
            }
        }
        $from = max(now()->toDateString(), substr($repeat->starts_on, 0, 10));
        $plan = self::plan((int) $repeat->business_id, (int) $repeat->employee_id, $weekDate, (int) $repeat->created_by);
        $added = 0;
        foreach ($lines as $line) {
            $date = $week->copy()->addDays($line['day_of_week'] - 1)->toDateString();
            $there = EmployeeWeeklyPlanItem::where('employee_weekly_plan_id', $plan->id)->where('day_of_week', $line['day_of_week'])
                ->where('category_id', $line['category_id'])->where('title', $line['title'])->whereNull('carried_due')->exists();
            if ($date < $from || $there) {
                continue;
            }
            EmployeeWeeklyPlanItem::create($line + [
                'employee_weekly_plan_id' => $plan->id, 'completed_count' => 0, 'is_completed' => false, 'status' => 'pending',
                'source' => 'recurring', 'needs_check' => (bool) $repeat->needs_check, 'assigned_by' => $repeat->created_by,
            ]);
            $added++;
        }
        $repeat->update(['last_week' => $weekDate]);

        return $added;
    }
}
