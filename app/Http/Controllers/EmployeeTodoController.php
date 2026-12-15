<?php

namespace App\Http\Controllers;

use App\EmployeeTodoRepeat;
use App\EmployeeTodoSession;
use App\EmployeeWeeklyPlan;
use App\EmployeeWeeklyPlanItem;
use App\Services\EmployeeTodoNotifier;
use App\Services\EmployeeTodoPerformance;
use App\Services\ProductionFlow;
use App\Services\ProductionPerformance;
use App\Services\TodoPlanner;
use App\TaskCategory;
use App\User;
use App\WeeklyPlanTemplate;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EmployeeTodoController extends Controller
{
    use Concerns\EmployeeTodoAccess;

    private function employees()
    {
        return User::where('business_id', $this->businessId())
            ->user()
            ->where('status', 'active')
            ->where('is_cmmsn_agnt', 0)
            ->orderBy('first_name')
            ->get()
            ->map(fn ($u) => [
                'id'       => $u->id,
                'name'     => EmployeeWeeklyPlan::userDisplayName($u),
                'initials' => strtoupper(substr($u->first_name ?? $u->username ?? 'U', 0, 1).substr($u->last_name ?? '', 0, 1)),
            ]);
    }

    private function getOrCreateEmployeePlan(int $employeeId, Carbon $weekStart): EmployeeWeeklyPlan
    {
        $this->assertEmployeeInBusiness($employeeId);

        return EmployeeWeeklyPlan::firstOrCreate(
            [
                'business_id'     => $this->businessId(),
                'employee_id'     => $employeeId,
                'week_start_date' => $weekStart->toDateString(),
            ],
            ['created_by' => auth()->id()]
        );
    }

    public function index(Request $request)
    {
        try {
            if (! $this->canManage()) {
                return redirect()->route('employee-todos.my-week', $request->only('week'));
            }

            return $this->renderTodoView($this->weekView($request, false), $request);
        } catch (\Throwable $e) {
            return $this->todoDebugResponse($e, $request);
        }
    }

    public function myWeek(Request $request)
    {
        try {
            if (! $this->isStaffUser()) {
                abort(403, 'You do not have access to To-Do.');
            }

            $request->merge(['employee' => auth()->id()]);

            return $this->renderTodoView($this->weekView($request, true), $request);
        } catch (\Throwable $e) {
            return $this->todoDebugResponse($e, $request);
        }
    }

    public function taskView(Request $request)
    {
        try {
            return $this->renderTodoView($this->buildTaskView($request), $request);
        } catch (\Throwable $e) {
            return $this->todoDebugResponse($e, $request);
        }
    }

    private function renderTodoView($view, Request $request)
    {
        if ($request->query('todo_debug')) {
            return response($view->render());
        }

        return $view;
    }

    private function todoDebugResponse(\Throwable $e, Request $request)
    {
        report($e);

        if ($request->query('todo_debug')) {
            $html = '<pre style="white-space:pre-wrap;padding:24px;background:#111;color:#86efac;font:13px/1.45 monospace;">'
                .e($e->getMessage())."\n\n"
                .e($e->getFile().':'.$e->getLine())."\n\n"
                .e($e->getTraceAsString())
                .'</pre>';

            return response($html, 500);
        }

        throw $e;
    }

    private function weekView(Request $request, bool $personalOnly)
    {
        $weekStart    = EmployeeWeeklyPlan::normalizeWeekStart($request->get('week'));
        $canManage    = $this->canManage() && ! $personalOnly;
        $allEmployees = $this->employees();
        $employeeId   = $request->get('employee');

        if ($personalOnly || ! $canManage) {
            $employeeId = auth()->id();
        } elseif (! $employeeId || $employeeId === 'all') {
            $employeeId = $allEmployees->first()['id'] ?? null;
        }

        $allCategories = TaskCategory::forBusiness($this->businessId())
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $plan  = null;
        $items = collect();
        $dayStats = [];
        $weekStats = ['total' => 0, 'completed' => 0, 'percent' => 0];
        $visibleCategoryIds = [];

        $badgeStats = ['stars' => 0, 'super' => 0, 'great' => 0, 'done' => 0, 'total' => 0, 'overdue' => 0];
        $myStatus = ['color' => 'green', 'label' => 'On Track', 'key' => 'on_track'];
        $todayItems = collect();
        $overdueItems = collect();
        $todayDow = (int) Carbon::now()->dayOfWeekIso;
        $perf = null;

        if ($employeeId) {
            TodoPlanner::prepare($this->businessId());
            $plan = $this->getOrCreateEmployeePlan((int) $employeeId, $weekStart);
            try {
                $perf = app(EmployeeTodoPerformance::class);
                $perf->refreshOverdueForPlan($plan);
            } catch (\Throwable $e) {
                \Log::warning('employee-todos overdue refresh failed: '.$e->getMessage());
            }
            $flatItems = $plan->items()
                ->with('category')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
            $plan->setRelation('items', $flatItems);
            $items = $flatItems->groupBy(fn ($i) => $i->category_id.'_'.$i->day_of_week);

            // Only show category rows that already have tasks for this employee/week
            $visibleCategoryIds = $flatItems->pluck('category_id')->unique()->filter()->values()->all();

            $weekStats = $plan->completionStats();
            try {
                $perf = $perf ?: app(EmployeeTodoPerformance::class);
                $badgeStats = $perf->weekBadgeStats($flatItems);
                $myStatus = $perf->myStatus($flatItems);
            } catch (\Throwable $e) {
                \Log::warning('employee-todos badge stats failed: '.$e->getMessage());
            }
            $todayItems = $flatItems->filter(fn ($i) => (int) $i->day_of_week === $todayDow || in_array($i->status, ['in_progress', 'paused'], true))->values();
            $overdueItems = $flatItems->filter(fn ($i) => ($i->status ?? null) === 'overdue')->values();

            foreach (EmployeeWeeklyPlan::dayLabels() as $d => $label) {
                $dayItems = $flatItems->where('day_of_week', $d);
                $total    = $dayItems->count();
                $done     = $dayItems->where('is_completed', true)->count();
                $dayStats[$d] = [
                    'total'   => $total,
                    'done'    => $done,
                    'percent' => $total > 0 ? round(($done / $total) * 100) : 0,
                ];
            }
        }

        $categories = $allCategories->whereIn('id', $visibleCategoryIds)->values();

        $templates = $canManage
            ? WeeklyPlanTemplate::where('business_id', $this->businessId())->orderBy('name')->get(['id', 'name'])
            : collect();

        $repeats = $canManage && $employeeId
            ? EmployeeTodoRepeat::with('template')->where('business_id', $this->businessId())->where('employee_id', $employeeId)->orderBy('id')->get()
            : collect();

        $prevWeek = $weekStart->copy()->subWeek()->toDateString();
        $nextWeek = $weekStart->copy()->addWeek()->toDateString();
        $weekEnd  = $weekStart->copy()->addDays(6);

        $days = [];
        foreach (EmployeeWeeklyPlan::dayLabels() as $num => $label) {
            $days[$num] = [
                'label' => $label,
                'short' => EmployeeWeeklyPlan::dayShortLabels()[$num],
                'date'  => $weekStart->copy()->addDays($num - 1),
            ];
        }

        $selectedEmp = $employeeId
            ? $allEmployees->firstWhere('id', (int) $employeeId)
            : null;

        $daysMeta = collect($days)->map(fn ($d, $num) => [
            'num'   => (int) $num,
            'label' => $d['label'],
            'short' => $d['short'],
            'date'  => $d['date']->format('d M'),
        ])->values()->all();

        return view('employee-todos.index', compact(
            'plan', 'weekStart', 'weekEnd', 'prevWeek', 'nextWeek',
            'allEmployees', 'categories', 'allCategories', 'items', 'days', 'dayStats', 'weekStats',
            'canManage', 'employeeId', 'personalOnly', 'templates', 'selectedEmp',
            'repeats', 'badgeStats', 'myStatus', 'todayItems', 'overdueItems', 'todayDow', 'daysMeta'
        ));
    }

    private function isStaffUser(): bool
    {
        $user = auth()->user();

        return $user
            && $user->user_type === 'user'
            && ! $user->is_cmmsn_agnt
            && (int) $user->business_id === $this->businessId();
    }

    public function storeItem(Request $request)
    {
        $this->authorizeManage();

        $data = $request->validate([
            'week'              => ['required', 'date'],
            'employee_id'       => ['required', 'integer', 'exists:users,id'],
            'category_id'       => ['required', 'integer'],
            'day_of_week'       => ['required', 'integer', 'min:1', 'max:7'],
            'title'             => ['required', 'string', 'max:200'],
            'description'       => ['nullable', 'string', 'max:5000'],
            'task_time'         => ['nullable', 'string', 'max:10'],
            'checklist_count'   => ['nullable', 'integer', 'min:1', 'max:99'],
            'allocated_hours'   => ['nullable', 'integer', 'min:0', 'max:99'],
            'allocated_minutes' => ['nullable', 'integer', 'min:0', 'max:59'],
            'needs_check'       => ['nullable', 'boolean'],
            'repeat'            => ['nullable', 'in:'.implode(',', array_keys(ProductionPerformanceController::REPEATS))],
            'confirmed'         => ['nullable', 'boolean'],
        ]);

        $allocated = ((int) ($data['allocated_hours'] ?? 0) * 60) + (int) ($data['allocated_minutes'] ?? 0);
        if ($allocated < 1) {
            return response()->json([
                'success' => false,
                'message' => 'Allocated time is required (hours and/or minutes).',
            ], 422);
        }

        try {
            $weekStart = EmployeeWeeklyPlan::normalizeWeekStart($data['week']);
            if (empty($data['confirmed'])) {
                $question = (new ProductionPerformance($this->businessId()))->busyQuestion(
                    (int) $data['employee_id'], $weekStart->copy()->addDays((int) $data['day_of_week'] - 1)->toDateString()
                );
                if ($question) {
                    return response()->json(['success' => false, 'confirm' => true] + $question);
                }
            }
            $plan      = $this->getOrCreateEmployeePlan((int) $data['employee_id'], $weekStart);
            $this->assertCategory($data['category_id']);

            $maxSort = $plan->items()
                ->where('category_id', $data['category_id'])
                ->where('day_of_week', $data['day_of_week'])
                ->max('sort_order');

            $item = EmployeeWeeklyPlanItem::create([
                'employee_weekly_plan_id' => $plan->id,
                'category_id'             => $data['category_id'],
                'day_of_week'             => $data['day_of_week'],
                'title'                   => trim($data['title']),
                'description'             => !empty($data['description']) ? trim($data['description']) : null,
                'task_time'               => $data['task_time'] ?? null,
                'checklist_count'         => max(1, (int) ($data['checklist_count'] ?? 1)),
                'allocated_minutes'       => $allocated,
                'completed_count'         => 0,
                'is_completed'            => false,
                'status'                  => 'pending',
                'source'                  => 'manual',
                'needs_check'             => ! empty($data['needs_check']),
                'assigned_by'             => auth()->id(),
                'sort_order'              => ($maxSort ?? 0) + 1,
            ]);
            ProductionPerformanceController::repeat($item, $plan, $data['repeat'] ?? null);

            $whatsapp = null;
            if ($this->canManage() && (int) $data['employee_id'] !== auth()->id()) {
                $employee = User::find((int) $data['employee_id']);
                if ($employee) {
                    try {
                        $whatsapp = app(EmployeeTodoNotifier::class)->notifyNewTask(
                            $employee,
                            $item->load('category'),
                            $weekStart
                        );
                    } catch (\Throwable $we) {
                        \Log::warning('EmployeeTodo storeItem WhatsApp notification failed: '.$we->getMessage());
                        $whatsapp = ['success' => false, 'message' => 'WhatsApp not sent (service error)'];
                    }
                }
            }

            return response()->json([
                'success'  => true,
                'item'     => $this->itemPayload($item->load('category'), $plan),
                'stats'    => $this->statsPayload($plan),
                'whatsapp' => $whatsapp,
            ]);
        } catch (\Throwable $e) {
            \Log::error('EmployeeTodo storeItem failed: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to save task: '.$e->getMessage(),
            ], 500);
        }
    }

    public function updateItem(Request $request, EmployeeWeeklyPlanItem $item)
    {
        $this->authorizeItem($item, true);

        $data = $request->validate([
            'category_id'       => ['required', 'integer'],
            'day_of_week'       => ['required', 'integer', 'min:1', 'max:7'],
            'title'             => ['required', 'string', 'max:200'],
            'description'       => ['nullable', 'string', 'max:5000'],
            'task_time'         => ['nullable', 'string', 'max:10'],
            'checklist_count'   => ['nullable', 'integer', 'min:1', 'max:99'],
            'allocated_hours'   => ['nullable', 'integer', 'min:0', 'max:99'],
            'allocated_minutes' => ['nullable', 'integer', 'min:0', 'max:59'],
            'needs_check'       => ['nullable', 'boolean'],
        ]);

        $allocated = ((int) ($data['allocated_hours'] ?? 0) * 60) + (int) ($data['allocated_minutes'] ?? 0);
        if ($allocated < 1) {
            return response()->json([
                'success' => false,
                'message' => 'Allocated time is required (hours and/or minutes).',
            ], 422);
        }

        $this->assertCategory($data['category_id']);
        $item->load('plan', 'category');

        $item->update([
            'category_id'       => (int) $data['category_id'],
            'day_of_week'       => (int) $data['day_of_week'],
            'title'             => trim($data['title']),
            'description'       => ! empty($data['description']) ? trim($data['description']) : null,
            'task_time'         => $data['task_time'] ?: null,
            'checklist_count'   => max(1, (int) ($data['checklist_count'] ?? 1)),
            'allocated_minutes' => $allocated,
            'needs_check'       => array_key_exists('needs_check', $data) ? ! empty($data['needs_check']) : (bool) $item->needs_check,
        ]);
        if (! $item->is_completed) {
            $day = $item->plan->week_start_date->copy()->addDays((int) $data['day_of_week'] - 1)->toDateString();
            if ($day >= now()->toDateString()) {
                $item->update(['carried_due' => null, 'late_sent_at' => null, 'start_sent_at' => null]); // planned again for that day
            }
            $item->update(['status' => app(EmployeeTodoPerformance::class)->openStatus($item)]); // the day may have changed
        }

        return response()->json([
            'success' => true,
            'item'    => $this->itemPayload($item->fresh(['category', 'plan']), $item->plan),
            'stats'   => $this->statsPayload($item->plan->fresh()),
        ]);
    }

    /** Open a finished to-do again: a wrong End by the employee, or the manager any time. */
    public function toggleItem(EmployeeWeeklyPlanItem $item)
    {
        $this->authorizeItem($item);
        $item->load('plan');
        $perf = app(EmployeeTodoPerformance::class);

        if (! $item->is_completed) {
            return response()->json(['success' => false, 'message' => 'Use Start / End to complete timed tasks.'], 422);
        }
        if ((int) $item->plan->employee_id === auth()->id() && $perf->canUndo($item)) {
            $perf->undoEnd($item);
        } elseif ($this->canManage()) {
            $perf->reopen($item, (int) auth()->id());
        } else {
            return response()->json([
                'success' => false,
                'message' => 'A to-do can be opened again only in the first '.EmployeeTodoPerformance::UNDO_MINUTES.' minutes. Ask the manager.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'The to-do is open again.',
            'item'    => $this->itemPayload($item->fresh(['category', 'plan']), $item->plan),
            'stats'   => $this->statsPayload($item->plan->fresh()),
        ]);
    }

    public function startItem(EmployeeWeeklyPlanItem $item)
    {
        $this->authorizeItem($item);
        $item->load('plan');

        if ((int) $item->plan->employee_id !== auth()->id()) {
            abort(403, 'Only the assigned employee can start this task.');
        }

        $result = app(EmployeeTodoPerformance::class)->start($item);

        return response()->json([
            'success'     => $result['success'],
            'message'     => $result['message'] ?? null,
            'paused'      => ! empty($result['paused']),
            'early_start' => $result['early_start'] ?? false,
            'popup'       => $result['popup'] ?? null,
            'item'        => isset($result['item'])
                ? $this->itemPayload($result['item'], $item->plan)
                : null,
            'stats'       => $this->statsPayload($item->plan->fresh()),
        ], $result['success'] ? 200 : 422);
    }

    public function pauseItem(EmployeeWeeklyPlanItem $item)
    {
        $this->authorizeItem($item);
        $item->load('plan');
        $result = app(EmployeeTodoPerformance::class)->pause($item);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'item'    => isset($result['item']) ? $this->itemPayload($result['item'], $item->plan) : null,
            'stats'   => $this->statsPayload($item->plan->fresh()),
        ], $result['success'] ? 200 : 422);
    }

    public function endItem(Request $request, EmployeeWeeklyPlanItem $item)
    {
        $data = $request->validate([
            'note'  => ['nullable', 'string', 'max:1000'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:12288'],
        ], ['photo.max' => 'The photo is too big. The limit is 12 MB.', 'photo.mimes' => 'Choose a photo.', 'photo.uploaded' => 'The photo could not be sent. Try a smaller one.']);
        $this->authorizeItem($item);
        $item->load('plan');

        if ((int) $item->plan->employee_id !== auth()->id()) {
            abort(403, 'Only the assigned employee can end this task.');
        }

        $proof = $request->hasFile('photo') ? $request->file('photo')->store('todo-proofs/'.date('Y-m'), 'local') : null;
        $result = app(EmployeeTodoPerformance::class)->end($item, $data['note'] ?? null, $proof);
        if ($result['success'] && ProductionFlow::settings()['todo_messages']) {
            $done = $result['item'];
            app(ProductionFlow::class)->later(fn () => app(EmployeeTodoNotifier::class)->notifyDone($done));
        } elseif (! $result['success'] && $proof) {
            Storage::disk('local')->delete($proof);
        }

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'] ?? null,
            'ask_note' => ! empty($result['ask_note']),
            'popup'   => $result['popup'] ?? null,
            'result'  => $result['result'] ?? null,
            'item'    => isset($result['item'])
                ? $this->itemPayload($result['item'], $item->plan)
                : null,
            'stats'   => $this->statsPayload($item->plan->fresh()),
        ], $result['success'] ? 200 : 422);
    }

    private function buildTaskView(Request $request)
    {
        $this->authorizeManage();

        $weekStart = EmployeeWeeklyPlan::normalizeWeekStart($request->get('week'));
        $weekEnd   = $weekStart->copy()->addDays(6);
        $prevWeek  = $weekStart->copy()->subWeek()->toDateString();
        $nextWeek  = $weekStart->copy()->addWeek()->toDateString();
        $tab = in_array($request->get('tab'), ['overview', 'performance', 'charts', 'employee'], true)
            ? $request->get('tab')
            : 'overview';

        $perf = app(EmployeeTodoPerformance::class);
        try {
            $perf->refreshOverdueForBusiness($this->businessId());
        } catch (\Throwable $e) {
            \Log::warning('employee-todos task-view overdue refresh failed: '.$e->getMessage());
        }

        $employees = $this->employees();
        $selectedEmployeeId = (int) ($request->get('employee') ?: ($employees->first()['id'] ?? 0));
        if ($selectedEmployeeId && ! $employees->firstWhere('id', $selectedEmployeeId)) {
            $selectedEmployeeId = (int) ($employees->first()['id'] ?? 0);
        }

        $plans = EmployeeWeeklyPlan::where('business_id', $this->businessId())
            ->where('week_start_date', $weekStart->toDateString())
            ->with(['items.category', 'employee'])
            ->get()
            ->keyBy('employee_id');

        $todayDow = (int) Carbon::now()->dayOfWeekIso;
        $rows = [];
        $chart = [
            'names'     => [],
            'completed' => [],
            'overdue'   => [],
            'supers'    => [],
            'great'     => [],
            'stars'     => [],
        ];
        $overview = [
            'working'   => 0,
            'overdue'   => 0,
            'completed' => 0,
            'pending'   => 0,
        ];

        $points = $this->weekPoints($weekStart);
        foreach ($employees as $emp) {
            $plan = $plans->get($emp['id']);
            $items = $plan ? $plan->items : collect();
            $badges = $perf->weekBadgeStats($items);
            $status = $perf->myStatus($items);
            $todayDone = $items->where('day_of_week', $todayDow)->where('is_completed', true)->count();
            $todayTotal = $items->where('day_of_week', $todayDow)->count();
            $inProgress = $items->where('status', 'in_progress')->count();

            if ($inProgress > 0) {
                $overview['working']++;
            }
            if ($badges['overdue'] > 0) {
                $overview['overdue']++;
            }
            $overview['completed'] += $badges['done'];
            $overview['pending'] += max(0, $badges['total'] - $badges['done']);

            $taskCards = $items->map(fn ($i) => $perf->itemToArray($i))->values()->all();

            $avgRatio = null;
            $completedTimed = $items->filter(fn ($i) => $i->started_at && $i->ended_at && $i->allocated_minutes);
            if ($completedTimed->isNotEmpty()) {
                $ratios = $completedTimed->map(function ($i) {
                    $actual = max(1, (int) ceil(EmployeeTodoPerformance::workedSeconds($i) / 60));

                    return $actual / max(1, (int) $i->allocated_minutes);
                });
                $avgRatio = round($ratios->avg(), 2);
            }

            $rows[] = [
                'employee'   => $emp,
                'badges'     => $badges,
                'status'     => $status,
                'today_done' => $todayDone,
                'today_total'=> $todayTotal,
                'in_progress'=> $inProgress,
                'avg_ratio'  => $avgRatio,
                'tasks'      => $taskCards,
                'score'      => $points[$emp['id']]['score'] ?? 0,
                'rank'       => $points[$emp['id']]['rank'] ?? null,
            ];

            $chart['names'][] = $emp['name'];
            $chart['completed'][] = $badges['done'];
            $chart['overdue'][] = $badges['overdue'];
            $chart['supers'][] = $badges['super'];
            $chart['great'][] = $badges['great'];
            $chart['stars'][] = $badges['stars'];
        }

        usort($rows, fn ($a, $b) => [$a['rank'] ?? 99999, $a['employee']['name']] <=> [$b['rank'] ?? 99999, $b['employee']['name']]);
        $rankedRows = array_values(array_filter($rows, fn ($row) => $row['rank'] !== null));

        $days = [];
        foreach (EmployeeWeeklyPlan::dayLabels() as $num => $label) {
            $days[$num] = [
                'label' => $label,
                'short' => EmployeeWeeklyPlan::dayShortLabels()[$num],
                'date'  => $weekStart->copy()->addDays($num - 1),
            ];
        }

        $employeeTrend = $this->buildEmployeeTrend(
            $perf,
            $selectedEmployeeId,
            $weekStart,
            $employees->firstWhere('id', $selectedEmployeeId)
        );
        $employeeTrendChart = $employeeTrend['chart'] ?? [
            'labels' => [],
            'scores' => [],
            'done' => [],
            'overdue' => [],
        ];

        $empParam = $tab === 'employee' ? $selectedEmployeeId : null;
        $tvPrevUrl = route('employee-todos.task-view', array_filter([
            'week' => $prevWeek,
            'tab' => $tab,
            'employee' => $empParam,
        ]));
        $tvNextUrl = route('employee-todos.task-view', array_filter([
            'week' => $nextWeek,
            'tab' => $tab,
            'employee' => $empParam,
        ]));
        $tvThisUrl = route('employee-todos.task-view', array_filter([
            'week' => now()->startOfWeek()->toDateString(),
            'tab' => $tab,
            'employee' => $empParam,
        ]));
        $tvTabUrls = [
            'overview' => route('employee-todos.task-view', ['week' => $weekStart->toDateString(), 'tab' => 'overview']),
            'performance' => route('employee-todos.task-view', ['week' => $weekStart->toDateString(), 'tab' => 'performance']),
            'employee' => route('employee-todos.task-view', array_filter([
                'week' => $weekStart->toDateString(),
                'tab' => 'employee',
                'employee' => $selectedEmployeeId ?: null,
            ])),
            'charts' => route('employee-todos.task-view', ['week' => $weekStart->toDateString(), 'tab' => 'charts']),
        ];

        return view('employee-todos.task-view', compact(
            'weekStart', 'weekEnd', 'prevWeek', 'nextWeek', 'tab',
            'rows', 'rankedRows', 'overview', 'chart', 'days', 'todayDow',
            'employees', 'selectedEmployeeId', 'employeeTrend', 'employeeTrendChart',
            'tvPrevUrl', 'tvNextUrl', 'tvThisUrl', 'tvTabUrls'
        ));
    }

    /** The same points and places as in Production Performance, so there is only one ranking. */
    private function weekPoints(Carbon $weekStart): array
    {
        $key = 'week_points_'.$this->businessId().'_'.$weekStart->toDateString().'_'.now()->toDateString();

        return Cache::remember($key, 300, fn () => array_map(
            fn ($row) => ['score' => $row['score'], 'rank' => $row['rank']],
            (new ProductionPerformance($this->businessId()))->ranking($weekStart->copy(), $weekStart->copy()->addDays(6))
        ));
    }

    private function buildEmployeeTrend(
        EmployeeTodoPerformance $perf,
        int $employeeId,
        Carbon $selectedWeekStart,
        ?array $employee
    ): array {
        $empty = [
            'employee'     => $employee,
            'weeks'        => [],
            'chart'        => ['labels' => [], 'scores' => [], 'done' => [], 'overdue' => []],
            'current'      => null,
            'previous'     => null,
            'trend'        => ['key' => 'none', 'label' => 'No data yet', 'delta_score' => 0, 'delta_done' => 0],
            'current_tasks'=> [],
        ];

        if ($employeeId < 1 || ! $employee) {
            return $empty;
        }

        $weekStarts = [];
        for ($i = 5; $i >= 0; $i--) {
            $weekStarts[] = $selectedWeekStart->copy()->subWeeks($i)->toDateString();
        }

        $plans = EmployeeWeeklyPlan::where('business_id', $this->businessId())
            ->where('employee_id', $employeeId)
            ->whereIn('week_start_date', $weekStarts)
            ->with(['items.category'])
            ->get()
            ->keyBy(fn ($p) => Carbon::parse($p->week_start_date)->toDateString());

        $weeks = [];
        foreach ($weekStarts as $ws) {
            $plan = $plans->get($ws);
            $items = $plan ? $plan->items : collect();
            $badges = $perf->weekBadgeStats($items);
            $status = $perf->myStatus($items);
            $score = $this->weekPoints(Carbon::parse($ws))[$employeeId]['score'] ?? 0;

            $avgRatio = null;
            $timed = $items->filter(fn ($i) => $i->started_at && $i->ended_at && $i->allocated_minutes);
            if ($timed->isNotEmpty()) {
                $avgRatio = round($timed->map(function ($i) {
                    $actual = max(1, (int) ceil(EmployeeTodoPerformance::workedSeconds($i) / 60));

                    return $actual / max(1, (int) $i->allocated_minutes);
                })->avg(), 2);
            }

            $start = Carbon::parse($ws);
            $weeks[] = [
                'week_start' => $ws,
                'label'      => $start->format('d M').' – '.$start->copy()->addDays(6)->format('d M'),
                'is_current' => $ws === $selectedWeekStart->toDateString(),
                'badges'     => $badges,
                'status'     => $status,
                'score'      => $score,
                'avg_ratio'  => $avgRatio,
                'tasks'      => $items->map(fn ($i) => $perf->itemToArray($i))->values()->all(),
            ];
        }

        $current = collect($weeks)->firstWhere('is_current');
        $prevIndex = null;
        foreach ($weeks as $idx => $week) {
            if (! empty($week['is_current'])) {
                $prevIndex = $idx - 1;
                break;
            }
        }
        $previous = ($prevIndex !== null && $prevIndex >= 0) ? $weeks[$prevIndex] : null;

        $trend = ['key' => 'none', 'label' => 'No comparison yet', 'delta_score' => 0, 'delta_done' => 0];
        if ($current && $previous) {
            $deltaScore = (int) $current['score'] - (int) $previous['score'];
            $deltaDone = (int) $current['badges']['done'] - (int) $previous['badges']['done'];
            if ($deltaScore > 0 || ($deltaScore === 0 && $deltaDone > 0)) {
                $trend = [
                    'key' => 'up',
                    'label' => 'Performance improved vs last week',
                    'delta_score' => $deltaScore,
                    'delta_done' => $deltaDone,
                ];
            } elseif ($deltaScore < 0 || ($deltaScore === 0 && $deltaDone < 0)) {
                $trend = [
                    'key' => 'down',
                    'label' => 'Performance dropped vs last week',
                    'delta_score' => $deltaScore,
                    'delta_done' => $deltaDone,
                ];
            } else {
                $trend = [
                    'key' => 'same',
                    'label' => 'Performance same as last week',
                    'delta_score' => 0,
                    'delta_done' => 0,
                ];
            }
        }

        return [
            'employee'      => $employee,
            'weeks'         => $weeks,
            'chart'         => [
                'labels'  => array_column($weeks, 'label'),
                'scores'  => array_column($weeks, 'score'),
                'done'    => array_map(fn ($w) => $w['badges']['done'], $weeks),
                'overdue' => array_map(fn ($w) => $w['badges']['overdue'], $weeks),
            ],
            'current'       => $current,
            'previous'      => $previous,
            'trend'         => $trend,
            'current_tasks' => $current['tasks'] ?? [],
        ];
    }

    public function deleteItem(EmployeeWeeklyPlanItem $item)
    {
        $this->authorizeItem($item, true);
        $plan = $item->plan;
        EmployeeTodoSession::where('item_id', $item->id)->delete();
        if ($item->proof_file) {
            Storage::disk('local')->delete($item->proof_file);
        }
        $item->delete();

        return response()->json([
            'success' => true,
            'stats'   => $this->statsPayload($plan->fresh()),
        ]);
    }

    public function assignTemplate(Request $request)
    {
        $this->authorizeManage();

        $data = $request->validate([
            'week'        => ['required', 'date'],
            'employee_id' => ['required', 'integer', 'exists:users,id'],
            'template_id' => ['required', 'integer', 'exists:weekly_plan_templates,id'],
            'mode'        => ['required', 'in:merge,replace'],
            'every_week'  => ['nullable', 'boolean'],
        ]);

        $weekStart = EmployeeWeeklyPlan::normalizeWeekStart($data['week']);
        $template  = WeeklyPlanTemplate::where('business_id', $this->businessId())
            ->where('id', $data['template_id'])
            ->with('items')
            ->firstOrFail();

        $plan = $this->getOrCreateEmployeePlan((int) $data['employee_id'], $weekStart);
        $addedCount = 0;

        DB::transaction(function () use ($plan, $template, $data, &$addedCount) {
            if ($data['mode'] === 'replace') {
                // Started and finished work stays: it is the record of what the person did.
                $plan->items()->whereNull('started_at')->where('is_completed', 0)->delete();
            }
            // A repeating one that was missed is not carried to the next week, because a new one comes then.
            $source = empty($data['every_week']) ? 'template' : 'recurring';
            foreach ($template->items as $src) {
                if ($data['mode'] === 'merge') {
                    $same = $plan->items()
                        ->where('category_id', $src->category_id)
                        ->where('day_of_week', $src->day_of_week)
                        ->where('title', $src->title)
                        ->whereIn('source', ['template', 'recurring']);
                    if ($same->exists()) {
                        if ($source === 'recurring') {
                            $same->update(['source' => $source]);
                        }
                        continue;
                    }
                }

                EmployeeWeeklyPlanItem::create([
                    'employee_weekly_plan_id' => $plan->id,
                    'category_id'             => $src->category_id,
                    'day_of_week'             => $src->day_of_week,
                    'title'                   => $src->title,
                    'description'             => $src->description ?? null,
                    'task_time'               => $src->task_time,
                    'checklist_count'         => $src->checklist_count,
                    'allocated_minutes'       => max(1, (int) ($src->allocated_minutes ?: 60)),
                    'completed_count'         => 0,
                    'is_completed'            => false,
                    'status'                  => 'pending',
                    'source'                  => $source,
                    'assigned_by'             => auth()->id(),
                    'sort_order'              => $src->sort_order,
                ]);
                $addedCount++;
            }

            $plan->update(['template_id' => $template->id]);
            if (! empty($data['every_week'])) {
                EmployeeTodoRepeat::updateOrCreate(
                    ['business_id' => $this->businessId(), 'employee_id' => $plan->employee_id, 'template_id' => $template->id],
                    ['starts_on' => $plan->week_start_date->toDateString(), 'last_week' => $plan->week_start_date->toDateString(), 'created_by' => auth()->id()]
                );
            }
        });

        $whatsapp = null;
        if ($addedCount > 0) {
            $employee = User::find((int) $data['employee_id']);
            if ($employee) {
                try {
                    $whatsapp = app(EmployeeTodoNotifier::class)->notifyTemplateAssigned(
                        $employee,
                        $weekStart,
                        $addedCount,
                        $template->name
                    );
                } catch (\Throwable $we) {
                    \Log::warning('EmployeeTodo assignTemplate WhatsApp notification failed: '.$we->getMessage());
                    $whatsapp = ['success' => false, 'message' => 'WhatsApp not sent (service error)'];
                }
            }
        }

        return response()->json([
            'success'  => true,
            'message'  => 'Template assigned.',
            'redirect' => route('employee-todos.index', [
                'week'     => $weekStart->toDateString(),
                'employee' => $data['employee_id'],
            ]),
            'whatsapp' => $whatsapp,
        ]);
    }

    public function copyWeek(Request $request)
    {
        $this->authorizeManage();

        $data = $request->validate([
            'week'        => ['required', 'date'],
            'employee_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $targetStart = EmployeeWeeklyPlan::normalizeWeekStart($data['week']);
        $sourceStart = $targetStart->copy()->subWeek();

        $sourcePlan = EmployeeWeeklyPlan::where('business_id', $this->businessId())
            ->where('employee_id', $data['employee_id'])
            ->where('week_start_date', $sourceStart->toDateString())
            ->first();

        if (! $sourcePlan || $sourcePlan->items()->count() === 0) {
            return back()->withErrors(['week' => 'No tasks found in the previous week for this employee.']);
        }

        $targetPlan = $this->getOrCreateEmployeePlan((int) $data['employee_id'], $targetStart);

        [$added, $kept] = [0, 0];
        DB::transaction(function () use ($sourcePlan, $targetPlan, &$added, &$kept) {
            // Nothing of this week is removed. What is there already is not added twice.
            $key = fn ($item) => $item->category_id.'|'.$item->day_of_week.'|'.mb_strtolower(trim($item->title));
            $there = array_count_values($targetPlan->items()->get()->map($key)->all());

            foreach ($sourcePlan->items()->orderBy('sort_order')->get() as $src) {
                if (! empty($there[$key($src)])) {
                    $there[$key($src)]--;
                    $kept++;

                    continue;
                }
                $added++;
                EmployeeWeeklyPlanItem::create([
                    'employee_weekly_plan_id' => $targetPlan->id,
                    'category_id'             => $src->category_id,
                    'day_of_week'             => $src->day_of_week,
                    'title'                   => $src->title,
                    'description'             => $src->description ?? null,
                    'task_time'               => $src->task_time,
                    'checklist_count'         => $src->checklist_count,
                    'allocated_minutes'       => max(1, (int) ($src->allocated_minutes ?: 60)),
                    'completed_count'         => 0,
                    'is_completed'            => false,
                    'completed_at'            => null,
                    'started_at'              => null,
                    'ended_at'                => null,
                    'status'                  => 'pending',
                    'performance_tier'        => null,
                    'earned_star'             => false,
                    'early_start'             => false,
                    'source'                  => $src->source === 'recurring' ? 'manual' : $src->source,
                    'needs_check'             => (bool) $src->needs_check,
                    'assigned_by'             => auth()->id(),
                    'sort_order'              => $src->sort_order,
                ]);
            }

            $targetPlan->update([
                'notes'       => $targetPlan->notes ?: $sourcePlan->notes,
                'template_id' => $targetPlan->template_id ?: $sourcePlan->template_id,
            ]);
        });

        return redirect()
            ->route('employee-todos.index', ['week' => $targetStart->toDateString(), 'employee' => $data['employee_id']])
            ->with('success', $added.' tasks added from the previous week.'.($kept ? ' '.$kept.' were already here.' : ''));
    }

    public function updatePlanNotes(Request $request)
    {
        $data = $request->validate([
            'week'        => ['required', 'date'],
            'employee_id' => ['required', 'integer', 'exists:users,id'],
            'notes'       => ['nullable', 'string', 'max:2000'],
        ]);

        if (! $this->canManage() && (int) $data['employee_id'] !== auth()->id()) {
            abort(403);
        }

        $plan = $this->getOrCreateEmployeePlan(
            (int) $data['employee_id'],
            EmployeeWeeklyPlan::normalizeWeekStart($data['week'])
        );
        $plan->update(['notes' => $data['notes'] ?? null]);

        return back()->with('success', 'Week notes saved.');
    }

    private function authorizeItem(EmployeeWeeklyPlanItem $item, bool $manageOnly = false): void
    {
        $item->loadMissing('plan');
        if ((int) $item->plan->business_id !== $this->businessId()) {
            abort(404);
        }

        if ($manageOnly && ! $this->canManage()) {
            abort(403);
        }

        if (! $this->canManage() && (int) $item->plan->employee_id !== auth()->id()) {
            abort(403);
        }
    }

    private function assertEmployeeInBusiness(int $userId): void
    {
        $exists = User::where('business_id', $this->businessId())
            ->where('id', $userId)->user()->exists();
        if (! $exists) {
            abort(422, 'Invalid employee.');
        }
    }

    private function assertCategory(int $categoryId): void
    {
        $exists = TaskCategory::forBusiness($this->businessId())->where('id', $categoryId)->exists();
        if (! $exists) {
            abort(422, 'Invalid category.');
        }
    }

    private function itemPayload(EmployeeWeeklyPlanItem $item, EmployeeWeeklyPlan $plan): array
    {
        $item->setRelation('plan', $plan);

        return app(EmployeeTodoPerformance::class)->itemToArray($item);
    }

    private function statsPayload(EmployeeWeeklyPlan $plan): array
    {
        $plan->load('items');
        $perf = app(EmployeeTodoPerformance::class);
        $week = $plan->completionStats();
        $days = [];
        foreach (EmployeeWeeklyPlan::dayLabels() as $d => $label) {
            $dayItems = $plan->items->where('day_of_week', $d);
            $total    = $dayItems->count();
            $done     = $dayItems->where('is_completed', true)->count();
            $days[$d] = [
                'total'   => $total,
                'done'    => $done,
                'percent' => $total > 0 ? round(($done / $total) * 100) : 0,
            ];
        }

        return [
            'week'   => $week,
            'days'   => $days,
            'badges' => $perf->weekBadgeStats($plan->items),
            'status' => $perf->myStatus($plan->items),
        ];
    }
}
