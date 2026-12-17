<?php

namespace App\Services;

use App\EmployeeWeeklyPlanItem;
use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionJobStage;
use App\ProductionWorkSession;
use App\User;
use App\WorkLeftover;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work somebody goes home without finishing. Before Out they say what happens to it: go on tomorrow,
 * give it to somebody else, or it is blocked. Going without saying tells the managers. Nothing is closed.
 */
class WorkLeftovers
{
    /** Points off the score for each job or to-do left without saying anything. */
    public const SILENT_POINTS = 2;

    private int $businessId;

    public function __construct(int $businessId)
    {
        $this->businessId = $businessId;
    }

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ?? ($ready = Schema::hasTable('work_leftovers'));
    }

    /**
     * Work of this person that is not finished: jobs they worked on today in a section that is not done yet,
     * and to-dos for today or started. Keys are the same as for giving work on: job-12-printing, todo-34.
     */
    public function open(int $userId, ?string $day = null): array
    {
        $day = $day ?: now()->toDateString();
        $out = [];
        $stageIds = ProductionWorkSession::where('user_id', $userId)
            ->where(fn ($q) => $q->where('started_at', '>=', $day.' 00:00:00')->orWhereNull('ended_at'))
            ->where('started_at', '<=', $day.' 23:59:59')->distinct()->pluck('stage_id')->all();
        $stages = ProductionJobStage::whereIn('id', $stageIds)->whereNull('completed_at')->whereNull('task_ended_at')->get();
        $jobs = ProductionJob::whereIn('id', $stages->pluck('job_id')->unique()->values()->all())->notCancelled()->where('current_stage', '!=', 'completed')->get()->keyBy('id');
        foreach ($stages as $stage) {
            $job = $jobs->get($stage->job_id);
            if (! $job || $job->current_stage !== $stage->stage) {
                continue;
            }
            $out['job-'.$job->id.'-'.$stage->stage] = [
                'key' => 'job-'.$job->id.'-'.$stage->stage, 'kind' => 'job', 'job_id' => (int) $job->id, 'stage' => $stage->stage, 'item_id' => null,
                'label' => $job->job_number.' '.$job->title.' ('.(ProductionJob::allStages()[$stage->stage] ?? $stage->stage).')',
                'due' => $job->due_date ? $job->due_date->toDateString() : null,
                'running' => ProductionWorkSession::where('stage_id', $stage->id)->where('user_id', $userId)->whereNull('ended_at')->exists(),
            ];
        }
        $todos = (new ProductionPerformance($this->businessId))->openTodos([$userId])[$userId]['due'] ?? [];
        foreach ($todos as $item) {
            if ($item->due_on > $day) {
                continue;
            }
            $out['todo-'.$item->id] = [
                'key' => 'todo-'.$item->id, 'kind' => 'todo', 'job_id' => null, 'stage' => null, 'item_id' => (int) $item->id,
                'label' => 'To-do: '.$item->title, 'due' => $item->due_on, 'running' => $item->status === 'in_progress',
            ];
        }

        return array_values($out);
    }

    /** What to ask when somebody presses Out: the open work and who could take each one over. */
    public function question(int $userId): array
    {
        $open = $this->open($userId);
        if (! $open) {
            return [];
        }
        $people = [];
        foreach ((new WorkHandovers($this->businessId))->options($userId) as $row) {
            $people[$row['key']] = $row['people'];
        }
        $said = WorkLeftover::where('user_id', $userId)->where('day', now()->toDateString())->get()
            ->keyBy(fn ($row) => $row->kind === 'job' ? 'job-'.$row->job_id.'-'.$row->stage : 'todo-'.$row->item_id);

        return array_values(array_filter(array_map(fn ($row) => $row + ['people' => $people[$row['key']] ?? []], $open), fn ($row) => ! $said->has($row['key'])));
    }

    /**
     * Saves what the person said about each piece of work.
     *
     * @param  array  $answers  key => [choice, percent, reason, to]
     */
    public function answer(int $userId, array $answers): array
    {
        $open = collect($this->question($userId))->keyBy('key');
        $lines = [];
        $given = [];
        foreach ($answers as $key => $answer) {
            $work = $open->get($key);
            if (! $work) {
                continue;
            }
            $choice = $answer['choice'] ?? '';
            if (! in_array($choice, ['continue', 'give', 'blocked'], true)) {
                throw new \RuntimeException('Choose what happens to: '.$work['label']);
            }
            $reason = trim((string) ($answer['reason'] ?? ''));
            if ($choice !== 'continue' && mb_strlen($reason) < 3) {
                throw new \RuntimeException('Write the reason for: '.$work['label']);
            }
            $to = (int) ($answer['to'] ?? 0);
            if ($choice === 'give' && ! in_array($to, array_column($work['people'], 'id'), true)) {
                throw new \RuntimeException('Choose who takes over: '.$work['label']);
            }
            $percent = isset($answer['percent']) && $answer['percent'] !== '' ? max(0, min(100, (int) $answer['percent'])) : null;
            $given[] = [$work, $choice, $percent, $reason, $to];
        }
        if (count($given) < $open->count()) {
            throw new \RuntimeException('Say what happens to every job and to-do that is not finished.');
        }

        DB::transaction(function () use ($given, $userId, &$lines) {
            foreach ($given as [$work, $choice, $percent, $reason, $to]) {
                $row = $this->save($userId, $work, $choice, $percent, $reason ?: null, $to ?: null);
                if ($choice === 'give') {
                    (new WorkHandovers($this->businessId))->give($work['key'], $userId, $to, 'Going home: '.$reason, $userId, false);
                }
                if ($work['job_id'] && ($job = ProductionJob::find($work['job_id']))) {
                    app(ProductionFlow::class)->log($job, 'Left unfinished for the day: '.WorkLeftover::CHOICES[$choice]
                        .($percent !== null ? ', '.$percent.'% done' : '').($reason ? '. '.$reason : ''), $userId);
                }
                $lines[] = $this->line($row);
            }
        });
        $blocked = array_filter($given, fn ($g) => $g[1] === 'blocked');
        if ($blocked && ProductionFlow::settings()['alert_unfinished']) {
            $name = EmployeeTodoNotifier::name($userId);
            $text = implode("\n", array_merge(['🚧 *Blocked work, '.$name.' went home*', ''], array_map(fn ($g) => '• '.$g[0]['label'].': '.$g[3], $blocked), ['', route('production.performance', ['tab' => 'unfinished'])]));
            app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->tellManagers($text));
        }

        return ['success' => true, 'message' => 'Saved. You can mark Out now.'];
    }

    /** Called after Out is saved: work nobody said anything about is written down and the managers are told. */
    public function afterOut(int $userId, string $day): void
    {
        $said = WorkLeftover::where('user_id', $userId)->where('day', $day)->get()
            ->keyBy(fn ($row) => $row->kind === 'job' ? 'job-'.$row->job_id.'-'.$row->stage : 'todo-'.$row->item_id);
        $silent = [];
        foreach ($this->open($userId, $day) as $work) {
            if (! $said->has($work['key'])) {
                $silent[] = $this->save($userId, $work, 'none', null, null, null, $day);
            }
        }
        if ($silent && ProductionFlow::settings()['alert_unfinished']) {
            $text = implode("\n", array_merge(
                ['🏠 *'.EmployeeTodoNotifier::name($userId).' went home, work not finished*', 'Nothing was said about:', ''],
                array_map(fn ($row) => '• '.$row->work, $silent),
                ['', 'Nothing was closed. Decide here:', route('production.performance', ['tab' => 'unfinished'])]
            ));
            app(ProductionFlow::class)->later(fn () => app(ProductionNotifier::class)->tellManagers($text));
        }
    }

    private function save(int $userId, array $work, string $choice, ?int $percent, ?string $reason, ?int $to, ?string $day = null): WorkLeftover
    {
        return WorkLeftover::updateOrCreate(
            ['user_id' => $userId, 'day' => $day ?: now()->toDateString(), 'kind' => $work['kind'], 'job_id' => $work['job_id'], 'stage' => $work['stage'], 'item_id' => $work['item_id']],
            ['business_id' => $this->businessId, 'work' => mb_substr($work['label'], 0, 300), 'choice' => $choice, 'percent' => $percent, 'reason' => $reason, 'to_user_id' => $to,
                'status' => $choice === 'give' ? 'done' : 'open', 'outcome' => $choice === 'give' ? 'reassigned' : null]
        );
    }

    private function line(WorkLeftover $row): string
    {
        return $row->work.': '.WorkLeftover::CHOICES[$row->choice].($row->percent !== null ? ', '.$row->percent.'% done' : '');
    }

    // ── The next day ─────────────────────────────────────────────────────────

    /** Work of this person left on an earlier day that is still open: shown first thing in the morning. */
    public function fromBefore(int $userId): Collection
    {
        $this->closeFinished();

        return WorkLeftover::with(['job', 'item'])->where('user_id', $userId)->where('status', 'open')
            ->where('day', '<', now()->toDateString())->orderBy('day')->orderBy('id')->get();
    }

    /** The person goes on with it: the timer starts again. */
    public function goOn(WorkLeftover $row, int $userId): array
    {
        if ((int) $row->user_id !== $userId || $row->status !== 'open') {
            throw new \RuntimeException('This is not open for you any more.');
        }
        if ($row->kind === 'job') {
            $job = ProductionJob::findOrFail($row->job_id);
            if ($job->current_stage !== $row->stage || ! $job->isOpen()) {
                $this->close($row, 'finished', null, 'Moved on already.');
                throw new \RuntimeException('This job has moved on already.');
            }
            app(ProductionFlow::class)->startWork($job, $userId);
        } else {
            $item = EmployeeWeeklyPlanItem::findOrFail($row->item_id);
            $result = app(EmployeeTodoPerformance::class)->start($item);
            if (empty($result['success'])) {
                throw new \RuntimeException($result['message'] ?? 'Could not start.');
            }
        }
        $this->close($row, 'continued', $userId);

        return ['success' => true, 'message' => 'Timer started: '.$row->work];
    }

    // ── The managers ─────────────────────────────────────────────────────────

    /** Everything still open, the oldest first, and what was decided lately. */
    public function board(): array
    {
        $this->closeFinished();
        $with = ['user', 'toUser', 'handler', 'job'];

        return [
            'open' => WorkLeftover::with($with)->where('business_id', $this->businessId)->where('status', 'open')->orderBy('day')->orderBy('user_id')->get(),
            'done' => WorkLeftover::with($with)->where('business_id', $this->businessId)->where('status', 'done')->where('updated_at', '>=', now()->subDays(14))->orderByDesc('updated_at')->limit(100)->get(),
        ];
    }

    /**
     * The manager decides: give it to somebody else, keep it for the same person, or move the due date.
     *
     * @param  array  $data  to, date, note
     */
    public function decide(WorkLeftover $row, string $action, array $data, int $managerId): array
    {
        if ($row->status !== 'open') {
            throw new \RuntimeException('This is decided already.');
        }
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        if ($action === 'reassign') {
            $key = $row->kind === 'job' ? 'job-'.$row->job_id.'-'.$row->stage : 'todo-'.$row->item_id;
            (new WorkHandovers($this->businessId))->give($key, (int) $row->user_id, (int) ($data['to'] ?? 0), $note ?: 'Left unfinished: given on by the manager.', $managerId, true);
            $this->close($row, 'reassigned', $managerId, $note, (int) $data['to']);

            return ['success' => true, 'message' => 'Given to '.EmployeeTodoNotifier::name((int) $data['to']).'.'];
        }
        if ($action === 'extend') {
            $date = (string) ($data['date'] ?? '');
            if (! preg_match('/^\d{4}-\d\d-\d\d$/', $date) || $date < now()->toDateString()) {
                throw new \RuntimeException('Choose the new due date, today or later.');
            }
            if ($row->kind === 'job') {
                $job = ProductionJob::findOrFail($row->job_id);
                $old = $job->due_date ? $job->due_date->format('d M') : 'none';
                $job->update(['due_date' => $date]);
                app(ProductionFlow::class)->log($job, 'Due date moved from '.$old.' to '.date('d M', strtotime($date)).' (left unfinished).'.($note ? ' '.$note : ''), $managerId);
            } else {
                EmployeeWeeklyPlanItem::where('id', $row->item_id)->update(['carried_due' => $date]);
            }
            $this->close($row, 'extended', $managerId, $note ?: 'New due date '.date('d M', strtotime($date)));

            return ['success' => true, 'message' => 'Due date moved.'];
        }
        if ($action === 'keep') {
            $this->close($row, 'kept', $managerId, $note);

            return ['success' => true, 'message' => 'It stays with '.EmployeeTodoNotifier::name((int) $row->user_id).'.'];
        }
        throw new \RuntimeException('Unknown action.');
    }

    private function close(WorkLeftover $row, string $outcome, ?int $by, ?string $note = null, ?int $to = null): void
    {
        $row->update(['status' => 'done', 'outcome' => $outcome, 'handled_by' => $by, 'handled_at' => now(), 'note' => $note ? mb_substr($note, 0, 500) : $row->note, 'to_user_id' => $to ?: $row->to_user_id]);
    }

    /** Work finished or moved on in the meantime is closed by itself. */
    private function closeFinished(): void
    {
        foreach (WorkLeftover::where('business_id', $this->businessId)->where('status', 'open')->get() as $row) {
            if ($row->kind === 'job') {
                $job = ProductionJob::find($row->job_id);
                $done = ! $job || $job->current_stage !== $row->stage || ! $job->isOpen()
                    || ProductionJobStage::where('job_id', $row->job_id)->where('stage', $row->stage)->whereNull('completed_at')->whereNotNull('task_ended_at')->exists();
                $going = $job && ProductionWorkSession::where('job_id', $row->job_id)->where('user_id', $row->user_id)->where('started_at', '>', $row->day->toDateString().' 23:59:59')->exists();
            } else {
                $item = EmployeeWeeklyPlanItem::find($row->item_id);
                $done = ! $item || $item->is_completed || ! $item->plan || (int) $item->plan->employee_id !== (int) $row->user_id;
                $going = $item && DB::table('employee_todo_sessions')->where('item_id', $row->item_id)->where('started_at', '>', $row->day->toDateString().' 23:59:59')->exists();
            }
            if ($done || $going) {
                $this->close($row, $done ? 'finished' : 'continued', null);
            }
        }
    }

    // ── Score ────────────────────────────────────────────────────────────────

    /** Per person: how often work was left, and how often without saying, between two dates. */
    public function counts(array $userIds, string $from, string $to): array
    {
        if (! self::ready() || ! $userIds) {
            return [];
        }
        $out = [];
        foreach (WorkLeftover::whereIn('user_id', $userIds)->whereBetween('day', [$from, $to])->get() as $row) {
            $out[$row->user_id] = $out[$row->user_id] ?? ['left' => 0, 'silent' => 0, 'reasons' => []];
            $out[$row->user_id]['left']++;
            $out[$row->user_id]['silent'] += $row->choice === 'none' ? 1 : 0;
            if ($row->reason) {
                $out[$row->user_id]['reasons'][] = $row->day->format('d M').': '.$row->work.', '.$row->reason;
            }
        }

        return $out;
    }

    // ── Gone without Out ─────────────────────────────────────────────────────

    /**
     * A timer still runs after the end of the shift and the person has not touched the system for a while:
     * maybe gone home without Out. The managers are told once. The timer is not stopped: it may be OT.
     */
    public function quietTimers(int $minutes): array
    {
        if ($minutes <= 0) {
            return [];
        }
        $out = [];
        $util = app(\Modules\Essentials\Utils\EssentialsUtil::class);
        foreach (ProductionWorkSession::whereNull('ended_at')->where('started_at', '>=', now()->subHours(16)->toDateTimeString())->get()->groupBy('user_id') as $userId => $sessions) {
            $user = User::where('id', $userId)->where('business_id', $this->businessId)->first();
            if (! $user) {
                continue;
            }
            $shift = $util->resolveShiftForUser($userId, now());
            $end = $shift && ! empty($shift->end_time) ? strtotime(now()->toDateString().' '.$shift->end_time) : strtotime(now()->toDateString().' 18:00:00');
            $seen = SystemActivity::ready() ? DB::table('user_presences')->where('user_id', $userId)->value('last_input_at') : null;
            $last = max($seen ? strtotime($seen) : 0, $sessions->max(fn ($s) => $s->started_at->getTimestamp()));
            if (now()->getTimestamp() < $end || now()->getTimestamp() - $last < $minutes * 60) {
                continue;
            }
            $jobs = ProductionJob::whereIn('id', $sessions->pluck('job_id')->all())->get();
            $out[] = [
                'user_id' => (int) $userId, 'ref' => 'quiet-'.$sessions->max('id'),
                'text' => '❓ *'.ProductionJobAssignment::userDisplayName($user).'*: the timer still runs on '.$jobs->map(fn ($j) => $j->job_number.' '.$j->title)->implode(', ')
                    .', but nothing was done in the system for '.ProductionJobStage::duration(intdiv(now()->getTimestamp() - $last, 60))
                    .'. Maybe gone home without Out, or still working (OT). Nothing was stopped.',
            ];
        }

        return $out;
    }
}
