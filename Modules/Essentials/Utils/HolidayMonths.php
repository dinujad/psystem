<?php

namespace Modules\Essentials\Utils;

use DB;
use Illuminate\Support\Facades\Schema;
use Modules\Essentials\Entities\EssentialsHoliday;

/**
 * The monthly holiday calendar (HRM → Holidays). Sundays are holidays for everyone and are
 * never stored; an admin adds the other holidays of each month and confirms the month.
 */
class HolidayMonths
{
    const TABLE = 'essentials_holiday_months';

    private static $ready = null;

    public static function ready()
    {
        if (self::$ready === null) {
            self::$ready = Schema::hasTable(self::TABLE);
        }

        return self::$ready;
    }

    /**
     * The month an admin still has to set, or NULL: this month until it is confirmed, then
     * next month from the last three days of this one.
     */
    public static function pending($business_id, $today = null)
    {
        if (! self::ready()) {
            return null;
        }
        $ts = strtotime(($today ?: date('Y-m-d')).' 12:00');
        $months = [date('Y-m', $ts)];
        if ((int) date('t', $ts) - (int) date('j', $ts) < 3) {
            $months[] = date('Y-m', strtotime(date('Y-m-01', $ts).' +1 month'));
        }
        $confirmed = DB::table(self::TABLE)->where('business_id', $business_id)->whereIn('month', $months)->pluck('month')->all();

        return array_values(array_diff($months, $confirmed))[0] ?? null;
    }

    /** Everything the calendar shows for one month ('YYYY-MM'). */
    public static function calendar($business_id, $month)
    {
        $start = $month.'-01';
        $end = date('Y-m-t', strtotime($start));
        $holidays = EssentialsHoliday::where('business_id', $business_id)
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->get();

        $days = [];
        for ($ts = strtotime($start.' 12:00'); date('Y-m-d', $ts) <= $end; $ts = strtotime('+1 day', $ts)) {
            $date = date('Y-m-d', $ts);
            $day = ['date' => $date, 'sunday' => date('w', $ts) === '0', 'name' => '', 'fixed' => ''];
            foreach ($holidays as $holiday) {
                if ($date < substr((string) $holiday->start_date, 0, 10) || $date > substr((string) $holiday->end_date, 0, 10)) {
                    continue;
                }
                // Longer or one-location holidays are edited in the list below the calendar.
                $key = self::editable($holiday) ? 'name' : 'fixed';
                $day[$key] = $holiday->name ?: 'Holiday';
            }
            $days[] = $day;
        }

        $confirmed = self::ready()
            ? DB::table(self::TABLE.' as m')->leftJoin('users as u', 'u.id', '=', 'm.confirmed_by')
                ->where('m.business_id', $business_id)->where('m.month', $month)
                ->first(['m.updated_at', 'u.first_name', 'u.last_name'])
            : null;

        return [
            'month' => $month,
            'label' => date('F Y', strtotime($start)),
            'blanks' => (int) date('N', strtotime($start)) - 1,
            'days' => $days,
            'previous' => date('Y-m', strtotime($start.' -1 month')),
            'next' => date('Y-m', strtotime($start.' +1 month')),
            'confirmed' => $confirmed,
        ];
    }

    /** Save the one-day, all-location holidays of a month ([date => name]) and confirm the month. */
    public static function save($business_id, $month, array $names, $by)
    {
        $start = $month.'-01';
        $end = date('Y-m-t', strtotime($start));
        $wanted = [];
        foreach ($names as $date => $name) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) && $date >= $start && $date <= $end && ! is_array($name)) {
                // An empty name arrives as NULL; the day is still a holiday.
                $wanted[$date] = mb_substr(trim((string) $name), 0, 190) ?: 'Holiday';
            }
        }

        DB::transaction(function () use ($business_id, $month, $start, $end, $wanted, $by) {
            $existing = EssentialsHoliday::where('business_id', $business_id)
                ->whereDate('start_date', '>=', $start)
                ->whereDate('start_date', '<=', $end)
                ->get();
            foreach ($existing as $holiday) {
                if (! self::editable($holiday)) {
                    continue;
                }
                $date = substr((string) $holiday->start_date, 0, 10);
                if (! isset($wanted[$date])) {
                    $holiday->delete();

                    continue;
                }
                if ($holiday->name !== $wanted[$date]) {
                    $holiday->update(['name' => $wanted[$date]]);
                }
                unset($wanted[$date]);
            }
            foreach ($wanted as $date => $name) {
                EssentialsHoliday::create([
                    'business_id' => $business_id,
                    'name' => $name,
                    'start_date' => $date,
                    'end_date' => $date,
                ]);
            }

            $key = ['business_id' => $business_id, 'month' => $month];
            $now = date('Y-m-d H:i:s');
            $new = DB::table(self::TABLE)->where($key)->exists() ? [] : ['created_at' => $now];
            DB::table(self::TABLE)->updateOrInsert($key, $new + ['confirmed_by' => $by, 'updated_at' => $now]);
        });
    }

    private static function editable($holiday)
    {
        return empty($holiday->location_id)
            && substr((string) $holiday->start_date, 0, 10) === substr((string) $holiday->end_date, 0, 10);
    }
}
