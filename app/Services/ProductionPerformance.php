<?php

namespace App\Services;

use App\EmployeeTodoSession;
use App\EmployeeWeeklyPlan;
use App\EmployeeWeeklyPlanItem;
use App\ProductionEmployeeRating;
use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionJobItem;
use App\ProductionJobSectionPlan;
use App\ProductionJobStage;
use App\ProductionJobTask;
use App\ProductionRework;
use App\ProductionStageApproval;
use App\ProductionStageEmployee;
use App\ProductionWorkSession;
use App\User;
use App\WorkBreak;
use App\WorkHandover;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is working, who is free, how fast and how well everybody works.
 *
 * Time comes from the production timers, the to-do Start / End and the attendance. When two timers of
 * one person run together the time is shared between them, so nobody earns the same hour twice.
 */
class ProductionPerformance
{
    /** Earlier jobs of the same product needed before the system rates the speed. */
    public const MIN_HISTORY = 3;

    /** What somebody does now. */
    public const STATES = ['working' => 'On work', 'system' => 'In the system', 'free' => 'Free', 'break' => 'On break', 'left' => 'Gone home', 'leave' => 'On leave', 'out' => 'Not in'];

    private const HISTORY_DAYS = 365;

    /** A timer left running longer than this was forgotten, not worked. */
    private const LONGEST_HOURS = 12;

    /** Used for the rank while a person has no rating at all. */
    private const NEUTRAL_RATING = 3.5;

    private const REWORK_POINTS = 5;

    private const OVERDUE_POINTS = 2;

    private int $businessId;

    private ?Collection $staff = null;

    public function __construct(int $businessId)
    {
        $this->businessId = $businessId;
    }

    // ── People ───────────────────────────────────────────────────────────────

    /** Active staff who are in a section, or had attendance or a to-do in the last 30 days. Keyed by id. */
    public function staff(): Collection
    {
        if ($this->staff) {
            return $this->staff;
        }
        $since = now()->subDays(30);
        $ids = ProductionStageEmployee::distinct()->pluck('user_id')
            ->concat(DB::table('essentials_attendances')->where('business_id', $this->businessId)
                ->where('clock_in_time', '>=', $since->toDateTimeString())->distinct()->pluck('user_id'))
            ->concat(EmployeeWeeklyPlan::where('business_id', $this->businessId)->where('week_start_date', '>=', $since->toDateString())
                ->whereHas('items')->distinct()->pluck('employee_id'))
            ->concat(SystemActivity::ready() ? DB::table('user_presences')->where('business_id', $this->businessId)
                ->where('last_seen_at', '>=', $since->toDateTimeString())->pluck('user_id') : collect())
            ->unique()->values();
        $sections = ProductionStageEmployee::whereIn('user_id', $ids)->get()->groupBy('user_id');

        return $this->staff = User::where('business_id', $this->businessId)->where('status', 'active')
            ->whereIn('id', $ids)->orderBy('first_name')->get()
            ->map(function ($user) use ($sections) {
                $stages = ($sections->get($user->id) ?: collect())->pluck('stage')->all();

                return [
                    'id' => (int) $user->id,
                    'name' => EmployeeWeeklyPlan::userDisplayName($user),
                    'stages' => $stages,
                    'sections' => implode(', ', array_map(fn ($s) => ProductionJob::allStages()[$s] ?? $s, $stages)),
                ];
            })->keyBy('id');
    }

    // ── Now ──────────────────────────────────────────────────────────────────

    /** Everybody with what they do at this moment, the queue of each section and what needs attention. */
    public function live(): array
    {
        $staff = $this->staff();
        $ids = $staff->keys()->all();
        $now = now()->getTimestamp();
        $today = now()->toDateString();

        $attendance = [];
        $late = [];
        foreach (app(\Modules\Essentials\Utils\EssentialsUtil::class)->todayAttendanceBoard($this->businessId)['rows'] as $row) {
            $attendance[$row['user_id']] = $row;
        }
        $leave = DB::table('essentials_leaves')->where('business_id', $this->businessId)->where('status', 'approved')
            ->where('start_date', '<=', $today)->where('end_date', '>=', $today)->pluck('user_id')->all();

        $data = $this->intervals($ids, strtotime($today), $now);
        $open = $data['sessions']->whereNull('ended_at')->groupBy('user_id');
        $openTodos = $data['todoSessions']->whereNull('ended_at')->groupBy('user_id');
        $breaks = $data['breaks']->whereNull('ended_at')->keyBy('user_id');
        $plans = $this->openTodos($ids);
        $system = app(SystemActivity::class)->now($ids);

        // Jobs with a name on the section where they are now, and the work there is not finished.
        $named = [];
        $here = ProductionJob::where('current_stage', '!=', 'completed')->where('status', 'active')->get()->keyBy('id');
        $finished = ProductionJobStage::whereIn('job_id', $here->keys()->all())->whereNull('completed_at')->whereNotNull('task_ended_at')->pluck('job_id')->all();
        foreach (ProductionJobAssignment::whereIn('job_id', $here->keys()->all())->whereIn('user_id', $ids)->get() as $row) {
            if ($here->get($row->job_id)->current_stage === $row->stage && ! in_array($row->job_id, $finished)) {
                $named[$row->user_id] = ($named[$row->user_id] ?? 0) + 1;
            }
        }

        $rows = [];
        foreach ($staff as $id => $person) {
            $row = $attendance[$id] ?? ['status' => 'absent', 'clock_in' => '', 'clock_in_label' => '', 'clock_out_label' => '', 'late_minutes' => 0];
            $day = $this->daily($data['byUser'][$id] ?? [])[$today] ?? $this->emptyDay();
            $doing = [];
            foreach ($open->get($id) ?: [] as $session) {
                $job = $data['jobs']->get($session->job_id);
                $doing[] = [
                    'type' => 'job', 'label' => $job ? $job->job_number.' '.$job->title : 'Production job',
                    'url' => route('production.show', $session->job_id), 'since' => $session->started_at->getTimestamp(),
                ];
            }
            foreach ($openTodos->get($id) ?: [] as $todo) {
                $doing[] = ['type' => 'todo', 'label' => ($item = $data['todos']->get($todo->item_id)) ? $item->title : 'To-do', 'url' => null, 'since' => $todo->started_at->getTimestamp()];
            }

            // A timer forgotten since yesterday does not mean the person is working.
            $active = array_filter($doing, fn ($d) => $now - $d['since'] <= self::LONGEST_HOURS * 3600);
            $break = $breaks->get($id);
            if ($break && $break->started_at->toDateString() === $today) {
                $state = 'break';
                $since = $break->started_at->getTimestamp();
                $doing = [['type' => 'break', 'label' => $break->label(), 'url' => null, 'since' => $since]];
            } elseif ($active) {
                $state = 'working';
                $since = min(array_column($active, 'since'));
            } elseif (($system[$id]['state'] ?? '') === 'active' && $row['status'] !== 'out') {
                // Not on a job or a to-do, but working in the system: billing, quotations, orders.
                $state = 'system';
                $since = max($system[$id]['page_since'] ?: $system[$id]['input'], $day['last_work'] ?: 0);
            } elseif ($row['status'] === 'in') {
                $state = 'free';
                $since = max(strtotime($row['clock_in']), $day['last_work']);
            } else {
                $state = $row['status'] === 'out' ? 'left' : (in_array($id, $leave) ? 'leave' : 'out');
                $since = null;
            }
            if ($row['late_minutes'] > 0) {
                $late[] = $person['name'];
            }
            $rows[$id] = $person + [
                'state' => $state, 'since' => $since, 'minutes' => $since ? intdiv($now - $since, 60) : 0, 'doing' => $doing,
                'in' => $row['clock_in_label'], 'out' => $row['clock_out_label'], 'late' => (int) $row['late_minutes'],
                'system' => $system[$id] ?? null,
                'day' => $day, 'waiting_todos' => count($plans[$id]['due'] ?? []), 'jobs_open' => $named[$id] ?? 0, 'overdue' => count($plans[$id]['overdue'] ?? []),
            ];
        }
        uasort($rows, function ($a, $b) {
            $order = ['free' => 0, 'break' => 1, 'system' => 2, 'working' => 3, 'left' => 4, 'leave' => 5, 'out' => 6];

            return [$order[$a['state']], -$a['minutes'], $a['name']] <=> [$order[$b['state']], -$b['minutes'], $b['name']];
        });

        $count = array_count_values(array_column($rows, 'state')) + ['working' => 0, 'system' => 0, 'free' => 0, 'break' => 0, 'left' => 0, 'leave' => 0, 'out' => 0];
        $sections = $this->sections($rows);
        // Still at work after the end of the shift: OT.
        foreach ((new Overtime())->liveMinutes($rows) as $id => $ot) {
            $rows[$id]['ot'] = $ot;
        }
        $count['ot'] = count(array_filter($rows, fn ($r) => ! empty($r['ot'])));
        $help = \Illuminate\Support\Facades\Schema::hasTable('help_requests') ? (new HelpRequests($this->businessId))->open() : collect();

        return ['rows' => $rows, 'count' => $count, 'sections' => $sections, 'checks' => $this->checks($staff), 'handovers' => $this->waitingHandovers(), 'alerts' => $this->alerts($rows, $sections, $late), 'help' => $help, 'at' => now()->format('h:i A')];
    }

