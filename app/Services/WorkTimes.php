<?php

namespace App\Services;

use App\EmployeeTodoSession;
use App\EmployeeWeeklyPlanItem;
use App\ProductionJob;
use App\ProductionJobStage;
use App\ProductionWorkSession;
use App\User;
use App\WorkBreak;
use App\WorkTimeFix;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** The single timers of one person on one day, for the manager to correct. */
class WorkTimes
{
    private const MODELS = ['job' => ProductionWorkSession::class, 'todo' => EmployeeTodoSession::class, 'break' => WorkBreak::class];

    public function day(int $userId, string $date): array
    {
        $rows = [];
        foreach (self::MODELS as $kind => $model) {
            $list = $model::where('user_id', $userId)->where('started_at', '<=', $date.' 23:59:59')
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $date.' 00:00:00'))->get();
            foreach ($list as $row) {
                $rows[] = ['kind' => $kind, 'id' => $row->id, 'label' => $this->label($kind, $row), 'start' => $row->started_at, 'end' => $row->ended_at, 'auto' => (bool) $row->auto_ended];
            }
        }
        usort($rows, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $rows;
    }

    private function label(string $kind, $row): string
    {
        if ($kind === 'break') {
            return $row->label();
        }
        if ($kind === 'todo') {
            $item = EmployeeWeeklyPlanItem::find($row->item_id);

            return 'To-do: '.($item ? $item->title : 'removed');
        }
        $job = ProductionJob::find($row->job_id);

        return $job ? $job->job_number.' '.$job->title : 'Production job';
    }

    /** $start = null removes the timer. */
    public function fix(int $businessId, string $kind, int $id, ?string $start, ?string $end, string $reason, int $byUserId): array
    {
        $model = self::MODELS[$kind] ?? null;
        $row = $model ? $model::find($id) : null;
        if (! $row || ! User::where('id', $row->user_id)->where('business_id', $businessId)->exists()) {
            throw new \RuntimeException('This timer is not there any more.');
        }
        $from = $start ? Carbon::parse($start) : null;
        $to = $start && $end ? Carbon::parse($end) : null;
        if ($from) {
            if (! $to && $row->ended_at) {
                throw new \RuntimeException('Enter when the work stopped.');
            }
            if ($from->gt(now()) || ($to && $to->gt(now()))) {
                throw new \RuntimeException('The time cannot be later than now.');
            }
            if ($to && ! $to->gt($from)) {
                throw new \RuntimeException('The end must be later than the start.');
            }
            if ($to && $from->diffInMinutes($to) > 24 * 60) {
                throw new \RuntimeException('One timer cannot be longer than 24 hours.');
            }
        }

        DB::transaction(function () use ($businessId, $kind, $row, $from, $to, $reason, $byUserId) {
            $label = $this->label($kind, $row);
            WorkTimeFix::create([
                'business_id' => $businessId, 'kind' => $kind, 'row_id' => $row->id, 'user_id' => $row->user_id, 'work' => mb_substr($label, 0, 300),
                'old_start' => $row->started_at, 'old_end' => $row->ended_at, 'new_start' => $from, 'new_end' => $to, 'reason' => $reason, 'fixed_by' => $byUserId,
            ]);
            $old = self::span($row->started_at, $row->ended_at);
            $from ? $row->update(['started_at' => $from, 'ended_at' => $to, 'auto_ended' => 0]) : $row->delete();
            if ($kind === 'job') {
                $this->syncStage((int) $row->stage_id);
                if ($job = ProductionJob::find($row->job_id)) {
                    app(ProductionFlow::class)->log($job, 'Time of '.EmployeeTodoNotifier::name($row->user_id).' corrected from '.$old.' to '.($from ? self::span($from, $to) : 'nothing').'. Reason: '.$reason, $byUserId);
                }
            } elseif ($kind === 'todo') {
                $this->syncTodo((int) $row->item_id, (int) $row->user_id);
            }
        });

        return ['success' => true, 'message' => $from ? 'Time corrected.' : 'Timer removed.'];
    }

    public static function span($start, $end): string
    {
        return Carbon::parse($start)->format('d M h:i A').' - '.($end ? Carbon::parse($end)->format('h:i A') : 'running');
    }

    private function syncStage(int $stageId): void
    {
        $stage = ProductionJobStage::find($stageId);
        $rows = ProductionWorkSession::where('stage_id', $stageId)->orderBy('started_at')->get();
        if ($stage && $rows->isNotEmpty()) {
            $last = $rows->max(fn ($r) => $r->ended_at ? $r->ended_at->getTimestamp() : 0);
            $stage->update([
                'task_started_at' => $rows->first()->started_at,
                'task_ended_at' => $stage->task_ended_at && $last ? Carbon::parse(date('Y-m-d H:i:s', $last)) : $stage->task_ended_at,
            ]);
        }
    }

    private function syncTodo(int $itemId, int $userId): void
    {
        $item = EmployeeWeeklyPlanItem::find($itemId);
        if (! $item || ! $item->plan || (int) $item->plan->employee_id !== $userId) {
            return;
        }
        $rows = EmployeeTodoSession::where('item_id', $itemId)->where('user_id', $userId)->orderBy('started_at')->get();
        if ($rows->isEmpty()) {
            if (! $item->is_completed) {
                $item->update(['started_at' => null]);
                $item->update(['status' => app(EmployeeTodoPerformance::class)->openStatus($item)]);
            }

            return;
        }
        $last = Carbon::parse(date('Y-m-d H:i:s', $rows->max(fn ($r) => ($r->ended_at ?: now())->getTimestamp())));
        $item->update(['started_at' => $rows->first()->started_at] + ($item->is_completed ? ['ended_at' => $last, 'completed_at' => $last] : []));
        $item = $item->fresh();
        if ($item->is_completed) {
            // The badge follows the corrected time.
            $tier = app(EmployeeTodoPerformance::class)->computeTiers($item, $last);
            $quick = EmployeeTodoPerformance::isQuick($item, $last);
            $item->update(['performance_tier' => $quick ? 'normal' : $tier['tier'], 'earned_star' => ! $quick && $tier['earned_star']]);
        } else {
            $item->update(['status' => app(EmployeeTodoPerformance::class)->openStatus($item)]);
        }
    }
}
