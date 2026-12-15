<?php

namespace Modules\Essentials\Utils;

/**
 * Works out one employee's basic salary for a month, day by day. No database access:
 * EssentialsUtil::salarySheet() collects the attendance, holidays and leave and passes them in.
 *
 * Every day gets a status, and is either a paid day or not:
 *   worked       came to work                                   paid
 *   worked_off   worked on a Sunday / holiday / weekly off day  paid by the hour on top (see below)
 *   leave        approved leave                                 paid if the setting says so
 *   sunday, holiday, weekly_off                                 paid if the setting says so
 *   pending      today or later, not worked yet                 counted as worked (monthly pay only)
 *   absent, not_joined, no_pay                                  not paid
 *
 * Off days are paid only to somebody who worked or was on leave at least once in the month.
 * With "full" salary, absent days are shown but not taken off.
 */
class SalarySheet
{
    /**
     * @param  array  $in  start, end, today (Y-m-d), salary, pay_period (month|week|day),
     *                     days_per_month (0 = days in the month, otherwise a fixed number), rules,
     *                     holidays [date => name], weekly_off [date => true], leaves [date => true],
     *                     attendance [date => ['in', 'out', 'open']], ot_days, deduction_days
     */
    public static function build(array $in)
    {
        $rules = $in['rules'];
        $full = $rules['salary_by'] === 'full';
        $otByDate = self::otByDate($in['ot_days']);
        $cutByDate = [];
        foreach ($in['deduction_days'] as $row) {
            $cutByDate[$row['date']] = $row;
        }

        $days = [];
        $count = array_fill_keys(['worked', 'worked_off', 'leave', 'sunday', 'holiday', 'weekly_off', 'pending', 'absent', 'not_joined', 'no_pay'], 0);
        for ($ts = strtotime($in['start'].' 12:00'); date('Y-m-d', $ts) <= $in['end']; $ts = strtotime('+1 day', $ts)) {
            $date = date('Y-m-d', $ts);
            $att = $in['attendance'][$date] ?? null;
            $off = isset($in['holidays'][$date]) ? 'holiday'
                : (date('w', $ts) === '0' ? 'sunday' : (isset($in['weekly_off'][$date]) ? 'weekly_off' : null));

            if (! empty($rules['joined_on']) && $date < $rules['joined_on']) {
                $status = 'not_joined';
            } elseif (! empty($rules['pay_from']) && $date < $rules['pay_from']) {
                $status = 'no_pay';
            } elseif ($att) {
                $status = $off ? 'worked_off' : 'worked';
            } elseif ($off) {
                $status = $off;
            } elseif (isset($in['leaves'][$date])) {
                $status = 'leave';
            } else {
                $status = $date >= $in['today'] ? 'pending' : 'absent';
            }
            $count[$status]++;

            $ot = $otByDate[$date] ?? ['hours' => 0.0, 'amount' => 0.0, 'type' => null, 'rate' => 0.0];
            $cut = $cutByDate[$date] ?? null;
            $days[] = [
                'date' => $date,
                'status' => $status,
                'off' => $off,
                'holiday' => $in['holidays'][$date] ?? null,
                'in' => $att['in'] ?? '',
                'out' => $att['out'] ?? '',
                'open' => ! empty($att['open']),
                'ot_type' => $ot['type'],
                'ot_hours' => round($ot['hours'], 2),
                'ot_rate' => $ot['rate'],
                'ot_amount' => round($ot['amount'], 2),
                'half' => $cut ? $cut['half_amount'] : 0.0,
                'half_label' => $cut && $cut['type'] !== 'full' ? $cut['type_label'] : '',
                'late_minutes' => $cut ? $cut['late_minutes'] : 0,
                'early_minutes' => $cut ? $cut['early_minutes'] : 0,
                'short' => $cut ? $cut['short_amount'] : 0.0,
            ];
        }

        $came = $count['worked'] + $count['worked_off'] + $count['leave'] > 0;
        $paid = 0;
        $dailyDays = 0;
        foreach ($days as &$day) {
            $day['paid'] = self::isPaid($day, $rules, $full, $came);
            $day['reason'] = self::reason($day, $rules, $full, $came);
            $paid += $day['paid'] ? 1 : 0;
            // Weekly and daily pay: only days really worked (or paid leave); Sunday work is paid by the hour.
            $dailyDays += $day['paid'] && (in_array($day['status'], ['worked', 'leave'], true)
                || ($day['status'] === 'worked_off' && $day['ot_amount'] <= 0)) ? 1 : 0;
        }
        unset($day);

        return [
            'basic' => self::basic($in, $days, $paid, $dailyDays, $full),
            'days' => $days,
            'count' => $count,
            'total_days' => count($days),
            'paid_days' => $paid,
            'unpaid_days' => count($days) - $paid,
            'open_days' => count(array_filter($days, function ($d) {
                return $d['open'] && $d['status'] !== 'no_pay';
            })),
            'nothing_marked' => ! $full && ! $came,
            'salary' => (float) $in['salary'],
            'pay_period' => $in['pay_period'],
            'salary_by' => $rules['salary_by'],
            'joined_on' => $rules['joined_on'],
            'pay_from' => $rules['pay_from'],
            'no_pay_days' => $rules['no_pay_days'],
        ];
    }

