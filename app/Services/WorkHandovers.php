<?php

namespace App\Services;

use App\EmployeeTodoSession;
use App\EmployeeWeeklyPlan;
use App\EmployeeWeeklyPlanItem;
use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionStageEmployee;
use App\ProductionWorkSession;
use App\User;
use App\WorkHandover;
use Illuminate\Support\Facades\DB;

/** Gives the job or to-do of one person to another. Always with a reason, and asked by staff it needs an approval. */
class WorkHandovers
{
    private int $businessId;

    public function __construct(int $businessId)
    {
        $this->businessId = $businessId;
    }

    /** The open work of one person with the people who can take it over. */
    public function options(int $userId): array
    {
        $jobs = [];
        foreach ($this->jobStages($userId) as [$job, $stage]) {
            $jobs[] = [
                'key' => 'job-'.$job->id.'-'.$stage, 'label' => $job->job_number.' '.$job->title.' ('.ProductionJob::allStages()[$stage].')',
                'people' => $this->names(array_diff(ProductionStageEmployee::activeIds($stage), [$userId])),
            ];
        }
        $todos = (new ProductionPerformance($this->businessId))->openTodos([$userId])[$userId] ?? [];
        $items = [];
        $staff = null;
        foreach (array_merge($todos['overdue'] ?? [], $todos['due'] ?? [], $todos['later'] ?? []) as $item) {
            $staff = $staff ?? $this->names(User::where('business_id', $this->businessId)->where('status', 'active')->where('user_type', 'user')
                ->where('id', '!=', $userId)->pluck('id')->all());
            $items[] = ['key' => 'todo-'.$item->id, 'label' => 'To-do: '.$item->title.' ('.date('D d M', strtotime($item->due_on)).')', 'people' => $staff];
        }

        return array_merge($jobs, $items);
    }

    /** Jobs with this person's name on a section it is in or still has to reach, and jobs their timer runs on. */
    private function jobStages(int $userId): array
    {
        $out = [];
        $stages = ProductionStageEmployee::stagesForUser($userId);
        foreach (ProductionJobAssignment::where('user_id', $userId)->whereIn('stage', $stages)->get() as $row) {
            $out[$row->job_id.'-'.$row->stage] = [$row->job_id, $row->stage];
        }
        foreach (ProductionWorkSession::where('user_id', $userId)->whereNull('ended_at')->get() as $session) {
            if ($session->stageRecord) {
                $out[$session->job_id.'-'.$session->stageRecord->stage] = [$session->job_id, $session->stageRecord->stage];
            }
        }
        $jobs = ProductionJob::whereIn('id', array_values(array_unique(array_column($out, 0))))->where('current_stage', '!=', 'completed')->notCancelled()->get()->keyBy('id');
        $rows = [];
        foreach ($out as [$jobId, $stage]) {
            $job = $jobs->get($jobId);
            if ($job && ($job->current_stage === $stage || in_array($stage, $job->laterStages(), true))) {
                $rows[] = [$job, $stage];
            }
        }

        return $rows;
    }

    private function names(array $ids): array
    {
        return User::whereIn('id', array_values($ids))->orderBy('first_name')->get()
            ->map(fn ($user) => ['id' => (int) $user->id, 'name' => ProductionJobAssignment::userDisplayName($user)])->values()->all();
    }

    /** @param string $key job-12-printing or todo-34 */
    public function give(string $key, int $fromUserId, int $toUserId, string $reason, int $byUserId, bool $manager): array
    {
        $work = null;
        foreach ($this->options($fromUserId) as $row) {
            $work = $row['key'] === $key ? $row : $work;
        }
        if (! $work) {
            throw new \RuntimeException('This work is not open for this person any more. Refresh the page.');
        }
        if (! in_array($toUserId, array_column($work['people'], 'id'), true)) {
            throw new \RuntimeException('Choose somebody who can do this work.');
        }
        $parts = explode('-', $key);
        $what = $parts[0] === 'job' ? ['job_id' => (int) $parts[1], 'stage' => $parts[2]] : ['item_id' => (int) $parts[1]];
        $waiting = WorkHandover::where('status', 'pending')->where('from_user_id', $fromUserId);
        foreach ($what as $column => $value) {
            $waiting->where($column, $value);
        }
        $waiting = $waiting->first();
        if ($waiting && ! $manager) {
            throw new \RuntimeException('You have already asked for this. It waits for the manager.');
        }

        $handover = WorkHandover::create($what + [
            'business_id' => $this->businessId, 'work' => mb_substr($work['label'], 0, 300), 'from_user_id' => $fromUserId, 'to_user_id' => $toUserId,
            'reason' => $reason, 'status' => 'pending', 'requested_by' => $byUserId,
        ]);
        if ($manager) {
            if ($waiting) {
                $waiting->update(['status' => 'rejected', 'reviewed_by' => $byUserId, 'reviewed_at' => now(), 'review_note' => 'Given by the manager.']);
            }

            return $this->approve($handover, $byUserId);
        }

        $from = ProductionJobAssignment::userDisplayName($handover->fromUser);
        $to = ProductionJobAssignment::userDisplayName($handover->toUser);
        if ($handover->job) {
            app(ProductionFlow::class)->log($handover->job, 'Asked to give the work of '.$from.' to '.$to.'. Reason: '.$reason, $byUserId);
        }
        app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->tellManagers(implode("\n", [
            '🔁 *Work to another person: approval needed*', '', '*Work:* '.$handover->work, '*From:* '.$from, '*To:* '.$to, '*Reason:* '.$reason, '', route('production.performance'),
        ])));

