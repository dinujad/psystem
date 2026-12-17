<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * OT seen from production: who works past the shift now, OT per person with the jobs done in it,
 * and the manager's approval. With approval on, salary counts only approved OT from the day it was switched on.
 */
class Overtime
{
    /** Set while the approval board reads the OT as worked, before approval. */
    public static bool $asWorked = false;

    private static ?array $approvals = null;

    public static function approvalOn(): bool
    {
        $settings = ProductionFlow::settings();

        return ! empty($settings['ot_approval']) && ! empty($settings['ot_approval_from']);
    }

    /**
     * Minutes of OT that count on a day, or null when approval does not apply.
     * Called by the HRM OT calculation for every day with OT.
     */
    public static function allowedMinutes(int $userId, string $day, int $minutes): ?int
    {
        if (self::$asWorked || ! self::approvalOn() || $day < ProductionFlow::settings()['ot_approval_from'] || ! Schema::hasTable('ot_approvals')) {
            return null;
        }
        $row = self::approval($userId, $day);
        if (! $row || $row->status !== 'approved') {
            return 0;
        }

        return $row->minutes !== null ? min($minutes, (int) $row->minutes) : $minutes;
    }

    private static function approval(int $userId, string $day)
    {
        if (self::$approvals === null) {
            self::$approvals = [];
        }
        $key = $userId.'|'.$day;
        if (! array_key_exists($key, self::$approvals)) {
            self::$approvals[$key] = DB::table('ot_approvals')->where('user_id', $userId)->where('day', $day)->first();
        }

        return self::$approvals[$key];
    }

    public static function forget(): void
    {
        self::$approvals = null;
    }

    /** Minutes past the end of today's shift for each person who is still in. */
    public function liveMinutes(array $rows): array
    {
        $util = app(\Modules\Essentials\Utils\EssentialsUtil::class);
        $out = [];
        $now = now()->getTimestamp();
        foreach ($rows as $id => $row) {
            if (! in_array($row['state'], ['working', 'system', 'free', 'break'], true)) {
                continue;
            }
            try {
                $shift = $util->resolveShiftForUser($id, now());
            } catch (\Throwable $e) {
                $shift = null;
            }
            if (! $shift || ($shift->type ?? 'fixed_shift') !== 'fixed_shift' || empty($shift->end_time)) {
                continue;
            }
            $end = strtotime(now()->toDateString().' '.$shift->end_time);
            if (! empty($shift->start_time) && $shift->end_time < $shift->start_time) {
                continue; // a night shift ends tomorrow
            }
            if ($now > $end) {
                $out[$id] = ['minutes' => intdiv($now - $end, 60), 'shift_end' => date('h:i A', $end)];
            }
        }

        return $out;
    }

