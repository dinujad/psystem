<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ProductionAccess;
use App\ProductionJob;
use App\ProductionJobItem;
use App\ProductionJobStage;
use App\ProductionJobTask;
use App\ProductionMaterialRequest;
use App\ProductionStageApproval;
use App\ProductionStageEmployee;
use App\ProductionWorkSession;
use App\Services\ProductionFlow;
use App\Services\ProductionNotifier;
use App\Transaction;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Buttons on a production job: pause, send back, hold, cancel, tasks, items, invoice. */
class ProductionWorkflowController extends Controller
{
    use ProductionAccess;

    private ProductionFlow $flow;

    public function __construct(ProductionFlow $flow)
    {
        $this->flow = $flow;
    }

    public function pause(ProductionJob $job)
    {
        // Everybody may stop their own timer, also on a job that was given to others.
        if (ProductionWorkSession::where('job_id', $job->id)->where('user_id', auth()->id())->whereNull('ended_at')->exists()) {
            $this->flow->pauseWork($job, auth()->id());

            return response()->json(['success' => true, 'message' => 'Paused. Press Continue when you start again.']);
        }

        return $this->act($job, function () use ($job) {
            $this->flow->pauseWork($job, auth()->id());

            return ['success' => true, 'message' => 'Paused. Press Continue when you start again.'];
        });
    }

    public function sendBack(Request $request, ProductionJob $job)
    {
        $data = $request->validate([
            'to' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:500'],
            'fault_stage' => ['nullable', Rule::in(array_merge(ProductionStageEmployee::workableStages(), ['customer', 'material']))],
            'fault_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'loss_amount' => ['nullable', 'numeric', 'min:0'],
        ], ['reason.required' => 'Write what is wrong.']);

        return $this->act($job, fn () => $this->flow->requestReturn(
            $job, $data['to'], collect($data)->except('to')->all(), auth()->id(), $this->isProductionManager()
        ));
    }

    /** A finished job opened again, for example after a complaint. */
    public function reopen(Request $request, ProductionJob $job)
    {
        $this->checkMonitor();
        $data = $request->validate([
            'to' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:500'],
            'fault_stage' => ['nullable', Rule::in(array_merge(ProductionStageEmployee::workableStages(), ['customer', 'material']))],
            'fault_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'loss_amount' => ['nullable', 'numeric', 'min:0'],
        ], ['reason.required' => 'Write what is wrong.']);

        return $this->act($job, fn () => $this->flow->reopen($job, $data['to'], collect($data)->except('to')->all(), auth()->id()));
    }