    /** Work that staff want to give to somebody else, until the manager answers. */
    private function waitingHandovers(): Collection
    {
        return WorkHandover::with(['fromUser', 'toUser', 'requester'])->where('business_id', $this->businessId)->where('status', 'pending')->orderBy('id')->get();
    }

    /** Breaks between two days, per person, the longest total first. */
    public function breaks(Carbon $from, Carbon $to, ?array $only = null): array
    {
        $staff = $only ? $this->staff()->whereIn('id', $only) : $this->staff();
        $now = now()->getTimestamp();
        $out = [];
        $rows = WorkBreak::where('business_id', $this->businessId)->whereIn('user_id', $staff->pluck('id')->values()->all())
            ->where('started_at', '>=', $from->toDateString().' 00:00:00')->where('started_at', '<=', $to->toDateString().' 23:59:59')->orderBy('started_at')->get();
        foreach ($staff as $person) {
            $out[$person['id']] = $person + ['count' => 0, 'total' => 0, 'longest' => 0, 'kinds' => ['tea' => 0, 'lunch' => 0, 'other' => 0], 'days' => [], 'list' => [], 'on' => false];
        }
        foreach ($rows as $row) {
            [$s, $e] = self::breakSpan($row, $now);
            $minutes = intdiv($e - $s, 60);
            $person = &$out[$row->user_id];
            $person['count']++;
            $person['total'] += $minutes;
            $person['longest'] = max($person['longest'], $minutes);
            $person['kinds'][isset($person['kinds'][$row->kind]) ? $row->kind : 'other'] += $minutes;
            $person['days'][date('Y-m-d', $s)] = 1;
            $person['on'] = $person['on'] || (! $row->ended_at && date('Y-m-d', $s) === date('Y-m-d', $now));
            $person['list'][] = ['kind' => $row->label(), 'start' => $s, 'end' => $row->ended_at || $e < $now ? $e : null, 'minutes' => $minutes, 'auto' => (bool) $row->auto_ended];
            unset($person);
        }
        foreach ($out as $id => $person) {
            $out[$id]['average'] = $person['days'] ? (int) round($person['total'] / count($person['days'])) : 0;
        }
        uasort($out, fn ($a, $b) => [$b['total'], $b['count'], $a['name']] <=> [$a['total'], $a['count'], $b['name']]);

        return $out;
    }

    /** Start and end of a break. One that was never ended stops when the person normally goes home. */
    private static function breakSpan(WorkBreak $row, int $now): array
    {
        $s = $row->started_at->getTimestamp();
        if ($row->ended_at) {
            return [$s, max($s, $row->ended_at->getTimestamp())];
        }

        return [$s, date('Y-m-d', $s) === date('Y-m-d', $now) ? $now : ProductionFlow::forgottenEnd($row->started_at, null)->getTimestamp()];
    }

    /** To-dos the manager has to look at: finished very fast, or given with "needs approval". */
    private function checks(Collection $staff): array
    {
        $items = EmployeeWeeklyPlanItem::where('check_status', 'waiting')
            ->whereHas('plan', fn ($q) => $q->where('business_id', $this->businessId))->orderBy('id')->limit(50)->get();

        return $items->map(function ($item) use ($staff) {
            $person = $staff->get($item->plan->employee_id);

            return [
                'id' => $item->id, 'title' => $item->title, 'note' => $item->finish_note,
                'name' => $person ? $person['name'] : EmployeeWeeklyPlan::userDisplayName($item->plan->employee),
                'planned' => (int) ($item->allocated_minutes ?: 60),
                'actual' => intdiv(EmployeeTodoPerformance::workedSeconds($item), 60),
                'proof' => $item->proof_file ? route('work.proof', $item->id) : null,
                'at' => $item->ended_at ? $item->ended_at->format('d M, h:i A') : '',
            ];
        })->values()->all();
    }

