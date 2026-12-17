<?php

namespace App\Services;

use App\DeliveryParcel;
use App\EmployeeTodoSession;
use App\EmployeeWeeklyPlanItem;
use App\ProductionEmployeeRating;
use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionJobEvent;
use App\ProductionJobItem;
use App\ProductionJobSectionPlan;
use App\ProductionJobStage;
use App\ProductionJobTask;
use App\ProductionMaterialRequest;
use App\ProductionRework;
use App\ProductionStageApproval;
use App\ProductionStageEmployee;
use App\ProductionWorkSession;
use App\System;
use App\Transaction;
use App\User;
use App\Utils\TransactionUtil;
use App\WorkBreak;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything that happens to a production job between sections. Rules that stop an action throw
 * a RuntimeException with the message for the user. Questions come back as ['confirm' => key].
 */
class ProductionFlow
{
    public const HOLD_REASONS = [
        'design_approval' => 'Waiting for the customer to approve the design',
        'advance' => 'Waiting for the advance payment',
        'materials' => 'Waiting for materials',
        'customer' => 'Waiting for details from the customer',
        'machine' => 'Machine problem',
        'other' => 'Other',
    ];

    private const SETTINGS = [
        'approve_every_move' => false,
        'notify_ready' => true,
        'notify_out' => true,
        'todo_messages' => true,
        'remind_jobs' => true, 'day_summary' => true,
        'manager_numbers' => '',
        // Alerts to the managers. Minutes or percent; 0 switches one off.
        'alert_idle' => 20, 'alert_free' => 45, 'alert_over' => 50, 'alert_quiet' => 60,
        'alert_deadline' => true, 'alert_urgent' => true, 'alert_unfinished' => true, 'alert_sensitive' => true, 'alert_help' => 15,
        'night_from' => 22, 'night_to' => 6, 'many_discounts' => 10,
        'weekly_report' => true,
        'ot_approval' => false, 'ot_approval_from' => '',
        'notify_delay' => false, 'track_link' => true,
    ];

    /** A timer left running longer than this was forgotten, not worked. */
    private const LONGEST_SESSION_HOURS = 12;

    private ProductionNotifier $notifier;

    public function __construct(ProductionNotifier $notifier)
    {
        $this->notifier = $notifier;
    }

    // ── Settings ─────────────────────────────────────────────────────────────

    public static function settings(): array
    {
        $saved = json_decode((string) System::getProperty('production_settings'), true);

        return array_merge(self::SETTINGS, array_intersect_key(is_array($saved) ? $saved : [], self::SETTINGS));
    }

    public static function saveSettings(array $values): void
    {
        System::addProperty('production_settings', json_encode(array_intersect_key($values, self::SETTINGS)));
    }

    // ── Work timer ───────────────────────────────────────────────────────────

    /** Start, continue after a pause, or join somebody who is already working. */
    public function startWork(ProductionJob $job, int $userId): ProductionJobStage
    {
        return DB::transaction(function () use ($job, $userId) {
            $job = $this->lock($job);
            $this->mustBeOpen($job);
            $stage = $this->openStage($job);
            if (! $stage) {
                throw new \RuntimeException('Stage record not found.');
            }
            if ($this->openSessions($job)->where('user_id', $userId)->isNotEmpty()) {
                throw new \RuntimeException('You are already working on this job.');
            }
            WorkBreaks::backToWork($userId);
            ProductionWorkSession::create([
                'job_id' => $job->id, 'stage_id' => $stage->id, 'user_id' => $userId, 'started_at' => now(),
            ]);
            $stage->update(['task_started_at' => $stage->task_started_at ?: now(), 'task_ended_at' => null]);

            return $stage;
        });
    }

    /** Stops the timer of this person. The others working on the job go on. */
    public function pauseWork(ProductionJob $job, int $userId): void
    {
        $mine = $this->openSessions($job)->where('user_id', $userId);
        if ($mine->isEmpty()) {
            throw new \RuntimeException('Your timer is not running on this job.');
        }
        $mine->each(fn ($session) => $this->closeSession($session));
    }

    /** After a break: the job is still open here and not finished or given to others in the meantime. */
    public function mayGoOn(ProductionJob $job, int $userId): bool
    {
        $stage = $this->openStage($job);
        $member = ProductionStageEmployee::where('stage', $job->current_stage)->where('user_id', $userId)->first();
        $named = ProductionJobAssignment::ofTeam($job->current_stage)->where('job_id', $job->id)->pluck('user_id')->all();

        return $job->isOpen() && $stage && $stage->task_started_at && ! $stage->task_ended_at
            && $stage->sessions->where('user_id', $userId)->isNotEmpty()
            && (! $member || $member->is_head || ! $named || in_array($userId, $named));
    }

    /** Stops the timers of people who may not work on the job any more, because it was given to others. Returns their names. */
    public function stopRemoved(ProductionJob $job, ?int $byUserId): array
    {
        $may = ProductionJobAssignment::ofTeam($job->current_stage)->where('job_id', $job->id)->pluck('user_id')->all();
        if (! $may) {
            return [];
        }
        $heads = ProductionStageEmployee::where('stage', $job->current_stage)->where('is_head', 1)->pluck('user_id')->all();
        $names = [];
        foreach ($this->openSessions($job) as $session) {
            $member = ProductionStageEmployee::where('stage', $job->current_stage)->where('user_id', $session->user_id)->exists();
            if ($member && ! in_array($session->user_id, array_merge($may, $heads))) {
                $this->closeSession($session);
                $names[] = ProductionJobAssignment::userDisplayName($session->user);
            }
        }
        if ($names) {
            $this->log($job, 'Taken off the job, timer stopped: '.implode(', ', $names), $byUserId);
        }

        return $names;
    }

    // ── Leaving a team ───────────────────────────────────────────────────────

