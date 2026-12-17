<?php

namespace App\Http\Controllers;

use App\EmployeeTodoRepeat;
use App\EmployeeWeeklyPlan;
use App\EmployeeWeeklyPlanItem;
use App\Http\Controllers\Concerns\ProductionAccess;
use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionJobStage;
use App\ProductionWorkSession;
use App\Services\EmployeeTodoNotifier;
use App\Services\HelpRequests;
use App\Services\Overtime;
use App\Services\OwnerReports;
use App\Services\SensitiveActions;
use App\Services\WorkLeftovers;
use App\Services\WorkPlanner;
use App\Services\WorkWatch;
use App\WorkLeftover;
use Illuminate\Support\Facades\Schema;
use App\Services\EmployeeTodoPerformance;
use App\Services\ProductionFlow;
use App\Services\ProductionPerformance;
use App\Services\SystemActivity;
use App\Services\TodoPlanner;
use App\Services\WorkBreaks;
use App\Services\WorkTimes;
use App\TaskCategory;
use App\User;
use App\WorkHandover;
use App\WorkTimeFix;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/** Who works on what, who is free, how well everybody works, and giving out work. */
class ProductionPerformanceController extends Controller
{
    use ProductionAccess;

    /** How often a to-do comes back, and on which days. */
    public const REPEATS = ['week' => 'Every week on this day', 'workdays' => 'Every day, Monday to Saturday', 'daily' => 'Every day, Sunday too'];

    public const TABS = [
        'live' => 'Now', 'ranking' => 'Ranking', 'scorecard' => 'Scorecard', 'employees' => 'Employee reports', 'workload' => 'Workload and skills',
        'unfinished' => 'Left unfinished', 'ot' => 'OT', 'alerts' => 'Alerts and help', 'watch' => 'Watch', 'system' => 'System use',
        'machines' => 'Machines', 'profit' => 'Job profit', 'breaks' => 'Breaks', 'handovers' => 'Work given to others', 'times' => 'Correct times', 'ratings' => 'Final ratings',
    ];

    private const PERIODS = ['today' => 'Today', 'week' => 'This week', 'last_week' => 'Last week', 'month' => 'This month', 'last_month' => 'Last month', 'custom' => 'Other dates'];

