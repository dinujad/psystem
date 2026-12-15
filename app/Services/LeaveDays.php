<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Approved leave. Work due on a leave day is due on the first day after the leave. */
class LeaveDays
{
    /** @var array user id => [date => true] */
    private static array $days = [];

    public static function forget(): void
    {
        self::$days = [];
    }

    /** Reads the leaves of many people with one query. */
    public static function load(array $userIds): void
    {
        $new = array_diff(array_map('intval', $userIds), array_keys(self::$days));
        if (! $new) {
            return;
        }
        foreach ($new as $id) {
            self::$days[$id] = [];
        }
        $rows = DB::table('essentials_leaves')->whereIn('user_id', $new)->where('status', 'approved')
            ->where('end_date', '>=', now()->subDays(200)->toDateString())->get();
        foreach ($rows as $row) {
            for ($date = substr($row->start_date, 0, 10), $n = 0; $date <= substr($row->end_date, 0, 10) && $n < 400; $n++) {
                self::$days[(int) $row->user_id][$date] = true;
                $date = date('Y-m-d', strtotime($date.' +1 day'));
            }
        }
    }

    public static function dueOn(int $userId, string $date): string
    {
        self::load([$userId]);
        while (isset(self::$days[$userId][$date])) {
            $date = date('Y-m-d', strtotime($date.' +1 day'));
        }

        return $date;
    }
}
