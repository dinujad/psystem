<?php

namespace App\Http\Controllers;

use App\EmployeeTodoRepeat;
use App\EmployeeWeeklyPlanItem;
use App\Http\Controllers\Concerns\ProductionAccess;
use App\Services\WorkBreaks;
use App\Services\WorkHandovers;
use App\Services\WorkTimes;
use App\User;
use App\WorkBreak;
use App\WorkHandover;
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