    public function index(Request $request)
    {
        $this->checkMonitor();
        $tab = array_key_exists((string) $request->get('tab'), self::TABS) ? $request->get('tab') : 'live';
        $performance = $this->performance();
        [$period, $from, $to] = $this->period($request);
        $data = [
            'tab' => $tab, 'periods' => self::PERIODS, 'period' => $period, 'from' => $from, 'to' => $to,
            'staff' => $performance->staff(), 'categories' => $this->categories(), 'isProductionManager' => $this->isProductionManager(),
            'waitingCount' => ProductionFlow::unratedJobs()->count(), 'tabs' => self::TABS,
        ];
        $businessId = (int) session('user.business_id');
        $data['counts'] = [
            'unfinished' => WorkLeftovers::ready() ? WorkLeftover::where('business_id', $businessId)->where('status', 'open')->count() : 0,
            'help' => Schema::hasTable('help_requests') ? \App\HelpRequest::where('business_id', $businessId)->where('status', 'open')->count() : 0,
        ];
        if ($tab === 'unfinished') {
            $data['leftovers'] = (new WorkLeftovers($businessId))->board();
        }
        if ($tab === 'ot') {
            $data['ot'] = (new Overtime())->board($businessId, $from->toDateString(), $to->toDateString());
            $data['otOn'] = Overtime::approvalOn();
            $data['otFrom'] = ProductionFlow::settings()['ot_approval_from'];
        }
        if ($tab === 'watch') {
            $kind = array_key_exists((string) $request->get('kind'), SensitiveActions::KINDS) ? $request->get('kind') : null;
            $who = (int) $request->get('user') ?: null;
            $watch = new SensitiveActions();
            $data += [
                'watchKind' => $kind, 'watchUser' => $who,
                'actions' => SensitiveActions::ready() ? $watch->list($businessId, $from->toDateString(), $to->toDateString(), $kind, $who) : collect(),
                'watchTotals' => SensitiveActions::ready() ? $watch->totals($businessId, $from->toDateString(), $to->toDateString()) : [],
                'suspicious' => SensitiveActions::ready() ? $watch->suspicious($businessId, $from->toDateString(), $to->toDateString()) : [],
                'names' => User::where('business_id', $businessId)->get()->mapWithKeys(fn ($u) => [$u->id => ProductionJobAssignment::userDisplayName($u)])->all(),
            ];
        }
        if ($tab === 'alerts') {
            $data['alerts'] = WorkWatch::ready() ? WorkWatch::recent($businessId, 14) : collect();
            $data['helpOpen'] = Schema::hasTable('help_requests') ? (new HelpRequests($businessId))->open() : collect();
            $data['settings'] = ProductionFlow::settings();
        }
        if ($tab === 'workload') {
            $planner = new WorkPlanner($businessId);
            $data += [
                'workload' => $planner->workload(), 'waitingJobs' => $planner->waitingForPerson(), 'atRisk' => $planner->atRisk(),
                'skills' => $planner->skills(), 'skillColumns' => $planner->skillColumns(), 'learned' => $planner->learnedTimes(),
            ];
        }
        if ($tab === 'machines') {
            $data['machines'] = Schema::hasTable('production_machines') ? (new HelpRequests($businessId))->machineReport($from->toDateString(), $to->toDateString()) : [];
        }
        if ($tab === 'profit') {
            $owner = new OwnerReports($businessId);
            $data['profit'] = $owner->jobProfit($from->toDateString(), $to->toDateString());
            $data['waste'] = $owner->waste($from->toDateString(), $to->toDateString());
        }
        if ($tab === 'scorecard') {
            $data['cards'] = (new OwnerReports($businessId))->scorecards($from, $to);
        }
        if ($tab === 'ratings') {
            $data['waitingRatings'] = app(ProductionFlow::class)->waitingForFinalRating((int) auth()->id());
        }

        if ($tab === 'breaks') {
            $data['breaks'] = $performance->breaks($from, $to);
        }
        if ($tab === 'handovers') {
            $data['handovers'] = WorkHandover::with(['fromUser', 'toUser', 'requester', 'reviewer'])->where('business_id', session('user.business_id'))
                ->where(fn ($q) => $q->where('status', 'pending')->orWhereBetween('created_at', [$from->toDateString().' 00:00:00', $to->toDateString().' 23:59:59']))
                ->orderByDesc('id')->limit(300)->get();
        }
        if ($tab === 'system') {
            $ids = $data['staff']->keys()->all();
            $now = app(SystemActivity::class)->now($ids);
            $usage = app(SystemActivity::class)->summary($ids, $from, $to);
            foreach ($usage as $id => $row) {
                $usage[$id] = $data['staff']->get($id) + $row + ['now' => $now[$id] ?? null];
            }
            uasort($usage, fn ($a, $b) => [$b['minutes'], $b['actions'], $a['name']] <=> [$a['minutes'], $a['actions'], $b['name']]);
            $userId = (int) ($request->get('user') ?: array_key_first($usage));
            $date = preg_match('/^\d{4}-\d\d-\d\d$/', (string) $request->get('date')) ? $request->get('date') : now()->toDateString();
            $data += ['usage' => $usage, 'timeUser' => $userId, 'timeDate' => $date, 'timeline' => app(SystemActivity::class)->timeline($userId, $date)];
        }
        if ($tab === 'times') {
            $userId = (int) ($request->get('user') ?: $data['staff']->keys()->first());
            $date = preg_match('/^\d{4}-\d\d-\d\d$/', (string) $request->get('date')) ? $request->get('date') : now()->toDateString();
            $data += [
                'timeUser' => $userId, 'timeDate' => $date, 'times' => $data['staff']->get($userId) ? app(WorkTimes::class)->day($userId, $date) : [],
                'fixes' => WorkTimeFix::with('fixer')->where('business_id', session('user.business_id'))->where('user_id', $userId)->orderByDesc('id')->limit(30)->get(),
            ];
        }

        if ($tab === 'live' || $tab === 'employees') {
            $data['team'] = $performance->live();
        }
        if ($tab === 'ranking' || $tab === 'employees') {
            $data['rows'] = $performance->ranking($from, $to);
            $days = $from->diffInDays($to) + 1;
            $before = $performance->ranking($from->copy()->subDays($days), $from->copy()->subDay());
            $data['before'] = array_map(fn ($row) => $row['rank'], $before);
        }
        if ($tab === 'employees') {
            $userId = (int) $request->get('user');
            $data['person'] = $data['rows'][$userId] ?? null;
            $data['personBreaks'] = $data['person'] ? $performance->breaks($from, $to, [$userId])[$userId] ?? null : null;
        }

        return view('production.performance.index', $data);
    }