    /** Jobs waiting in each section with nobody on them, next to the people who are free there. */
    private function sections(array $rows): array
    {
        $jobs = ProductionJob::where('current_stage', '!=', 'completed')->where('status', 'active')->workOrder()->get();
        $records = ProductionJobStage::whereIn('job_id', $jobs->pluck('id'))->whereNull('completed_at')->get()->keyBy('job_id');
        $busy = ProductionWorkSession::whereNull('ended_at')->whereIn('job_id', $jobs->pluck('id'))->pluck('job_id')->all();
        $asked = ProductionStageApproval::pending()->whereIn('job_id', $jobs->pluck('id'))->pluck('job_id')->all();
        $sections = [];
        foreach (ProductionStageEmployee::workableStages() as $stage) {
            $here = $jobs->where('current_stage', $stage);
            $waiting = $here->filter(function ($job) use ($records, $busy) {
                $record = $records->get($job->id);

                return ! in_array($job->id, $busy) && ! ($record && $record->task_ended_at);
            });
            // The work is finished, but the job still stands here.
            $ready = $here->filter(fn ($job) => $records->get($job->id) && $records->get($job->id)->task_ended_at);
            $team = array_filter($rows, fn ($r) => in_array($stage, $r['stages'], true));
            $sections[$stage] = [
                'label' => ProductionJob::allStages()[$stage], 'color' => ProductionJob::stageColor($stage),
                'jobs' => $here->count(), 'waiting' => $waiting->count(),
                'working' => count(array_filter($team, fn ($r) => $r['state'] === 'working')),
                'free' => array_values(array_map(fn ($r) => $r['name'], array_filter($team, fn ($r) => $r['state'] === 'free'))),
                'ready' => $ready->map(fn ($job) => [
                    'id' => $job->id, 'label' => $job->job_number.' '.$job->title, 'late' => $job->isOverdue(),
                    'since' => $records->get($job->id)->task_ended_at->getTimestamp(), 'asked' => in_array($job->id, $asked),
                ])->values()->all(),
                'queue' => $waiting->map(fn ($job) => [
                    'id' => $job->id, 'label' => $job->job_number.' '.$job->title, 'late' => $job->isOverdue(),
                    'since' => $records->get($job->id) ? $records->get($job->id)->started_at->getTimestamp() : null,
                ])->values()->all(),
            ];
        }

        return $sections;
    }

    private function alerts(array $rows, array $sections, array $late): array
    {
        $alerts = [];
        foreach ($rows as $row) {
            foreach ($row['doing'] as $work) {
                if (now()->getTimestamp() - $work['since'] > self::LONGEST_HOURS * 3600) {
                    $alerts[] = $row['name'].' has a timer running since '.date('d M, h:i A', $work['since']).' on '.$work['label'].'.';
                }
            }
            if ($row['state'] === 'break' && $row['minutes'] >= 60) {
                $alerts[] = $row['name'].' has been on a break for '.ProductionJobStage::duration($row['minutes']).'.';
            }
            if (in_array($row['state'], ['left', 'leave', 'out'], true) && $row['waiting_todos'] + $row['jobs_open'] > 0) {
                $what = array_filter([$row['jobs_open'] ? $row['jobs_open'].' '.($row['jobs_open'] === 1 ? 'job' : 'jobs') : '', $row['waiting_todos'] ? $row['waiting_todos'].' '.($row['waiting_todos'] === 1 ? 'to-do' : 'to-dos').' for today' : '']);
                $alerts[] = $row['name'].' '.['left' => 'has gone home', 'leave' => 'is on leave', 'out' => 'is not in'][$row['state']].' with '.implode(' and ', $what).' open. Give the work to somebody else if it cannot wait.';
            }
            if ($row['state'] === 'free' && $row['minutes'] >= 60) {
                $alerts[] = $row['name'].' has been free for '.ProductionJobStage::duration($row['minutes']).'.'
                    .(($row['system']['state'] ?? '') === 'idle' ? ' The system is open on '.$row['system']['page'].' with nobody using it.' : '');
            }
            if ($row['overdue']) {
                $alerts[] = $row['name'].' has '.$row['overdue'].' overdue to-do'.($row['overdue'] > 1 ? 's' : '').'.';
            }
        }
        foreach ($sections as $section) {
            // One line per section; the jobs themselves are in the list of the section.
            foreach ([false, true] as $asked) {
                $still = array_values(array_filter($section['ready'], fn ($job) => $job['asked'] === $asked && now()->getTimestamp() - $job['since'] >= 3600));
                if ($still) {
                    usort($still, fn ($a, $b) => $a['since'] <=> $b['since']);
                    $alerts[] = $section['label'].': '.$still[0]['label'].(count($still) > 1 ? ' and '.(count($still) - 1).' more' : '').' finished '
                        .(count($still) > 1 ? '(the first on ' : '(').date('d M, h:i A', $still[0]['since']).'), '
                        .($asked ? 'waiting for the approval of the manager.' : 'but not moved to the next section.');
                }
            }
            $lateJobs = count(array_filter($section['queue'], fn ($j) => $j['late']));
            if ($lateJobs) {
                $alerts[] = $section['label'].': '.$lateJobs.' job'.($lateJobs > 1 ? 's' : '').' past the due date with nobody working.';
            }
            if ($section['waiting'] && $section['free']) {
                $alerts[] = $section['label'].': '.$section['waiting'].' job'.($section['waiting'] > 1 ? 's' : '').' waiting while '.implode(', ', $section['free']).' '.(count($section['free']) > 1 ? 'are' : 'is').' free.';
            }
        }
        if ($late) {
            $alerts[] = 'Came late today: '.implode(', ', $late).'.';
        }

        return $alerts;
    }

    /** What one person is doing now, for the question before giving them more work. */
    public function status(int $userId): ?array
    {
        return $this->live()['rows'][$userId] ?? null;
    }

