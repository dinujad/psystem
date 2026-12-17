<?php

namespace App\Http\Controllers;

use App\EmployeeTodoRepeat;
use App\EmployeeWeeklyPlanItem;
use App\HelpRequest;
use App\Http\Controllers\Concerns\ProductionAccess;
use App\ProductionMachine;
use App\Services\HelpRequests;
use App\Services\WorkBreaks;
use App\Services\WorkHandovers;
use App\Services\WorkLeftovers;
use App\Services\WorkTimes;
use App\User;
use App\WorkBreak;
use App\WorkHandover;
use App\WorkLeftover;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Breaks, giving work to somebody else, correcting timers, proof photos and repeating to-dos. */
class WorkController extends Controller
{
    use ProductionAccess;

    // ── Breaks ───────────────────────────────────────────────────────────────

    public function startBreak(Request $request)
    {
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(WorkBreak::KINDS))]]);

        return $this->answer(function () use ($data) {
            app(WorkBreaks::class)->start((int) auth()->id(), $this->businessId(), $data['kind']);

            return ['success' => true, 'message' => 'Break started. Your timers are paused.'];
        });
    }

    public function endBreak()
    {
        $goOn = app(WorkBreaks::class)->finish((int) auth()->id(), true);

        return response()->json(['success' => true, 'message' => 'Break ended.'.($goOn ? ' Going on with '.implode(', ', $goOn).'.' : '')]);
    }

    /** Once a minute from every open page: still here, and was the mouse or the keyboard used. */
    public function ping(Request $request)
    {
        app(\App\Services\SystemActivity::class)->ping((int) auth()->id(), $this->businessId(), $request->boolean('active'));

        return response()->json(['success' => true]);
    }

    // ── Giving work to somebody else ─────────────────────────────────────────

    public function handoverOptions(Request $request)
    {
        $userId = $this->person($request->get('user'));

        return response()->json(['name' => \App\Services\EmployeeTodoNotifier::name($userId), 'work' => $this->handovers()->options($userId)]);
    }

    public function handover(Request $request)
    {
        $data = $request->validate([
            'user' => ['nullable', 'integer'],
            'work' => ['required', 'string', 'max:80'],
            'to' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], ['work.required' => 'Choose the work.', 'to.required' => 'Choose who takes it over.', 'reason.required' => 'Write the reason.', 'reason.min' => 'Write the reason.']);
        $userId = $this->person($data['user'] ?? null);

        return $this->answer(fn () => $this->handovers()->give($data['work'], $userId, (int) $data['to'], trim($data['reason']), (int) auth()->id(), $this->isMonitor()));
    }

    public function answerHandover(Request $request, WorkHandover $handover)
    {
        $this->checkMonitor();
        abort_unless((int) $handover->business_id === $this->businessId(), 404);
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->answer(fn () => $data['approve']
            ? $this->handovers()->approve($handover, (int) auth()->id())
            : $this->handovers()->reject($handover, $data['note'] ?? null, (int) auth()->id()));
    }

    /** Staff see their own work. Admin and the Production Manager may choose anybody. */
    private function person($userId): int
    {
        $userId = (int) ($userId ?: auth()->id());
        if ($userId !== (int) auth()->id()) {
            $this->checkMonitor();
            abort_unless(User::where('id', $userId)->where('business_id', $this->businessId())->exists(), 404);
        }

        return $userId;
    }

    // ── Correcting timers ────────────────────────────────────────────────────

    public function fixTime(Request $request, string $kind, int $id)
    {
        $this->checkMonitor();
        $data = $request->validate([
            'start' => ['required_without:remove', 'nullable', 'date'],
            'end' => ['nullable', 'date'],
            'remove' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], ['reason.required' => 'Write why the time is corrected.', 'reason.min' => 'Write why the time is corrected.', 'start.required_without' => 'Enter when the work started.']);
        $remove = ! empty($data['remove']);

        return $this->answer(fn () => app(WorkTimes::class)->fix(
            $this->businessId(), $kind, $id, $remove ? null : $data['start'], $remove ? null : ($data['end'] ?? null), trim($data['reason']), (int) auth()->id()
        ));
    }

    // ── To-dos ───────────────────────────────────────────────────────────────

    /** The photo of the finished work, for the employee and the managers. */
    public function proof(EmployeeWeeklyPlanItem $item)
    {
        abort_unless($item->plan && (int) $item->plan->business_id === $this->businessId() && $item->proof_file, 404);
        if ((int) $item->plan->employee_id !== (int) auth()->id() && ! auth()->user()->can('employee_todos.manage')) {
            $this->checkMonitor();
        }
        abort_unless(Storage::disk('local')->exists($item->proof_file), 404);

        return Storage::disk('local')->response($item->proof_file);
    }

    public function stopRepeat(EmployeeTodoRepeat $repeat)
    {
        if (! $this->isMonitor() && ! auth()->user()->can('employee_todos.manage')) {
            abort(403);
        }
        abort_unless((int) $repeat->business_id === $this->businessId(), 404);
        $repeat->delete();

        return response()->json(['success' => true, 'message' => 'It does not come back next week. The to-dos already in the plan stay.']);
    }

    // ── My day ───────────────────────────────────────────────────────────────

    /** Everything of today for the person: time, jobs, to-dos, OT, work left yesterday and the help button. */
    public function myDay()
    {
        $userId = (int) auth()->id();
        $performance = new \App\Services\ProductionPerformance($this->businessId());
        $live = $performance->live()['rows'][$userId] ?? null;
        $ot = $live ? (new \App\Services\Overtime())->liveMinutes([$userId => $live])[$userId] ?? null : null;
        $week = $performance->ranking(\App\EmployeeWeeklyPlan::normalizeWeekStart(), today());

        return view('work.my_day', [
            'live' => $live, 'ot' => $ot, 'me' => $week[$userId] ?? null, 'ranked' => count(array_filter($week, fn ($r) => $r['rank'])),
            'help' => \App\HelpRequest::where('user_id', $userId)->where('created_at', '>=', today())->orderByDesc('id')->get(),
        ]);
    }

    // ── Going home with work not finished ────────────────────────────────────

    /** Asked before Out: the work that is not finished. Empty when there is nothing to ask. */
    public function leaving(Request $request)
    {
        $userId = $this->person($request->get('user'));
        if (! WorkLeftovers::ready()) {
            return response()->json(['work' => []]);
        }

        return response()->json(['work' => (new WorkLeftovers($this->businessId()))->question($userId), 'choices' => array_slice(\App\WorkLeftover::CHOICES, 0, 3)]);
    }

    public function saveLeaving(Request $request)
    {
        $data = $request->validate(['user' => ['nullable', 'integer'], 'answers' => ['required', 'array']]);
        $userId = $this->person($data['user'] ?? null);

        return $this->answer(fn () => (new WorkLeftovers($this->businessId()))->answer($userId, $data['answers']));
    }

    public function goOn(WorkLeftover $leftover)
    {
        abort_unless((int) $leftover->business_id === $this->businessId(), 404);

        return $this->answer(fn () => (new WorkLeftovers($this->businessId()))->goOn($leftover, (int) auth()->id()));
    }

    public function decideLeftover(Request $request, WorkLeftover $leftover)
    {
        $this->checkMonitor();
        abort_unless((int) $leftover->business_id === $this->businessId(), 404);
        $data = $request->validate([
            'action' => ['required', Rule::in(['reassign', 'extend', 'keep'])], 'to' => ['nullable', 'integer'],
            'date' => ['nullable', 'date'], 'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->answer(fn () => (new WorkLeftovers($this->businessId()))->decide($leftover, $data['action'], $data, (int) auth()->id()));
    }

    // ── Help ─────────────────────────────────────────────────────────────────

    public function helpOptions()
    {
        return response()->json((new HelpRequests($this->businessId()))->options((int) auth()->id()));
    }

    public function askHelp(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(HelpRequest::KINDS))], 'job_id' => ['nullable', 'integer'],
            'machine_id' => ['nullable', 'integer'], 'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->answer(fn () => (new HelpRequests($this->businessId()))->ask((int) auth()->id(), $data['kind'], $data['job_id'] ?? null, $data['machine_id'] ?? null, isset($data['note']) ? trim($data['note']) : null));
    }

    public function answerHelp(Request $request, HelpRequest $help)
    {
        $this->checkMonitor();
        abort_unless((int) $help->business_id === $this->businessId(), 404);
        $data = $request->validate(['answer' => ['nullable', 'string', 'max:500']]);

        return $this->answer(fn () => (new HelpRequests($this->businessId()))->answer($help, $data['answer'] ?? null, (int) auth()->id()));
    }

    public function helpSorted(HelpRequest $help)
    {
        abort_unless((int) $help->business_id === $this->businessId(), 404);

        return $this->answer(fn () => (new HelpRequests($this->businessId()))->sorted($help, (int) auth()->id()));
    }

    // ── OT, skills, machines ─────────────────────────────────────────────────

    public function decideOt(Request $request)
    {
        $this->checkMonitor();
        $data = $request->validate([
            'user' => ['required', 'integer'], 'day' => ['required', 'date_format:Y-m-d'], 'approve' => ['required', 'boolean'],
            'hours' => ['nullable', 'numeric', 'min:0', 'max:24'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        abort_unless(User::where('id', $data['user'])->where('business_id', $this->businessId())->exists(), 404);

        return $this->answer(function () use ($data) {
            $minutes = isset($data['hours']) && $data['hours'] !== '' ? (int) round($data['hours'] * 60) : null;
            (new \App\Services\Overtime())->decide($this->businessId(), (int) $data['user'], $data['day'], (bool) $data['approve'], $minutes, $data['note'] ?? null, (int) auth()->id());

            return ['success' => true, 'message' => $data['approve'] ? 'OT approved.' : 'OT rejected.'];
        });
    }

    public function setSkill(Request $request)
    {
        $this->checkMonitor();
        $data = $request->validate(['user' => ['required', 'integer'], 'skill' => ['required', 'string', 'max:100'], 'level' => ['required', 'integer', 'min:0', 'max:3']]);
        abort_unless(User::where('id', $data['user'])->where('business_id', $this->businessId())->exists(), 404);

        return $this->answer(function () use ($data) {
            (new \App\Services\WorkPlanner($this->businessId()))->setSkill((int) $data['user'], $data['skill'], (int) $data['level']);

            return ['success' => true, 'message' => 'Saved.'];
        });
    }

    public function saveMachine(Request $request)
    {
        $this->checkMonitor();
        $data = $request->validate([
            'id' => ['nullable', 'integer'], 'name' => ['required', 'string', 'max:150'], 'stage' => ['nullable', Rule::in(\App\ProductionStageEmployee::workableStages())],
            'service_days' => ['nullable', 'integer', 'min:1', 'max:3650'], 'last_service' => ['nullable', 'date'], 'active' => ['nullable', 'boolean'],
        ], ['name.required' => 'Write the name of the machine.']);
        $machine = ! empty($data['id']) ? ProductionMachine::where('business_id', $this->businessId())->findOrFail($data['id']) : new ProductionMachine(['business_id' => $this->businessId()]);
        $machine->fill([
            'name' => trim($data['name']), 'stage' => $data['stage'] ?? null, 'service_days' => $data['service_days'] ?? null,
            'last_service' => $data['last_service'] ?? null, 'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
        ])->save();

        return response()->json(['success' => true, 'message' => 'Machine saved.']);
    }

    public function machineDown(Request $request, ProductionMachine $machine)
    {
        $this->checkMonitor();
        abort_unless((int) $machine->business_id === $this->businessId(), 404);
        $data = $request->validate(['kind' => ['required', Rule::in(['broken', 'service'])], 'reason' => ['nullable', 'string', 'max:500']]);

        return $this->answer(function () use ($machine, $data) {
            (new HelpRequests($this->businessId()))->machineDown($machine, $data['kind'], $data['reason'] ?? null, (int) auth()->id());

            return ['success' => true, 'message' => $machine->name.' marked '.($data['kind'] === 'service' ? 'in service.' : 'broken.')];
        });
    }

    public function machineUp(Request $request, ProductionMachine $machine)
    {
        $this->checkMonitor();
        abort_unless((int) $machine->business_id === $this->businessId(), 404);
        $data = $request->validate(['cost' => ['nullable', 'numeric', 'min:0'], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->answer(function () use ($machine, $data) {
            (new HelpRequests($this->businessId()))->machineUp($machine, (float) ($data['cost'] ?? 0), $data['note'] ?? null, (int) auth()->id());

            return ['success' => true, 'message' => $machine->name.' works again.'];
        });
    }

    // ── Shared ───────────────────────────────────────────────────────────────

    private function businessId(): int
    {
        return (int) session('user.business_id');
    }

    private function handovers(): WorkHandovers
    {
        return new WorkHandovers($this->businessId());
    }

    private function answer(callable $action)
    {
        try {
            return response()->json($action());
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