    /** Open jobs with this person's name in a section the job is in now or still has to reach. */
    public function jobsOfMember(ProductionStageEmployee $member): Collection
    {
        return ProductionJob::where('current_stage', '!=', 'completed')->notCancelled()
            ->whereIn('id', ProductionJobAssignment::where('stage', $member->stage)->where('user_id', $member->user_id)->select('job_id'))
            ->orderBy('id')->get()
            ->filter(fn ($job) => $job->current_stage === $member->stage || in_array($member->stage, $job->laterStages(), true))->values();
    }

    /** Takes a person out of a section. The jobs go to somebody else, or to everybody in the section. */
    public function leaveTeam(ProductionStageEmployee $member, ?int $toUserId, int $byUserId): string
    {
        $stage = $member->stage;
        $name = ProductionJobAssignment::userDisplayName($member->user);
        $jobs = $this->jobsOfMember($member);
        if ($toUserId && ($toUserId === (int) $member->user_id || ! ProductionStageEmployee::where('stage', $stage)->where('user_id', $toUserId)->exists())) {
            throw new \RuntimeException('Choose somebody who is in this section.');
        }
        DB::transaction(function () use ($member, $stage, $jobs, $toUserId, $byUserId, $name) {
            $open = ProductionWorkSession::where('user_id', $member->user_id)->whereNull('ended_at')
                ->whereIn('stage_id', ProductionJobStage::where('stage', $stage)->whereNull('completed_at')->select('id'))->get();
            $open->each(fn ($session) => $this->closeSession($session));
            foreach ($jobs as $job) {
                ProductionJobAssignment::where('job_id', $job->id)->where('stage', $stage)->where('user_id', $member->user_id)->delete();
                if ($toUserId && ! ProductionJobAssignment::where('job_id', $job->id)->where('stage', $stage)->where('user_id', $toUserId)->exists()) {
                    ProductionJobAssignment::create(['job_id' => $job->id, 'stage' => $stage, 'user_id' => $toUserId, 'assigned_by' => $byUserId]);
                }
                $this->log($job, $name.' left '.ProductionJob::allStages()[$stage].'. Job given to '
                    .($toUserId ? ProductionJobAssignment::userDisplayName(User::find($toUserId)) : 'the rest of the section').'.', $byUserId);
            }
            $member->delete();
        });
        $here = $jobs->where('current_stage', $stage);
        if ($toUserId && $here->isNotEmpty()) {
            $this->later(fn () => $here->each(fn ($job) => $this->notifier->notifyPerson($toUserId, $stage, $job->fresh())));
        }

        return $name.' is removed.'.($jobs->isNotEmpty() ? ' '.$jobs->count().' '.($jobs->count() === 1 ? 'job' : 'jobs').' given on.' : '');
    }

    /** The section finished its work on this job. */
    public function endWork(ProductionJob $job): ProductionJobStage
    {
        $this->mustBeOpen($job);
        $stage = $this->openStage($job);
        if (! $stage || ! $stage->task_started_at) {
            throw new \RuntimeException('Start the task first.');
        }
        if ($stage->task_ended_at) {
            throw new \RuntimeException('Task already ended.');
        }
        $this->closeAllSessions($job);
        $stage->update(['task_ended_at' => now()]);

        return $stage->load('sessions');
    }

    /** Called when somebody is marked out: the timers they forgot stop at that time. */
    public static function clockedOut(int $userId, $in, $out): void
    {
        $out = Carbon::parse($out)->toDateTimeString();
        ProductionWorkSession::where('user_id', $userId)->whereNull('ended_at')
            ->where('started_at', '>=', Carbon::parse($in)->toDateTimeString())
            ->where('started_at', '<=', $out)
            ->update(['ended_at' => $out, 'auto_ended' => 1]);
        $todos = EmployeeTodoSession::where('user_id', $userId)->whereNull('ended_at')
            ->where('started_at', '>=', Carbon::parse($in)->toDateTimeString())->where('started_at', '<=', $out)->get();
        foreach ($todos as $session) {
            $session->update(['ended_at' => $out, 'auto_ended' => 1]);
            EmployeeWeeklyPlanItem::where('id', $session->item_id)->where('is_completed', 0)->update(['status' => 'paused']);
        }
        WorkBreak::where('user_id', $userId)->whereNull('ended_at')->where('started_at', '>=', Carbon::parse($in)->toDateTimeString())
            ->where('started_at', '<=', $out)->update(['ended_at' => $out, 'auto_ended' => 1]);
    }

    private function closeSession(ProductionWorkSession $session): void
    {
        self::closeTimer($session);
    }

    /** Ends a job timer, a to-do timer or a break. A forgotten one ends when the person went home. */
    public static function closeTimer($session): void
    {
        $now = now();
        if ($session->started_at->diffInHours($now) < self::LONGEST_SESSION_HOURS) {
            $session->update(['ended_at' => $now]);

            return;
        }
        $session->update(['ended_at' => self::forgottenEnd($session->started_at, self::dayEnd($session)), 'auto_ended' => 1]);
    }

    /** End of a forgotten timer: when the person left that day, or 6 pm, or an hour for a later start. */
    public static function forgottenEnd(Carbon $start, ?Carbon $left): Carbon
    {
        if ($left && $left->gt($start) && $start->diffInHours($left) < self::LONGEST_SESSION_HOURS) {
            return $left;
        }
        $evening = $start->copy()->setTime(18, 0);

        return $evening->gt($start) ? $evening : $start->copy()->addHour();
    }