    /** To-dos not finished yet, for today and overdue, per person. */
    public function openTodos(array $userIds): array
    {
        // Open to-dos of earlier weeks are moved into this week by the planner.
        TodoPlanner::prepare($this->businessId);
        LeaveDays::load($userIds);
        $plans = EmployeeWeeklyPlan::whereIn('employee_id', $userIds)->where('business_id', $this->businessId)
            ->where('week_start_date', EmployeeWeeklyPlan::normalizeWeekStart()->toDateString())->get()->keyBy('id');
        $today = now()->toDateString();
        $out = [];
        foreach (EmployeeWeeklyPlanItem::with('category')->whereIn('employee_weekly_plan_id', $plans->keys()->all())->where('is_completed', 0)->orderBy('sort_order')->get() as $item) {
            $plan = $plans->get($item->employee_weekly_plan_id);
            $date = EmployeeTodoPerformance::dueOn($item, $plan);
            $group = $item->started_at || $date === $today ? 'due' : ($date < $today ? 'overdue' : 'later');
            $item->due_on = $date;
            $out[$plan->employee_id][$group][] = $item;
        }

        return $out;
    }

    /** Asked before more work is given to somebody who is busy or away today. null when nothing has to be asked. */
    public function busyQuestion(int $userId, ?string $date): ?array
    {
        if ($date && Carbon::parse($date)->toDateString() !== now()->toDateString()) {
            $day = Carbon::parse($date)->toDateString();
            $person = $this->staff()->get($userId);
            if ($person && $day > now()->toDateString() && LeaveDays::dueOn($userId, $day) !== $day) {
                return ['title' => $person['name'].' is on leave on '.date('d M', strtotime($day)), 'message' => 'The to-do waits for the first day after the leave.'];
            }

            return null; // for another day
        }
        $person = $this->status($userId);
        if (! $person) {
            return null;
        }
        if ($person['state'] === 'working') {
            $work = array_map(fn ($d) => $d['label'].' (since '.date('h:i A', $d['since']).')', $person['doing']);

            return ['title' => $person['name'].' is on work now', 'message' => implode("\n", $work)];
        }
        $away = ['left' => 'has gone home today', 'leave' => 'is on leave today', 'out' => 'has not come to work yet today'];

        return isset($away[$person['state']])
            ? ['title' => $person['name'].' '.$away[$person['state']], 'message' => 'They will see it on their dashboard when they come.'] : null;
    }

    // ── Time ─────────────────────────────────────────────────────────────────