    public function hold(Request $request, ProductionJob $job)
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(ProductionFlow::HOLD_REASONS))],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->act($job, fn () => $this->flow->hold($job, $data['reason'], $data['note'] ?? null, auth()->id()));
    }

    public function resume(ProductionJob $job)
    {
        return $this->act($job, fn () => $this->flow->resume($job, auth()->id()));
    }

    public function cancel(Request $request, ProductionJob $job)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Write why the job is cancelled.']);

        return $this->act($job, fn () => $this->flow->requestCancel($job, $data['reason'], auth()->id(), $this->isProductionManager()));
    }

    public function restore(ProductionJob $job)
    {
        $this->checkManagerAccess();

        return $this->act($job, fn () => $this->flow->restore($job, auth()->id()));
    }

    /** Part of a material used on the job was spoilt. The stock stays as it is: it was used. */
    public function materialWaste(Request $request, ProductionJob $job, \App\ProductionJobMaterial $usage)
    {
        abort_unless((int) $usage->job_id === (int) $job->id, 404);
        $data = $request->validate(['waste_quantity' => ['required', 'numeric', 'min:0'], 'waste_reason' => ['nullable', 'string', 'max:300']],
            ['waste_quantity.required' => 'Enter how much was wasted.']);
        if ($job->current_stage === 'completed' && ! $this->isProductionManager()) {
            return response()->json(['success' => false, 'message' => 'Only the Production Manager can change a finished job.'], 403);
        }
        if (! $this->isProductionManager() && ! $this->canAccessJob($job)) {
            return response()->json(['success' => false, 'message' => 'This job is not in your section now.'], 403);
        }
        $qty = (float) $data['waste_quantity'];
        if ($qty > (float) $usage->quantity) {
            return response()->json(['success' => false, 'message' => 'Waste cannot be more than the '.(float) $usage->quantity.' used.']);
        }
        if ($qty > 0 && mb_strlen(trim((string) ($data['waste_reason'] ?? ''))) < 3) {
            return response()->json(['success' => false, 'message' => 'Write why it was wasted.']);
        }
        $usage->forceFill(['waste_quantity' => $qty, 'waste_reason' => $qty > 0 ? trim($data['waste_reason']) : null])->save();
        $name = $usage->material->name ?? 'Material';
        app(ProductionFlow::class)->log($job, $qty > 0 ? 'Wasted '.$qty.' of '.$name.': '.trim($data['waste_reason']) : 'Waste of '.$name.' cleared.', (int) auth()->id());

        return response()->json(['success' => true, 'message' => 'Saved.']);
    }

    /** Tick or untick a task of the section the job is in. */
    public function toggleTask(ProductionJob $job, ProductionJobTask $task)
    {
        return $this->act($job, function () use ($job, $task) {
            if ((int) $task->job_id !== (int) $job->id || $task->stage !== $job->current_stage || ! $job->isOpen()) {
                throw new \RuntimeException('This task is not in the section the job is in now.');
            }
            $done = ! $task->is_completed;
            $task->update(['is_completed' => $done, 'completed_at' => $done ? now() : null, 'completed_by' => $done ? auth()->id() : null]);

            return ['success' => true, 'done' => $done, 'message' => $done ? 'Task done.' : 'Task open again.'];
        });
    }

    // ── Items ────────────────────────────────────────────────────────────────

    public function addItem(Request $request, ProductionJob $job)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'quantity' => ['required', 'numeric', 'min:0.001', 'max:1000000'],
        ]);

        return $this->act($job, function () use ($job, $data) {
            $this->mustBeOpen($job);
            ProductionJobItem::create(['job_id' => $job->id] + $data);

            return ['success' => true, 'message' => 'Item added.'];
        });
    }

    public function removeItem(ProductionJob $job, ProductionJobItem $item)
    {
        return $this->act($job, function () use ($job, $item) {
            $this->mustBeOpen($job);
            abort_unless((int) $item->job_id === (int) $job->id, 404);
            $item->delete();

            return ['success' => true, 'message' => 'Item removed.'];
        });
    }

    public function sendItems(Request $request, ProductionJob $job)
    {
        $data = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['nullable', 'numeric', 'min:0'],
            'to' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:500'],
            'confirmed' => ['nullable', 'array'],
        ]);

        return $this->act($job, fn () => $this->flow->sendItems(
            $job, $data['items'], $data['to'] ?? null, $data['notes'] ?? null, auth()->id(), $this->isProductionManager(), $data['confirmed'] ?? []
        ));
    }

    // ── Invoice ──────────────────────────────────────────────────────────────

    public function searchInvoices(Request $request)
    {
        $this->checkOffice();
        $q = trim((string) $request->get('q', ''));
        $phone = ProductionFlow::phoneKey($request->get('phone'));
        $businessId = (int) session('user.business_id');

        if ($q === '') {
            $sales = $phone ? ProductionFlow::openSales($businessId, $phone)->limit(10)->get() : collect();
        } else {
            $sales = Transaction::with('contact')->where('business_id', $businessId)->where('type', 'sell')->where('status', 'final')
                ->where(function ($w) use ($q) {
                    $w->where('invoice_no', 'like', "%{$q}%")->orWhereHas('contact', function ($c) use ($q) {
                        $c->where('name', 'like', "%{$q}%")->orWhere('supplier_business_name', 'like', "%{$q}%")->orWhere('mobile', 'like', "%{$q}%");
                    });
                })->orderByDesc('id')->limit(15)->get();
        }

        return response()->json($sales->map(fn ($sale) => [
            'id' => $sale->id,
            'invoice_no' => $sale->invoice_no,
            'customer' => optional($sale->contact)->supplier_business_name ?: (optional($sale->contact)->name ?: 'Walk-in'),
            'date' => substr((string) $sale->transaction_date, 0, 10),
            'total' => number_format((float) $sale->final_total, 2),
            'status' => $sale->payment_status,
        ])->values());
    }

    public function linkInvoice(Request $request, ProductionJob $job)
    {
        $this->checkOffice();
        $data = $request->validate(['sale_id' => ['required', 'integer']]);
        $sale = Transaction::where('business_id', session('user.business_id'))->where('type', 'sell')->where('status', 'final')
            ->findOrFail($data['sale_id']);
        if ($job->parent_job_id) {
            return response()->json(['success' => false, 'message' => 'Link the invoice to the main job '.$job->parent->job_number.'.']);
        }
        $this->flow->linkInvoice($job, $sale, auth()->id());

        return response()->json(['success' => true, 'message' => 'Linked to invoice '.$sale->invoice_no.'.']);
    }

    public function unlinkInvoice(ProductionJob $job)
    {
        $this->checkOffice();
        $this->flow->unlinkInvoice($job, auth()->id());

        return response()->json(['success' => true, 'message' => 'Invoice link removed.']);
    }

    // ── Live pages, settings, team ───────────────────────────────────────────

    /** A short code that changes when something on the page changed. Open pages ask for it every few seconds. */
    public function pulse(Request $request)
    {
        $this->checkAccess();
        $stage = (string) $request->get('stage');
        $jobId = (int) $request->get('job');

        $jobs = ProductionJob::query()->where('current_stage', '!=', 'completed')->notCancelled();
        if ($jobId) {
            $jobs = ProductionJob::whereKey($jobId);
        } elseif (in_array($stage, ProductionStageEmployee::workableStages(), true)) {
            $jobs->where('current_stage', $stage);
        }
        $ids = (clone $jobs)->orderBy('id')->pluck('updated_at', 'id');
        $keys = $ids->keys()->all();
        $stages = ProductionJobStage::whereIn('job_id', $keys)->whereNull('completed_at')->orderBy('id')
            ->get(['id', 'task_started_at', 'task_ended_at'])->map(fn ($s) => $s->id.$s->task_started_at.$s->task_ended_at);

        return response()->json(['code' => md5(json_encode([
            $ids->map(fn ($at) => (string) $at),
            $stages,
            ProductionWorkSession::whereIn('job_id', $keys)->whereNull('ended_at')->orderBy('id')->pluck('id'),
            ProductionJobTask::whereIn('job_id', $keys)->where('is_completed', 1)->count(),
            ProductionStageApproval::pending()->orderBy('id')->pluck('id'),
            ProductionMaterialRequest::pending()->orderBy('id')->pluck('id'),
            ProductionJobItem::whereIn('job_id', $keys)->sum('quantity'),
        ]))]);
    }

    public function saveSettings(Request $request)
    {
        $this->checkManagerAccess();
        $data = $request->validate([
            'manager_numbers' => ['nullable', 'string', 'max:300'],
            'alert_idle' => ['nullable', 'integer', 'min:0', 'max:600'], 'alert_free' => ['nullable', 'integer', 'min:0', 'max:600'],
            'alert_over' => ['nullable', 'integer', 'min:0', 'max:1000'], 'alert_quiet' => ['nullable', 'integer', 'min:0', 'max:600'],
            'alert_help' => ['nullable', 'integer', 'min:0', 'max:600'], 'many_discounts' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'night_from' => ['nullable', 'integer', 'min:0', 'max:23'], 'night_to' => ['nullable', 'integer', 'min:0', 'max:23'],
        ]);
        $old = ProductionFlow::settings();
        $otOn = $request->boolean('ot_approval');
        ProductionFlow::saveSettings([
            'alert_idle' => (int) ($data['alert_idle'] ?? 0), 'alert_free' => (int) ($data['alert_free'] ?? 0), 'alert_over' => (int) ($data['alert_over'] ?? 0),
            'alert_quiet' => (int) ($data['alert_quiet'] ?? 0), 'alert_help' => (int) ($data['alert_help'] ?? 0), 'many_discounts' => (int) ($data['many_discounts'] ?? 0),
            'night_from' => (int) ($data['night_from'] ?? 22), 'night_to' => (int) ($data['night_to'] ?? 6),
            'alert_deadline' => $request->boolean('alert_deadline'), 'alert_urgent' => $request->boolean('alert_urgent'),
            'alert_unfinished' => $request->boolean('alert_unfinished'), 'alert_sensitive' => $request->boolean('alert_sensitive'),
            'weekly_report' => $request->boolean('weekly_report'), 'notify_delay' => $request->boolean('notify_delay'), 'track_link' => $request->boolean('track_link'),
            // OT approval counts from the day it is switched on, so earlier salaries do not change.
            'ot_approval' => $otOn, 'ot_approval_from' => $otOn ? ($old['ot_approval'] && $old['ot_approval_from'] ? $old['ot_approval_from'] : now()->toDateString()) : '',
            'approve_every_move' => $request->boolean('approve_every_move'),
            'notify_ready' => $request->boolean('notify_ready'),
            'notify_out' => $request->boolean('notify_out'),
            'todo_messages' => $request->boolean('todo_messages'),
            'remind_jobs' => $request->boolean('remind_jobs'),
            'day_summary' => $request->boolean('day_summary'),
            'manager_numbers' => (string) ($data['manager_numbers'] ?? ''),
        ]);

        return redirect()->route('production.manager', ['tab' => 'settings'])->with('status', ['success' => 1, 'msg' => 'Production settings saved.']);
    }

    /** New password for a team member, sent to their WhatsApp. */
    public function resetLogin(ProductionStageEmployee $assignment)
    {
        $this->checkAccess();
        $this->checkTeamAdmin();
        $user = $assignment->user;
        abort_unless($user && (int) $user->business_id === (int) session('user.business_id'), 404);

        $notifier = app(ProductionNotifier::class);
        $login = $notifier->issueLoginCredentials($user, (int) $user->business_id);
        $sent = $notifier->notifyTeamMemberCredentials($assignment, $assignment->stage, $login, (string) $assignment->whatsapp_number);

        return response()->json([
            'success' => true,
            'message' => ! empty($sent['success'])
                ? 'New password sent on WhatsApp.'
                : 'WhatsApp message failed. Username: '.$login['username'].'  New password: '.$login['password'],
        ]);
    }

    // ── Shared ───────────────────────────────────────────────────────────────

    /** Run an action on a job. Rules that stop it come back as a message, not an error page. */
    private function act(ProductionJob $job, callable $action)
    {
        $this->checkAccess();
        if (! $this->canAccessJob($job)) {
            return response()->json(['success' => false, 'message' => 'This job is not in your section now.'], 403);
        }
        try {
            return response()->json($action());
        } catch (\RuntimeException $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface || $e instanceof \PDOException) {
                throw $e;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    private function mustBeOpen(ProductionJob $job): void
    {
        if ($job->status === 'cancelled' || $job->current_stage === 'completed') {
            throw new \RuntimeException('This job is already closed.');
        }
    }

    private function checkOffice(): void
    {
        $this->checkAccess();
        if (! $this->hasFullProductionAccess()) {
            abort(403, 'Only admin can do this.');
        }
    }
}
