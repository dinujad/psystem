<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Http\Controllers\Concerns\ProductionAccess;
use App\InventoryMaterial;
use App\Product;
use App\ProductionEmployeeRating;
use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionJobFile;
use App\ProductionJobItem;
use App\ProductionJobMaterial;
use App\ProductionJobSectionPlan;
use App\ProductionJobStage;
use App\ProductionJobTask;
use App\ProductionMaterialRequest;
use App\ProductionRework;
use App\ProductionStageApproval;
use App\ProductionStageEmployee;
use App\PurchaseLine;
use App\Services\ProductionCostService;
use App\Services\ProductionFlow;
use App\Services\ProductionNotifier;
use App\Services\WhatsappLidResolver;
use App\Transaction;
use App\Unit;
use App\User;
use App\Utils\ProductUtil;
use App\Variation;
use App\WhatsappChatAssignment;
use App\WhatsappContact;
use App\WhatsappMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductionController extends Controller
{
    use ProductionAccess;

    private function businessUsers()
    {
        $businessId = request()->session()->get('user.business_id');

        return User::where('business_id', $businessId)
            ->user()
            ->where('is_cmmsn_agnt', 0)
            ->select([
                'id',
                DB::raw("CONCAT(COALESCE(surname, ''), ' ', COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) as full_name"),
                'email',
            ])
            ->orderBy('first_name')
            ->get();
    }

    // ── Kanban board ─────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $this->checkAccess();

        if (! $this->hasFullProductionAccess()) {
            $allowedStages = $this->assignedStages();
            if (empty($allowedStages)) {
                abort(403, 'You are not assigned to any production section.');
            }

            return redirect()->route('production.section', $allowedStages[0]);
        }

        $stageFilter = $request->get('stage');
        $search      = $request->get('q');

        $query = ProductionJob::with(['files', 'latestStage.movedBy', 'creator', 'materials', 'stageHistory', 'inquiry', 'sale'])
            ->notCancelled()
            ->orderByRaw("FIELD(current_stage,'design','printing','production','quality','dispatch','completed')")
            ->workOrder();

        if ($stageFilter && $stageFilter !== 'all') {
            $query->where('current_stage', $stageFilter);
        }
        if ($search) {
            $query->where(fn ($q) =>
                $q->where('customer_name', 'like', "%{$search}%")
                  ->orWhere('job_number', 'like', "%{$search}%")
                  ->orWhere('title', 'like', "%{$search}%")
                  ->orWhere('customer_phone', 'like', "%{$search}%")
            );
        }

        if (! $this->hasFullProductionAccess()) {
            $allowedStages = $this->assignedStages();
            if (empty($allowedStages)) {
                abort(403, 'You are not assigned to any production section.');
            }
            $query->whereIn('current_stage', $allowedStages);
        }

        $jobs           = $query->get();
        $stages         = ProductionJob::allStages();
        $stageEmployees = ProductionStageEmployee::groupedByStage();
        $grouped        = [];
        $visibleStages  = $this->hasFullProductionAccess()
            ? array_keys($stages)
            : $this->assignedStages();

        foreach ($visibleStages as $s) {
            if (! isset($stages[$s])) {
                continue;
            }
            $grouped[$s] = $jobs->where('current_stage', $s)->values();
        }

        $isAdmin = $this->isAdmin();
        $canViewCosts = $this->hasFullProductionAccess();
        $jobCosts = [];

        if ($canViewCosts) {
            $costService = app(ProductionCostService::class);
            foreach ($jobs as $job) {
                $jobCosts[$job->id] = $costService->buildJobCostRow($job);
            }
        }

        $costSummary = ['total_cost' => 0, 'total_revenue' => 0, 'total_profit' => 0];
        if ($canViewCosts) {
            $costSummary = [
                'total_cost'    => round(collect($jobCosts)->sum('total_cost'), 2),
                'total_revenue' => round(collect($jobCosts)->sum('revenue'), 2),
                'total_profit'  => round(collect($jobCosts)->sum('profit'), 2),
            ];
        }

        return view('production.index', compact(
            'grouped', 'stages', 'jobs', 'stageFilter', 'search', 'stageEmployees', 'visibleStages', 'isAdmin',
            'canViewCosts', 'jobCosts', 'costSummary'
        ));
    }

    // ── Section dashboard (one section at a time) ────────────────────────────

    public function sectionDashboard(Request $request, string $stage)
    {
        $this->checkAccess();

        if (! in_array($stage, ProductionStageEmployee::workableStages(), true)) {
            abort(404);
        }

        if (! $this->canAccessStage($stage)) {
            abort(403, 'You are not assigned to this production section.');
        }

        $search = $request->get('q');
        $filter = $request->get('filter', 'all');

        $jobs = $this->sectionJobs($stage, $search)->where('current_stage', $stage)->workOrder()->get();

        $openStages = ProductionJobStage::with('sessions.user')->whereIn('job_id', $jobs->pluck('id'))
            ->where('stage', $stage)
            ->whereNull('completed_at')
            ->get()
            ->keyBy('job_id');

        // new, progress, paused, ready or hold
        $workStatus = [];
        foreach ($jobs as $job) {
            $record = $openStages->get($job->id);
            $workStatus[$job->id] = $job->status === 'hold' ? 'hold' : ($record ? $record->workStatus() : 'new');
        }
        $counts = array_count_values($workStatus) + ['new' => 0, 'progress' => 0, 'paused' => 0, 'ready' => 0, 'hold' => 0];

        // Jobs on their way here, and jobs this section passed on in the last 30 days.
        $before = array_slice(ProductionStageEmployee::workableStages(), 0, array_search($stage, ProductionStageEmployee::workableStages(), true));
        $coming = $this->sectionJobs($stage, $search)->throughStage($stage)->whereIn('current_stage', $before ?: ['none'])->workOrder();
        $sentOn = $this->sectionJobs($stage, $search)->where('current_stage', '!=', $stage)
            ->whereHas('stageHistory', fn ($h) => $h->where('stage', $stage)->where('completed_at', '>=', now()->subDays(30)))
            ->orderByDesc('updated_at');

        $stats = [
            'all'      => $jobs->count(),
            'new'      => $counts['new'],
            'progress' => $counts['progress'] + $counts['paused'],
            'ready'    => $counts['ready'],
            'hold'     => $counts['hold'],
            'coming'   => (clone $coming)->count(),
            'sent'     => (clone $sentOn)->count(),
        ];
        if (! isset($stats[$filter])) {
            $filter = 'all';
        }

        $elsewhere = in_array($filter, ['coming', 'sent'], true);
        if ($elsewhere) {
            $jobs = ($filter === 'coming' ? $coming : $sentOn)->limit(100)->get();
        } elseif ($filter !== 'all') {
            $wanted = $filter === 'progress' ? ['progress', 'paused'] : [$filter];
            $jobs = $jobs->filter(fn ($job) => in_array($workStatus[$job->id], $wanted, true))->values();
        }

        $pendingApprovals = ProductionStageApproval::pending()
            ->whereIn('job_id', $jobs->pluck('id'))
            ->where('from_stage', $stage)
            ->get()
            ->keyBy('job_id');

        $flow       = app(ProductionFlow::class);
        $actionJobs = [];
        $dues       = [];
        if (! $elsewhere) {
            foreach ($jobs as $job) {
                $actionJobs[$job->id] = $this->actionData($job, $flow);
                $dues[$job->id]       = $stage === 'dispatch' ? $flow->dueInfo($job) : null;
            }
        }

        $stages         = ProductionJob::allStages();
        $stageLabel     = $stages[$stage];
        $stageColor     = ProductionJob::stageColor($stage);
        $isAdmin        = $this->hasFullProductionAccess();
        $myStages       = $isAdmin ? ProductionStageEmployee::workableStages() : $this->assignedStages();
        $sectionHead    = ProductionStageEmployee::headForStage($stage)?->load('user');

        $isProductionManager = $this->isProductionManager();

        $myWork = null;
        try {
            $businessId = (int) $request->session()->get('user.business_id');
            $user = auth()->user();
            $myWork = app(\Modules\Essentials\Utils\EssentialsUtil::class)->myHomeAttendance((int) $user->id, $businessId);
            $myWork['require_location'] = 1;
            $myWork['can_self_mark'] = true;
        } catch (\Throwable $e) {
            \Log::warning('section attendance widget failed: '.$e->getMessage());
        }

        $waitingRatings = $this->canAccessStage($stage) ? $flow->waitingForFinalRating((int) auth()->id(), $stage) : [];

        return view('production.section', compact(
            'waitingRatings', 'stage', 'stageLabel', 'stageColor', 'jobs', 'openStages', 'workStatus', 'stats',
            'search', 'filter', 'elsewhere', 'isAdmin', 'myStages', 'stages', 'sectionHead',
            'pendingApprovals', 'isProductionManager', 'myWork', 'actionJobs', 'dues'
        ));
    }

    /** Jobs of a section this user may see: the head sees all, others their own and the unassigned ones. */
    private function sectionJobs(string $stage, ?string $search)
    {
        $query = ProductionJob::with(['files', 'items', 'sectionPlans', 'tasks', 'assignments.user', 'parent.sale', 'sale'])->notCancelled();

        if ($search) {
            $query->where(fn ($q) =>
                $q->where('customer_name', 'like', "%{$search}%")
                  ->orWhere('job_number', 'like', "%{$search}%")
                  ->orWhere('title', 'like', "%{$search}%")
                  ->orWhere('customer_phone', 'like', "%{$search}%")
            );
        }

        $userId = auth()->id();
        $seesAll = $this->hasFullProductionAccess()
            || ProductionStageEmployee::where('stage', $stage)->where('user_id', $userId)->where('is_head', true)->exists();
        if (! $seesAll) {
            $query->where(function ($q) use ($userId, $stage) {
                $q->whereDoesntHave('assignments', fn ($a) => $a->ofTeam($stage))
                    ->orWhereHas('assignments', fn ($a) => $a->where('stage', $stage)->where('user_id', $userId));
            });
        }

        return $query;
    }

    /** What the action windows need to know about a job. */
    private function actionData(ProductionJob $job, ProductionFlow $flow): array
    {
        $labels = ProductionJob::allStages();
        $named  = fn (array $keys) => array_map(fn ($key) => ['key' => $key, 'label' => $labels[$key]], $keys);
        $before = $job->earlierStages();

        return [
            'id'      => $job->id,
            'number'  => $job->job_number,
            'title'   => $job->title,
            'stage'   => $job->current_stage,
            'label'   => $labels[$job->current_stage],
            'later'   => $named($job->laterStages()),
            'earlier' => $named($before),
            'rate'    => $before && $job->current_stage !== 'completed'
                ? $flow->workers($job, end($before))->where('id', '!=', auth()->id())->map(fn ($user) => [
                    'id' => $user->id, 'name' => ProductionJobAssignment::userDisplayName($user),
                ])->values()->all()
                : [],
            'items'   => $job->items->map(fn ($item) => ['id' => $item->id, 'name' => $item->name, 'quantity' => (float) $item->quantity])->all(),
        ];
    }

    // ── Create job (manual or from inquiry) ──────────────────────────────────

    public function create(Request $request)
    {
        return redirect()->route('production.start-job', $request->only('inquiry_id'));
    }

    public function store(Request $request)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can create production jobs.');
        }

        $data = $request->validate([
            'customer_name'    => ['required', 'string', 'max:120'],
            'customer_phone'   => ['nullable', 'string', 'max:30'],
            'title'            => ['required', 'string', 'max:200'],
            'description'      => ['nullable', 'string', 'max:2000'],
            'google_drive_url' => ['nullable', 'url', 'max:500'],
            'priority'         => ['required', 'in:low,normal,high,urgent'],
            'due_date'         => ['nullable', 'date'],
            'inquiry_id'       => ['nullable', 'integer', 'exists:whatsapp_chat_assignments,id'],
            'files.*'          => ['nullable', 'file', 'max:20480'],
            'file_labels.*'    => ['nullable', 'string', 'max:80'],
        ]);

        $job = ProductionJob::create([
            'job_number'       => ProductionJob::generateJobNumber(),
            'inquiry_id'       => $data['inquiry_id'] ?? null,
            'customer_name'    => $data['customer_name'],
            'customer_phone'   => $data['customer_phone'] ?? null,
            'title'            => $data['title'],
            'description'      => $data['description'] ?? null,
            'google_drive_url' => $data['google_drive_url'] ?? null,
            'priority'         => $data['priority'],
            'due_date'         => $data['due_date'] ?? null,
            'current_stage'    => 'design',
            'created_by'       => auth()->id(),
        ]);

        // First stage entry
        ProductionJobStage::create([
            'job_id'     => $job->id,
            'stage'      => 'design',
            'notes'      => 'Job created — sent to Design Team.',
            'moved_by'   => auth()->id(),
            'started_at' => now(),
        ]);

        // Handle file uploads
        if ($request->hasFile('files')) {
            $this->attachFiles($job, $request->file('files'), $request->input('file_labels', []));
        }

        $flow = app(ProductionFlow::class);
        $flow->autoLinkJob($job, (int) session('user.business_id'));
        $flow->later(fn () => app(ProductionNotifier::class)->notifyStageTeam('design', $job->fresh()));

        return redirect()->route('production.show', $job)->with('success', "Job {$job->job_number} created.");
    }

    // ── Start Job wizard (admin) ─────────────────────────────────────────────

    public function startJobForm(Request $request)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can start production jobs.');
        }

        $inquiryId = $request->get('inquiry_id');
        $inquiry   = $inquiryId ? WhatsappChatAssignment::find($inquiryId) : null;

        // Started from an invoice: its customer and products are filled in.
        $saleId = old('sale_id', $request->get('sale_id'));
        $sale   = $saleId ? Transaction::with(['contact', 'sell_lines.product', 'sell_lines.variations'])
            ->where('business_id', session('user.business_id'))->where('type', 'sell')->where('status', 'final')->find($saleId) : null;

        $stages         = ProductionJob::allStages();
        $workableStages = ProductionStageEmployee::workableStages();
        $stageEmployees = ProductionStageEmployee::groupedByStage();
        $stageHeads     = [];
        foreach ($workableStages as $s) {
            $stageHeads[$s] = ProductionStageEmployee::headForStage($s)?->load('user');
        }

        return view('production.start-job', compact(
            'inquiry', 'sale', 'stages', 'workableStages', 'stageEmployees', 'stageHeads'
        ));
    }

    public function searchWhatsappChats(Request $request)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403);
        }

        $q = trim((string) $request->get('q', ''));

        $threads = WhatsappMessage::selectRaw('phone_number, MAX(created_at) as last_at')
            ->when($q !== '', fn ($query) => $query->where('phone_number', 'like', "%{$q}%"))
            ->groupBy('phone_number')
            ->orderByDesc('last_at')
            ->limit(25)
            ->get();

        $phones   = $threads->pluck('phone_number')->all();
        $contacts = WhatsappContact::whereIn('phone_number', $phones)->get()->keyBy('phone_number');
        $inquiries = WhatsappChatAssignment::whereIn('phone_number', $phones)
            ->where('status', 'open')
            ->get()
            ->keyBy('phone_number');

        if ($q !== '') {
            $namedPhones = WhatsappContact::where('name', 'like', "%{$q}%")
                ->orWhere('wa_name', 'like', "%{$q}%")
                ->limit(15)
                ->pluck('phone_number')
                ->all();

            foreach ($namedPhones as $phone) {
                if (! in_array($phone, $phones, true)) {
                    $phones[] = $phone;
                }
            }

            $inqPhones = WhatsappChatAssignment::where('status', 'open')
                ->where(function ($query) use ($q) {
                    $query->where('customer_name', 'like', "%{$q}%")
                        ->orWhere('phone_number', 'like', "%{$q}%");
                })
                ->limit(15)
                ->pluck('phone_number')
                ->all();

            foreach ($inqPhones as $phone) {
                if (! in_array($phone, $phones, true)) {
                    $phones[] = $phone;
                }
            }
        }

        $results = collect($phones)->unique()->take(25)->map(function ($phone) use ($contacts, $inquiries) {
            $resolved = WhatsappLidResolver::resolve($phone);
            $contact = $contacts->get($phone) ?? $contacts->get($resolved);
            $inquiry = $inquiries->get($phone) ?? $inquiries->get($resolved);

            $name = $contact?->displayName()
                ?? $inquiry?->customer_name
                ?? (WhatsappLidResolver::isLikelyLid($phone) ? 'Unknown Contact' : ('+' . $resolved));

            return [
                'phone'       => $resolved,
                'name'        => $name,
                'inquiry_id'  => $inquiry?->id,
                'category'    => $inquiry?->inquiry_category,
            ];
        })->values();

        return response()->json($results);
    }

    public function startJobStore(Request $request)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can start production jobs.');
        }

        $workableStages = ProductionStageEmployee::workableStages();

        $data = $request->validate([
            'customer_name'    => ['required', 'string', 'max:120'],
            'customer_phone'   => ['nullable', 'string', 'max:30'],
            'title'            => ['required', 'string', 'max:200'],
            'description'      => ['nullable', 'string', 'max:2000'],
            'google_drive_url' => ['nullable', 'url', 'max:500'],
            'priority'         => ['required', 'in:low,normal,high,urgent'],
            'due_date'         => ['nullable', 'date', 'after_or_equal:today'],
            'inquiry_id'       => ['nullable', 'integer', 'exists:whatsapp_chat_assignments,id'],
            'whatsapp_phone'   => ['nullable', 'string', 'max:30'],
            'notify_customer'  => ['nullable', 'boolean'],
            'files.*'          => ['nullable', 'file', 'max:20480'],
            'file_labels.*'    => ['nullable', 'string', 'max:80'],
            'sections'         => ['nullable', 'array'],
            'sections.*.estimated_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'sections.*.notes'             => ['nullable', 'string', 'max:500'],
            'tasks'            => ['nullable', 'array'],
            'tasks.*.stage'    => ['required_with:tasks', 'string', 'in:' . implode(',', $workableStages)],
            'tasks.*.title'    => ['required_with:tasks', 'string', 'max:200'],
            'tasks.*.estimated_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'materials'        => ['nullable', 'array'],
            'materials.*.material_id' => ['required_with:materials', 'integer', 'exists:inventory_materials,id'],
            'materials.*.quantity'    => ['required_with:materials', 'numeric', 'min:0.001'],
            'materials.*.stage'       => ['nullable', 'string', 'in:' . implode(',', $workableStages)],
            'assignments'             => ['nullable', 'array'],
            'assignments.*'           => ['nullable', 'array'],
            'assignments.*.*'         => ['integer', 'exists:users,id'],
            'route'                   => ['required', 'array', 'min:1'],
            'route.*'                 => ['string', 'in:' . implode(',', $workableStages)],
            'items'                   => ['nullable', 'array'],
            'items.*.name'            => ['nullable', 'string', 'max:200'],
            'items.*.quantity'        => ['nullable', 'numeric', 'min:0.001'],
            'sale_id'                 => ['nullable', 'integer'],
        ], ['route.required' => 'Choose at least one section for the job.']);

        $route = array_values(array_intersect($workableStages, $data['route']));
        $sale  = ! empty($data['sale_id'])
            ? Transaction::where('business_id', session('user.business_id'))->where('type', 'sell')->where('status', 'final')->findOrFail($data['sale_id'])
            : null;
        // Nothing is planned for a section the job does not go to.
        $data['assignments'] = array_intersect_key($data['assignments'] ?? [], array_flip($route));
        $data['sections']    = array_intersect_key($data['sections'] ?? [], array_flip($route));
        $data['tasks']       = array_filter($data['tasks'] ?? [], fn ($task) => in_array($task['stage'], $route, true));

        $stageTeams = ProductionStageEmployee::groupedByStage();
        foreach ($data['assignments'] ?? [] as $stage => $userIds) {
            if (! in_array($stage, $workableStages, true)) {
                continue;
            }
            $allowed = ($stageTeams[$stage] ?? collect())->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            foreach (array_unique($userIds ?? []) as $userId) {
                if (! in_array((int) $userId, $allowed, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "assignments.{$stage}" => ['Selected member is not in this section team.'],
                    ]);
                }
            }
        }

        $customerPhone = $data['customer_phone'] ?? null;
        if (! empty($data['whatsapp_phone'])) {
            $customerPhone = preg_replace('/\D/', '', $data['whatsapp_phone']);
        } elseif ($customerPhone) {
            $customerPhone = ProductionNotifier::normalizePhone($customerPhone);
        }

        $notifier = app(ProductionNotifier::class);
        $job      = null;

        try {
            DB::transaction(function () use ($request, $data, $customerPhone, $workableStages, $route, $sale, &$job) {
            $job = ProductionJob::create([
                'job_number'       => ProductionJob::generateJobNumber(),
                'inquiry_id'       => $data['inquiry_id'] ?? null,
                'customer_name'    => $data['customer_name'],
                'customer_phone'   => $customerPhone ?: null,
                'title'            => $data['title'],
                'description'      => $data['description'] ?? null,
                'google_drive_url' => $data['google_drive_url'] ?? null,
                'priority'         => $data['priority'],
                'due_date'         => $data['due_date'] ?? null,
                'current_stage'    => $route[0],
                'route'            => $route === $workableStages ? null : $route,
                'sale_id'          => $sale ? $sale->id : null,
                'created_by'       => auth()->id(),
                'started_at'       => now(),
            ]);

            foreach ($data['items'] ?? [] as $item) {
                if (trim((string) ($item['name'] ?? '')) !== '') {
                    ProductionJobItem::create(['job_id' => $job->id, 'name' => trim($item['name']), 'quantity' => $item['quantity'] ?? 1]);
                }
            }

            ProductionJobStage::create([
                'job_id'     => $job->id,
                'stage'      => $route[0],
                'notes'      => 'Job started — sent to '.ProductionJob::allStages()[$route[0]].'.',
                'moved_by'   => auth()->id(),
                'started_at' => now(),
            ]);

            foreach ($workableStages as $stage) {
                $section = $data['sections'][$stage] ?? [];
                if (empty($section['estimated_minutes']) && empty($section['notes'])) {
                    continue;
                }

                ProductionJobSectionPlan::create([
                    'job_id'             => $job->id,
                    'stage'              => $stage,
                    'estimated_minutes'  => $section['estimated_minutes'] ?? null,
                    'notes'              => $section['notes'] ?? null,
                ]);
            }

            foreach ($data['tasks'] ?? [] as $idx => $task) {
                if (empty(trim($task['title'] ?? ''))) {
                    continue;
                }

                ProductionJobTask::create([
                    'job_id'            => $job->id,
                    'stage'             => $task['stage'],
                    'title'             => trim($task['title']),
                    'estimated_minutes' => $task['estimated_minutes'] ?? null,
                    'sort_order'        => $idx,
                ]);
            }

            foreach ($data['materials'] ?? [] as $row) {
                if (empty($row['material_id']) || empty($row['quantity'])) {
                    continue;
                }
                $this->issueMaterialToJob($job, (int) $row['material_id'], (float) $row['quantity'], $row['stage'] ?? (in_array('production', $route, true) ? 'production' : $route[0]));
            }

            foreach ($data['assignments'] ?? [] as $stage => $userIds) {
                if (! in_array($stage, $workableStages, true)) {
                    continue;
                }
                foreach (array_unique($userIds ?? []) as $userId) {
                    ProductionJobAssignment::create([
                        'job_id'      => $job->id,
                        'stage'       => $stage,
                        'user_id'     => (int) $userId,
                        'assigned_by' => auth()->id(),
                    ]);
                }
            }

            if ($request->hasFile('files')) {
                $this->attachFiles($job, $request->file('files'), $request->input('file_labels', []));
            }
        });
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['materials' => $e->getMessage()]);
        }

        $flow = app(ProductionFlow::class);
        $flow->autoLinkJob($job, (int) session('user.business_id'));
        $flow->later(fn () => $notifier->notifyStageTeam($route[0], $job->fresh()));

        $customerNotified = false;
        if ($request->boolean('notify_customer', true) && $job->customer_phone) {
            $result = $notifier->notifyCustomerJobStarted($job);
            $customerNotified = ! empty($result['success']);
            if ($customerNotified) {
                $job->update(['customer_notified_at_start' => true]);
            }
        }

        $msg = "Job {$job->job_number} started successfully.";
        if ($request->boolean('notify_customer', true) && $job->customer_phone) {
            $msg .= $customerNotified
                ? ' Customer notified on WhatsApp.'
                : ' Could not send WhatsApp to customer (check phone number).';
        }

        return redirect()->route('production.show', $job)->with('success', $msg);
    }

    private function issueMaterialToJob(ProductionJob $job, int $materialId, float $quantity, string $stage = 'production'): ProductionJobMaterial
    {
        // Locked, so two people cannot issue the same stock.
        return DB::transaction(function () use ($job, $materialId, $quantity, $stage) {
        $material = InventoryMaterial::lockForUpdate()->findOrFail($materialId);

        if (! $material->hasEnoughStock($quantity)) {
            throw new \RuntimeException(
                "Insufficient stock for {$material->name}. Available: {$material->current_stock} " . ($material->unit?->abbreviation ?? '')
            );
        }

        $material->decrement('current_stock', $quantity);

        return ProductionJobMaterial::create([
            'job_id'      => $job->id,
            'stage'       => $stage,
            'material_id' => $materialId,
            'quantity'    => $quantity,
            'unit_price'  => $material->price_per_unit,
            'added_by'    => auth()->id(),
        ]);
        });
    }

    // ── Admin: all jobs list ──────────────────────────────────────────────────

    public function allJobs(Request $request)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can view all production jobs.');
        }

        $search = $request->get('q');
        $stage  = $request->get('stage');
        $status = $request->get('status', 'all'); // all | ongoing | completed

        $applyFilters = function ($q) use ($search, $stage, $status) {
            if ($search) {
                $q->where(fn ($sub) =>
                    $sub->where('job_number', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhere('customer_phone', 'like', "%{$search}%")
                );
            }

            if ($status === 'completed') {
                $q->where('current_stage', 'completed');
            } elseif ($status === 'ongoing') {
                $q->where('current_stage', '!=', 'completed')->where('status', 'active');
            } elseif (in_array($status, ['hold', 'cancelled'], true)) {
                $q->where('status', $status);
            }

            if ($stage && $stage !== 'all') {
                $q->where('current_stage', $stage);
            }
        };

        $query = ProductionJob::with(['creator', 'latestStage.movedBy', 'product', 'materials', 'stageHistory', 'inquiry', 'sale'])->orderByDesc('id');
        $applyFilters($query);

        $jobs   = $query->paginate(25)->withQueryString();
        $stages = ProductionJob::allStages();
        $canViewCosts = $this->hasFullProductionAccess();
        $jobCosts = [];

        if ($canViewCosts) {
            $costService = app(ProductionCostService::class);
            foreach ($jobs as $job) {
                $jobCosts[$job->id] = $costService->buildJobCostRow($job);
            }
        }

        // Counts respect the search term but not the status/stage toggle.
        $baseCount = ProductionJob::query();
        if ($search) {
            $baseCount->where(fn ($sub) =>
                $sub->where('job_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%")
            );
        }
        $statusCounts = [
            'all'       => (clone $baseCount)->count(),
            'ongoing'   => (clone $baseCount)->where('current_stage', '!=', 'completed')->where('status', 'active')->count(),
            'hold'      => (clone $baseCount)->where('status', 'hold')->count(),
            'cancelled' => (clone $baseCount)->where('status', 'cancelled')->count(),
            'completed' => (clone $baseCount)->where('current_stage', 'completed')->count(),
        ];

        return view('production.jobs', compact('jobs', 'stages', 'search', 'stage', 'status', 'statusCounts', 'canViewCosts', 'jobCosts'));
    }

    // ── Job detail ────────────────────────────────────────────────────────────

    public function show(ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->canViewJob($job)) {
            abort(403, 'This job does not go through your section.');
        }

        $job->load([
            'inquiry.agent', 'creator', 'files.uploader', 'items', 'reworks.faultUser', 'events.user',
            'parent.files.uploader', 'parent.sale', 'parts', 'sale', 'tasks.completedBy',
            'stageHistory.movedBy', 'stageHistory.sessions.user', 'product',
            'materials.material.unit', 'materials.addedBy',
            'sectionPlans', 'tasks', 'assignments.user',
        ]);

        $stages    = ProductionJob::allStages();
        $flow      = app(ProductionFlow::class);
        $isAdmin   = $this->hasFullProductionAccess();
        $canDoTask = $this->canAccessJob($job);
        $actionJob = $this->actionData($job, $flow);
        $due       = $flow->dueInfo($job);
        $parcel    = $flow->parcel($job);
        $canSeeInvoice = $isAdmin || in_array('dispatch', $this->assignedStages(), true);
        $canRequestMaterials = $this->canRequestMaterials($job);
        $canIssueMaterials = $this->canIssueMaterials($job);
        $isProductionManager = $this->isProductionManager();
        $pendingApproval = ProductionStageApproval::pending()
            ->where('job_id', $job->id)
            ->where('from_stage', $job->current_stage)
            ->latest('id')
            ->first();
        $pendingMaterialRequests = ProductionMaterialRequest::with('material.unit', 'requester')
            ->where('job_id', $job->id)
            ->pending()
            ->orderByDesc('id')
            ->get();

        $currentStageRecord = ProductionJobStage::where('job_id', $job->id)
            ->where('stage', $job->current_stage)
            ->whereNull('completed_at')
            ->latest('started_at')
            ->first();

        $productionStageRecord = $job->stageHistory->where('stage', 'production')->first();
        $myStages              = $this->assignedStages();
        $sectionDashboardUrl   = $isAdmin && $job->current_stage === 'completed'
            ? route('production.index')
            : route('production.section', $isAdmin || in_array($job->current_stage, $myStages, true) ? $job->current_stage : $myStages[0]);

        // Per-employee ratings grouped by the stage that was rated.
        $employeeRatings = ProductionEmployeeRating::with(['ratedUser', 'ratedBy'])
            ->where('job_id', $job->id)
            ->orderBy('id')
            ->get();
        $finalRatings    = $employeeRatings->where('is_final', true);
        $employeeRatings = $employeeRatings->where('is_final', false)->groupBy('rated_stage');
        $finalToRate     = $this->canRateFinal($job) ? app(ProductionFlow::class)->finalRating($job, (int) auth()->id()) : null;

        $costService  = app(ProductionCostService::class);
        $materialCost = $costService->materialCost($job);
        $stageCost    = $costService->stageCost($job);
        $totalCost    = $costService->totalCost($job);
        $jobRevenue   = $isAdmin ? $costService->jobRevenue($job) : 0;
        $jobProfit    = $isAdmin ? $costService->jobProfit($job) : 0;
        $stageCosts   = $isAdmin ? $costService->stageCostBreakdown($job) : [];

        return view('production.show', compact(
            'job', 'stages', 'isAdmin', 'actionJob', 'due', 'parcel', 'canSeeInvoice',
            'currentStageRecord', 'canDoTask', 'canIssueMaterials', 'canRequestMaterials', 'productionStageRecord', 'sectionDashboardUrl',
            'employeeRatings', 'finalRatings', 'finalToRate', 'materialCost', 'stageCost', 'totalCost', 'jobRevenue', 'jobProfit', 'stageCosts',
            'isProductionManager', 'pendingApproval', 'pendingMaterialRequests'
        ) + ['history' => $flow->history($job), 'isMonitor' => $this->isMonitor()]);
    }

    // ── Edit job ─────────────────────────────────────────────────────────────

    public function edit(ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can edit production jobs.');
        }
        return view('production.edit', [
            'job'            => $job->load('assignments'),
            'stages'         => ProductionJob::allStages(),
            'workableStages' => ProductionStageEmployee::workableStages(),
            'stageEmployees' => ProductionStageEmployee::groupedByStage(),
        ]);
    }

    public function update(Request $request, ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can edit production jobs.');
        }

        $data = $request->validate([
            'title'            => ['required', 'string', 'max:200'],
            'description'      => ['nullable', 'string', 'max:2000'],
            'google_drive_url' => ['nullable', 'url', 'max:500'],
            'priority'         => ['required', 'in:low,normal,high,urgent'],
            'due_date'         => ['nullable', 'date'],
            'route'            => ['nullable', 'array'],
            'route.*'          => ['string', 'in:' . implode(',', ProductionStageEmployee::workableStages())],
            'assignments'      => ['nullable', 'array'],
            'assignments.*.*'  => ['integer', 'exists:users,id'],
            'assign_reason'    => ['nullable', 'string', 'max:500'],
        ]);
        $named = fn () => ProductionJobAssignment::where('job_id', $job->id)->get()->groupBy('stage')->map(fn ($rows) => $rows->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all())->all();
        $was = $named();
        $ahead = $job->current_stage === 'completed' ? [] : array_merge([$job->current_stage], $job->laterStages());
        $removed = [];
        foreach ($was as $stage => $ids) {
            if (in_array($stage, $ahead, true)) {
                $active = array_map('intval', ProductionStageEmployee::activeIds($stage));
                $removed = array_merge($removed, array_diff(array_intersect($ids, $active), array_map('intval', $data['assignments'][$stage] ?? [])));
            }
        }
        if ($removed && trim((string) ($data['assign_reason'] ?? '')) === '') {
            return back()->withInput()->withErrors(['assign_reason' => 'You took somebody off this job. Write the reason.']);
        }

        DB::transaction(function () use ($job, $data) {
            $job->update(collect($data)->except(['route', 'assignments', 'assign_reason'])->all());

            // Only the sections still to come can change.
            if ($job->current_stage !== 'completed') {
                $workable = ProductionStageEmployee::workableStages();
                $ahead    = array_slice($workable, array_search($job->current_stage, $workable, true));
                $route    = array_values(array_filter($workable, fn ($stage) => in_array($stage, $ahead, true)
                    ? $stage === $job->current_stage || in_array($stage, $data['route'] ?? [], true)
                    : in_array($stage, $job->routeStages(), true)));
                $job->update(['route' => $route === $workable ? null : $route]);

                $teams = ProductionStageEmployee::groupedByStage();
                ProductionJobAssignment::where('job_id', $job->id)->whereIn('stage', $ahead)->delete();
                foreach (array_intersect($ahead, $route) as $stage) {
                    $chosen = array_intersect($teams[$stage]->pluck('user_id')->all(), $data['assignments'][$stage] ?? []);
                    foreach (array_unique($chosen) as $userId) {
                        ProductionJobAssignment::create(['job_id' => $job->id, 'stage' => $stage, 'user_id' => $userId, 'assigned_by' => auth()->id()]);
                    }
                }
            }
        });

        $now = $named();
        $label = fn ($ids) => $ids ? implode(', ', array_map(fn ($id) => \App\Services\EmployeeTodoNotifier::name($id), $ids)) : 'everybody in the section';
        foreach (array_unique(array_merge(array_keys($was), array_keys($now))) as $stage) {
            if (($was[$stage] ?? []) !== ($now[$stage] ?? [])) {
                app(ProductionFlow::class)->log($job, (ProductionJob::allStages()[$stage] ?? $stage).': people changed from '.$label($was[$stage] ?? []).' to '.$label($now[$stage] ?? [])
                    .'.'.(trim((string) ($data['assign_reason'] ?? '')) !== '' ? ' Reason: '.trim($data['assign_reason']) : ''), (int) auth()->id());
            }
        }

        $stopped = $job->current_stage === 'completed' ? [] : app(ProductionFlow::class)->stopRemoved($job->fresh(), (int) auth()->id());

        return redirect()->route('production.show', $job)->with('success', 'Job updated.'
            .($stopped ? ' Timer stopped for '.implode(', ', $stopped).': not on this job any more.' : ''));
    }

    // ── Move to next stage ────────────────────────────────────────────────────

    public function advance(Request $request, ProductionJob $job)
    {
        $data = $request->validate([
            'to'              => ['nullable', 'string'],
            'notes'           => ['nullable', 'string', 'max:500'],
            'stage_rate'      => ['nullable', 'numeric', 'min:0'],
            'stage_rate_notes'=> ['nullable', 'string', 'max:300'],
            'quality_rating'  => ['nullable', 'integer', 'min:1', 'max:5'],
            'quality_comment' => ['nullable', 'string', 'max:500'],
            'confirmed'       => ['nullable', 'array'],
        ]);

        return $this->work($job, fn (ProductionFlow $flow) => $flow->requestMove(
            $job, $data['to'] ?? null, collect($data)->except(['to', 'confirmed'])->all(),
            auth()->id(), $this->isProductionManager(), $data['confirmed'] ?? []
        ));
    }

    /** Run a workflow action. Rules that stop it come back as a message. */
    private function work(ProductionJob $job, callable $action)
    {
        $this->checkAccess();
        if (! $this->canAccessJob($job)) {
            return response()->json(['success' => false, 'message' => 'This job is not in your section now.'], 403);
        }
        try {
            return response()->json($action(app(ProductionFlow::class)));
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    public function managerDashboard(Request $request)
    {
        $this->checkManagerAccess();

        $tab = $request->get('tab', 'moves');
        if (! in_array($tab, ['moves', 'materials', 'returns', 'settings'], true)) {
            $tab = 'moves';
        }

        $filter = $request->get('filter', 'pending');
        if (! in_array($filter, ['pending', 'approved', 'rejected', 'all'], true)) {
            $filter = 'pending';
        }

        $moveCounts = [
            'pending'  => ProductionStageApproval::pending()->count(),
            'approved' => ProductionStageApproval::where('status', 'approved')->count(),
            'rejected' => ProductionStageApproval::where('status', 'rejected')->count(),
            'all'      => ProductionStageApproval::count(),
        ];

        $materialCounts = [
            'pending'  => ProductionMaterialRequest::pending()->count(),
            'approved' => ProductionMaterialRequest::where('status', 'approved')->count(),
            'rejected' => ProductionMaterialRequest::where('status', 'rejected')->count(),
            'all'      => ProductionMaterialRequest::count(),
        ];

        $counts = $tab === 'materials' ? $materialCounts : $moveCounts;
        $stages = ProductionJob::allStages();

        if ($tab === 'returns' || $tab === 'settings') {
            $month   = preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', (string) $request->get('month')) ? $request->get('month') : date('Y-m');
            $returns = $tab === 'returns'
                ? ProductionRework::with(['job', 'faultUser', 'creator'])
                    ->whereBetween('created_at', [$month.'-01 00:00:00', date('Y-m-t', strtotime($month.'-01')).' 23:59:59'])->orderByDesc('id')->get()
                : collect();
            $settings = ProductionFlow::settings();

            return view('production.manager', compact('tab', 'filter', 'counts', 'moveCounts', 'materialCounts', 'stages', 'month', 'returns', 'settings'));
        }

        if ($tab === 'materials') {
            $query = ProductionMaterialRequest::with([
                'job', 'material.unit', 'requester', 'reviewer',
            ])->orderByDesc('id');

            if ($filter !== 'all') {
                $query->where('status', $filter);
            }

            $materialRequests = $query->paginate(30)->appends(['tab' => $tab, 'filter' => $filter]);
            $requests = collect();

            return view('production.manager', compact(
                'tab', 'filter', 'counts', 'moveCounts', 'materialCounts', 'stages', 'requests', 'materialRequests'
            ));
        }

        $query = ProductionStageApproval::with([
            'job', 'requester', 'reviewer',
        ])->orderByDesc('id');

        if ($filter !== 'all') {
            $query->where('status', $filter);
        }

        $requests = $query->paginate(30)->appends(['tab' => $tab, 'filter' => $filter]);
        $materialRequests = collect();

        return view('production.manager', compact(
            'tab', 'filter', 'counts', 'moveCounts', 'materialCounts', 'stages', 'requests', 'materialRequests'
        ));
    }

    public function approveMaterialRequest(Request $request, ProductionMaterialRequest $materialRequest)
    {
        $this->checkManagerAccess();

        if (! $materialRequest->isPending()) {
            return response()->json(['success' => false, 'message' => 'This request was already reviewed.'], 422);
        }

        $data = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $job = ProductionJob::findOrFail($materialRequest->job_id);

        if ($job->status === 'cancelled') {
            return response()->json(['success' => false, 'message' => 'This job is cancelled. Reject the request.'], 422);
        }

        try {
            $usage = $this->issueMaterialToJob(
                $job,
                (int) $materialRequest->material_id,
                (float) $materialRequest->quantity,
                $materialRequest->stage ?: 'production'
            );
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $materialRequest->update([
            'status' => 'approved',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'review_notes' => $data['review_notes'] ?? null,
            'issued_usage_id' => $usage->id,
        ]);
        $this->tellMaterialRequester($materialRequest, true);

        return response()->json([
            'success' => true,
            'message' => 'Approved. Material issued to the job.',
        ]);
    }

    public function rejectMaterialRequest(Request $request, ProductionMaterialRequest $materialRequest)
    {
        $this->checkManagerAccess();

        if (! $materialRequest->isPending()) {
            return response()->json(['success' => false, 'message' => 'This request was already reviewed.'], 422);
        }

        $data = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $materialRequest->update([
            'status' => 'rejected',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'review_notes' => $data['review_notes'] ?? 'Rejected by Production Manager.',
        ]);
        $this->tellMaterialRequester($materialRequest, false);

        return response()->json([
            'success' => true,
            'message' => 'Material request rejected.',
        ]);
    }

    private function tellMaterialRequester(ProductionMaterialRequest $request, bool $approved): void
    {
        app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->notifyRequester(
            (int) $request->requested_by, $request->job,
            'Material '.($request->material->name ?? '').' × '.(float) $request->quantity, $approved, $request->review_notes
        ));
    }

    public function approveStageMove(Request $request, ProductionStageApproval $approval)
    {
        return $this->reviewRequest($request, $approval, 'approve');
    }

    public function rejectStageMove(Request $request, ProductionStageApproval $approval)
    {
        return $this->reviewRequest($request, $approval, 'reject');
    }

    private function reviewRequest(Request $request, ProductionStageApproval $approval, string $action)
    {
        $this->checkManagerAccess();
        if (! $approval->isPending()) {
            return response()->json(['success' => false, 'message' => 'This request was already reviewed.'], 422);
        }
        $data = $request->validate(['review_notes' => ['nullable', 'string', 'max:500']]);

        return $this->work($approval->job, fn (ProductionFlow $flow) => $flow->{$action}($approval, $data['review_notes'] ?? null, auth()->id()));
    }

    // ── Task Start / End ──────────────────────────────────────────────────────

    public function taskStart(Request $request, ProductionJob $job)
    {
        $data = $request->validate([
            'ratings'                  => ['nullable', 'array'],
            'ratings.*.rated_user_id'  => ['required_with:ratings', 'integer', 'exists:users,id'],
            'ratings.*.rating'         => ['required_with:ratings', 'integer', 'min:1', 'max:5'],
            'ratings.*.comment'        => ['nullable', 'string', 'max:500'],
        ]);

        return $this->work($job, function (ProductionFlow $flow) use ($job, $data) {
            $flow->startWork($job, auth()->id());
            $rated = $this->saveRatings($flow, $job, $data['ratings'] ?? []);

            return ['success' => true, 'rated' => $rated, 'message' => $rated ? 'Ratings saved. Timer started.' : 'Timer started.'];
        });
    }

    /** Ratings for the work received from the section before. Only the people who worked on this job. */
    private function saveRatings(ProductionFlow $flow, ProductionJob $job, array $ratings): bool
    {
        $before = $job->earlierStages();
        $prevStage = end($before);
        if (! $prevStage || ! $ratings) {
            return false;
        }
        $workers = $flow->workers($job, $prevStage)->pluck('id')->map(fn ($id) => (int) $id)->reject(fn ($id) => $id === (int) auth()->id())->all();
        $saved = false;
        foreach ($ratings as $entry) {
            if (! in_array((int) $entry['rated_user_id'], $workers, true)) {
                continue;
            }
            ProductionEmployeeRating::updateOrCreate(
                ['job_id' => $job->id, 'rated_stage' => $prevStage, 'rated_user_id' => (int) $entry['rated_user_id'], 'is_final' => 0],
                [
                    'rater_stage' => $job->current_stage,
                    'rated_by'    => auth()->id(),
                    'rating'      => (int) $entry['rating'],
                    'comment'     => $entry['comment'] ?? null,
                ]
            );
            $saved = true;
        }

        return $saved;
    }

    /** True while somebody who did the work before has no stars from this section. Asked at the latest when the section ends its work. */
    private function ratingOwed(ProductionFlow $flow, ProductionJob $job): bool
    {
        $before = $job->earlierStages();
        $prevStage = end($before);
        if (! $prevStage || $this->hasFullProductionAccess()) {
            return false;
        }
        $rated = ProductionEmployeeRating::where('job_id', $job->id)->where('rated_stage', $prevStage)->where('is_final', 0)->pluck('rated_user_id')->all();

        return $flow->workers($job, $prevStage)->filter(fn ($user) => (int) $user->id !== (int) auth()->id() && ! in_array($user->id, $rated))->isNotEmpty();
    }

    public function taskEnd(Request $request, ProductionJob $job)
    {
        $data = $request->validate([
            'ratings'                  => ['nullable', 'array'],
            'ratings.*.rated_user_id'  => ['required_with:ratings', 'integer', 'exists:users,id'],
            'ratings.*.rating'         => ['required_with:ratings', 'integer', 'min:1', 'max:5'],
            'ratings.*.comment'        => ['nullable', 'string', 'max:500'],
        ]);

        return $this->work($job, function (ProductionFlow $flow) use ($job, $data) {
            $this->saveRatings($flow, $job, $data['ratings'] ?? []);
            if ($this->ratingOwed($flow, $job)) {
                return ['success' => false, 'rate_first' => true, 'message' => 'Give stars to everybody who did the work before you. Then the work can be ended.'];
            }
            $duration = ProductionJobStage::duration($flow->endWork($job)->task_duration);
            $moveNow = $job->laterStages() && ! $flow->pendingRequest($job);

            return ['success' => true, 'move_now' => $moveNow, 'duration' => $duration, 'message' => 'Task ended. Working time '.$duration.'.'];
        });
    }

    public function searchJobMaterials(Request $request, ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->canRequestMaterials($job)) {
            return response()->json([], 403);
        }

        return $this->searchInventoryMaterialsJson($request);
    }

    public function searchInventoryMaterials(Request $request)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403);
        }

        return $this->searchInventoryMaterialsJson($request);
    }

    private function searchInventoryMaterialsJson(Request $request)
    {
        $q = $request->get('q', '');

        $results = InventoryMaterial::with(['unit', 'category'])
            ->where('name', 'like', "%{$q}%")
            ->orderBy('name')
            ->limit(12)
            ->get()
            ->map(fn ($m) => [
                'id'       => $m->id,
                'name'     => $m->name,
                'category' => $m->category?->name,
                'unit'     => $m->unit?->abbreviation ?? '',
                'price'    => $m->price_per_unit,
                'stock'    => $m->current_stock,
            ]);

        return response()->json($results);
    }

    public function addMaterial(Request $request, ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->canRequestMaterials($job)) {
            return response()->json(['success' => false, 'message' => 'You cannot request materials for this job.'], 403);
        }

        $data = $request->validate([
            'material_id' => ['required', 'integer', 'exists:inventory_materials,id'],
            'quantity'    => ['required', 'numeric', 'min:0.001'],
            'notes'       => ['nullable', 'string', 'max:500'],
        ]);

        $material = InventoryMaterial::with('unit')->findOrFail($data['material_id']);
        $qty = (float) $data['quantity'];

        if (! $material->hasEnoughStock($qty)) {
            return response()->json([
                'success' => false,
                'message' => "Insufficient stock for {$material->name}. Available: {$material->current_stock} ".($material->unit?->abbreviation ?? ''),
            ]);
        }

        // Production Manager can issue immediately; Workshop team must request approval.
        if ($this->isProductionManager()) {
            try {
                $usage = $this->issueMaterialToJob($job, (int) $data['material_id'], $qty, $job->current_stage);
            } catch (\RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()]);
            }

            return response()->json([
                'success' => true,
                'pending' => false,
                'usage'   => [
                    'id'         => $usage->id,
                    'name'       => $material->name,
                    'quantity'   => $usage->quantity,
                    'unit'       => $material->unit?->abbreviation ?? '',
                    'unit_price' => $usage->unit_price,
                    'subtotal'   => round($usage->quantity * $usage->unit_price, 2),
                    'stock_left' => $material->fresh()->current_stock,
                ],
            ]);
        }

        $existing = ProductionMaterialRequest::pending()
            ->where('job_id', $job->id)
            ->where('material_id', $data['material_id'])
            ->where('quantity', $qty)
            ->first();

        if ($existing) {
            return response()->json([
                'success' => false,
                'pending' => true,
                'message' => 'Same material request is already waiting for Production Manager approval.',
            ]);
        }

        ProductionMaterialRequest::create([
            'job_id' => $job->id,
            'material_id' => (int) $data['material_id'],
            'quantity' => $qty,
            'stage' => $job->current_stage,
            'status' => 'pending',
            'requested_by' => auth()->id(),
            'notes' => $data['notes'] ?? null,
        ]);
        $text = 'Material needed: '.$material->name.' × '.$qty.' '.($material->unit?->abbreviation ?? '');
        app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->notifyManagers(
            '📦 *Material request*', $job, $text, auth()->id(), route('production.manager', ['tab' => 'materials'])
        ));

        return response()->json([
            'success' => true,
            'pending' => true,
            'message' => 'Material request sent to Production Manager for approval.',
            'request' => [
                'name' => $material->name,
                'quantity' => $qty,
                'unit' => $material->unit?->abbreviation ?? '',
                'stock' => $material->current_stock,
            ],
        ]);
    }

    public function removeMaterial(ProductionJob $job, ProductionJobMaterial $usage)
    {
        $this->checkAccess();

        if ($usage->job_id !== $job->id) {
            abort(404);
        }

        if (! $this->isProductionManager() || $job->current_stage === 'completed') {
            return response()->json(['success' => false, 'message' => 'You cannot remove materials for this job.'], 403);
        }

        // Restore stock
        $usage->material->increment('current_stock', $usage->quantity);
        $usage->delete();

        return response()->json(['success' => true]);
    }

    // ── Admin detail view ─────────────────────────────────────────────────────

    public function adminDetail(ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Admin access required.');
        }

        $job->load([
            'stageHistory.movedBy',
            'materials.material.unit',
            'materials.addedBy',
            'creator',
            'inquiry.agent',
        ]);

        $stages       = ProductionJob::allStages();
        $totalRate    = $job->stageHistory->sum('stage_rate');
        $materialCost = $job->materials->sum(fn ($m) => $m->quantity * $m->unit_price);
        $grandTotal   = $totalRate + $materialCost;

        $costService = app(ProductionCostService::class);
        $jobRevenue  = $costService->jobRevenue($job);
        $jobProfit   = $grandTotal > 0 || $jobRevenue > 0 ? $jobRevenue - $grandTotal : 0;

        return view('production.detail', compact(
            'job', 'stages', 'totalRate', 'materialCost', 'grandTotal', 'jobRevenue', 'jobProfit'
        ));
    }

    // ── Upload additional files ───────────────────────────────────────────────

    public function uploadFiles(Request $request, ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->canAccessJob($job)) {
            return response()->json(['success' => false, 'message' => 'You are not assigned to this production section.'], 403);
        }

        $request->validate([
            'files.*'       => ['required', 'file', 'max:20480'],
            'file_labels.*' => ['nullable', 'string', 'max:80'],
        ]);

        $this->attachFiles($job, $request->file('files'), $request->input('file_labels', []));

        return response()->json(['success' => true]);
    }

    public function deleteFile(ProductionJobFile $file)
    {
        $this->checkAccess();
        $file->load('job');
        if (! $this->canAccessJob($file->job)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        if (\App\Support\UploadStorage::appExists($file->file_path)) {
            \App\Support\UploadStorage::deleteApp($file->file_path);
        }
        $file->delete();

        return response()->json(['success' => true]);
    }

    public function downloadFile(ProductionJobFile $file)
    {
        $this->checkAccess();
        if (! $this->canViewJob($file->job)) {
            abort(403, 'This job does not go through your section.');
        }

        return \App\Support\UploadStorage::appDownload($file->file_path, $file->original_name);
    }

    // ── Update Google Drive URL ───────────────────────────────────────────────

    public function updateDrive(Request $request, ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->canAccessJob($job)) {
            return response()->json(['success' => false, 'message' => 'You are not assigned to this production section.'], 403);
        }

        $data = $request->validate([
            'google_drive_url' => ['nullable', 'url', 'max:500'],
        ]);

        $job->update(['google_drive_url' => $data['google_drive_url']]);

        return response()->json(['success' => true, 'url' => $job->google_drive_url]);
    }

    // ── Team management (admin) ─────────────────────────────────────────────

    public function team()
    {
        $this->checkAccess();
        $this->checkTeamAdmin();

        $stages         = ProductionJob::allStages();
        $workableStages = ProductionStageEmployee::workableStages();
        $stageEmployees = ProductionStageEmployee::groupedByStage();
        $users          = $this->businessUsers();
        $stageColors    = collect($workableStages)->mapWithKeys(
            fn ($s) => [$s => ProductionJob::stageColor($s)]
        );

        return view('production.team', compact('stages', 'workableStages', 'stageEmployees', 'users', 'stageColors'));
    }

    public function assignTeamMember(Request $request)
    {
        $this->checkAccess();
        $this->checkTeamAdmin();

        $data = $request->validate([
            'stage'            => ['required', 'in:'.implode(',', ProductionStageEmployee::workableStages())],
            'user_id'          => ['required', 'integer', 'exists:users,id'],
            'whatsapp_number'  => ['required', 'string', 'min:9', 'max:20'],
        ]);

        $businessId = request()->session()->get('user.business_id');
        $user = User::where('business_id', $businessId)->user()->findOrFail($data['user_id']);
        $whatsapp = ProductionNotifier::normalizePhone($data['whatsapp_number']);

        if (strlen($whatsapp) < 9) {
            return response()->json(['success' => false, 'message' => 'Enter a valid WhatsApp number.'], 422);
        }

        $assignment = ProductionStageEmployee::updateOrCreate(
            ['stage' => $data['stage'], 'user_id' => $user->id],
            ['whatsapp_number' => $whatsapp, 'assigned_by' => auth()->id()]
        );

        $assignment->load('user');

        // A login is made only for somebody who has none. Others keep their own password.
        $notifier = app(ProductionNotifier::class);
        $newLogin = empty($user->username) || empty($user->password) || ! $user->allow_login;
        $waResult = $newLogin
            ? $notifier->notifyTeamMemberCredentials($assignment, $data['stage'], $notifier->issueLoginCredentials($user, (int) $businessId), $whatsapp)
            : $notifier->notifyTeamMemberAdded($assignment, $data['stage'], $whatsapp);

        return response()->json([
            'success' => true,
            'member'  => [
                'id'               => $assignment->id,
                'user_id'          => $assignment->user_id,
                'name'             => trim($assignment->user->surname . ' ' . $assignment->user->first_name . ' ' . $assignment->user->last_name),
                'email'            => $assignment->user->email,
                'whatsapp_number'  => $assignment->whatsapp_number,
                'is_head'          => (bool) $assignment->is_head,
                'initials'         => $this->userInitials($assignment->user),
            ],
            'new_login'        => $newLogin,
            'whatsapp_sent'    => ! empty($waResult['success']),
            'whatsapp_message' => $waResult['message'] ?? null,
        ]);
    }

    /** Takes somebody out of a section. With open jobs it first asks who gets them. */
    public function removeTeamMember(Request $request, ProductionStageEmployee $assignment)
    {
        $this->checkAccess();
        $this->checkTeamAdmin();
        $data = $request->validate(['confirmed' => ['nullable', 'boolean'], 'to' => ['nullable', 'integer']]);
        $flow = app(ProductionFlow::class);

        $jobs = $flow->jobsOfMember($assignment);
        if ($jobs->isNotEmpty() && empty($data['confirmed'])) {
            return response()->json([
                'success' => false,
                'confirm' => true,
                'jobs' => $jobs->map(fn ($job) => $job->job_number.' '.$job->title)->values(),
                'team' => ProductionStageEmployee::with('user')->where('stage', $assignment->stage)->where('user_id', '!=', $assignment->user_id)->get()
                    ->map(fn ($row) => ['id' => $row->user_id, 'name' => ProductionJobAssignment::userDisplayName($row->user)])->values(),
            ]);
        }
        try {
            $message = $flow->leaveTeam($assignment, isset($data['to']) ? (int) $data['to'] : null, (int) auth()->id());
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'message' => $message]);
    }

    public function setTeamHead(Request $request)
    {
        $this->checkAccess();
        $this->checkTeamAdmin();

        $data = $request->validate([
            'assignment_id' => ['required', 'integer', 'exists:production_stage_employees,id'],
        ]);

        $assignment = ProductionStageEmployee::with('user')->findOrFail($data['assignment_id']);

        ProductionStageEmployee::where('stage', $assignment->stage)->update(['is_head' => false]);
        $assignment->update(['is_head' => true]);

        $user = $assignment->user;

        return response()->json([
            'success' => true,
            'head'    => [
                'id'              => $assignment->id,
                'name'            => trim(($user->surname ?? '') . ' ' . ($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->username ?? ''),
                'whatsapp_number' => $assignment->whatsapp_number,
            ],
        ]);
    }

    private function userInitials(User $user): string
    {
        $parts = array_filter([$user->first_name, $user->last_name]);
        if (empty($parts)) {
            return strtoupper(substr($user->username ?? 'U', 0, 2));
        }

        return strtoupper(collect($parts)->map(fn ($p) => substr($p, 0, 1))->join(''));
    }

    // ── Convert completed job to product ─────────────────────────────────────

    public function convertProductForm(ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can convert jobs to products.');
        }
        if ($job->current_stage !== 'completed') {
            return response()->json(['success' => false, 'message' => 'Only completed jobs can be converted to products.'], 422);
        }

        $businessId = request()->session()->get('user.business_id');
        $job->load(['materials.material', 'stageHistory']);

        if ($job->isConverted()) {
            return response()->json([
                'success'      => true,
                'converted'    => true,
                'product_name' => $job->product?->name,
                'product_url'  => $job->product_id ? $this->productPageUrl($job->product_id) : null,
                'converted_at' => $job->converted_at?->format('d M Y, h:i A'),
                'converted_qty'=> $job->converted_qty,
            ]);
        }

        $locations = BusinessLocation::forDropdown($businessId, false, false, true, false);
        $units     = Unit::forDropdown($businessId, false);

        $materialCost = round($job->total_material_cost, 2);
        $fullCost     = round($job->grand_total, 2);

        return response()->json([
            'success'          => true,
            'converted'        => false,
            'job'              => [
                'id'          => $job->id,
                'job_number'  => $job->job_number,
                'title'       => $job->title,
                'customer'    => $job->customer_name,
                'description' => $job->description,
            ],
            'default_name'              => $job->title,
            'suggested_purchase_price'  => $materialCost,
            'suggested_selling_price'   => $fullCost > 0 ? $fullCost : $materialCost,
            'material_count'            => $job->materials->count(),
            'default_qty'               => 1,
            'locations'        => collect($locations)->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
            'units'            => collect($units)->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
        ]);
    }

    public function searchProductsForConvert(Request $request)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403);
        }

        $term       = $request->get('q', '');
        $locationId = $request->get('location_id');
        $businessId = $request->session()->get('user.business_id');

        $query = Variation::query()
            ->join('products', 'products.id', '=', 'variations.product_id')
            ->leftJoin('variation_location_details as vld', function ($join) use ($locationId) {
                $join->on('vld.variation_id', '=', 'variations.id');
                if ($locationId) {
                    $join->where('vld.location_id', '=', $locationId);
                }
            })
            ->where('products.business_id', $businessId)
            ->where('products.type', 'single')
            ->where('products.is_inactive', 0);

        if ($term) {
            $query->where(function ($q) use ($term) {
                $q->where('products.name', 'like', "%{$term}%")
                  ->orWhere('products.sku', 'like', "%{$term}%")
                  ->orWhere('variations.sub_sku', 'like', "%{$term}%");
            });
        }

        $products = $query
            ->select([
                'products.id as product_id',
                'products.name',
                'products.sku',
                'variations.id as variation_id',
                'variations.default_sell_price',
                'variations.sell_price_inc_tax',
                DB::raw('COALESCE(vld.qty_available, 0) as qty_available'),
            ])
            ->orderBy('products.name')
            ->limit(20)
            ->get();

        return response()->json(['success' => true, 'products' => $products]);
    }

    public function convertToProduct(Request $request, ProductionJob $job)
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can convert jobs to products.');
        }
        if ($job->current_stage !== 'completed') {
            return response()->json(['success' => false, 'message' => 'Only completed jobs can be converted.'], 422);
        }
        if ($job->isConverted()) {
            return response()->json(['success' => false, 'message' => 'This job was already converted to a product.'], 422);
        }

        $data = $request->validate([
            'mode'           => ['required', 'in:existing,new'],
            'location_id'    => ['required', 'integer'],
            'quantity'       => ['required', 'numeric', 'min:0.01'],
            'product_id'     => ['required_if:mode,existing', 'nullable', 'integer'],
            'variation_id'   => ['required_if:mode,existing', 'nullable', 'integer'],
            'name'           => ['required_if:mode,new', 'nullable', 'string', 'max:191'],
            'unit_id'        => ['required_if:mode,new', 'nullable', 'integer'],
            'purchase_price' => ['required_if:mode,new', 'nullable', 'numeric', 'min:0'],
            'selling_price'  => ['required_if:mode,new', 'nullable', 'numeric', 'min:0'],
            'profit_percent' => ['nullable', 'numeric', 'min:0'],
        ]);

        $businessId   = $request->session()->get('user.business_id');
        $productUtil  = app(ProductUtil::class);
        $qty          = (float) $data['quantity'];
        $locationId   = (int) $data['location_id'];

        try {
            DB::beginTransaction();

            if ($data['mode'] === 'new') {
                $purchasePrice = (float) $data['purchase_price'];
                $sellingPrice  = (float) $data['selling_price'];
                $profitPercent = isset($data['profit_percent'])
                    ? (float) $data['profit_percent']
                    : ($purchasePrice > 0 ? round((($sellingPrice - $purchasePrice) / $purchasePrice) * 100, 2) : 0);

                $product = Product::create([
                    'name'         => $data['name'],
                    'business_id'  => $businessId,
                    'created_by'   => auth()->id(),
                    'unit_id'      => (int) $data['unit_id'],
                    'type'         => 'single',
                    'enable_stock' => 1,
                    'sku'          => ' ',
                    'barcode_type' => 'C128',
                    'tax_type'     => 'exclusive',
                    'product_description' => $job->description,
                ]);

                $product->sku = $productUtil->generateProductSku($product->id);
                $product->save();

                $productUtil->createSingleProductVariation(
                    $product->id,
                    $product->sku,
                    $purchasePrice,
                    $purchasePrice,
                    $profitPercent,
                    $sellingPrice,
                    $sellingPrice
                );

                $variation = Variation::where('product_id', $product->id)->firstOrFail();
                $productId = $product->id;
                $variationId = $variation->id;
            } else {
                $product = Product::where('business_id', $businessId)->findOrFail((int) $data['product_id']);
                $variation = Variation::where('product_id', $product->id)
                    ->where('id', (int) $data['variation_id'])
                    ->firstOrFail();
                $productId = $product->id;
                $variationId = $variation->id;

                if ($product->enable_stock != 1) {
                    $product->update(['enable_stock' => 1]);
                }
            }

            $existingLocations = $product->product_locations()->pluck('product_locations.location_id')->toArray();
            if (! in_array($locationId, $existingLocations, true)) {
                $existingLocations[] = $locationId;
                $product->product_locations()->sync($existingLocations);
            }

            $unitCost = $data['mode'] === 'new'
                ? (float) $data['purchase_price']
                : (float) ($variation->default_purchase_price ?? 0);

            $this->recordProductionStockTransaction(
                $job,
                $businessId,
                $locationId,
                $productId,
                $variationId,
                $qty,
                $unitCost,
                $productUtil,
                true
            );

            $job->update([
                'product_id'    => $productId,
                'variation_id'  => $variationId,
                'converted_qty' => $qty,
                'converted_at'  => now(),
                'converted_by'  => auth()->id(),
            ]);

            DB::commit();

            return response()->json([
                'success'      => true,
                'message'      => $data['mode'] === 'new'
                    ? 'New product created and stock added successfully.'
                    : 'Stock added to existing product successfully.',
                'product_name' => $product->fresh()->name,
                'product_url'  => $this->productPageUrl($productId),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Production convert to product failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Conversion failed. Please try again.'], 500);
        }
    }

    // ── Helper ───────────────────────────────────────────────────────────────

    private function productPageUrl(int $productId): string
    {
        return route('products.index', ['view_product' => $productId]);
    }

    private function recordProductionStockTransaction(
        ProductionJob $job,
        int $businessId,
        int $locationId,
        int $productId,
        int $variationId,
        float $qty,
        float $unitCost,
        ProductUtil $productUtil,
        bool $updateStock = true
    ): Transaction {
        $variation = Variation::findOrFail($variationId);
        $purchasePrice = $unitCost > 0 ? $unitCost : (float) ($variation->default_purchase_price ?? 0);
        $purchasePriceIncTax = $purchasePrice > 0 ? $purchasePrice : (float) ($variation->dpp_inc_tax ?? 0);
        if ($purchasePriceIncTax <= 0) {
            $purchasePriceIncTax = $purchasePrice;
        }

        $total = $purchasePriceIncTax * $qty;
        $notes = $job->title;
        if ($job->customer_name) {
            $notes .= ' | Customer: ' . $job->customer_name;
        }

        $transaction = Transaction::create([
            'type'               => 'production_purchase',
            'status'             => 'received',
            'business_id'        => $businessId,
            'transaction_date'   => now(),
            'location_id'        => $locationId,
            'ref_no'             => $job->job_number,
            'additional_notes'   => $notes,
            'total_before_tax'   => $total,
            'final_total'        => $total,
            'payment_status'     => 'paid',
            'created_by'         => auth()->id(),
            'production_job_id'  => $job->id,
        ]);

        $purchaseLine = new PurchaseLine();
        $purchaseLine->product_id = $productId;
        $purchaseLine->variation_id = $variationId;
        $purchaseLine->quantity = $qty;
        $purchaseLine->pp_without_discount = $purchasePrice;
        $purchaseLine->purchase_price = $purchasePrice;
        $purchaseLine->purchase_price_inc_tax = $purchasePriceIncTax;
        $purchaseLine->item_tax = max(0, $purchasePriceIncTax - $purchasePrice);
        $transaction->purchase_lines()->save($purchaseLine);

        if ($updateStock) {
            $productUtil->updateProductQuantity($locationId, $productId, $variationId, $qty, 0, null, false);
        }

        return $transaction;
    }

    private function attachFiles(ProductionJob $job, array $files, array $labels): void
    {
        $dir = 'production/' . $job->id;

        foreach ($files as $idx => $file) {
            if (! $file || ! $file->isValid()) continue;

            $ext   = strtolower($file->getClientOriginalExtension());
            $fname = 'file_' . uniqid() . '.' . $ext;
            \App\Support\UploadStorage::putAppFileAs($dir, $file, $fname);

            ProductionJobFile::create([
                'job_id'        => $job->id,
                'original_name' => $file->getClientOriginalName(),
                'file_path'     => $dir . '/' . $fname,
                'mime_type'     => $file->getClientMimeType(),
                'file_size'     => $file->getSize(),
                'label'         => $labels[$idx] ?? null,
                'uploaded_by'   => auth()->id(),
            ]);
        }
    }

    // ── Static helper: auto-create job from inquiry ───────────────────────────

    public static function createFromInquiry(WhatsappChatAssignment $inquiry, ?string $googleDriveUrl = null): ProductionJob
    {
        $job = ProductionJob::create([
            'job_number'       => ProductionJob::generateJobNumber(),
            'inquiry_id'       => $inquiry->id,
            'customer_name'    => $inquiry->customer_name ?: $inquiry->phone_number,
            'customer_phone'   => $inquiry->phone_number,
            'title'            => ($inquiry->inquiry_category ?? 'Print Job') . ' — ' . ($inquiry->customer_name ?: $inquiry->phone_number),
            'description'      => $inquiry->inquiry_notes,
            'google_drive_url' => $googleDriveUrl,
            'current_stage'    => 'design',
            'priority'         => 'normal',
            'created_by'       => auth()->id(),
        ]);

        ProductionJobStage::create([
            'job_id'     => $job->id,
            'stage'      => 'design',
            'notes'      => 'Auto-created from WhatsApp Inquiry #' . $inquiry->id . ' — status set to Sent to Production.',
            'moved_by'   => auth()->id(),
            'started_at' => now(),
        ]);

        $flow = app(ProductionFlow::class);
        $flow->autoLinkJob($job, (int) session('user.business_id'));
        $flow->later(fn () => app(ProductionNotifier::class)->notifyStageTeam('design', $job->fresh()));

        return $job;
    }
}