    /** The owner's page for the phone: who is where, sales, jobs and what needs a look. */
    public function owner()
    {
        $this->checkMonitor();

        return view('production.performance.owner', ['o' => (new OwnerReports((int) session('user.business_id')))->phone()]);
    }

    /** The live board again, for the page and for the home dashboard. */
    public function live(Request $request)
    {
        $this->checkMonitor();

        return view($request->get('home') ? 'production.performance._home' : 'production.performance._live', ['team' => $this->performance()->live()]);
    }

    /** The employee's own report. */
    public function mine(Request $request)
    {
        [$period, $from, $to] = $this->period($request);
        $rows = $this->performance()->ranking($from, $to);

        return view('production.performance.mine', [
            'periods' => self::PERIODS, 'period' => $period, 'from' => $from, 'to' => $to,
            'person' => $rows[auth()->id()] ?? null, 'personBreaks' => $this->performance()->breaks($from, $to, [(int) auth()->id()])[auth()->id()] ?? null, 'ranked' => count(array_filter($rows, fn ($row) => $row['rank'])),
        ]);
    }

    /** "My work today" on the dashboard of every employee. */
    public function myTasks()
    {
        return view('partials.my_tasks_list', self::myTasksData());
    }

    public static function myTasksData(): array
    {
        $userId = (int) auth()->id();
        $businessId = (int) session('user.business_id');
        $performance = new ProductionPerformance($businessId);
        $todos = $performance->openTodos([$userId])[$userId] ?? [];
        $place = Cache::remember('production_rank_'.$businessId.'_'.now()->toDateString(), 600, function () use ($performance) {
            $rows = $performance->ranking(EmployeeWeeklyPlan::normalizeWeekStart(), today());

            return ['of' => count(array_filter($rows, fn ($r) => $r['rank'])), 'rows' => array_map(fn ($r) => ['rank' => $r['rank'], 'score' => $r['score']], $rows)];
        });

        return [
            'myBreak' => WorkBreaks::current($userId),
            'myGiven' => WorkHandover::with(['toUser', 'fromUser'])->where('status', 'pending')->where('from_user_id', $userId)->get(),
            'myNamed' => ProductionJob::whereIn('id', ProductionJobAssignment::where('user_id', $userId)->select('job_id'))->where('status', 'active')->where('current_stage', '!=', 'completed')
                ->with('assignments')->workOrder()->get()
                ->filter(fn ($job) => $job->assignments->where('stage', $job->current_stage)->where('user_id', $userId)->isNotEmpty() && ! ProductionJobStage::where('job_id', $job->id)->where('stage', $job->current_stage)->whereNull('completed_at')->whereNotNull('task_ended_at')->exists()
                    && ! ProductionWorkSession::where('job_id', $job->id)->where('user_id', $userId)->whereNull('ended_at')->exists())->values()->all(),
            'myRunning' => ProductionWorkSession::where('user_id', $userId)->whereNull('ended_at')->orderBy('started_at')->get()
                ->map(fn ($s) => ['job' => ProductionJob::find($s->job_id), 'since' => $s->started_at])->filter(fn ($r) => $r['job'])->values()->all(),
            'myDone' => EmployeeWeeklyPlanItem::where('is_completed', 1)->where('ended_at', '>=', now()->subMinutes(EmployeeTodoPerformance::UNDO_MINUTES))
                ->whereHas('plan', fn ($q) => $q->where('employee_id', $userId)->where('business_id', $businessId))->orderByDesc('ended_at')->get()
                ->filter(fn ($i) => app(EmployeeTodoPerformance::class)->canUndo($i))->values()->all(),
            'myTodos' => array_merge($todos['overdue'] ?? [], $todos['due'] ?? []), 'myLater' => count($todos['later'] ?? []),
            'myPlace' => ($place['rows'][$userId]['rank'] ?? null) ? $place['rows'][$userId] + ['of' => $place['of']] : null,
            // Work left on an earlier day, first thing in the morning.
            'myLeft' => WorkLeftovers::ready() ? (new WorkLeftovers($businessId))->fromBefore($userId) : collect(),
            'myHelp' => Schema::hasTable('help_requests') ? \App\HelpRequest::where('user_id', $userId)->where('status', 'open')->get() : collect(),
        ];
    }