        return ['success' => true, 'message' => 'Sent for approval. It stays with you until the manager approves.'];
    }

    public function approve(WorkHandover $handover, int $managerId): array
    {
        $this->mustWait($handover);
        DB::transaction(function () use ($handover, $managerId) {
            $handover->job_id ? $this->giveJob($handover, $managerId) : $this->giveTodo($handover, $managerId);
            $handover->update(['status' => 'approved', 'reviewed_by' => $managerId, 'reviewed_at' => now()]);
        });
        $to = ProductionJobAssignment::userDisplayName($handover->toUser);
        if ((int) $handover->requested_by !== $managerId) {
            $this->tell((int) $handover->requested_by, '✅ *Approved:* '.$handover->work.' is now with '.$to.'.');
        }
        if (! in_array((int) $handover->from_user_id, [$managerId, (int) $handover->requested_by], true)) {
            $this->tell((int) $handover->from_user_id, '🔁 '.$handover->work.' was given to '.$to.'. Reason: '.$handover->reason);
        }

        return ['success' => true, 'message' => 'Given to '.$to.'.'];
    }

    public function reject(WorkHandover $handover, ?string $note, int $managerId): array
    {
        $this->mustWait($handover);
        $handover->update(['status' => 'rejected', 'reviewed_by' => $managerId, 'reviewed_at' => now(), 'review_note' => $note]);
        if ($handover->job) {
            app(ProductionFlow::class)->log($handover->job, 'Not given to '.ProductionJobAssignment::userDisplayName($handover->toUser).($note ? ': '.$note : ''), $managerId);
        }
        $this->tell((int) $handover->requested_by, '❌ *Not approved:* '.$handover->work.' stays with '.ProductionJobAssignment::userDisplayName($handover->fromUser).'.'.($note ? ' '.$note : ''));

        return ['success' => true, 'message' => 'Rejected. The work stays with the same person.'];
    }

    private function giveJob(WorkHandover $handover, int $managerId): void
    {
        $job = ProductionJob::find($handover->job_id);
        $stage = $handover->stage;
        [$from, $to] = [(int) $handover->from_user_id, (int) $handover->to_user_id];
        if (! $job || ! in_array($job->status, ['active', 'hold'], true) || ($job->current_stage !== $stage && ! in_array($stage, $job->laterStages(), true))) {
            throw new \RuntimeException('This job has already left that section. Reject the request.');
        }
        if (! in_array($to, ProductionStageEmployee::activeIds($stage))) {
            throw new \RuntimeException('That person is not in the section any more.');
        }
        $names = [$to];
        if ($job->current_stage === $stage) {
            foreach (ProductionWorkSession::where('job_id', $job->id)->whereNull('ended_at')->get() as $session) {
                if ((int) $session->user_id === $from) {
                    ProductionFlow::closeTimer($session);
                } else {
                    $names[] = (int) $session->user_id; // works on it now, so stays on it
                }
            }
        }
        ProductionJobAssignment::where('job_id', $job->id)->where('stage', $stage)->where('user_id', $from)->delete();
        foreach (array_unique($names) as $id) {
            if (! ProductionJobAssignment::where('job_id', $job->id)->where('stage', $stage)->where('user_id', $id)->exists()) {
                ProductionJobAssignment::create(['job_id' => $job->id, 'stage' => $stage, 'user_id' => $id, 'assigned_by' => $managerId]);
            }
        }
        $text = ProductionJob::allStages()[$stage].': given from '.ProductionJobAssignment::userDisplayName($handover->fromUser).' to '.ProductionJobAssignment::userDisplayName($handover->toUser)
            .'. Reason: '.$handover->reason
            .((int) $handover->requested_by !== $managerId ? ' (asked by '.ProductionJobAssignment::userDisplayName($handover->requester).')' : '');
        app(ProductionFlow::class)->log($job, $text, $managerId);
        if ($job->current_stage === $stage) {
            app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->notifyPerson($to, $stage, $job->fresh()));
        }
    }

    private function giveTodo(WorkHandover $handover, int $managerId): void
    {
        $item = EmployeeWeeklyPlanItem::find($handover->item_id);
        if (! $item || $item->is_completed || (int) $item->plan->employee_id !== (int) $handover->from_user_id) {
            throw new \RuntimeException('This to-do is already finished or given to somebody. Reject the request.');
        }
        // The time the first person worked stays with that person.
        EmployeeTodoSession::where('item_id', $item->id)->whereNull('ended_at')->get()->each(fn ($session) => ProductionFlow::closeTimer($session));
        $date = max(now()->toDateString(), EmployeeTodoPerformance::plannedDate($item, $item->plan));
        $week = EmployeeWeeklyPlan::normalizeWeekStart($date);
        $plan = TodoPlanner::plan($this->businessId, (int) $handover->to_user_id, $week->toDateString(), $managerId);
        $item->update([
            'employee_weekly_plan_id' => $plan->id, 'day_of_week' => (int) date('N', strtotime($date)), 'carried_due' => null, 'started_at' => null,
            'early_start' => false, 'status' => 'pending', 'assigned_by' => $managerId, 'check_status' => null, 'check_note' => null,
            'near_sent_at' => null, 'start_sent_at' => null, 'late_sent_at' => null,
        ]);
        $user = User::find($handover->to_user_id);
        app(ProductionFlow::class)->later(fn () => app(EmployeeTodoNotifier::class)->notifyNewTask($user, $item->fresh(), $week));
    }

    private function mustWait(WorkHandover $handover): void
    {
        if ($handover->status !== 'pending') {
            throw new \RuntimeException('This request was already answered.');
        }
    }

    private function tell(int $userId, string $text): void
    {
        app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->tellPerson($userId, $text));
    }
}
