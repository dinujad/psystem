<?php

namespace App\Services;

use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionJobStage;
use App\ProductionMachine;
use App\ProductionStageEmployee;
use App\ProductionWorkSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who has how much work, the best person for a waiting job, how long work should take,
 * the jobs that will not be ready by the due date, and what each person can do.
 */
class WorkPlanner
{
    public const LEVELS = [1 => 'Learning', 2 => 'Can do it', 3 => 'Expert'];

    /** Minutes of a working day, when the shift is not known. */
    private const DAY_MINUTES = 8 * 60;

    private int $businessId;

    private ProductionPerformance $performance;

    private ?array $open = null;

    public function __construct(int $businessId)
    {
        $this->businessId = $businessId;
        $this->performance = new ProductionPerformance($businessId);
    }

    // ── Open work ────────────────────────────────────────────────────────────

    /** Every open job in its section now, with the time it should take, the time worked and who has it. */
    public function openJobs(): array
    {
        if ($this->open !== null) {
            return $this->open;
        }
        $jobs = ProductionJob::with('assignments')->where('current_stage', '!=', 'completed')->notCancelled()->workOrder()->get();
        $records = ProductionJobStage::whereIn('job_id', $jobs->pluck('id')->all())->whereNull('completed_at')->get()->keyBy('job_id');
        $estimates = $this->performance->estimates($jobs->map(fn ($j) => [(int) $j->id, $j->current_stage])->values()->all());
        $worked = $this->performance->workedOn($records->pluck('id')->values()->all());
        $out = [];
        foreach ($jobs as $job) {
            $record = $records->get($job->id);
            if ($record && $record->task_ended_at) {
                continue; // section work done, waits to move on
            }
            $estimate = $estimates[$job->id.'|'.$job->current_stage] ?? ['minutes' => null, 'basis' => '', 'people' => []];
            $done = $record ? (int) round($worked[$record->id] ?? 0) : 0;
            $people = $job->assignments->where('stage', $job->current_stage)->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
            $running = $record ? ProductionWorkSession::where('stage_id', $record->id)->whereNull('ended_at')->pluck('user_id')->map(fn ($id) => (int) $id)->all() : [];
            $out[$job->id] = [
                'job' => $job, 'stage' => $job->current_stage, 'stage_label' => ProductionJob::allStages()[$job->current_stage] ?? $job->current_stage,
                'expected' => $estimate['minutes'], 'basis' => $estimate['basis'], 'speeds' => $estimate['people'], 'worked' => $done,
                'left' => $estimate['minutes'] !== null ? max(0, $estimate['minutes'] - $done) : null,
                'people' => array_values(array_unique(array_merge($people, $running))), 'running' => $running,
                'due' => $job->due_date ? $job->due_date->toDateString() : null, 'hold' => $job->status === 'hold',
            ];
        }

        return $this->open = $out;
    }

    // ── Workload ─────────────────────────────────────────────────────────────

