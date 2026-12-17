<?php

namespace App\Services;

use App\Business;
use App\EmployeeWeeklyPlan;
use App\EmployeeWeeklyPlanItem;
use App\ProductionJob;
use App\ProductionJobStage;
use App\ProductionStageEmployee;
use Illuminate\Support\Facades\Cache;

/** WhatsApp reminders for to-dos and stuck production jobs. Run by the scheduler every five minutes. */
class WorkReminders
{
    /** Part of the time allowed after which the employee is told. */
    private const NEAR_PART = 0.8;

    private EmployeeTodoNotifier $todos;

    private ProductionNotifier $production;

    public function __construct(EmployeeTodoNotifier $todos, ProductionNotifier $production)
    {
        $this->todos = $todos;
        $this->production = $production;
    }

    public function run(): void
    {
        $settings = ProductionFlow::settings();
        $zone = date_default_timezone_get();
        foreach (Business::whereIn('id', EmployeeWeeklyPlan::distinct()->pluck('business_id')->all())->get() as $business) {
            date_default_timezone_set($business->time_zone ?: $zone);
            LeaveDays::forget();
            TodoPlanner::prepare((int) $business->id);
            if ($settings['todo_messages']) {
                $this->todoMessages((int) $business->id);
            }
        }
        $first = Business::orderBy('id')->first();
        date_default_timezone_set($first && $first->time_zone ? $first->time_zone : $zone);
        $key = 'production_digest_'.now()->toDateString();
        if ($settings['remind_jobs'] && (int) now()->format('G') >= 8 && (int) now()->format('G') < 12 && Cache::add($key, 1, 86400)) {
            $this->jobDigest();
        }
        $key = 'production_day_summary_'.now()->toDateString();
        if ($settings['day_summary'] && (int) now()->format('G') >= 19 && (int) now()->format('G') < 23 && Cache::add($key, 1, 86400)) {
            $this->daySummary($first ? (int) $first->id : 1);
        }
        if (Cache::add('system_activity_pruned_'.now()->toDateString(), 1, 86400)) {
            SystemActivity::prune();
            WorkWatch::prune();
        }
        // Alerts to the managers, the weekly report and the late-job message to customers.
        if (WorkWatch::ready()) {
            try {
                (new WorkWatch($first ? (int) $first->id : 1))->run();
            } catch (\Throwable $e) {
                \Log::warning('Work alerts failed: '.$e->getMessage());
            }
        }
        date_default_timezone_set($zone);
    }

    /** The day of every person in one message to the managers. */
    public function daySummary(int $businessId): void
    {
        $rows = array_filter((new ProductionPerformance($businessId))->ranking(now()->copy()->startOfDay(), now()->copy()->startOfDay()), fn ($row) => $row['attended'] > 0);
        if (! $rows) {
            return;
        }
        uasort($rows, fn ($a, $b) => [$b['worked'] + $b['system'], $a['name']] <=> [$a['worked'] + $a['system'], $b['name']]);
        $d = fn ($m) => \App\ProductionJobStage::duration((int) $m);
        $lines = ['📊 *The day of the team, '.now()->format('D d M').'*'];
        foreach ($rows as $row) {
            $lines[] = '';
            $lines[] = '*'.$row['name'].'*';
            $lines[] = 'Work '.$d($row['worked']).', in the system '.$d($row['system']).', break '.$d($row['break']).', free '.$d($row['free']);
            $done = array_filter([
                $row['jobs_done'] ? $row['jobs_done'].' '.($row['jobs_done'] === 1 ? 'job' : 'jobs').' finished' : '',
                $row['todos_done'] ? $row['todos_done'].' '.($row['todos_done'] === 1 ? 'to-do' : 'to-dos').' finished' : '',
                $row['overdue'] ? $row['overdue'].' overdue' : '',
            ]);
            if ($done) {
                $lines[] = implode(', ', $done);
            }
        }
        $lines[] = '';
        $lines[] = route('production.performance', ['tab' => 'ranking', 'period' => 'today']);
        $this->production->tellManagers(implode("\n", $lines));
    }

    public function todoMessages(int $businessId): void
    {
        $hour = (int) now()->format('G');
        $today = now()->toDateString();
        $plans = EmployeeWeeklyPlan::where('business_id', $businessId)->where('week_start_date', EmployeeWeeklyPlan::normalizeWeekStart()->toDateString())->get()->keyBy('id');
        LeaveDays::load($plans->pluck('employee_id')->all());
        $late = [];
        foreach (EmployeeWeeklyPlanItem::whereIn('employee_weekly_plan_id', $plans->keys()->all())->where('is_completed', 0)->get() as $item) {
            $plan = $plans->get($item->employee_weekly_plan_id);
            $employee = (int) $plan->employee_id;
            $due = EmployeeTodoPerformance::dueOn($item, $plan);

            if ($item->status === 'in_progress' && ! $item->near_sent_at && EmployeeTodoPerformance::running($item)) {
                $minutes = intdiv(EmployeeTodoPerformance::workedSeconds($item), 60);
                $allowed = (int) ($item->allocated_minutes ?: 60);
                if ($minutes >= $allowed * self::NEAR_PART) {
                    $item->update(['near_sent_at' => now()]);
                    $this->todos->tell($employee, '⏳ *'.$item->title.'*'."\n".($minutes < $allowed
                        ? 'About '.($allowed - $minutes).' minutes are left of the '.$item->allocatedLabel().' allowed.'
                        : 'The '.$item->allocatedLabel().' allowed are over. Press End if it is finished, or Pause if you do something else.'));
                }
            }
            if (! $item->started_at && $item->task_time && $due === $today && ! $item->start_sent_at) {
                $gone = now()->getTimestamp() - strtotime($today.' '.substr($item->task_time, 0, 5));
                if ($gone >= 0 && $gone < 3600) {
                    $item->update(['start_sent_at' => now()]);
                    $this->todos->tell($employee, '⏰ It is time for: *'.$item->title.'* ('.substr($item->task_time, 0, 5).').');
                }
            }
            if (! $item->started_at && $due < $today && ! $item->late_sent_at && $hour >= 8 && $hour < 19) {
                $item->update(['late_sent_at' => now()]);
                $late[$employee][$employee][] = $item->title.' ('.date('D d M', strtotime($due)).')';
                if ($item->assigned_by && (int) $item->assigned_by !== $employee) {
                    $late[(int) $item->assigned_by][$employee][] = $item->title.' ('.date('D d M', strtotime($due)).')';
                }
            }
        }
        // One message for each person, with everything in it.
        foreach ($late as $userId => $people) {
            $lines = ['🔴 *Late to-dos*'];
            foreach ($people as $employee => $titles) {
                $lines[] = '';
                $lines[] = $employee === $userId ? '*Yours:*' : '*'.EmployeeTodoNotifier::name($employee).':*';
                foreach ($titles as $title) {
                    $lines[] = '• '.$title;
                }
            }
            $this->todos->tell($userId, implode("\n", $lines));
        }
    }