    /**
     * OT per person and day between two dates, as worked, with the approval and the jobs and to-dos done in the OT time.
     *
     * @return array user id => name, minutes, approved, amount, days[]
     */
    public function board(int $businessId, string $from, string $to): array
    {
        self::$asWorked = true;
        try {
            $board = app(\Modules\Essentials\Utils\EssentialsUtil::class)->getAllEmployeesOvertimeBoard($businessId, $from, $to, true);
        } finally {
            self::$asWorked = false;
        }
        self::forget();
        $approvals = Schema::hasTable('ot_approvals') ? DB::table('ot_approvals')->where('business_id', $businessId)->whereBetween('day', [$from, $to])->get()
            ->keyBy(fn ($r) => $r->user_id.'|'.$r->day) : collect();
        $approverIds = $approvals->pluck('by')->unique()->values()->all();
        $approvers = $approverIds ? \App\User::whereIn('id', $approverIds)->get()->keyBy('id') : collect();
        $need = self::approvalOn();
        $since = ProductionFlow::settings()['ot_approval_from'] ?? '';
        $out = [];
        foreach ($board['rows'] as $row) {
            $person = ['user_id' => (int) $row['user_id'], 'name' => $row['name'], 'minutes' => 0, 'counted' => 0, 'amount' => (float) $row['amount'], 'waiting' => 0, 'days' => []];
            foreach ($row['days'] as $day) {
                $minutes = (int) round((float) $day['total_hours'] * 60);
                $approval = $approvals->get($row['user_id'].'|'.$day['date']);
                $applies = $need && $day['date'] >= $since;
                $counted = ! $applies ? $minutes : ($approval && $approval->status === 'approved' ? ($approval->minutes !== null ? min($minutes, (int) $approval->minutes) : $minutes) : 0);
                $state = ! $applies ? 'not_needed' : ($approval ? $approval->status : 'waiting');
                $person['minutes'] += $minutes;
                $person['counted'] += $counted;
                $person['waiting'] += $state === 'waiting' ? 1 : 0;
                $person['days'][] = $day + [
                    'minutes' => $minutes, 'counted' => $counted, 'state' => $state, 'note' => $approval->note ?? null,
                    'by' => $approval && $approvers->get($approval->by) ? \App\ProductionJobAssignment::userDisplayName($approvers->get($approval->by)) : null,
                    'work' => $this->workInOt((int) $row['user_id'], $day),
                ];
            }
            usort($person['days'], fn ($a, $b) => strcmp($b['date'], $a['date']));
            $out[$person['user_id']] = $person;
        }
        uasort($out, fn ($a, $b) => $b['minutes'] <=> $a['minutes']);

        return $out;
    }

    /** Jobs and to-dos with a timer running in the OT part of the day. */
    private function workInOt(int $userId, array $day): array
    {
        $date = $day['date'];
        $in = strtotime($date.' '.$day['clock_in']);
        $out = strtotime($date.' '.$day['clock_out']);
        if ($out < $in) {
            $out += 86400;
        }
        $windows = [];
        if ($day['type'] !== 'normal') {
            $windows[] = [$in, $out];
        } else {
            $start = $day['shift_start'] ? strtotime($date.' '.$day['shift_start']) : null;
            if ($start && (float) $day['early_hours'] > 0) {
                $windows[] = [$in, $start];
            }
            if ((float) $day['after_hours'] > 0) {
                $windows[] = [$out - (int) round((float) $day['after_hours'] * 3600), $out];
            }
        }
        $names = [];
        foreach ($windows as [$s, $e]) {
            $from = date('Y-m-d H:i:s', $s);
            $to = date('Y-m-d H:i:s', $e);
            $jobs = DB::table('production_work_sessions as w')->join('production_jobs as j', 'j.id', '=', 'w.job_id')
                ->where('w.user_id', $userId)->where('w.started_at', '<', $to)->where(fn ($q) => $q->whereNull('w.ended_at')->orWhere('w.ended_at', '>', $from))
                ->distinct()->get(['j.job_number', 'j.title']);
            foreach ($jobs as $job) {
                $names[] = $job->job_number.' '.$job->title;
            }
            if (Schema::hasTable('employee_todo_sessions')) {
                $todos = DB::table('employee_todo_sessions as t')->join('employee_weekly_plan_items as i', 'i.id', '=', 't.item_id')
                    ->where('t.user_id', $userId)->where('t.started_at', '<', $to)->where(fn ($q) => $q->whereNull('t.ended_at')->orWhere('t.ended_at', '>', $from))
                    ->distinct()->pluck('i.title');
                foreach ($todos as $title) {
                    $names[] = 'To-do: '.$title;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** The manager approves or rejects the OT of one day. $minutes null = all of it. */
    public function decide(int $businessId, int $userId, string $day, bool $approve, ?int $minutes, ?string $note, int $by): void
    {
        if (! preg_match('/^\d{4}-\d\d-\d\d$/', $day)) {
            throw new \RuntimeException('Wrong date.');
        }
        DB::table('ot_approvals')->updateOrInsert(['user_id' => $userId, 'day' => $day], [
            'business_id' => $businessId, 'status' => $approve ? 'approved' : 'rejected', 'minutes' => $approve && $minutes !== null ? max(0, $minutes) : null,
            'note' => $note ? mb_substr($note, 0, 500) : null, 'by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::forget();
    }
}