    /** Give a to-do or a waiting job to somebody. A person who is busy or away needs a second yes. */
    public function assign(Request $request)
    {
        $this->checkMonitor();
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in(['todo', 'job'])],
            'job_id' => ['required_if:kind,job', 'nullable', 'integer'],
            'title' => ['required_if:kind,todo', 'nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category_id' => ['nullable', 'integer'],
            'date' => ['required_if:kind,todo', 'nullable', 'date', 'after_or_equal:today'],
            'minutes' => ['required_if:kind,todo', 'nullable', 'integer', 'min:5', 'max:5940'],
            'needs_check' => ['nullable', 'boolean'],
            'repeat' => ['nullable', Rule::in(array_keys(self::REPEATS))],
            'confirmed' => ['nullable', 'boolean'],
        ], [
            'title.required_if' => 'Write what has to be done.', 'job_id.required_if' => 'Choose the job.',
            'minutes.required_if' => 'Enter the time allowed.', 'minutes.min' => 'The time allowed must be 5 minutes or more.',
        ]);
        $user = User::where('business_id', session('user.business_id'))->find($data['user_id']);
        if (! $user || $user->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'Choose an employee.'], 422);
        }
        if (empty($data['confirmed']) && $question = $this->performance()->busyQuestion((int) $user->id, $data['kind'] === 'todo' ? $data['date'] : null)) {
            return response()->json(['success' => false, 'confirm' => true] + $question);
        }

        try {
            $message = $data['kind'] === 'job'
                ? app(ProductionFlow::class)->assignPerson(ProductionJob::findOrFail($data['job_id']), (int) $user->id, (int) auth()->id())
                : $this->giveTodo($user, $data);
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                throw $e;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'message' => $message]);
    }

    /** A to-do finished much faster than planned: approve it, or send it back to be done again. */
    public function check(Request $request, EmployeeWeeklyPlanItem $item)
    {
        if (! auth()->user()->can('employee_todos.manage')) {
            $this->checkMonitor();
        }
        abort_unless($item->plan && (int) $item->plan->business_id === (int) session('user.business_id'), 404);
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);
        if ($item->check_status !== 'waiting') {
            return response()->json(['success' => false, 'message' => 'This to-do was already checked.']);
        }
        if ($data['approve']) {
            $item->update(['check_status' => 'approved', 'checked_by' => auth()->id()]);

            return response()->json(['success' => true, 'message' => 'Approved. The planned time counts as work.']);
        }
        app(EmployeeTodoPerformance::class)->reopen($item, (int) auth()->id(), $data['note'] ?? null);

        return response()->json(['success' => true, 'message' => 'Sent back. It shows again on the dashboard of the employee.']);
    }

    private function giveTodo(User $user, array $data): string
    {
        $date = Carbon::parse($data['date']);
        $week = EmployeeWeeklyPlan::normalizeWeekStart($date->toDateString());
        $category = $this->categories()->firstWhere('id', $data['category_id'] ?? 0) ?: $this->categories()->first()
            ?: TaskCategory::create(['business_id' => session('user.business_id'), 'name' => 'General', 'color' => '#6b7280', 'sort_order' => 0, 'is_active' => 1]);
        $plan = EmployeeWeeklyPlan::firstOrCreate(
            ['business_id' => session('user.business_id'), 'employee_id' => $user->id, 'week_start_date' => $week->toDateString()],
            ['created_by' => auth()->id()]
        );
        $item = EmployeeWeeklyPlanItem::create([
            'employee_weekly_plan_id' => $plan->id,
            'category_id' => $category->id,
            'day_of_week' => $date->dayOfWeekIso,
            'title' => trim($data['title']),
            'description' => $data['description'] ?? null,
            'checklist_count' => 1,
            'allocated_minutes' => (int) $data['minutes'],
            'completed_count' => 0,
            'is_completed' => false,
            'status' => 'pending',
            'source' => 'manual',
            'needs_check' => ! empty($data['needs_check']),
            'assigned_by' => auth()->id(),
            'sort_order' => (int) $plan->items()->where('day_of_week', $date->dayOfWeekIso)->max('sort_order') + 1,
        ]);
        self::repeat($item, $plan, $data['repeat'] ?? null);
        app(ProductionFlow::class)->later(fn () => app(EmployeeTodoNotifier::class)->notifyNewTask($user, $item->load('category'), $week));

        return 'To-do given to '.EmployeeWeeklyPlan::userDisplayName($user).'.';
    }

    /** Makes a to-do come back by itself. The days left of this week are added at once. */
    public static function repeat(EmployeeWeeklyPlanItem $item, EmployeeWeeklyPlan $plan, ?string $how): void
    {
        $days = ['week' => [(int) $item->day_of_week], 'workdays' => [1, 2, 3, 4, 5, 6], 'daily' => [1, 2, 3, 4, 5, 6, 7]][$how] ?? null;
        if (! $days) {
            return;
        }
        $item->update(['source' => 'recurring']); // missed ones are not carried to the next week, a new one comes then
        $repeat = EmployeeTodoRepeat::create([
            'business_id' => $plan->business_id, 'employee_id' => $plan->employee_id, 'category_id' => $item->category_id, 'title' => $item->title,
            'description' => $item->description, 'task_time' => $item->task_time, 'allocated_minutes' => $item->allocated_minutes, 'needs_check' => (bool) $item->needs_check,
            'days' => $days, 'starts_on' => EmployeeTodoPerformance::plannedDate($item, $plan), 'created_by' => auth()->id(),
        ]);
        if ($plan->week_start_date->toDateString() <= EmployeeWeeklyPlan::normalizeWeekStart()->toDateString()) {
            app(TodoPlanner::class)->repeat($repeat);
        }
    }

    public function finalRating(Request $request, ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->canRateFinal($job)) {
            return response()->json(['success' => false, 'message' => 'Only the section that finished the job or the manager can rate it.'], 403);
        }
        $data = $request->validate([
            'ratings' => ['required', 'array'],
            'ratings.*.user_id' => ['required', 'integer'],
            'ratings.*.stage' => ['required', 'string', 'max:30'],
            'ratings.*.rating' => ['required', 'integer', 'min:1', 'max:5'],
            'ratings.*.comment' => ['nullable', 'string', 'max:500'],
        ], ['ratings.required' => 'Give stars to at least one person.']);
        try {
            return response()->json(app(ProductionFlow::class)->saveFinalRating($job, $data['ratings'], (int) auth()->id()));
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    // ── Shared ───────────────────────────────────────────────────────────────

    private function performance(): ProductionPerformance
    {
        return new ProductionPerformance((int) session('user.business_id'));
    }

    private function categories()
    {
        return TaskCategory::forBusiness((int) session('user.business_id'))->where('is_active', 1)->orderBy('sort_order')->orderBy('name')->get();
    }

    /** [period, first day, last day] */
    private function period(Request $request): array
    {
        $period = isset(self::PERIODS[$request->get('period')]) ? $request->get('period') : 'week';
        $week = EmployeeWeeklyPlan::normalizeWeekStart();
        $today = Carbon::today();
        if ($period === 'custom') {
            try {
                $from = Carbon::parse($request->get('from') ?: $today->toDateString())->startOfDay();
                $to = Carbon::parse($request->get('to') ?: $today->toDateString())->startOfDay();
            } catch (\Exception $e) {
                $from = $to = $today->copy();
            }
            if ($to->lt($from)) {
                [$from, $to] = [$to, $from];
            }
            if ($from->diffInDays($to) > 92) {
                $from = $to->copy()->subDays(92); // keeps the page fast
            }

            return [$period, $from, $to];
        }
        $ranges = [
            'today' => [$today->copy(), $today->copy()],
            'week' => [$week->copy(), $week->copy()->addDays(6)],
            'last_week' => [$week->copy()->subDays(7), $week->copy()->subDay()],
            'month' => [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()->startOfDay()],
            'last_month' => [$today->copy()->startOfMonth()->subMonth(), $today->copy()->startOfMonth()->subDay()],
        ];

        return array_merge([$period], $ranges[$period]);
    }
}