    /** Stuck jobs. The managers get everything, each section head the jobs of the section. */
    public function jobDigest(): void
    {
        $groups = $this->stuckJobs();
        if (! $groups) {
            return;
        }
        $this->production->tellManagers($this->digest('📋 *Production jobs that need you today*', $groups)."\n\n".route('production.performance'));

        foreach (ProductionStageEmployee::workableStages() as $stage) {
            $here = [];
            foreach ($groups as $title => $rows) {
                $rows = array_filter($rows, fn ($row) => $row['stage'] === $stage);
                if ($rows) {
                    $here[$title] = $rows;
                }
            }
            $heads = ProductionStageEmployee::where('stage', $stage)->where('is_head', 1)->whereIn('user_id', ProductionStageEmployee::activeIds($stage))->pluck('user_id')->all()
                ?: ProductionStageEmployee::activeIds($stage);
            foreach ($here ? $heads : [] as $userId) {
                $this->production->tellPerson((int) $userId, $this->digest('📋 *'.ProductionJob::allStages()[$stage].': jobs that need you today*', $here)."\n\n".route('production.section', $stage));
            }
        }
    }

    private function digest(string $heading, array $groups): string
    {
        $lines = [$heading];
        foreach ($groups as $title => $rows) {
            $lines[] = '';
            $lines[] = '*'.$title.'*';
            foreach (array_slice($rows, 0, 10) as $row) {
                $lines[] = '• '.$row['text'];
            }
            if (count($rows) > 10) {
                $lines[] = 'and '.(count($rows) - 10).' more';
            }
        }

        return implode("\n", $lines);
    }

    /** @return array title => rows with stage and text. Each job shows once, under its most urgent reason. */
    public function stuckJobs(): array
    {
        $jobs = ProductionJob::where('current_stage', '!=', 'completed')->notCancelled()->orderBy('due_date')->get();
        $records = ProductionJobStage::whereIn('job_id', $jobs->pluck('id'))->whereNull('completed_at')->get()->keyBy('job_id');
        $labels = ProductionJob::allStages();
        [$today, $tomorrow] = [now()->toDateString(), now()->copy()->addDays(1)->toDateString()];
        $groups = ['Past the due date' => [], 'Due today' => [], 'Due tomorrow' => [], 'On hold' => [], 'Nobody has started' => [], 'Finished, not moved on' => []];
        foreach ($jobs as $job) {
            $due = $job->due_date ? $job->due_date->toDateString() : null;
            $record = $records->get($job->id);
            $name = $job->job_number.' '.$job->title.', '.($labels[$job->current_stage] ?? $job->current_stage);
            $days = fn ($at) => $at ? intdiv(now()->getTimestamp() - $at->getTimestamp(), 86400) : 0;
            $ago = fn ($n) => $n.' '.($n === 1 ? 'day' : 'days');
            if ($job->status === 'hold') {
                $held = $days($job->status_at);
                if ($held >= 1 || ($due && $due <= $tomorrow)) {
                    $groups['On hold'][] = ['stage' => $job->current_stage, 'text' => $name.': '.$ago($held).', '.lcfirst(ProductionFlow::HOLD_REASONS[$job->hold_reason] ?? 'on hold').($due && $due <= $tomorrow ? ', due '.date('d M', strtotime($due)) : '')];
                }
            } elseif ($due && $due < $today) {
                $groups['Past the due date'][] = ['stage' => $job->current_stage, 'text' => $name.': due '.date('d M', strtotime($due))];
            } elseif ($due === $today || $due === $tomorrow) {
                $groups[$due === $today ? 'Due today' : 'Due tomorrow'][] = ['stage' => $job->current_stage, 'text' => $name];
            } elseif ($record && ! $record->task_started_at && $days($record->started_at) >= 1) {
                $groups['Nobody has started'][] = ['stage' => $job->current_stage, 'text' => $name.': waiting '.$ago($days($record->started_at))];
            } elseif ($record && $record->task_ended_at && $days($record->task_ended_at) >= 1) {
                $groups['Finished, not moved on'][] = ['stage' => $job->current_stage, 'text' => $name.': finished '.$ago($days($record->task_ended_at)).' ago'];
            }
        }

        return array_filter($groups);
    }
}
