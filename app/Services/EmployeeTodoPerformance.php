<?php

namespace App\Services;

use App\EmployeeTodoSession;
use App\EmployeeWeeklyPlan;
use App\EmployeeWeeklyPlanItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class EmployeeTodoPerformance
{
    private static ?bool $hasColumns = null;

    /** Finished in less than this part of the time allowed: the manager checks it. */
    public const QUICK_PART = 0.2;

    /** How long the employee can take back a wrong End. */
    public const UNDO_MINUTES = 30;

    /** A to-do is overdue only when its day is over and nobody has started it. */
    public function openStatus(EmployeeWeeklyPlanItem $item, ?EmployeeWeeklyPlan $plan = null): string
    {
        if ($item->started_at) {
            return self::running($item) ? 'in_progress' : 'paused';
        }
        $plan = $plan ?: $item->plan;

        return $plan && self::dueOn($item, $plan) < now()->toDateString() ? 'overdue' : 'pending';
    }

    /** The day it was planned for. A to-do from an earlier week keeps its real day. */
    public static function plannedDate(EmployeeWeeklyPlanItem $item, EmployeeWeeklyPlan $plan): string
    {
        return $item->carried_due ? substr((string) $item->carried_due, 0, 10)
            : date('Y-m-d', strtotime($plan->week_start_date->toDateString().' +'.max(0, $item->day_of_week - 1).' days'));
    }

    /** The day it has to be done. On a leave day it moves to the first day after the leave. */
    public static function dueOn(EmployeeWeeklyPlanItem $item, EmployeeWeeklyPlan $plan): string
    {
        return LeaveDays::dueOn((int) $plan->employee_id, self::plannedDate($item, $plan));
    }

    public static function running(EmployeeWeeklyPlanItem $item): bool
    {
        return EmployeeTodoSession::where('item_id', $item->id)->whereNull('ended_at')->exists();
    }

    /** Seconds the person who has the to-do now worked on it, without pauses. */
    public static function workedSeconds(EmployeeWeeklyPlanItem $item, ?Carbon $until = null): int
    {
        $until = $until ?: now();
        $rows = EmployeeTodoSession::where('item_id', $item->id)->where('user_id', $item->plan ? $item->plan->employee_id : 0)->get();
        if ($rows->isEmpty()) {
            return $item->started_at ? (int) Carbon::parse($item->started_at)->diffInSeconds($item->ended_at ?: $until) : 0;
        }
        $seconds = 0;
        foreach ($rows as $row) {
            $seconds += max(0, ($row->ended_at ?: $until)->getTimestamp() - $row->started_at->getTimestamp());
        }

        return $seconds;
    }

    public static function isQuick(EmployeeWeeklyPlanItem $item, Carbon $endedAt): bool
    {
        $planned = (int) ($item->allocated_minutes ?: 60);

        return $item->started_at && self::workedSeconds($item, $endedAt) < $planned * 60 * self::QUICK_PART;
    }

    public function canUndo(EmployeeWeeklyPlanItem $item): bool
    {
        return $item->is_completed && $item->started_at && $item->ended_at && $item->check_status !== 'approved'
            && Carbon::parse($item->ended_at)->diffInMinutes(now()) < self::UNDO_MINUTES;
    }

    /** A wrong End taken back by the employee: the to-do goes on from where it was. */
    public function undoEnd(EmployeeWeeklyPlanItem $item): void
    {
        $user = (int) $item->plan->employee_id;
        $last = EmployeeTodoSession::where('item_id', $item->id)->where('user_id', $user)->orderByDesc('id')->first();
        // The timer goes on as if End was never pressed, unless another to-do was started since.
        $other = EmployeeTodoSession::where('user_id', $user)->whereNull('ended_at')->exists();
        if ($last && ! $other && ! WorkBreaks::current($user)) {
            $last->update(['ended_at' => null, 'auto_ended' => 0]);
        }
        $item->update($this->openValues() + ['check_status' => null, 'finish_note' => null]);
        $item->update(['status' => $this->openStatus($item)]);
    }

    /** Opened again by the manager: the employee starts it once more. */
    public function reopen(EmployeeWeeklyPlanItem $item, int $managerId, ?string $note = null): void
    {
        $item->update($this->openValues() + [
            'started_at' => null, 'early_start' => false, 'status' => 'pending',
            'check_status' => 'rejected', 'check_note' => $note, 'checked_by' => $managerId,
        ]);
        $item->update(['status' => $this->openStatus($item)]);
    }

    private function openValues(): array
    {
        return [
            'is_completed' => false, 'completed_count' => 0, 'completed_at' => null, 'ended_at' => null,
            'performance_tier' => null, 'earned_star' => false,
        ];
    }

    public function hasPerformanceColumns(): bool
    {
        if (self::$hasColumns === null) {
            self::$hasColumns = Schema::hasColumn('employee_weekly_plan_items', 'status')
                && Schema::hasColumn('employee_weekly_plan_items', 'allocated_minutes');
        }

        return self::$hasColumns;
    }

    public function assignedDate(EmployeeWeeklyPlanItem $item, ?EmployeeWeeklyPlan $plan = null): Carbon
    {
        if (! $plan) {
            if ($item->relationLoaded('plan')) {
                $plan = $item->plan;
            } else {
                $item->loadMissing('plan');
                $plan = $item->plan;
            }
        }

        if ($item->carried_due) {
            return Carbon::parse($item->carried_due)->startOfDay();
        }

        if (! $plan || empty($plan->week_start_date)) {
            return Carbon::today()->startOfDay();
        }

        $weekStart = Carbon::parse($plan->week_start_date)->startOfDay();

        return $weekStart->copy()->addDays(max(0, (int) $item->day_of_week - 1))->startOfDay();
    }

    public function refreshOverdueForPlan(EmployeeWeeklyPlan $plan): void
    {
        if (! $this->hasPerformanceColumns()) {
            return;
        }

        $plan->loadMissing('items');

        foreach ($plan->items as $item) {
            $item->setRelation('plan', $plan);

            if ($item->is_completed || ($item->status ?? null) === 'completed') {
                continue;
            }

            $status = $this->openStatus($item, $plan);
            if ($item->status !== $status) {
                $item->update(['status' => $status]);
            }
        }
    }

    public function refreshOverdueForBusiness(int $businessId): void
    {
        $weekStart = EmployeeWeeklyPlan::normalizeWeekStart();
        $plans = EmployeeWeeklyPlan::where('business_id', $businessId)
            ->whereBetween('week_start_date', [
                $weekStart->copy()->subWeeks(2)->toDateString(),
                $weekStart->toDateString(),
            ])
            ->with('items')
            ->get();

        foreach ($plans as $plan) {
            $this->refreshOverdueForPlan($plan);
        }
    }

    public function start(EmployeeWeeklyPlanItem $item): array
    {
        $item->loadMissing('plan', 'category');

        if ($item->is_completed || $item->status === 'completed') {
            return ['success' => false, 'message' => 'Task already completed.'];
        }
        if (self::running($item)) {
            return ['success' => false, 'message' => 'Task already started.', 'item' => $item];
        }

        $user = (int) $item->plan->employee_id;
        $again = (bool) $item->started_at;
        $assigned = $this->assignedDate($item);
        $earlyStart = $again ? (bool) $item->early_start : Carbon::today()->lt($assigned);

        // One to-do at a time: the one that was running waits.
        $paused = $this->pauseAll($user);
        WorkBreaks::backToWork($user);
        EmployeeTodoSession::create(['item_id' => $item->id, 'user_id' => $user, 'started_at' => now()]);
        $item->update([
            'started_at'  => $item->started_at ?: now(),
            'status'      => 'in_progress',
            'early_start' => $earlyStart,
        ]);

        return [
            'success'     => true,
            'early_start' => $earlyStart,
            'item'        => $item->fresh(['category', 'plan']),
            'message'     => $paused ? 'Started. Paused: '.implode(', ', $paused).'.' : null,
            'paused'      => (bool) $paused,
            'popup'       => $earlyStart && ! $again ? [
                'type'    => 'early_start',
                'title'   => 'Congratulations!',
                'message' => 'You started this task early — great initiative!',
            ] : null,
        ];
    }

    /** Stops every running to-do of a person. Returns the titles. */
    public function pauseAll(int $userId): array
    {
        $titles = [];
        foreach (EmployeeTodoSession::where('user_id', $userId)->whereNull('ended_at')->get() as $session) {
            ProductionFlow::closeTimer($session);
            $item = EmployeeWeeklyPlanItem::find($session->item_id);
            if ($item && ! $item->is_completed) {
                $item->update(['status' => 'paused']);
                $titles[] = $item->title;
            }
        }

        return $titles;
    }

    public function pause(EmployeeWeeklyPlanItem $item): array
    {
        $open = EmployeeTodoSession::where('item_id', $item->id)->whereNull('ended_at')->get();
        if ($item->is_completed || $open->isEmpty()) {
            return ['success' => false, 'message' => 'This to-do is not running.'];
        }
        $open->each(fn ($session) => ProductionFlow::closeTimer($session));
        $item->update(['status' => 'paused']);

        return ['success' => true, 'message' => 'Paused. Press Continue when you start again.', 'item' => $item->fresh(['category', 'plan'])];
    }

    /** @param string|null $proof path of the photo, already saved */
    public function end(EmployeeWeeklyPlanItem $item, ?string $note = null, ?string $proof = null): array
    {
        $item->loadMissing('plan', 'category');

        if ($item->is_completed || $item->status === 'completed') {
            return ['success' => false, 'message' => 'Task already completed.'];
        }
        if (! $item->started_at) {
            return ['success' => false, 'message' => 'Start the task before ending it.'];
        }

        $endedAt = now();
        $result = $this->computeTiers($item, $endedAt);
        $quick = self::isQuick($item, $endedAt);
        if ($quick && trim((string) $note) === '') {
            return [
                'success' => false,
                'ask_note' => true,
                'message' => 'Time allowed is '.$item->allocatedLabel().', but only '.intdiv(self::workedSeconds($item, $endedAt), 60).' minutes have passed. If it is finished, write what you did. The manager will check it.',
            ];
        }
        if ($item->needs_check && trim((string) $note) === '' && ! $proof && ! $item->proof_file) {
            return ['success' => false, 'ask_note' => true, 'message' => 'The manager approves this to-do. Add a photo of the finished work or write what you did.'];
        }
        if ($quick) {
            $result = ['tier' => 'normal', 'earned_star' => false, 'popup' => null] + $result;
        }

        EmployeeTodoSession::where('item_id', $item->id)->whereNull('ended_at')->get()->each(fn ($session) => ProductionFlow::closeTimer($session));
        $check = $quick || $item->needs_check;
        $item->update(($proof ? ['proof_file' => $proof] : []) + [
            'ended_at'         => $endedAt,
            'completed_at'     => $endedAt,
            'is_completed'     => true,
            'completed_count'  => $item->checklist_count,
            'status'           => 'completed',
            'performance_tier' => $result['tier'],
            'earned_star'      => $result['earned_star'],
            'finish_note'      => trim((string) $note) ?: null,
            'check_status'     => $check ? 'waiting' : null,
            'check_note'       => null,
        ]);

        $item = $item->fresh(['category', 'plan']);

        return [
            'success' => true,
            'item'    => $item,
            'popup'   => $result['popup'],
            'result'  => $result,
            'message' => $check ? 'Finished. The manager will check it.' : null,
        ];
    }

    public function computeTiers(EmployeeWeeklyPlanItem $item, ?Carbon $endedAt = null): array
    {
        $endedAt = $endedAt ?? ($item->ended_at ? Carbon::parse($item->ended_at) : now());
        $allocated = max(1, (int) ($item->allocated_minutes ?: 60));
        $actualMinutes = max(1, (int) ceil(self::workedSeconds($item, $endedAt) / 60));
        $assigned = $this->assignedDate($item);
        $finishedBeforeDay = $endedAt->copy()->startOfDay()->lt($assigned);
        $ratio = $actualMinutes / $allocated;

        $tier = 'normal';
        $earnedStar = false;

        if ($finishedBeforeDay && $ratio <= 1.0) {
            $tier = 'super';
            $earnedStar = true;
        } elseif ($ratio < 0.5) {
            $tier = 'super';
        } elseif ($ratio <= 1.0) {
            $tier = 'great';
        }

        $popup = null;
        if ($earnedStar) {
            $popup = [
                'type'    => 'star_super',
                'title'   => 'Super Performer + Star!',
                'message' => 'You finished before the assigned day and within the time budget. Outstanding work!',
            ];
        } elseif ($tier === 'super') {
            $popup = [
                'type'    => 'super',
                'title'   => 'Super Performer!',
                'message' => 'You completed this task in less than half the allocated time.',
            ];
        } elseif ($tier === 'great') {
            $popup = [
                'type'    => 'great',
                'title'   => 'Great job!',
                'message' => 'You finished within the allocated time. Keep it up!',
            ];
        }

        return [
            'tier'            => $tier,
            'earned_star'     => $earnedStar,
            'actual_minutes'  => $actualMinutes,
            'allocated_minutes' => $allocated,
            'finished_before_day' => $finishedBeforeDay,
            'popup'           => $popup,
        ];
    }

    /**
     * @param  Collection<int, EmployeeWeeklyPlanItem>  $items
     */
    public function weekBadgeStats(Collection $items): array
    {
        $completed = $items->filter(fn ($i) => $i->is_completed || $i->status === 'completed');

        return [
            'stars'  => $completed->where('earned_star', true)->count(),
            'super'  => $completed->where('performance_tier', 'super')->count(),
            'great'  => $completed->where('performance_tier', 'great')->count(),
            'done'   => $completed->count(),
            'total'  => $items->count(),
            'overdue'=> $items->where('status', 'overdue')->count(),
        ];
    }

    /**
     * @param  Collection<int, EmployeeWeeklyPlanItem>  $items
     * @return array{color:string,label:string,key:string}
     */
    public function myStatus(Collection $items): array
    {
        if ($items->where('status', 'overdue')->isNotEmpty()) {
            return ['color' => 'red', 'label' => 'Overdue', 'key' => 'overdue'];
        }

        $completed = $items->filter(fn ($i) => $i->is_completed || $i->status === 'completed');
        if ($completed->where('performance_tier', 'super')->isNotEmpty()
            || $completed->where('earned_star', true)->isNotEmpty()) {
            return ['color' => 'green', 'label' => 'Super Performer', 'key' => 'super'];
        }
        if ($completed->where('performance_tier', 'great')->isNotEmpty()) {
            return ['color' => 'yellow', 'label' => 'Great', 'key' => 'great'];
        }

        return ['color' => 'green', 'label' => 'On Track', 'key' => 'on_track'];
    }

    public function itemToArray(EmployeeWeeklyPlanItem $item): array
    {
        $actual = null;
        if ($item->started_at && $item->ended_at) {
            $actual = (int) ceil(self::workedSeconds($item) / 60);
        }

        $fmt = function ($value) {
            if (! $value) {
                return null;
            }

            return Carbon::parse($value)->format('d M H:i');
        };

        return [
            'id'                 => $item->id,
            'title'              => $item->title,
            'description'        => $item->description,
            'task_time'          => $item->task_time,
            'checklist_count'    => $item->checklist_count,
            'allocated_minutes'  => (int) ($item->allocated_minutes ?: 60),
            'is_completed'       => (bool) $item->is_completed,
            'completed_at'       => $fmt($item->completed_at),
            'started_at'         => $fmt($item->started_at),
            'ended_at'           => $fmt($item->ended_at),
            'started_at_raw'     => $item->started_at ? Carbon::parse($item->started_at)->toIso8601String() : null,
            'status'             => $item->status ?: ($item->is_completed ? 'completed' : 'pending'),
            'performance_tier'   => $item->performance_tier,
            'earned_star'        => (bool) $item->earned_star,
            'early_start'        => (bool) $item->early_start,
            'actual_minutes'     => $actual,
            'source'             => $item->source,
            'check_status'       => $item->check_status,
            'check_note'         => $item->check_note,
            'finish_note'        => $item->finish_note,
            'needs_check'        => (bool) $item->needs_check,
            'has_proof'          => (bool) $item->proof_file,
            'can_undo'           => $this->canUndo($item),
            'category_id'        => $item->category_id,
            'day_of_week'        => $item->day_of_week,
            'category_name'      => $item->category?->name,
            'category_color'     => $item->category?->color,
            'employee_id'        => $item->relationLoaded('plan') ? $item->plan?->employee_id : null,
        ];
    }
}