    /** Timers, to-dos and attendance between two moments, as [start, end, kind, id] per person. */
    private function intervals(array $ids, int $from, int $to): array
    {
        $start = date('Y-m-d H:i:s', $from);
        $end = date('Y-m-d H:i:s', $to);
        $now = now()->getTimestamp();
        $byUser = [];
        $add = function ($userId, $s, $e, $kind, $id) use (&$byUser, $from, $to) {
            $s = max($s, $from);
            $e = min($e, $to);
            if ($e > $s) {
                $byUser[$userId][] = [$s, $e, $kind, $id];
            }
        };

        $present = [];
        foreach (DB::table('essentials_attendances')->where('business_id', $this->businessId)->whereIn('user_id', $ids)
            ->where('clock_in_time', '<', $end)->where('clock_in_time', '>=', date('Y-m-d 00:00:00', $from))->orderBy('clock_in_time')->get() as $row) {
            $in = strtotime($row->clock_in_time);
            if ($row->clock_out_time) {
                $out = strtotime($row->clock_out_time);
            } elseif (date('Y-m-d', $in) === date('Y-m-d', $now)) {
                $out = $now;
            } else {
                $out = ProductionFlow::forgottenEnd(Carbon::parse($row->clock_in_time), null)->getTimestamp(); // Out was never marked
            }
            $present[$row->user_id][] = [$in, $out];
            $add($row->user_id, $in, $out, 'in', 0);
        }

        $sessions = ProductionWorkSession::whereIn('user_id', $ids)->where('started_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))->orderBy('started_at')->get();
        foreach ($sessions as $session) {
            $s = $session->started_at->getTimestamp();
            $e = $session->ended_at ? $session->ended_at->getTimestamp() : $now;
            if (! $session->ended_at && $now - $s > self::LONGEST_HOURS * 3600) {
                $e = ProductionFlow::forgottenEnd($session->started_at, null)->getTimestamp();
            }
            $add($session->user_id, $s, $e, 'job', $session->id);
        }

        $todoSessions = EmployeeTodoSession::whereIn('user_id', $ids)->where('started_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))->orderBy('started_at')->get();
        foreach ($todoSessions as $todo) {
            // Only the hours at work count: overnight is not work.
            foreach ($this->atWork($todo->started_at->getTimestamp(), $todo->ended_at ? $todo->ended_at->getTimestamp() : $now, $present[$todo->user_id] ?? []) as [$s, $e]) {
                $add($todo->user_id, $s, $e, 'todo', $todo->item_id);
            }
        }
        $todos = EmployeeWeeklyPlanItem::with('plan')->whereIn('id', $todoSessions->pluck('item_id')->unique()->values()->all())->get();

        $breaks = WorkBreak::whereIn('user_id', $ids)->where('started_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))->orderBy('started_at')->get();
        foreach ($breaks as $break) {
            [$s, $e] = self::breakSpan($break, $now);
            $add($break->user_id, $s, $e, 'break', $break->id);
        }

        foreach (app(SystemActivity::class)->spans($ids, $from, $to) as $userId => $list) {
            foreach ($list as [$s, $e]) {
                $add($userId, $s, $e, 'system', 0);
            }
        }

        return [
            'byUser' => $byUser, 'sessions' => $sessions->keyBy('id'), 'todos' => $todos->keyBy('id'), 'todoSessions' => $todoSessions, 'breaks' => $breaks,
            'jobs' => ProductionJob::whereIn('id', $sessions->pluck('job_id')->unique()->all())->get()->keyBy('id'),
        ];
    }

    /** The part of a long to-do inside the attendance. On the first day without attendance: until 6 pm. */
    private function atWork(int $start, int $end, array $present): array
    {
        $parts = [];
        $firstDay = date('Y-m-d', $start);
        $known = false;
        foreach ($present as [$in, $out]) {
            $known = $known || date('Y-m-d', $in) === $firstDay;
            if (min($end, $out) > max($start, $in)) {
                $parts[] = [max($start, $in), min($end, $out)];
            }
        }
        if (! $known) {
            $parts[] = [$start, min($end, ProductionFlow::forgottenEnd(Carbon::parse(date('Y-m-d H:i:s', $start)), null)->getTimestamp())];
        }

        return $parts;
    }

    private function emptyDay(): array
    {
        return ['in' => null, 'out' => null, 'attended' => 0, 'job' => 0, 'todo' => 0, 'free' => 0, 'break' => 0, 'system' => 0, 'segments' => [], 'share' => [], 'last_work' => 0];
    }

    /**
     * Cuts the time of one person into pieces: production, to-do, break or free. Pieces with more than one
     * timer are shared equally. Seconds, per day.
     */
    private function daily(array $intervals): array
    {
        $byDay = [];
        foreach ($intervals as [$s, $e, $kind, $id]) {
            while ($s < $e) {
                $day = date('Y-m-d', $s);
                $midnight = strtotime($day.' +1 day');
                $byDay[$day][] = [$s, min($e, $midnight), $kind, $id];
                $s = $midnight;
            }
        }
        $days = [];
        foreach ($byDay as $date => $list) {
            $day = $this->emptyDay();
            $cuts = array_unique(array_merge(array_column($list, 0), array_column($list, 1)));
            sort($cuts);
            for ($i = 1; $i < count($cuts); $i++) {
                [$s, $e] = [$cuts[$i - 1], $cuts[$i]];
                $active = array_filter($list, fn ($x) => $x[0] <= $s && $x[1] >= $e);
                if (! $active) {
                    continue;
                }
                $break = in_array('break', array_column($active, 2), true);
                $work = $break ? [] : array_filter($active, fn ($x) => $x[2] !== 'in' && $x[2] !== 'system');
                $kind = $break ? 'break' : ($work ? (in_array('job', array_column($work, 2), true) ? 'job' : 'todo')
                    : (in_array('system', array_column($active, 2), true) ? 'system' : 'free')); // using the system is not free time
                foreach ($work as $x) {
                    $key = $x[2].$x[3];
                    $day['share'][$key] = ($day['share'][$key] ?? 0) + ($e - $s) / count($work);
                    $day[$x[2]] += ($e - $s) / count($work);
                }
                if (! $work) {
                    $day[$kind] += $e - $s;
                }
                if ($kind !== 'free') {
                    $day['last_work'] = $e; // free time is counted from here
                }
                $day['attended'] += $e - $s;
                $last = count($day['segments']) - 1;
                if ($last >= 0 && $day['segments'][$last][2] === $kind && $day['segments'][$last][1] === $s) {
                    $day['segments'][$last][1] = $e;
                } else {
                    $day['segments'][] = [$s, $e, $kind];
                }
            }
            $day['in'] = $day['segments'][0][0];
            $day['out'] = end($day['segments'])[1];
            $days[$date] = $day;
        }
        krsort($days);

        return $days;
    }

    // ── Speed ────────────────────────────────────────────────────────────────

    /** Stars for the time taken against the usual time. */
    public static function speedStars(float $minutes, float $usual): int
    {
        $ratio = $minutes / max(1, $usual);

        return $ratio <= 0.85 ? 5 : ($ratio <= 1.1 ? 4 : ($ratio <= 1.35 ? 3 : ($ratio <= 1.75 ? 2 : 1)));
    }

    private static function nameKey(?string $name): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $name)));
    }

    /**
     * Compares finished section work with earlier work on the same product in the same section.
     * Only jobs of a similar size count: half to double the quantity. With too little history the
     * planned time of the job is used, and without that there is no rating.
     *
     * @return array stage id => minutes, usual, stars, basis
     */
    public function speed(Collection $stages): array
    {
        $stages = $stages->filter(fn ($s) => $s->task_ended_at && ! $s->is_rework);
        if ($stages->isEmpty()) {
            return [];
        }
        $jobs = $this->products($stages->pluck('job_id')->unique()->all());
        $since = now()->subDays(self::HISTORY_DAYS)->toDateTimeString();

        // Every job with one of these products, then the work done on them in the same sections.
        $names = [];
        $titles = [];
        foreach ($jobs as $job) {
            $names = array_merge($names, $job['names']);
            $titles = $job['names'] ? $titles : array_merge($titles, [$job['title']]);
        }
        $pastIds = ProductionJobItem::whereIn('name', array_values(array_unique($names)))->distinct()->pluck('job_id')
            ->concat($titles ? ProductionJob::whereIn('title', array_values(array_unique($titles)))->where('created_at', '>=', $since)->pluck('id') : [])
            ->unique()->values()->all();
        $past = ProductionJobStage::with('sessions')->whereIn('job_id', $pastIds)->whereIn('stage', $stages->pluck('stage')->unique()->values()->all())
            ->whereNotNull('task_ended_at')->where('task_ended_at', '>=', $since)->where('is_rework', 0)->get();
        $pastJobs = $this->products($past->pluck('job_id')->unique()->all());
        $double = $this->doubleCounted($past->pluck('id')->concat($stages->pluck('id'))->unique()->values()->all());
        $history = [];
        foreach ($past as $row) {
            $job = $pastJobs[$row->job_id] ?? null;
            $minutes = (int) round($row->task_duration - ($double[$row->id] ?? 0));
            if ($job && ! $job['split'] && $minutes >= 1 && ($row->sessions->isNotEmpty() || $minutes <= self::LONGEST_HOURS * 60)) {
                $history[$row->stage.'|'.$job['key']][] = ['id' => $row->id, 'at' => $row->task_ended_at->getTimestamp(), 'minutes' => $minutes, 'qty' => $job['qty']];
            }
        }

        $planned = $this->plannedMinutes($stages);
        $out = [];
        foreach ($stages as $stage) {
            $job = $jobs[$stage->job_id] ?? null;
            $minutes = (int) round($stage->task_duration - ($double[$stage->id] ?? 0));
            if (! $job || $minutes < 1) {
                continue;
            }
            $result = ['minutes' => $minutes, 'usual' => null, 'stars' => null, 'basis' => 'Not enough earlier work to compare'];
            $same = $job['split'] ? [] : array_filter($history[$stage->stage.'|'.$job['key']] ?? [], fn ($h) => $h['id'] != $stage->id
                && $h['at'] < $stage->task_ended_at->getTimestamp() && $h['qty'] >= $job['qty'] / 2 && $h['qty'] <= $job['qty'] * 2);
            if (count($same) >= self::MIN_HISTORY) {
                $result['usual'] = max(1, round(self::median(array_map(fn ($h) => $h['minutes'] / $h['qty'], $same)) * $job['qty']));
                $result['basis'] = count($same).' earlier jobs of the same product';
            } elseif (! empty($planned[$stage->job_id.'|'.$stage->stage])) {
                $result['usual'] = $planned[$stage->job_id.'|'.$stage->stage];
                $result['basis'] = 'Planned time of the job';
            }
            if ($result['usual'] && $minutes < $result['usual'] * 0.2) {
                $result['basis'] = 'Timer was on for too short a time to rate';
            } elseif ($result['usual']) {
                $result['stars'] = self::speedStars($minutes, $result['usual']);
            }
            $out[$stage->id] = $result;
        }

        return $out;
    }

    /**
     * Minutes to take off each piece of section work because the same person had timers on other jobs
     * at the same time. Two jobs together for an hour count as half an hour each.
     */
    private function doubleCounted(array $stageIds): array
    {
        if (! $stageIds) {
            return [];
        }
        $now = now()->toDateTimeString();
        $marks = implode(',', array_fill(0, count($stageIds), '?'));
        $pairs = DB::select(
            "SELECT a.id, a.stage_id, a.started_at AS s, COALESCE(a.ended_at, ?) AS e, b.started_at AS other_s, COALESCE(b.ended_at, ?) AS other_e
            FROM production_work_sessions a
            JOIN production_work_sessions b ON b.user_id = a.user_id AND b.job_id <> a.job_id
                AND b.started_at < COALESCE(a.ended_at, ?) AND COALESCE(b.ended_at, ?) > a.started_at
            WHERE a.stage_id IN ($marks)",
            array_merge([$now, $now, $now, $now], array_values($stageIds))
        );
        $sessions = [];
        foreach ($pairs as $pair) {
            $sessions[$pair->id] = $sessions[$pair->id] ?? ['stage' => $pair->stage_id, 's' => strtotime($pair->s), 'e' => strtotime($pair->e), 'others' => []];
            $sessions[$pair->id]['others'][] = [strtotime($pair->other_s), strtotime($pair->other_e)];
        }
        $out = [];
        foreach ($sessions as $own) {
            $cuts = [$own['s'], $own['e']];
            foreach ($own['others'] as [$s, $e]) {
                $cuts[] = max($own['s'], $s);
                $cuts[] = min($own['e'], $e);
            }
            $cuts = array_values(array_unique($cuts));
            sort($cuts);
            for ($i = 1; $i < count($cuts); $i++) {
                [$s, $e] = [$cuts[$i - 1], $cuts[$i]];
                $together = 1 + count(array_filter($own['others'], fn ($x) => $x[0] <= $s && $x[1] >= $e));
                $out[$own['stage']] = ($out[$own['stage']] ?? 0) + ($e - $s) / 60 * (1 - 1 / $together);
            }
        }

        return $out;
    }

    /** What each job makes: one key for the same set of products, and the total quantity. */
    private function products(array $jobIds): array
    {
        $items = ProductionJobItem::whereIn('job_id', $jobIds)->get()->groupBy('job_id');
        $parents = ProductionJob::whereIn('parent_job_id', $jobIds)->distinct()->pluck('parent_job_id')->all();
        $out = [];
        foreach (ProductionJob::whereIn('id', $jobIds)->get() as $job) {
            $mine = $items->get($job->id) ?: collect();
            $keys = $mine->map(fn ($i) => self::nameKey($i->name))->unique()->all() ?: [self::nameKey($job->title)];
            sort($keys);
            $out[$job->id] = [
                'key' => implode(' + ', $keys), 'qty' => max(0.001, (float) $mine->sum('quantity') ?: 1.0), 'title' => $job->title,
                'names' => $mine->map(fn ($i) => $i->name)->values()->all(),
                'label' => $mine->isNotEmpty() ? $mine->map(fn ($i) => $i->label())->implode(', ') : $job->title,
                // The items were divided after some sections were done, so the quantity is not what was worked on.
                'split' => $job->parent_job_id || in_array($job->id, $parents),
            ];
        }

        return $out;
    }

    private function plannedMinutes(Collection $stages): array
    {
        $ids = $stages->pluck('job_id')->unique()->all();
        $out = [];
        foreach (ProductionJobTask::whereIn('job_id', $ids)->get() as $task) {
            $key = $task->job_id.'|'.$task->stage;
            $out[$key] = ($out[$key] ?? 0) + (int) $task->estimated_minutes;
        }
        foreach (ProductionJobSectionPlan::whereIn('job_id', $ids)->get() as $plan) {
            if ($plan->estimated_minutes > 0) {
                $out[$plan->job_id.'|'.$plan->stage] = (int) $plan->estimated_minutes;
            }
        }

        return $out;
    }

    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);

        return $n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }

    /**
     * How long the section work of open jobs should take, learned from earlier finished work on the same
     * product in the same section (median minutes per piece × quantity, similar sizes only), otherwise the
     * planned time. Also how fast each person was on it: below 1 is faster than usual.
     *
     * @param  array  $pairs  [[job id, stage], ...]
     * @return array "job id|stage" => minutes, basis, jobs, people (user id => ratio)
     */
    public function estimates(array $pairs): array
    {
        if (! $pairs) {
            return [];
        }
        $jobs = $this->products(array_values(array_unique(array_column($pairs, 0))));
        $since = now()->subDays(self::HISTORY_DAYS)->toDateTimeString();
        $names = [];
        $titles = [];
        foreach ($jobs as $job) {
            $names = array_merge($names, $job['names']);
            $titles = $job['names'] ? $titles : array_merge($titles, [$job['title']]);
        }
        $pastIds = ProductionJobItem::whereIn('name', array_values(array_unique($names)))->distinct()->pluck('job_id')
            ->concat($titles ? ProductionJob::whereIn('title', array_values(array_unique($titles)))->where('created_at', '>=', $since)->pluck('id') : [])
            ->unique()->values()->all();
        $past = ProductionJobStage::with('sessions')->whereIn('job_id', $pastIds)->whereIn('stage', array_values(array_unique(array_column($pairs, 1))))
            ->whereNotNull('task_ended_at')->where('task_ended_at', '>=', $since)->where('is_rework', 0)->get();
        $pastJobs = $this->products($past->pluck('job_id')->unique()->all());
        $double = $this->doubleCounted($past->pluck('id')->values()->all());
        $history = [];
        foreach ($past as $row) {
            $job = $pastJobs[$row->job_id] ?? null;
            $minutes = (int) round($row->task_duration - ($double[$row->id] ?? 0));
            if ($job && ! $job['split'] && $minutes >= 1 && ($row->sessions->isNotEmpty() || $minutes <= self::LONGEST_HOURS * 60)) {
                $history[$row->stage.'|'.$job['key']][] = ['per' => $minutes / $job['qty'], 'qty' => $job['qty'], 'users' => $row->sessions->pluck('user_id')->unique()->all()];
            }
        }
        $planned = $this->plannedMinutes(collect(array_map(fn ($p) => (object) ['job_id' => $p[0]], $pairs)));
        $out = [];
        foreach ($pairs as [$jobId, $stage]) {
            $job = $jobs[$jobId] ?? null;
            $result = ['minutes' => null, 'basis' => 'No earlier work and no planned time', 'jobs' => 0, 'people' => []];
            if ($job) {
                $same = array_values(array_filter($history[$stage.'|'.$job['key']] ?? [], fn ($h) => $h['qty'] >= $job['qty'] / 2 && $h['qty'] <= $job['qty'] * 2));
                if (count($same) >= self::MIN_HISTORY) {
                    $usual = self::median(array_column($same, 'per'));
                    $result = ['minutes' => (int) max(1, round($usual * $job['qty'])), 'basis' => count($same).' earlier jobs of the same product', 'jobs' => count($same), 'people' => []];
                    $ratios = [];
                    foreach ($same as $h) {
                        foreach ($h['users'] as $userId) {
                            $ratios[$userId][] = $h['per'] / max(0.0001, $usual);
                        }
                    }
                    foreach ($ratios as $userId => $list) {
                        $result['people'][$userId] = round(self::median($list), 2);
                    }
                } elseif (! empty($planned[$jobId.'|'.$stage])) {
                    $result = ['minutes' => (int) $planned[$jobId.'|'.$stage], 'basis' => 'Planned time of the job', 'jobs' => 0, 'people' => []];
                }
            }
            $out[$jobId.'|'.$stage] = $result;
        }

        return $out;
    }

    /** Minutes already worked on the section work of these stage records. */
    public function workedOn(array $stageIds): array
    {
        $out = [];
        $now = now()->getTimestamp();
        foreach (ProductionWorkSession::whereIn('stage_id', $stageIds)->get() as $s) {
            $out[$s->stage_id] = ($out[$s->stage_id] ?? 0) + max(0, (($s->ended_at ? $s->ended_at->getTimestamp() : $now) - $s->started_at->getTimestamp()) / 60);
        }

        return $out;
    }

    // ── Work and score ───────────────────────────────────────────────────────

    /** Everything each person did between two dates, with the detail lists. */
    public function report(Carbon $from, Carbon $to, ?array $only = null): array
    {
        $staff = $only ? $this->staff()->whereIn('id', $only) : $this->staff();
        $ids = $staff->pluck('id')->values()->all();
        $start = strtotime($from->toDateString());
        $end = strtotime($to->toDateString().' +1 day');
        $range = [date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $end - 1)];
        $now = now()->getTimestamp();
        $today = now()->toDateString();

        $data = $this->intervals($ids, $start, min($end, $now));
        $stages = ProductionJobStage::with('sessions')->whereIn('id', $data['sessions']->pluck('stage_id')->unique()->values()->all())->get()->keyBy('id');
        $speed = $this->speed($stages);
        $products = $this->products($stages->pluck('job_id')->unique()->values()->all());

        $ratings = ProductionEmployeeRating::whereIn('rated_user_id', $ids)->whereBetween('updated_at', $range)->orderByDesc('id')->get()->groupBy('rated_user_id');
        $faults = ProductionRework::whereIn('fault_user_id', $ids)->whereBetween('created_at', $range)->orderByDesc('id')->get()->groupBy('fault_user_id');

        $plans = EmployeeWeeklyPlan::whereIn('employee_id', $ids)->where('business_id', $this->businessId)
            ->where('week_start_date', '>=', date('Y-m-d', $start - 35 * 86400))->get()->keyBy('id');
        LeaveDays::load($ids);
        $todosByUser = [];
        foreach (EmployeeWeeklyPlanItem::with('category')->whereIn('employee_weekly_plan_id', $plans->keys()->all())->get() as $item) {
            $plan = $plans->get($item->employee_weekly_plan_id);
            $item->due_on = EmployeeTodoPerformance::dueOn($item, $plan);
            $doneAt = $item->is_completed ? ($item->ended_at ?: $item->completed_at) : null;
            $doneHere = $doneAt && $doneAt->getTimestamp() >= $start && $doneAt->getTimestamp() < $end;
            $dueHere = ! $item->is_completed && $item->due_on >= date('Y-m-d', $start) && $item->due_on < date('Y-m-d', $end);
            if ($doneHere || $dueHere) {
                $todosByUser[$plan->employee_id][] = [$item, (bool) $doneHere];
            }
        }

        $left = (new WorkLeftovers($this->businessId))->counts($ids, date('Y-m-d', $start), date('Y-m-d', $end - 1));
        $out = [];
        foreach ($staff as $person) {
            $id = $person['id'];
            $days = $this->daily($data['byUser'][$id] ?? []);
            $share = [];
            foreach ($days as $day) {
                foreach ($day['share'] as $key => $seconds) {
                    $share[$key] = ($share[$key] ?? 0) + $seconds;
                }
            }

            // Production: one line for each job and section.
            $work = [];
            $credit = 0;
            $speedStars = [];
            foreach ($data['sessions']->where('user_id', $id)->groupBy('stage_id') as $stageId => $sessions) {
                $stage = $stages->get($stageId);
                $job = $stage ? $data['jobs']->get($stage->job_id) : null;
                if (! $job) {
                    continue;
                }
                $seconds = 0;
                foreach ($sessions as $session) {
                    $seconds += $share['job'.$session->id] ?? 0;
                }
                $result = $speed[$stageId] ?? null;
                $finished = $stage->task_ended_at && $stage->task_ended_at->getTimestamp() >= $start && $stage->task_ended_at->getTimestamp() < $end;
                $usual = $result['stars'] ?? null ? $result['usual'] / $result['minutes'] : 1;
                $credit += $seconds * self::fair($usual);
                if ($finished && ! empty($result['stars'])) {
                    $speedStars[] = $result['stars'];
                }
                $work[] = [
                    'job_id' => $job->id, 'number' => $job->job_number, 'title' => $job->title, 'customer' => $job->customer_name,
                    'stage' => ProductionJob::allStages()[$stage->stage] ?? $stage->stage, 'product' => $products[$job->id]['label'] ?? $job->title,
                    'key' => $products[$job->id]['key'] ?? '', 'at' => $sessions->last()->started_at->getTimestamp(), 'minutes' => (int) round($seconds / 60),
                    'together' => $stage->sessions->pluck('user_id')->unique()->count() - 1, 'rework' => (bool) $stage->is_rework,
                    'finished' => $finished, 'state' => $stage->task_ended_at ? 'Finished' : ($sessions->whereNull('ended_at')->isNotEmpty() ? 'Working now' : 'Not finished'),
                    'speed' => $result,
                ];
            }
            usort($work, fn ($a, $b) => $b['at'] <=> $a['at']);

            // To-dos: the planned time is what the work is worth.
            $todos = [];
            $done = $overdue = 0;
            foreach ($todosByUser[$id] ?? [] as [$item, $doneHere]) {
                $actual = $item->started_at && $item->ended_at ? (int) round(($share['todo'.$item->id] ?? 0) / 60) : null;
                $planned = (int) ($item->allocated_minutes ?: 60);
                $late = ! $item->is_completed && ! $item->started_at && $item->due_on < $today;
                // Finished much faster than planned: no speed rating, and the planned time counts only when the manager approves.
                $quick = $item->is_completed && $item->ended_at && EmployeeTodoPerformance::isQuick($item, $item->ended_at);
                $approved = $item->check_status === 'approved';
                $stars = $actual && ! $quick ? self::speedStars($actual, $planned) : null;
                if ($doneHere) {
                    $done++;
                    $credit += $actual === null || ($quick && $approved) ? $planned * 60 : $actual * 60 * ($quick ? 1 : self::fair($planned / max(1, $actual)));
                    if ($stars) {
                        $speedStars[] = $stars;
                    }
                }
                $overdue += $late ? 1 : 0;
                $todos[] = [
                    'title' => $item->title, 'category' => $item->category ? $item->category->name : '', 'date' => $item->due_on, 'planned' => $planned,
                    'actual' => $actual, 'stars' => $stars, 'note' => $item->finish_note, 'proof' => $item->proof_file ? route('work.proof', $item->id) : null,
                    'state' => $item->is_completed ? ($item->check_status === 'waiting' ? 'Done, to be checked' : ($item->check_status === 'approved' ? 'Done, approved' : 'Done')) : ($late ? 'Overdue' : ($item->started_at ? ($item->status === 'paused' ? 'Paused' : 'Working now') : 'Not started')),
                ];
            }
            usort($todos, fn ($a, $b) => $b['date'] <=> $a['date']);
            // Time on a to-do that was then given to somebody else still counts for this person.
            foreach ($data['todos'] as $item) {
                if ($item->plan && (int) $item->plan->employee_id !== $id) {
                    $credit += $share['todo'.$item->id] ?? 0;
                }
            }

            // The final rating of a finished job counts twice.
            $mine = $ratings->get($id) ?: collect();
            $weight = $points = 0;
            foreach ($mine as $rating) {
                $w = $rating->is_final ? 2 : 1;
                $weight += $w;
                $points += $w * $rating->rating;
            }
            $people = $weight ? $points / $weight : null;
            $system = $speedStars ? array_sum($speedStars) / count($speedStars) : null;
            $quality = $people !== null && $system !== null ? 0.7 * $people + 0.3 * $system : ($people ?? $system ?? self::NEUTRAL_RATING);
            $sentBack = $faults->get($id) ?: collect();

            $sum = fn ($key) => (int) round(array_sum(array_column($days, $key)) / 60);
            $out[$id] = $person + [
                'attended' => $sum('attended'), 'job' => $sum('job'), 'todo' => $sum('todo'), 'free' => $sum('free'), 'break' => $sum('break'), 'system' => $sum('system'),
                'worked' => $sum('job') + $sum('todo'),
                'busy' => $sum('attended') > $sum('break') ? (int) round(($sum('job') + $sum('todo')) / ($sum('attended') - $sum('break')) * 100) : 0,
                'day_count' => count($days), 'credit' => $credit / 60,
                'jobs_done' => count(array_unique(array_column(array_filter($work, fn ($w) => $w['finished']), 'job_id'))),
                'todos_done' => $done, 'overdue' => $overdue, 'people' => $people, 'people_count' => $mine->count(),
                'speed' => $system, 'speed_count' => count($speedStars), 'quality' => $quality, 'rated' => $people !== null || $system !== null,
                'faults' => $sentBack->count(), 'loss' => (float) $sentBack->sum('loss_amount'),
                'left' => $left[$id]['left'] ?? 0, 'left_silent' => $left[$id]['silent'] ?? 0, 'left_reasons' => $left[$id]['reasons'] ?? [],
                'days' => $days, 'work' => $work, 'todos' => $todos, 'ratings' => $mine, 'reworks' => $sentBack,
            ];
        }

        return $out;
    }

    /** Fast and slow work move the value of an hour, but never to more than half up or down. */
    private static function fair(float $ratio): float
    {
        return max(0.5, min(1.5, $ratio));
    }

    /**
     * Rank by work done and how well it was done.
     * Score = work compared with the person who did the most × average rating ÷ 5 × 100, less points for mistakes, overdue to-dos and work left without saying.
     */
    public function ranking(Carbon $from, Carbon $to): array
    {
        $rows = $this->report($from, $to);
        $most = max(array_merge([1], array_column($rows, 'credit')));
        foreach ($rows as $id => $row) {
            $base = 100 * $row['credit'] / $most * $row['quality'] / 5;
            $lost = self::REWORK_POINTS * $row['faults'] + self::OVERDUE_POINTS * $row['overdue'] + WorkLeftovers::SILENT_POINTS * $row['left_silent'];
            $rows[$id]['work_percent'] = (int) round(100 * $row['credit'] / $most);
            $rows[$id]['lost'] = $lost;
            $rows[$id]['score'] = (int) round(max(0, $base - $lost));
            $rows[$id]['rank'] = null;
        }
        uasort($rows, fn ($a, $b) => [$b['score'], $b['credit'], $a['name']] <=> [$a['score'], $a['credit'], $b['name']]);
        $rank = 0;
        foreach ($rows as $id => $row) {
            if ($row['credit'] > 0) {
                $rows[$id]['rank'] = ++$rank;
            }
        }

        return $rows;
    }

    /** Average speed of one person for each product, the fastest first. */
    public static function byProduct(array $work): array
    {
        $out = [];
        foreach ($work as $row) {
            if (empty($row['speed']['stars'])) {
                continue;
            }
            $key = $row['key'].'|'.$row['stage'];
            $out[$key] = $out[$key] ?? ['product' => $row['key'], 'stage' => $row['stage'], 'stars' => [], 'minutes' => 0, 'usual' => 0];
            $out[$key]['stars'][] = $row['speed']['stars'];
            $out[$key]['minutes'] += $row['speed']['minutes'];
            $out[$key]['usual'] += $row['speed']['usual'];
        }
        foreach ($out as $key => $row) {
            $out[$key]['jobs'] = count($row['stars']);
            $out[$key]['stars'] = array_sum($row['stars']) / count($row['stars']);
        }
        uasort($out, fn ($a, $b) => $b['stars'] <=> $a['stars']);

        return array_values($out);
    }
}