    private static function isPaid(array $day, array $rules, $full, $came)
    {
        if (in_array($day['status'], ['not_joined', 'no_pay'], true)) {
            return false;
        }
        if ($full) {
            return true;
        }

        switch ($day['status']) {
            case 'worked':
                return true;
            case 'worked_off':
                // With no hourly rate for that day it would otherwise be worked for nothing.
                return ! empty($rules['pay_off_days']) || $day['ot_amount'] <= 0;
            case 'leave':
                return ! empty($rules['pay_leave']);
            case 'sunday':
            case 'holiday':
            case 'weekly_off':
                return $came && ! empty($rules['pay_off_days']);
            case 'pending':
                return $came;
            default:
                return false;
        }
    }

    private static function reason(array $day, array $rules, $full, $came)
    {
        $offName = $day['off'] === 'holiday' ? 'Holiday: '.$day['holiday'] : ($day['off'] === 'sunday' ? 'Sunday' : 'Weekly off day');
        switch ($day['status']) {
            case 'not_joined':
                return 'Before the join date';
            case 'no_pay':
                return 'First '.$rules['no_pay_days'].' days — no pay';
            case 'worked':
                return $day['open'] ? 'Worked — no out time marked' : 'Worked';
            case 'worked_off':
                return 'Worked on '.$offName;
            case 'leave':
                return 'Approved leave';
            case 'pending':
                return 'Not reached yet';
            case 'absent':
                return $full ? 'Absent — full salary, not taken off' : 'Absent';
            default:
                return $offName.(! $came && ! $full ? ' — no work marked this month' : '');
        }
    }

    /** ['duration', 'unit', 'rate', 'amount'] for the payroll form: amount = duration × rate. */
    private static function basic(array $in, array $days, $paid, $dailyDays, $full)
    {
        $salary = (float) $in['salary'];
        $total = count($days);
        $line = function ($duration, $unit, $rate) {
            $rate = round($rate, 4);

            return ['duration' => $duration, 'unit' => $unit, 'rate' => $rate, 'amount' => round($duration * $rate, 2)];
        };

        if ($in['pay_period'] === 'day') {
            return $line($full ? $paid : $dailyDays, 'day', $salary);
        }
        if ($in['pay_period'] === 'week') {
            return $full
                ? $line($paid === $total ? 4 : round(4 * $paid / max(1, $total), 2), 'week', $salary)
                : $line($dailyDays, 'day', $salary / 6);
        }

        if ($paid === $total) {
            return $line(1, 'month', $salary);
        }
        $fixed = (int) $in['days_per_month'];
        if ($fixed <= 0) {
            return $line($paid, 'day', $salary / max(1, $total));
        }
        // A fixed number below 28 counts working days only, so unpaid Sundays are not taken off again.
        $unpaid = count(array_filter($days, function ($d) use ($fixed) {
            return ! $d['paid'] && ($fixed >= 28 || ! $d['off']);
        }));

        return $line($paid === 0 ? 0 : max(0, $fixed - $unpaid), 'day', $salary / $fixed);
    }

    private static function otByDate(array $otDays)
    {
        $out = [];
        foreach ($otDays as $row) {
            $date = $row['date'];
            $out[$date] = $out[$date] ?? ['hours' => 0.0, 'amount' => 0.0, 'type' => $row['type'], 'rate' => $row['rate']];
            $out[$date]['hours'] += (float) str_replace(',', '', $row['total_hours']);
            $out[$date]['amount'] += (float) $row['amount'];
        }

        return $out;
    }
}