    /**
     * Minutes of work waiting for each person: their share of open jobs and today's to-dos,
     * against the minutes left in their day.
     */
    public function workload(): array
    {
        $staff = $this->performance->staff();
        $live = $this->performance->live()['rows'];
        $todos = $this->performance->openTodos($staff->keys()->all());
        $rows = [];
        foreach ($staff as $id => $person) {
            $rows[$id] = $person + ['jobs' => [], 'job_minutes' => 0, 'unknown' => 0, 'todo_minutes' => 0, 'todos' => 0,
                'state' => $live[$id]['state'] ?? 'out', 'day_left' => $this->dayLeft($id, $live[$id] ?? null)];
        }
        foreach ($this->openJobs() as $row) {
            if ($row['hold'] || ! $row['people']) {
                continue;
            }
            $share = $row['left'] !== null ? $row['left'] / count($row['people']) : null;
            foreach ($row['people'] as $userId) {
                if (! isset($rows[$userId])) {
                    continue;
                }
                $rows[$userId]['jobs'][] = $row['job']->job_number;
                $share === null ? $rows[$userId]['unknown']++ : $rows[$userId]['job_minutes'] += $share;
            }
        }
        foreach ($todos as $userId => $groups) {
            foreach (array_merge($groups['overdue'] ?? [], $groups['due'] ?? []) as $item) {
                if (! isset($rows[$userId])) {
                    continue;
                }
                $left = max(0, (int) ($item->allocated_minutes ?: 60) - intdiv(EmployeeTodoPerformance::workedSeconds($item), 60));
                $rows[$userId]['todo_minutes'] += $left;
                $rows[$userId]['todos']++;
            }
        }
        foreach ($rows as $id => $row) {
            $total = (int) round($row['job_minutes'] + $row['todo_minutes']);
            $rows[$id]['total'] = $total;
            $rows[$id]['job_minutes'] = (int) round($row['job_minutes']);
            $rows[$id]['load'] = $row['day_left'] > 0 ? (int) round(100 * $total / $row['day_left']) : ($total > 0 ? 999 : 0);
        }
        uasort($rows, fn ($a, $b) => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

        return $rows;
    }

    /** Minutes left in today's working day of one person: to the end of the shift, or a whole day before they come. */
    private function dayLeft(int $userId, ?array $live): int
    {
        if (! $live || in_array($live['state'], ['left', 'leave'], true)) {
            return 0;
        }
        try {
            $shift = app(\Modules\Essentials\Utils\EssentialsUtil::class)->resolveShiftForUser($userId, now());
        } catch (\Throwable $e) {
            $shift = null;
        }
        $end = $shift && ! empty($shift->end_time) && ($shift->type ?? 'fixed_shift') === 'fixed_shift' ? strtotime(now()->toDateString().' '.$shift->end_time) : strtotime(now()->toDateString().' 18:00:00');
        $start = $shift && ! empty($shift->start_time) && ($shift->type ?? 'fixed_shift') === 'fixed_shift' ? strtotime(now()->toDateString().' '.$shift->start_time) : $end - self::DAY_MINUTES * 60;

        return max(0, intdiv($end - max($start, now()->getTimestamp()), 60));
    }

    // ── Best person ──────────────────────────────────────────────────────────

    /**
     * People of the section for a job, the best first: who knows the work, who was fast on the same
     * product before, who has the least waiting, and who is here today.
     */
    public function suggest(ProductionJob $job, ?array $workload = null): array
    {
        $stage = $job->current_stage;
        $ids = ProductionStageEmployee::activeIds($stage);
        if (! $ids) {
            return [];
        }
        $workload = $workload ?? $this->workload();
        $open = $this->openJobs()[$job->id] ?? null;
        $speeds = $open['speeds'] ?? [];
        $skills = $this->skills();
        $out = [];
        foreach ($ids as $userId) {
            $row = $workload[$userId] ?? null;
            if (! $row) {
                continue;
            }
            $level = $skills[$userId][$stage] ?? 2;
            $ratio = $speeds[$userId] ?? null;
            $away = in_array($row['state'], ['left', 'leave', 'out'], true);
            $score = $level * 25 + ($ratio !== null ? max(-25, min(25, (1 - $ratio) * 50)) : 0) - min(60, $row['total'] / 10) + ($away ? -40 : 15) + ($row['state'] === 'free' ? 15 : 0);
            $why = [self::LEVELS[$level] ?? 'Can do it'];
            if ($ratio !== null) {
                $why[] = $ratio <= 0.9 ? 'fast on this product before' : ($ratio >= 1.2 ? 'slower on this product before' : 'usual speed on this product');
            }
            $why[] = $row['total'] ? ProductionJobStage::duration($row['total']).' of work waiting' : 'nothing waiting';
            $why[] = ['free' => 'free now', 'working' => 'on work now', 'system' => 'in the system', 'break' => 'on a break', 'left' => 'gone home', 'leave' => 'on leave', 'out' => 'not in today'][$row['state']] ?? '';
            $out[] = ['id' => $userId, 'name' => $row['name'], 'score' => (int) round($score), 'why' => implode(', ', array_filter($why))];
        }
        usort($out, fn ($a, $b) => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);

        return $out;
    }

    /** Open jobs in a section with nobody named on them, with the best people for each. */
    public function waitingForPerson(): array
    {
        $workload = $this->workload();
        $out = [];
        foreach ($this->openJobs() as $row) {
            if (! $row['people'] && ! $row['hold'] && in_array($row['stage'], ProductionStageEmployee::workableStages(), true)) {
                $out[] = $row + ['best' => array_slice($this->suggest($row['job'], $workload), 0, 3)];
            }
        }

        return $out;
    }

    // ── Due dates ────────────────────────────────────────────────────────────

    /**
     * Jobs that will probably not be ready by the due date: the work still to do in this and the later
     * sections is more than the working time left. Without enough history every section counts as one hour.
     */
    public function atRisk(): array
    {
        $open = $this->openJobs();
        if (! $open) {
            return [];
        }
        $later = [];
        foreach ($open as $id => $row) {
            foreach ($row['job']->laterStages() as $stage) {
                $later[] = [$id, $stage];
            }
        }
        $estimates = $this->performance->estimates($later);
        $out = [];
        foreach ($open as $id => $row) {
            if (! $row['due'] || $row['due'] > now()->copy()->addDays(3)->toDateString()) {
                continue;
            }
            $need = $row['left'] ?? 60;
            foreach ($row['job']->laterStages() as $stage) {
                if ($stage !== 'completed') {
                    $need += $estimates[$id.'|'.$stage]['minutes'] ?? 60;
                }
            }
            $have = $this->workingMinutesUntil($row['due']);
            $late = $row['due'] < now()->toDateString();
            if ($late || $need > $have || $row['hold']) {
                $out[] = $row + ['need' => $need, 'have' => $have, 'late' => $late,
                    'why' => $late ? 'Past the due date' : ($row['hold'] ? 'On hold, due '.date('d M', strtotime($row['due'])) : 'About '.ProductionJobStage::duration($need).' of work left, '.ProductionJobStage::duration($have).' of working time until the due date')];
            }
        }

        return $out;
    }

    /** Working minutes from now to the end of the due day, 8 AM to 6 PM, Sundays off. */
    private function workingMinutesUntil(string $due): int
    {
        $minutes = 0;
        $day = now()->copy()->startOfDay();
        $now = now()->getTimestamp();
        while ($day->toDateString() <= $due) {
            if (! $day->isSunday()) {
                $s = max($now, strtotime($day->toDateString().' 08:00:00'));
                $e = strtotime($day->toDateString().' 18:00:00');
                $minutes += max(0, intdiv($e - $s, 60));
            }
            $day->addDay();
        }

        return $minutes;
    }

    // ── Skills ───────────────────────────────────────────────────────────────

    /** user id => skill => level. A section member with nothing set counts as "Can do it". */
    public function skills(): array
    {
        if (! Schema::hasTable('user_skills')) {
            return [];
        }
        $out = [];
        foreach (DB::table('user_skills')->where('business_id', $this->businessId)->get() as $row) {
            $out[(int) $row->user_id][$row->skill] = (int) $row->level;
        }

        return $out;
    }

    /** Skills shown as columns: the sections, then the machines. */
    public function skillColumns(): array
    {
        $columns = [];
        foreach (ProductionStageEmployee::workableStages() as $stage) {
            $columns[$stage] = ProductionJob::allStages()[$stage] ?? ucfirst($stage);
        }
        if (Schema::hasTable('production_machines')) {
            foreach (ProductionMachine::where('business_id', $this->businessId)->where('active', 1)->orderBy('name')->get() as $machine) {
                $columns['machine:'.$machine->id] = $machine->name;
            }
        }

        return $columns;
    }

    public function setSkill(int $userId, string $skill, int $level): void
    {
        if (! array_key_exists($skill, $this->skillColumns())) {
            throw new \RuntimeException('Unknown skill.');
        }
        if ($level <= 0) {
            DB::table('user_skills')->where('user_id', $userId)->where('skill', $skill)->delete();

            return;
        }
        DB::table('user_skills')->updateOrInsert(['user_id' => $userId, 'skill' => $skill], [
            'business_id' => $this->businessId, 'level' => min(3, $level), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Learned times per product and section, for the manager to see what the system expects. */
    public function learnedTimes(): array
    {
        $out = [];
        foreach ($this->openJobs() as $row) {
            if ($row['expected'] !== null) {
                $out[] = $row;
            }
        }

        return $out;
    }
}
