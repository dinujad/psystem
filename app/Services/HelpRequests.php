<?php

namespace App\Services;

use App\EmployeeTodoSession;
use App\EmployeeWeeklyPlanItem;
use App\HelpRequest;
use App\ProductionJob;
use App\ProductionMachine;
use App\ProductionMachineDown;
use App\ProductionWorkSession;
use Illuminate\Support\Facades\DB;

/**
 * "I need help", "Material is over", "The machine broke down": the managers are told at once and the
 * timers of the person stop, so waiting time does not count as work. A broken machine is marked down.
 */
class HelpRequests
{
    private int $businessId;

    public function __construct(int $businessId)
    {
        $this->businessId = $businessId;
    }

    /** What the person can ask about: the jobs they are on and the machines of their sections. */
    public function options(int $userId): array
    {
        $jobs = ProductionJob::whereIn('id', ProductionWorkSession::where('user_id', $userId)->whereNull('ended_at')->select('job_id'))->get()
            ->map(fn ($j) => ['id' => (int) $j->id, 'name' => $j->job_number.' '.$j->title])->values()->all();
        $machines = ProductionMachine::where('business_id', $this->businessId)->where('active', 1)->orderBy('name')->get()
            ->map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->name])->values()->all();

        return ['kinds' => HelpRequest::KINDS, 'jobs' => $jobs, 'machines' => $machines, 'open' => HelpRequest::where('user_id', $userId)->where('status', 'open')->count()];
    }

    public function ask(int $userId, string $kind, ?int $jobId, ?int $machineId, ?string $note): array
    {
        if (! isset(HelpRequest::KINDS[$kind])) {
            throw new \RuntimeException('Choose what you need.');
        }
        if ($kind === 'machine' && ! $machineId && ! $note) {
            throw new \RuntimeException('Choose the machine, or write which one.');
        }
        if (HelpRequest::where('user_id', $userId)->where('kind', $kind)->where('status', 'open')->where('created_at', '>=', now()->subMinutes(10))->exists()) {
            throw new \RuntimeException('You asked a few minutes ago. The manager is told already.');
        }
        $machine = $machineId ? ProductionMachine::where('business_id', $this->businessId)->find($machineId) : null;
        $job = $jobId ? ProductionJob::find($jobId) : null;

        $request = DB::transaction(function () use ($userId, $kind, $job, $machine, $note) {
            // Waiting is not work: the timers stop and the request remembers them.
            $paused = ['jobs' => [], 'todos' => []];
            foreach (ProductionWorkSession::where('user_id', $userId)->whereNull('ended_at')->get() as $session) {
                ProductionFlow::closeTimer($session);
                $paused['jobs'][] = (int) $session->job_id;
            }
            foreach (EmployeeTodoSession::where('user_id', $userId)->whereNull('ended_at')->get() as $session) {
                ProductionFlow::closeTimer($session);
                EmployeeWeeklyPlanItem::where('id', $session->item_id)->where('is_completed', 0)->update(['status' => 'paused']);
                $paused['todos'][] = (int) $session->item_id;
            }
            if ($machine && ! $machine->openDown) {
                ProductionMachineDown::create(['machine_id' => $machine->id, 'kind' => 'broken', 'started_at' => now(), 'reason' => $note ?: 'Reported by staff', 'by' => $userId]);
            }

            return HelpRequest::create([
                'business_id' => $this->businessId, 'user_id' => $userId, 'kind' => $kind, 'job_id' => $job->id ?? null, 'machine_id' => $machine->id ?? null,
                'note' => $note ? mb_substr($note, 0, 500) : null, 'paused' => $paused, 'status' => 'open',
            ]);
        });
        if ($job) {
            app(ProductionFlow::class)->log($job, HelpRequest::KINDS[$kind].($machine ? ': '.$machine->name : '').($note ? '. '.$note : ''), $userId);
        }
        $text = implode("\n", array_filter([
            ['help' => '🙋', 'material' => '📦', 'machine' => '🛠'][$kind].' *'.HelpRequest::KINDS[$kind].'*',
            '', '*From:* '.EmployeeTodoNotifier::name($userId),
            $job ? '*Job:* '.$job->job_number.' '.$job->title : null,
            $machine ? '*Machine:* '.$machine->name : null,
            $note ? '*Note:* '.$note : null,
            '', 'The timers are stopped until it is answered.', route('production.performance'),
        ], fn ($line) => $line !== null));
        app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->tellManagers($text));

        return ['success' => true, 'message' => 'The manager is told. Your timers are paused until somebody answers.', 'id' => $request->id];
    }

    /** The manager answers. The person is told and their timers go on. */
    public function answer(HelpRequest $request, ?string $answer, int $managerId): array
    {
        if ($request->status !== 'open') {
            throw new \RuntimeException('This was answered already.');
        }
        $request->update(['status' => 'done', 'handled_by' => $managerId, 'handled_at' => now(), 'answer' => $answer ? mb_substr($answer, 0, 500) : null]);
        $names = $this->goOn($request);
        $text = '✅ *'.HelpRequest::KINDS[$request->kind].'*: answered by '.EmployeeTodoNotifier::name($managerId).($answer ? "\n".$answer : '')
            .($names ? "\nTimers on again: ".implode(', ', $names) : '');
        app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->tellPerson((int) $request->user_id, $text));

        return ['success' => true, 'message' => 'Answered. '.EmployeeTodoNotifier::name((int) $request->user_id).' is told.'];
    }

    /** The person says it is sorted. */
    public function sorted(HelpRequest $request, int $userId): array
    {
        if ((int) $request->user_id !== $userId || $request->status !== 'open') {
            throw new \RuntimeException('This is not open any more.');
        }
        $request->update(['status' => 'done', 'handled_by' => $userId, 'handled_at' => now(), 'answer' => 'Sorted by the person']);
        $names = $this->goOn($request);

        return ['success' => true, 'message' => 'Good.'.($names ? ' Timers on again: '.implode(', ', $names).'.' : '')];
    }

    private function goOn(HelpRequest $request): array
    {
        $userId = (int) $request->user_id;
        if (WorkBreaks::current($userId) || (int) $request->created_at->format('Ymd') !== (int) now()->format('Ymd')) {
            return [];
        }
        $names = [];
        foreach ($request->paused['jobs'] ?? [] as $id) {
            $job = ProductionJob::find($id);
            try {
                if ($job && app(ProductionFlow::class)->mayGoOn($job, $userId)) {
                    app(ProductionFlow::class)->startWork($job, $userId);
                    $names[] = $job->job_number;
                }
            } catch (\RuntimeException $e) {
                // moved or finished meanwhile
            }
        }
        foreach ($request->paused['todos'] ?? [] as $id) {
            $item = EmployeeWeeklyPlanItem::find($id);
            if ($item && ! $item->is_completed && ! empty(app(EmployeeTodoPerformance::class)->start($item)['success'])) {
                $names[] = $item->title;
            }
        }

        return $names;
    }

    public function open()
    {
        return HelpRequest::with(['user', 'job', 'machine'])->where('business_id', $this->businessId)->where('status', 'open')->orderBy('id')->get();
    }

    // ── Machines ─────────────────────────────────────────────────────────────

    public function machineDown(ProductionMachine $machine, string $kind, ?string $reason, int $by): void
    {
        if ($machine->openDown) {
            throw new \RuntimeException($machine->name.' is marked down already.');
        }
        ProductionMachineDown::create(['machine_id' => $machine->id, 'kind' => $kind === 'service' ? 'service' : 'broken', 'started_at' => now(), 'reason' => $reason, 'by' => $by]);
    }

    public function machineUp(ProductionMachine $machine, float $cost, ?string $note, int $by): void
    {
        $down = $machine->openDown;
        if (! $down) {
            throw new \RuntimeException($machine->name.' is working already.');
        }
        $down->update(['ended_at' => now(), 'ended_by' => $by, 'cost' => $cost, 'reason' => trim(($down->reason ? $down->reason.'. ' : '').($note ?: '')) ?: null]);
        if ($down->kind === 'service') {
            $machine->update(['last_service' => now()->toDateString()]);
        }
        // Help requests about this machine are sorted with it.
        foreach (\App\HelpRequest::where('machine_id', $machine->id)->where('status', 'open')->get() as $request) {
            $this->answer($request, $machine->name.' works again.', $by);
        }
    }

    /** Each machine with the time it was down and the jobs that were waiting in its section meanwhile. */
    public function machineReport(string $from, string $to): array
    {
        $start = strtotime($from.' 00:00:00');
        $end = min(now()->getTimestamp(), strtotime($to.' 23:59:59'));
        $out = [];
        foreach (ProductionMachine::with('downs')->where('business_id', $this->businessId)->orderByDesc('active')->orderBy('name')->get() as $machine) {
            $downs = $machine->downs->filter(fn ($d) => $d->started_at->getTimestamp() <= $end && (! $d->ended_at || $d->ended_at->getTimestamp() >= $start));
            $minutes = $downs->sum(fn ($d) => $d->minutes($start, $end));
            $waiting = [];
            foreach ($downs as $d) {
                if ($machine->stage) {
                    $s = $d->started_at->toDateTimeString();
                    $e = ($d->ended_at ?: now())->toDateTimeString();
                    foreach (DB::table('production_job_stages as st')->join('production_jobs as j', 'j.id', '=', 'st.job_id')
                        ->where('st.stage', $machine->stage)->where('st.started_at', '<', $e)->where(fn ($q) => $q->whereNull('st.completed_at')->orWhere('st.completed_at', '>', $s))
                        ->pluck('j.job_number') as $number) {
                        $waiting[$number] = true;
                    }
                }
            }
            $next = $machine->nextService();
            $out[] = [
                'machine' => $machine, 'down' => $machine->openDown, 'minutes' => $minutes, 'times' => $downs->count(), 'cost' => (float) $downs->sum('cost'),
                'downs' => $downs->values(), 'jobs' => array_keys($waiting), 'next' => $next, 'service_due' => $next && $next <= now()->toDateString(),
            ];
        }

        return $out;
    }
}