    /** When this person left on the day of the session: the Out time, otherwise the end of the shift. */
    private static function dayEnd($session): ?Carbon
    {
        try {
            $out = DB::table('essentials_attendances')->where('user_id', $session->user_id)
                ->whereDate('clock_in_time', $session->started_at->toDateString())
                ->where('clock_out_time', '>', $session->started_at->toDateTimeString())
                ->orderBy('clock_out_time')->value('clock_out_time');
            if ($out) {
                return Carbon::parse($out);
            }
            $shift = app(\Modules\Essentials\Utils\EssentialsUtil::class)->resolveShiftForUser($session->user_id, $session->started_at->copy());

            return ! empty($shift->end_time) ? $session->started_at->copy()->setTimeFromTimeString($shift->end_time) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function openSessions(ProductionJob $job): Collection
    {
        return ProductionWorkSession::where('job_id', $job->id)->whereNull('ended_at')->get();
    }

    private function closeAllSessions(ProductionJob $job): void
    {
        $this->openSessions($job)->each(fn ($session) => $this->closeSession($session));
    }

    // ── Moving forward ───────────────────────────────────────────────────────

    /**
     * Move a job to a later section. A normal move goes through at once; skipping a section needs
     * the manager, and so does every move when that setting is on.
     *
     * @param  array  $confirmed  questions the user already said yes to
     */
    public function requestMove(ProductionJob $job, ?string $to, array $data, int $userId, bool $manager, array $confirmed = []): array
    {
        $this->mustBeOpen($job);
        $this->mustNotWait($job);
        $to = $this->laterStage($job, $to);

        $left = ProductionJobTask::where('job_id', $job->id)->where('stage', $job->current_stage)->where('is_completed', 0)->count();
        if ($left && ! $manager) {
            throw new \RuntimeException('Tick the '.$left.' remaining task(s) of this section first.');
        }
        if ($left && ! in_array('tasks', $confirmed, true)) {
            return ['success' => false, 'confirm' => 'tasks', 'message' => $left.' task(s) of this section are not ticked. Move the job anyway?'];
        }
        if ($question = $this->dueQuestion($job, $to, $confirmed)) {
            return $question;
        }

        $type = array_search($to, $job->laterStages(), true) > 0 ? 'skip' : 'move';
        if (! $manager && ($type === 'skip' || self::settings()['approve_every_move'])) {
            return $this->ask($job, $type, $to, $data, $userId);
        }

        return $this->move($job, $to, $data, $userId);
    }

    private function laterStage(ProductionJob $job, ?string $to): string
    {
        $later = $job->laterStages();
        $to = $to ?: ($later[0] ?? '');
        if (! in_array($to, $later, true)) {
            throw new \RuntimeException('This job cannot move to that section.');
        }

        return $to;
    }

    private function move(ProductionJob $job, string $to, array $data, int $userId): array
    {
        $from = $job->current_stage;
        $job = DB::transaction(function () use ($job, $from, $to, $data, $userId) {
            $job = $this->lockAt($job, $from);
            $this->closeStage($job, $data);

            if ($from === 'quality' && ! empty($data['quality_rating'])) {
                $workshop = ProductionJobStage::where('job_id', $job->id)->where('stage', 'production')->latest('id')->first();
                if ($workshop) {
                    $workshop->update(['quality_rating' => $data['quality_rating'], 'quality_comment' => $data['quality_comment'] ?? null]);
                }
            }
            $this->enterStage($job, $to, $data['notes'] ?? null, $userId);

            return $job;
        });

        $this->later(function () use ($job, $from, $to) {
            $job = $job->fresh();
            if ($to !== 'completed') {
                $this->notifier->notifyStageTeam($to, $job);
            }
            $this->tellCustomer($job, $from, $to);
        });

        $label = ProductionJob::allStages()[$to];

        return [
            'success' => true,
            'pending' => false,
            'message' => $to === 'completed' ? 'Job completed.' : 'Moved to '.$label.'.',
            'next_stage' => $to,
            'stage_label' => $label,
            'stage_color' => ProductionJob::stageColor($to),
            'rate' => $to === 'completed' ? $this->finalRating($job, $userId) : null,
        ];
    }

    // ── Final rating ─────────────────────────────────────────────────────────

    /** What the final rating window needs: everybody who worked on the job, section by section, except the rater. */
    public function finalRating(ProductionJob $job, int $raterId): ?array
    {
        $given = ProductionEmployeeRating::where('job_id', $job->id)->where('is_final', 1)->get()
            ->keyBy(fn ($r) => $r->rated_stage.'-'.$r->rated_user_id);
        $people = [];
        foreach ($job->earlierStages() as $stage) {
            foreach ($this->workers($job, $stage) as $user) {
                if ((int) $user->id === $raterId) {
                    continue; // somebody else rates this person
                }
                $rating = $given->get($stage.'-'.$user->id);
                $people[] = [
                    'id' => (int) $user->id, 'stage' => $stage, 'label' => ProductionJob::allStages()[$stage],
                    'name' => ProductionJobAssignment::userDisplayName($user),
                    'rating' => $rating ? (int) $rating->rating : 0, 'comment' => $rating ? (string) $rating->comment : '',
                ];
            }
        }

        return $people ? ['job' => $job->id, 'number' => $job->job_number, 'title' => $job->title, 'people' => $people] : null;
    }

    public function saveFinalRating(ProductionJob $job, array $ratings, int $raterId): array
    {
        $open = $this->finalRating($job, $raterId);
        $may = collect($open['people'] ?? [])->map(fn ($p) => $p['stage'].'-'.$p['id'])->all();
        $ratings = array_filter($ratings, fn ($r) => in_array($r['stage'].'-'.$r['user_id'], $may, true));
        if (! $ratings) {
            throw new \RuntimeException('Give stars to at least one person.');
        }
        DB::transaction(function () use ($job, $ratings, $raterId) {
            foreach ($ratings as $row) {
                ProductionEmployeeRating::updateOrCreate(
                    ['job_id' => $job->id, 'rated_stage' => $row['stage'], 'rated_user_id' => (int) $row['user_id'], 'is_final' => 1],
                    ['rater_stage' => 'completed', 'rated_by' => $raterId, 'rating' => (int) $row['rating'], 'comment' => $row['comment'] ?? null]
                );
            }
            // Nobody rates themselves, so the job stays in the list of the manager until the rater has a rating too.
            $own = false;
            foreach ($job->earlierStages() as $stage) {
                $own = $own || ($this->workers($job, $stage)->where('id', $raterId)->isNotEmpty() && ! ProductionEmployeeRating::where('job_id', $job->id)
                    ->where('rated_stage', $stage)->where('rated_user_id', $raterId)->where('is_final', 1)->exists());
            }
            $job->update(['final_rated_at' => $own ? null : now(), 'final_rated_by' => $raterId]);
        });

        return ['success' => true, 'message' => 'Final rating saved.'];
    }

    /** Finished jobs of the last 30 days nobody has rated yet. Only jobs with recorded work. */
    public static function unratedJobs()
    {
        return ProductionJob::where('current_stage', 'completed')->notCancelled()->whereNull('final_rated_at')
            ->whereIn('id', ProductionWorkSession::where('started_at', '>=', now()->subDays(60))->select('job_id'))
            ->whereIn('id', ProductionJobStage::where('stage', 'completed')->where('started_at', '>=', now()->subDays(30))->select('job_id'));
    }

    public function waitingForFinalRating(int $raterId, ?string $lastStage = null): array
    {
        $rows = [];
        foreach (self::unratedJobs()->orderByDesc('id')->limit(20)->get() as $job) {
            $before = $job->earlierStages();
            if ((int) $job->final_rated_by === $raterId) {
                continue; // did their part, the rest is for somebody else
            }
            if ((! $lastStage || end($before) === $lastStage) && $row = $this->finalRating($job, $raterId)) {
                $rows[] = $row + ['customer' => $job->customer_name];
            }
        }

        return $rows;
    }

    // ── Giving a job to a person ─────────────────────────────────────────────

    /** Adds one person to a job where it is now. People already working on it stay on it. */
    public function assignPerson(ProductionJob $job, int $userId, int $byUserId): string
    {
        $this->mustBeOpen($job);
        $stage = $job->current_stage;
        if (! ProductionStageEmployee::where('stage', $stage)->where('user_id', $userId)->exists()) {
            throw new \RuntimeException('This person is not in the '.ProductionJob::allStages()[$stage].' team.');
        }
        DB::transaction(function () use ($job, $stage, $userId, $byUserId) {
            // Once a job has names on it, only those people can work on it.
            $ids = $this->openSessions($job)->pluck('user_id')->push($userId)->unique();
            foreach ($ids as $id) {
                if (! ProductionJobAssignment::where('job_id', $job->id)->where('stage', $stage)->where('user_id', $id)->exists()) {
                    ProductionJobAssignment::create(['job_id' => $job->id, 'stage' => $stage, 'user_id' => $id, 'assigned_by' => $byUserId]);
                }
            }
        });
        $this->log($job, 'Given to '.ProductionJobAssignment::userDisplayName(User::find($userId)), $byUserId);
        $this->later(fn () => $this->notifier->notifyPerson($userId, $stage, $job->fresh()));

        return $job->job_number.' given to '.ProductionJobAssignment::userDisplayName(User::find($userId)).'.';
    }

    /** Ready when it reaches dispatch, out when it leaves it. A Fardar parcel sends its own message. */
    private function tellCustomer(ProductionJob $job, string $from, string $to): void
    {
        $settings = self::settings();

        if ($to === 'dispatch' || ($to === 'completed' && $from !== 'dispatch')) {
            if ($settings['notify_ready'] && ! $job->customer_ready_at
                && ! empty($this->notifier->notifyCustomerReady($job, $this->dueInfo($job))['success'])) {
                $job->update(['customer_ready_at' => now()]);
            }
        } elseif ($to === 'completed' && $settings['notify_out'] && ! $job->customer_out_at && ! $this->parcel($job)) {
            if (! empty($this->notifier->notifyCustomerOut($job)['success'])) {
                $job->update(['customer_out_at' => now()]);
            }
        }
    }

    // ── Sending back ─────────────────────────────────────────────────────────

    /** @param array $data reason, fault_stage, fault_user_id, loss_amount */
    public function requestReturn(ProductionJob $job, string $to, array $data, int $userId, bool $manager): array
    {
        $this->mustBeOpen($job);
        $this->mustNotWait($job);
        if (! in_array($to, $job->earlierStages(), true)) {
            throw new \RuntimeException('Choose an earlier section to send the job back to.');
        }

        return $manager ? $this->sendBack($job, $to, $data, $userId) : $this->ask($job, 'return', $to, $data, $userId);
    }

    private function sendBack(ProductionJob $job, string $to, array $data, int $userId): array
    {
        $from = $job->current_stage;
        $job = DB::transaction(function () use ($job, $from, $to, $data, $userId) {
            $job = $this->lockAt($job, $from);
            $this->closeStage($job, []);
            ProductionRework::create([
                'job_id' => $job->id,
                'from_stage' => $from,
                'to_stage' => $to,
                'reason' => $data['reason'],
                'fault_stage' => $data['fault_stage'] ?? null,
                'fault_user_id' => $data['fault_user_id'] ?? null,
                'loss_amount' => $data['loss_amount'] ?? 0,
                'created_by' => $userId,
            ]);
            // The work is done again from that section, so its tasks open again.
            $route = $job->routeStages();
            ProductionJobTask::where('job_id', $job->id)
                ->whereIn('stage', array_slice($route, array_search($to, $route, true)))
                ->update(['is_completed' => 0, 'completed_at' => null, 'completed_by' => null]);
            $this->enterStage($job, $to, 'Sent back: '.$data['reason'], $userId, true);

            return $job;
        });
        $label = ProductionJob::allStages()[$to];
        $this->log($job, 'Sent back to '.$label.': '.$data['reason'], $userId);
        $this->later(fn () => $this->notifier->notifyStageTeam($to, $job->fresh(), $data['reason']));

        return ['success' => true, 'pending' => false, 'message' => 'Sent back to '.$label.'.', 'next_stage' => $to, 'stage_label' => $label];
    }

    /** A finished job comes back, for example after a complaint. The mistake counts for the person who made it. */
    public function reopen(ProductionJob $job, string $to, array $data, int $userId): array
    {
        if ($job->current_stage !== 'completed' || $job->status === 'cancelled') {
            throw new \RuntimeException('Only a completed job can be opened again.');
        }
        if ($job->isConverted()) {
            throw new \RuntimeException('This job was made into a product. Start a new job for the correction.');
        }
        if (! in_array($to, $job->earlierStages(), true)) {
            throw new \RuntimeException('Choose the section that has to correct it.');
        }
        DB::transaction(function () use ($job, $to, $data, $userId) {
            $job = $this->lock($job);
            if ($job->current_stage !== 'completed') {
                throw new \RuntimeException('This job is already open.');
            }
            ProductionJobStage::where('job_id', $job->id)->where('stage', 'completed')->whereNull('completed_at')->update(['completed_at' => now()]);
            ProductionRework::create([
                'job_id' => $job->id, 'from_stage' => 'completed', 'to_stage' => $to, 'reason' => $data['reason'], 'is_complaint' => 1,
                'fault_stage' => $data['fault_stage'] ?? null, 'fault_user_id' => $data['fault_user_id'] ?? null,
                'loss_amount' => $data['loss_amount'] ?? 0, 'created_by' => $userId,
            ]);
            $route = $job->routeStages();
            ProductionJobTask::where('job_id', $job->id)->whereIn('stage', array_slice($route, array_search($to, $route, true)))
                ->update(['is_completed' => 0, 'completed_at' => null, 'completed_by' => null]);
            // Rated again when it is finished, and the customer is told again when it is ready.
            $job->update(['status' => 'active', 'final_rated_at' => null, 'final_rated_by' => null, 'customer_ready_at' => null, 'customer_out_at' => null]);
            $this->enterStage($job, $to, 'Opened again: '.$data['reason'], $userId, true);
        });
        $label = ProductionJob::allStages()[$to];
        $this->log($job, 'Opened again after it was completed, sent to '.$label.': '.$data['reason'], $userId);
        $this->later(fn () => $this->notifier->notifyStageTeam($to, $job->fresh(), $data['reason']));

        return ['success' => true, 'message' => 'Job is open again in '.$label.'.'];
    }

    // ── History ──────────────────────────────────────────────────────────────

    /** Everything that happened to a job with the time and the person, the newest first. */
    public function history(ProductionJob $job): array
    {
        $labels = ProductionJob::allStages();
        $names = [];
        $name = function ($id) use (&$names) {
            return $id ? ($names[$id] ?? $names[$id] = ProductionJobAssignment::userDisplayName(User::find($id))) : '';
        };
        $rows = [['at' => $job->created_at ?: $job->started_at, 'text' => 'Job created', 'who' => $name($job->created_by)]];
        $stages = ProductionJobStage::with('sessions')->where('job_id', $job->id)->orderBy('id')->get();
        foreach ($stages as $i => $stage) {
            $label = $labels[$stage->stage] ?? $stage->stage;
            $rows[] = ['at' => $stage->started_at, 'text' => ($i ? 'Moved to ' : 'Started in ').$label.($stage->notes ? ': '.$stage->notes : ''), 'who' => $name($stage->moved_by)];
            foreach ($stage->sessions as $session) {
                $rows[] = ['at' => $session->started_at, 'text' => 'Work started in '.$label, 'who' => $name($session->user_id)];
                if ($session->ended_at) {
                    $rows[] = ['at' => $session->ended_at, 'text' => 'Work stopped in '.$label.' after '.ProductionJobStage::duration($session->minutes())
                        .($session->auto_ended ? ' (stopped by the system)' : ''), 'who' => $name($session->user_id)];
                }
            }
            if ($stage->task_ended_at && $stage->task_started_at) {
                $rows[] = ['at' => $stage->task_ended_at, 'text' => $label.' finished its work', 'who' => ''];
            }
        }
        foreach (ProductionJobEvent::where('job_id', $job->id)->get() as $event) {
            $rows[] = ['at' => $event->created_at, 'text' => $event->text, 'who' => $name($event->user_id)];
        }
        foreach (ProductionStageApproval::where('job_id', $job->id)->get() as $request) {
            $rows[] = ['at' => $request->created_at, 'text' => 'Asked for approval: '.self::requestLabel($request).($request->notes ? ': '.$request->notes : ''), 'who' => $name($request->requested_by)];
            if ($request->reviewed_at) {
                $rows[] = ['at' => $request->reviewed_at, 'text' => ($request->status === 'approved' ? 'Approved: ' : 'Rejected: ').self::requestLabel($request).($request->review_notes ? ': '.$request->review_notes : ''), 'who' => $name($request->reviewed_by)];
            }
        }
        $rows = array_values(array_filter($rows, fn ($row) => $row['at']));
        $order = array_keys($rows);
        $at = fn ($i) => Carbon::parse($rows[$i]['at'])->getTimestamp();
        usort($order, fn ($a, $b) => [$at($b), $b] <=> [$at($a), $a]);

        return array_map(fn ($i) => $rows[$i], $order);
    }

    // ── Hold, cancel ─────────────────────────────────────────────────────────

    public function hold(ProductionJob $job, string $reason, ?string $note, int $userId): array
    {
        $this->mustBeOpen($job);
        $this->closeAllSessions($job);
        $job->update(['status' => 'hold', 'hold_reason' => $reason, 'status_note' => $note, 'status_at' => now()]);
        $text = self::HOLD_REASONS[$reason].($note ? ' ('.$note.')' : '');
        $this->log($job, 'Put on hold: '.$text, $userId);
        $this->later(fn () => $this->notifier->notifyManagers('⏸ *Job on hold*', $job, $text, $userId));

        return ['success' => true, 'message' => 'Job is on hold.'];
    }

    public function resume(ProductionJob $job, int $userId): array
    {
        if ($job->status !== 'hold') {
            throw new \RuntimeException('This job is not on hold.');
        }
        $job->update(['status' => 'active', 'hold_reason' => null, 'status_note' => null, 'status_at' => now()]);
        $this->log($job, 'Taken off hold', $userId);
        $this->later(fn () => $this->notifier->notifyStageTeam($job->current_stage, $job->fresh()));

        return ['success' => true, 'message' => 'Job is active again.'];
    }

    public function requestCancel(ProductionJob $job, string $reason, int $userId, bool $manager): array
    {
        if ($job->status === 'cancelled' || $job->current_stage === 'completed') {
            throw new \RuntimeException('This job is already closed.');
        }
        $this->mustNotWait($job);

        return $manager ? $this->cancel($job, $reason, $userId) : $this->ask($job, 'cancel', 'cancelled', ['reason' => $reason], $userId);
    }

    private function cancel(ProductionJob $job, string $reason, int $userId): array
    {
        DB::transaction(function () use ($job, $reason, $userId) {
            $this->closeAllSessions($job);
            $job->update(['status' => 'cancelled', 'hold_reason' => null, 'status_note' => $reason, 'status_at' => now()]);
            $closed = ['status' => 'rejected', 'reviewed_by' => $userId, 'reviewed_at' => now(), 'review_notes' => 'Job cancelled.'];
            ProductionStageApproval::pending()->where('job_id', $job->id)->where('type', '!=', 'cancel')->update($closed);
            ProductionMaterialRequest::pending()->where('job_id', $job->id)->update($closed);
        });
        $this->log($job, 'Cancelled: '.$reason, $userId);

        return ['success' => true, 'pending' => false, 'message' => 'Job cancelled. If issued materials went back to the store, remove them from the job.'];
    }

    public function restore(ProductionJob $job, int $userId): array
    {
        if ($job->status !== 'cancelled') {
            throw new \RuntimeException('This job is not cancelled.');
        }
        $job->update(['status' => 'active', 'status_note' => null, 'status_at' => now()]);
        $this->log($job, 'Opened again after being cancelled', $userId);

        return ['success' => true, 'message' => 'Job is active again.'];
    }

    // ── Manager approval ─────────────────────────────────────────────────────

    private function ask(ProductionJob $job, string $type, string $to, array $data, int $userId): array
    {
        $request = ProductionStageApproval::create([
            'job_id' => $job->id,
            'from_stage' => $job->current_stage,
            'to_stage' => $to,
            'type' => $type,
            'status' => 'pending',
            'requested_by' => $userId,
            'notes' => $data['reason'] ?? $data['notes'] ?? null,
            'payload' => $data,
        ]);
        $text = self::requestLabel($request).($request->notes ? ': '.$request->notes : '');
        $this->later(fn () => $this->notifier->notifyManagers('🔔 *Approval needed*', $job, $text, $userId, route('production.manager')));

        return ['success' => true, 'pending' => true, 'message' => 'Sent to the Production Manager for approval.'];
    }

    public static function requestLabel(ProductionStageApproval $request): string
    {
        $to = ProductionJob::allStages()[$request->to_stage] ?? $request->to_stage;
        $labels = ['return' => 'Send back to '.$to, 'skip' => 'Skip ahead to '.$to, 'cancel' => 'Cancel the job'];

        return $labels[$request->type] ?? 'Move to '.$to;
    }

    public function approve(ProductionStageApproval $request, ?string $note, int $managerId): array
    {
        $job = ProductionJob::findOrFail($request->job_id);
        if ($job->status === 'cancelled' || $job->current_stage !== $request->from_stage) {
            $this->review($request, 'rejected', $managerId, 'Closed: the job is no longer in that section.');

            throw new \RuntimeException('The job has moved or was cancelled. Request closed.');
        }
        $data = $request->payload ?? [];
        if ($request->type === 'return') {
            $result = $this->sendBack($job, $request->to_stage, $data, $managerId);
        } elseif ($request->type === 'cancel') {
            $result = $this->cancel($job, (string) $request->notes, $managerId);
        } else {
            $result = $this->move($job, $request->to_stage, $data, $managerId);
        }
        $this->review($request, 'approved', $managerId, $note);
        $this->tellRequester($request, $job, true);

        return ['message' => 'Approved. '.$result['message']] + $result;
    }

    public function reject(ProductionStageApproval $request, ?string $note, int $managerId): array
    {
        $this->review($request, 'rejected', $managerId, $note ?: 'Rejected by Production Manager.');
        $this->tellRequester($request, $request->job, false);

        return ['success' => true, 'message' => 'Request rejected. The job stays where it is.'];
    }

    private function review(ProductionStageApproval $request, string $status, int $managerId, ?string $note): void
    {
        $request->update(['status' => $status, 'reviewed_by' => $managerId, 'reviewed_at' => now(), 'review_notes' => $note]);
    }

    private function tellRequester(ProductionStageApproval $request, ?ProductionJob $job, bool $approved): void
    {
        if ($job) {
            $this->later(fn () => $this->notifier->notifyRequester(
                (int) $request->requested_by, $job, self::requestLabel($request), $approved, $request->review_notes
            ));
        }
    }

    // ── Items and parts ──────────────────────────────────────────────────────

    /**
     * Send the finished items to a later section. They become a part of the job with its own
     * number (PRN-2026-0001-A); the rest stays here.
     *
     * @param  array  $quantities  item id => quantity that is finished
     */
    public function sendItems(ProductionJob $job, array $quantities, ?string $to, ?string $notes, int $userId, bool $manager, array $confirmed = []): array
    {
        $this->mustBeOpen($job);
        $this->mustNotWait($job);
        $to = $this->laterStage($job, $to);
        if ($question = $this->dueQuestion($job, $to, $confirmed)) {
            return $question;
        }

        $part = DB::transaction(function () use ($job, $quantities, $userId) {
            $job = $this->lockAt($job, $job->current_stage);
            $items = $job->items()->get();
            $send = self::finishedItems($items, $quantities);
            $part = $this->makePart($job, $userId);
            $names = [];
            foreach ($items as $item) {
                if (! isset($send[$item->id])) {
                    continue;
                }
                $moved = ProductionJobItem::create(['job_id' => $part->id, 'name' => $item->name, 'quantity' => $send[$item->id]]);
                $names[] = $moved->label();
                $rest = round($item->quantity - $send[$item->id], 4);
                $rest > 0 ? $item->update(['quantity' => $rest]) : $item->delete();
            }
            $text = implode(', ', $names);
            $this->log($job, 'Part '.$part->job_number.' sent ahead: '.$text, $userId);
            $this->log($part, 'Split from '.$job->job_number.': '.$text, $userId);

            return $part;
        });

        $result = $this->requestMove($part, $to, ['notes' => $notes], $userId, $manager, ['due']);
        $result['message'] = $part->job_number.': '.$result['message'];

        return $result;
    }

    /** Checks the typed quantities. Returns item id => quantity to send. */
    public static function finishedItems(iterable $items, array $quantities): array
    {
        $send = [];
        $left = 0;
        foreach ($items as $item) {
            $quantity = round((float) ($quantities[$item->id] ?? 0), 4);
            if ($quantity < 0 || $quantity > $item->quantity) {
                throw new \RuntimeException('Only '.(float) $item->quantity.' of '.$item->name.' is in this job.');
            }
            if ($quantity > 0) {
                $send[$item->id] = $quantity;
            }
            $left += $item->quantity - $quantity;
        }
        if (! $send) {
            throw new \RuntimeException('Enter how many of each item are finished.');
        }
        if ($left < 0.0001) {
            throw new \RuntimeException('That is everything in this job. Use Move instead.');
        }

        return $send;
    }

    private function makePart(ProductionJob $job, int $userId): ProductionJob
    {
        $root = $job->parent ?: $job;
        $part = ProductionJob::create([
            'job_number' => $root->job_number.'-'.self::partSuffix(ProductionJob::where('parent_job_id', $root->id)->count()),
            'parent_job_id' => $root->id,
            'customer_name' => $job->customer_name,
            'customer_phone' => $job->customer_phone,
            'title' => $job->title,
            'description' => $job->description,
            'google_drive_url' => $job->google_drive_url,
            'priority' => $job->priority,
            'due_date' => $job->due_date,
            'current_stage' => $job->current_stage,
            'route' => $job->route,
            'created_by' => $userId,
            'started_at' => $job->started_at,
            'no_auto_link' => true, // its invoice is the one of the main job
        ]);
        $stage = $this->openStage($job);
        ProductionJobStage::create([
            'job_id' => $part->id,
            'stage' => $job->current_stage,
            'notes' => 'Part of '.$root->job_number.'. Its working time is in that job.',
            'moved_by' => $userId,
            'started_at' => $stage ? $stage->started_at : now(),
        ]);

        $copy = [
            ProductionJobAssignment::class => ['stage', 'user_id', 'assigned_by'],
            ProductionJobSectionPlan::class => ['stage', 'estimated_minutes', 'notes'],
            ProductionJobTask::class => ['stage', 'title', 'estimated_minutes', 'sort_order'],
        ];
        foreach ($copy as $model => $fields) {
            foreach ($model::where('job_id', $job->id)->whereIn('stage', $job->laterStages())->get() as $row) {
                $model::create(['job_id' => $part->id] + $row->only($fields));
            }
        }

        return $part;
    }

    /** 0 => A, 25 => Z, 26 => AA */
    public static function partSuffix(int $n): string
    {
        $text = '';
        for ($n++; $n > 0; $n = intdiv($n - 1, 26)) {
            $text = chr(65 + ($n - 1) % 26).$text;
        }

        return $text;
    }

    // ── Invoice and delivery ─────────────────────────────────────────────────

    /** What the customer still has to pay. null without an invoice. */
    public function dueInfo(ProductionJob $job): ?array
    {
        $sale = $job->invoice();
        if (! $sale) {
            return null;
        }
        $due = round(max(0, (float) $sale->final_total - (float) app(TransactionUtil::class)->getTotalPaid($sale->id)), 2);
        $parcel = $this->parcel($job);

        return [
            'sale_id' => $sale->id,
            'invoice_no' => $sale->invoice_no,
            'total' => (float) $sale->final_total,
            'due' => $due,
            'to_collect' => round(max(0, $due - ($parcel ? (float) $parcel->amount : 0)), 2), // Fardar collects the rest
        ];
    }

    /** Asked before work leaves the building. */
    private function dueQuestion(ProductionJob $job, string $to, array $confirmed): ?array
    {
        if (($job->current_stage !== 'dispatch' && $to !== 'completed') || in_array('due', $confirmed, true)) {
            return null;
        }
        $due = $this->dueInfo($job);
        if (! $due || $due['to_collect'] <= 0) {
            return null;
        }

        return ['success' => false, 'confirm' => 'due',
            'message' => 'Rs. '.number_format($due['to_collect'], 2).' is still unpaid on invoice '.$due['invoice_no'].'. Hand it over anyway?'];
    }

    /** The Fardar parcel of this job, if one was accepted. */
    public function parcel(ProductionJob $job): ?DeliveryParcel
    {
        $sale = $job->invoice();

        return DeliveryParcel::where('api_status_code', 200)->where('state', '!=', 'failed')
            ->where(function ($q) use ($job, $sale) {
                $q->where('production_job_id', $job->id);
                if ($sale) {
                    $q->orWhere(fn ($w) => $w->whereNull('production_job_id')->where('transaction_id', $sale->id));
                }
            })->orderByDesc('id')->first();
    }

    public function linkInvoice(ProductionJob $job, Transaction $sale, ?int $userId): void
    {
        $job->update(['sale_id' => $sale->id, 'no_auto_link' => false]);
        $job->setRelation('sale', $sale);
        $this->log($job, 'Linked to invoice '.$sale->invoice_no.($userId ? '' : ' (same phone number)'), $userId);
    }

    public function unlinkInvoice(ProductionJob $job, int $userId): void
    {
        $job->update(['sale_id' => null, 'no_auto_link' => true]);
        $this->log($job, 'Invoice link removed', $userId);
    }

    /** Link a job to its invoice when the phone number leaves no doubt: one job, one invoice. */
    public function autoLinkJob(ProductionJob $job, int $businessId): void
    {
        $phone = self::phoneKey($job->customer_phone);
        if ($job->sale_id || $job->parent_job_id || $job->no_auto_link || ! $phone || ! $businessId) {
            return;
        }
        $sales = self::openSales($businessId, $phone)->limit(2)->get();
        if ($sales->count() === 1 && $this->unlinkedJobs($phone)->count() === 1) {
            $this->linkInvoice($job, $sales->first(), null);
        }
    }

    public function autoLinkSale(Transaction $sale): void
    {
        $phone = self::phoneKey(optional($sale->contact)->mobile);
        if ($sale->type !== 'sell' || $sale->status !== 'final' || ! $phone || ProductionJob::where('sale_id', $sale->id)->exists()) {
            return;
        }
        $jobs = $this->unlinkedJobs($phone);
        if ($jobs->count() === 1 && self::openSales((int) $sale->business_id, $phone)->count() === 1) {
            $this->linkInvoice($jobs->first(), $sale, null);
        }
    }

    private function unlinkedJobs(string $phone): Collection
    {
        return ProductionJob::whereNull('sale_id')->whereNull('parent_job_id')->notCancelled()->where('no_auto_link', 0)
            ->where('created_at', '>=', now()->subDays(60))
            ->whereRaw("REPLACE(REPLACE(customer_phone, ' ', ''), '-', '') LIKE ?", ['%'.$phone])->limit(2)->get();
    }

    /** Invoices of the last 30 days that no job is linked to. */
    public static function openSales(int $businessId, ?string $phone = null)
    {
        $query = Transaction::with('contact')->where('business_id', $businessId)->where('type', 'sell')->where('status', 'final')
            ->where('transaction_date', '>=', now()->subDays(30))
            ->whereNotIn('id', ProductionJob::whereNotNull('sale_id')->select('sale_id'))
            ->orderByDesc('id');
        if ($phone) {
            $query->whereHas('contact', fn ($c) => $c->whereRaw("REPLACE(REPLACE(mobile, ' ', ''), '-', '') LIKE ?", ['%'.$phone]));
        }

        return $query;
    }

    /** Last 9 digits, the same for 077…, 9477… and +94 77…. null when it is not a full number. */
    public static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }

    // ── Shared ───────────────────────────────────────────────────────────────

    /** The people who worked on this job in a section: timers first, otherwise who was assigned. */
    public function workers(ProductionJob $job, string $stage): Collection
    {
        $ids = ProductionWorkSession::where('job_id', $job->id)
            ->whereIn('stage_id', ProductionJobStage::where('job_id', $job->id)->where('stage', $stage)->select('id'))
            ->distinct()->pluck('user_id');
        if ($ids->isEmpty() && $job->parent) {
            return $this->workers($job->parent, $stage);
        }
        if ($ids->isEmpty()) {
            $ids = ProductionJobAssignment::where('job_id', $job->id)->where('stage', $stage)->pluck('user_id');
        }

        return User::whereIn('id', $ids)->get();
    }

    public function pendingRequest(ProductionJob $job): ?ProductionStageApproval
    {
        return ProductionStageApproval::pending()->where('job_id', $job->id)->where('from_stage', $job->current_stage)->latest('id')->first();
    }

    public function openStage(ProductionJob $job): ?ProductionJobStage
    {
        return ProductionJobStage::with('sessions')->where('job_id', $job->id)->where('stage', $job->current_stage)
            ->whereNull('completed_at')->latest('id')->first();
    }

    public function log(ProductionJob $job, string $text, ?int $userId): void
    {
        ProductionJobEvent::create(['job_id' => $job->id, 'text' => mb_substr($text, 0, 500), 'user_id' => $userId]);
    }

    /** WhatsApp messages go out after the page has answered, so nobody waits for them. */
    public function later(callable $send): void
    {
        app()->terminating(function () use ($send) {
            try {
                $send();
            } catch (\Throwable $e) {
                \Log::warning('Production message failed: '.$e->getMessage());
            }
        });
    }

    private function closeStage(ProductionJob $job, array $data): void
    {
        $this->closeAllSessions($job);
        $stage = $this->openStage($job);
        if ($stage) {
            $stage->update([
                'completed_at' => now(),
                'task_ended_at' => $stage->task_started_at ? ($stage->task_ended_at ?: now()) : null,
                'stage_rate' => $data['stage_rate'] ?? null,
                'stage_rate_notes' => $data['stage_rate_notes'] ?? null,
            ]);
        }
    }

    private function enterStage(ProductionJob $job, string $stage, ?string $notes, int $userId, bool $rework = false): void
    {
        $job->update(['current_stage' => $stage]);
        ProductionJobStage::create([
            'job_id' => $job->id, 'stage' => $stage, 'notes' => $notes, 'moved_by' => $userId,
            'started_at' => now(), 'is_rework' => $rework,
        ]);
    }

    private function lock(ProductionJob $job): ProductionJob
    {
        return ProductionJob::whereKey($job->id)->lockForUpdate()->firstOrFail();
    }

    /** Lock the job and make sure nobody moved it in the meantime. */
    private function lockAt(ProductionJob $job, string $stage): ProductionJob
    {
        $job = $this->lock($job);
        $this->mustBeOpen($job);
        if ($job->current_stage !== $stage) {
            throw new \RuntimeException('This job has already moved. Refresh the page.');
        }

        return $job;
    }

    private function mustBeOpen(ProductionJob $job): void
    {
        if ($job->status === 'hold') {
            throw new \RuntimeException('This job is on hold. Take it off hold first.');
        }
        if (! $job->isOpen()) {
            throw new \RuntimeException('This job is already closed.');
        }
    }

    private function mustNotWait(ProductionJob $job): void
    {
        if ($this->pendingRequest($job)) {
            throw new \RuntimeException('A request for this job is already waiting for the Production Manager.');
        }
    }

    /** Section members by section, for the "whose mistake" list. */
    public static function teams(): array
    {
        $teams = [];
        foreach (ProductionStageEmployee::with('user')->get() as $row) {
            if ($row->user) {
                $teams[$row->stage][] = ['id' => $row->user_id, 'name' => ProductionJobAssignment::userDisplayName($row->user)];
            }
        }

        return $teams;
    }
}
