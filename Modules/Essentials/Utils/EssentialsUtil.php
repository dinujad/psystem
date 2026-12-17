<?php

namespace Modules\Essentials\Utils;

use App\Transaction;
use App\User;
use App\Utils\Util;
use DB;
use Illuminate\Support\Facades\View;
use Modules\Essentials\Entities\EssentialsAllowanceAndDeduction;
use Modules\Essentials\Entities\EssentialsAttendance;
use Modules\Essentials\Entities\EssentialsHoliday;
use Modules\Essentials\Entities\EssentialsLeave;
use Modules\Essentials\Entities\EssentialsUserShift;
use Modules\Essentials\Entities\Shift;

class EssentialsUtil extends Util
{
    /**
     * Function to calculate total work duration of a user for a period of time
     *
     * @param  string  $unit
     * @param  int  $user_id
     * @param  int  $business_id
     * @param  int  $start_date = null
     * @param  int  $end_date = null
     */
    public function getTotalWorkDuration(
        $unit,
        $user_id,
        $business_id,
        $start_date = null,
        $end_date = null
    ) {
        $total_work_duration = 0;
        if ($unit == 'hour') {
            $query = EssentialsAttendance::where('business_id', $business_id)
                                        ->where('user_id', $user_id)
                                        ->whereNotNull('clock_out_time');

            if (! empty($start_date) && ! empty($end_date)) {
                $query->whereDate('clock_in_time', '>=', $start_date)
                            ->whereDate('clock_in_time', '<=', $end_date);
            }

            $minutes_sum = $query->select(DB::raw('SUM(TIMESTAMPDIFF(MINUTE, clock_in_time, clock_out_time)) as total_minutes'))->first();
            $total_work_duration = ! empty($minutes_sum->total_minutes) ? $minutes_sum->total_minutes / 60 : 0;
        }

        return number_format($total_work_duration, 2);
    }

    /**
     * Overtime before a fixed shift starts and after it ends, priced at that shift's hourly OT rate.
     * Weekday and Saturday start at 09:00, so time worked before 09:00 counts as OT.
     * Flexible shifts and shifts with no OT rate contribute nothing.
     *
     * @param  int  $user_id
     * @param  int  $business_id
     * @param  string  $start_date
     * @param  string  $end_date
     * @return array{hours: string, amount: float}
     */
    public function getOvertimeForPeriod($user_id, $business_id, $start_date, $end_date, $include_open = false)
    {
        $breakdown = $this->getOvertimeBreakdownForPeriod($user_id, $business_id, $start_date, $end_date, $include_open);

        return [
            'hours' => $breakdown['hours'],
            'amount' => $breakdown['amount'],
        ];
    }

    /**
     * OT for a period, split by day type:
     *
     *  - normal  : working days — time before shift start (early) and after shift end (after),
     *              at the shift's OT rate.
     *  - sunday  : Sunday is a holiday for every employee; every minute worked is paid at the
     *              Sunday rate (falls back to the normal OT rate).
     *  - holiday : every minute worked on a holiday from HRM → Holidays is OT, at the shift's
     *              holiday OT rate (falls back to the normal OT rate). Holiday wins over Sunday.
     *
     * Rates come from HRM → Salary settings (employee, then default), then the shift.
     * Normal-day OT needs a fixed shift; Sunday and holiday work only needs a rate.
     * Days before the join date and inside the no-pay days earn nothing.
     * The old early_* / after_* keys are kept for existing callers.
     */
    public function getOvertimeBreakdownForPeriod($user_id, $business_id, $start_date, $end_date, $include_open = false)
    {
        $rules = SalaryRules::of($business_id, $user_id);
        $start_date = SalaryRules::paidStart($rules, $start_date);

        $attendances = EssentialsAttendance::with('shift')
            ->where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->whereDate('clock_in_time', '>=', $start_date)
            ->whereDate('clock_in_time', '<=', $end_date)
            ->where(function ($query) use ($include_open) {
                $query->whereNotNull('clock_out_time');
                if ($include_open) {
                    $query->orWhereDate('clock_in_time', \Carbon::today()->toDateString());
                }
            })
            ->orderBy('clock_in_time')
            ->get();

        $assignments = EssentialsUserShift::join('essentials_shifts as s', 's.id', '=', 'essentials_user_shifts.essentials_shift_id')
            ->where('essentials_user_shifts.user_id', $user_id)
            ->where('s.business_id', $business_id)
            ->select(
                'essentials_user_shifts.start_date',
                'essentials_user_shifts.end_date',
                's.type',
                's.start_time',
                's.end_time',
                's.ot_rate_per_hour',
                's.sunday_ot_rate_per_hour',
                's.holiday_ot_rate_per_hour',
                's.holidays',
                's.working_days'
            )
            ->get();

        $holidayLookup = $this->holidayLookupForUser($business_id, $user_id, $start_date, $end_date);

        $minutes = ['early' => 0, 'after' => 0, 'sunday' => 0, 'holiday' => 0];
        $amounts = ['early' => 0.0, 'after' => 0.0, 'sunday' => 0.0, 'holiday' => 0.0];
        $dayKeys = ['early' => [], 'after' => [], 'sunday' => [], 'holiday' => []];
        $days = [];

        foreach ($attendances as $row) {
            $clock_in = \Carbon::parse($row->clock_in_time);
            $clock_out = ! empty($row->clock_out_time) ? \Carbon::parse($row->clock_out_time) : \Carbon::now();
            $day_key = $clock_in->toDateString();
            $dayShift = $this->shiftForDate($assignments, $clock_in);

            $holidayName = $holidayLookup[$day_key] ?? null;
            if ($holidayName !== null) {
                $dayType = 'holiday';
            } elseif ($clock_in->isSunday()) {
                $dayType = 'sunday';
            } else {
                $dayType = 'normal';
            }

            if ($dayType === 'normal') {
                $shift = $dayShift ?: ($row->shift ?: $this->activeShiftOnDate($assignments, $day_key));
            } else {
                // Off day: no shift applies today, so price it with the employee's current shift.
                $shift = $dayShift ?: ($this->activeShiftOnDate($assignments, $day_key) ?: $row->shift);
            }

            $hasTimes = ! empty($shift) && $shift->type === 'fixed_shift' && ! empty($shift->end_time) && ! empty($shift->start_time);
            $baseRate = $rules['ot_rate_per_hour'] ?? ($hasTimes ? (float) $shift->ot_rate_per_hour : 0.0);
            if ($dayType === 'normal') {
                $rate = $hasTimes ? $baseRate : 0.0;
            } else {
                $own = $rules[$dayType.'_ot_rate_per_hour'];
                $special = $hasTimes ? $shift->{$dayType.'_ot_rate_per_hour'} : null;
                $rate = $own ?? ($special !== null && $special !== '' ? (float) $special : $baseRate);
            }
            if ($rate <= 0) {
                continue;
            }

            $day_early = 0;
            $day_after = 0;
            $day_full = 0;
            $shift_start_label = '';

            if ($dayType === 'normal') {
                $shift_start = $this->shiftStartDateTime($clock_in, $shift->start_time);
                $shift_end = $this->shiftEndDateTime($clock_in, $shift->start_time, $shift->end_time);
                $shift_start_label = $shift_start->format('h:i A');

                if ($clock_in->lt($shift_start)) {
                    $early_until = $clock_out->lt($shift_start) ? $clock_out : $shift_start;
                    if ($early_until->gt($clock_in)) {
                        $day_early = $clock_in->diffInMinutes($early_until);
                    }
                }
                if ($clock_out->gt($shift_end)) {
                    $day_after = $shift_end->diffInMinutes($clock_out);
                }

                if ($day_early <= 0 && $day_after <= 0) {
                    continue;
                }
                // With OT approval on, only what the manager approved counts.
                $allowed = \App\Services\Overtime::allowedMinutes((int) $user_id, $day_key, $day_early + $day_after);
                if ($allowed !== null) {
                    $part = $allowed / ($day_early + $day_after);
                    $day_early = (int) round($day_early * $part);
                    $day_after = $allowed - $day_early;
                    if ($allowed <= 0) {
                        continue;
                    }
                }

                $minutes['early'] += $day_early;
                $minutes['after'] += $day_after;
                $amounts['early'] += ($day_early / 60) * $rate;
                $amounts['after'] += ($day_after / 60) * $rate;
                if ($day_early > 0) {
                    $dayKeys['early'][$day_key] = true;
                }
                if ($day_after > 0) {
                    $dayKeys['after'][$day_key] = true;
                }
            } else {
                $day_full = $clock_out->gt($clock_in) ? $clock_in->diffInMinutes($clock_out) : 0;
                if ($day_full <= 0) {
                    continue;
                }
                $allowed = \App\Services\Overtime::allowedMinutes((int) $user_id, $day_key, $day_full);
                if ($allowed !== null) {
                    $day_full = $allowed;
                    if ($day_full <= 0) {
                        continue;
                    }
                }

                $minutes[$dayType] += $day_full;
                $amounts[$dayType] += ($day_full / 60) * $rate;
                $dayKeys[$dayType][$day_key] = true;
            }

            $days[] = [
                'date' => $day_key,
                'type' => $dayType,
                'type_label' => $dayType === 'holiday' ? 'Holiday: '.$holidayName : ($dayType === 'sunday' ? 'Sunday' : 'Normal day'),
                'clock_in' => $clock_in->format('h:i A'),
                'clock_out' => $clock_out->format('h:i A'),
                'shift_start' => $shift_start_label,
                'early_hours' => number_format($day_early / 60, 2),
                'after_hours' => number_format($day_after / 60, 2),
                'full_day_hours' => number_format($day_full / 60, 2),
                'total_hours' => number_format(($day_early + $day_after + $day_full) / 60, 2),
                'rate' => $rate,
                'amount' => round(($day_early + $day_after + $day_full) / 60 * $rate, 2),
            ];
        }

        $normal_minutes = $minutes['early'] + $minutes['after'];
        $normal_amount = $amounts['early'] + $amounts['after'];
        $total_minutes = array_sum($minutes);
        $total_amount = array_sum($amounts);
        $normal_days = array_merge($dayKeys['early'], $dayKeys['after']);

        return [
            'early_minutes' => $minutes['early'],
            'after_minutes' => $minutes['after'],
            'early_hours' => number_format($minutes['early'] / 60, 2),
            'after_hours' => number_format($minutes['after'] / 60, 2),
            'early_amount' => round($amounts['early'], 2),
            'after_amount' => round($amounts['after'], 2),
            'early_days' => count($dayKeys['early']),
            'after_days' => count($dayKeys['after']),

            'normal_minutes' => $normal_minutes,
            'normal_hours' => number_format($normal_minutes / 60, 2),
            'normal_amount' => round($normal_amount, 2),
            'normal_days' => count($normal_days),

            'sunday_minutes' => $minutes['sunday'],
            'sunday_hours' => number_format($minutes['sunday'] / 60, 2),
            'sunday_amount' => round($amounts['sunday'], 2),
            'sunday_days' => count($dayKeys['sunday']),

            'holiday_minutes' => $minutes['holiday'],
            'holiday_hours' => number_format($minutes['holiday'] / 60, 2),
            'holiday_amount' => round($amounts['holiday'], 2),
            'holiday_days' => count($dayKeys['holiday']),

            'hours' => number_format($total_minutes / 60, 2),
            'amount' => round($total_amount, 2),
            'days' => $days,
        ];
    }

    /**
     * Half-day and short-time (late arrival / early leave) deductions for one employee.
     *
     * Rules (per shift, HRM → Shifts):
     *  - Daily rate: monthly salary / days in that month (or a fixed number: Settings → Payroll),
     *    weekly salary / 6, or the daily salary. Hourly rate = daily rate / shift length.
     *  - Amounts set in HRM → Salary settings (late / early leave per hour, half-day amount) are
     *    used instead of the calculated ones; 0 there means "do not deduct". With a half-day
     *    amount and no mark on the shift, the middle of the shift is the half-day mark.
     *  - Half day: the employee leaves before the shift's half-day mark (worked the morning),
     *    or arrives at/after it (worked the afternoon). 50% of the daily rate is deducted.
     *  - Short time (if enabled on the shift): minutes missed inside the part of the shift
     *    the employee should have worked — late arrival + early leave — at the hourly rate.
     *    Lateness / early leave within the grace minutes is not counted.
     *  - Nothing is deducted on holidays, Sundays, unpaid first days, the shift's weekly
     *    off days, or days on approved leave. A day's deduction never exceeds the daily rate.
     *  - Several clock-ins on one day are treated as first clock-in → last clock-out.
     */
    public function getAttendanceDeductionsForPeriod($user_id, $business_id, $start_date, $end_date)
    {
        $result = [
            'daily_rate' => 0.0,
            'half_days' => 0,
            'half_day_amount' => 0.0,
            'short_minutes' => 0,
            'short_hours' => '0.00',
            'short_days' => 0,
            'short_amount' => 0.0,
            'amount' => 0.0,
            'days' => [],
        ];

        $user = User::where('business_id', $business_id)->find($user_id);
        if (empty($user)) {
            return $result;
        }

        $rules = SalaryRules::of($business_id, $user_id);
        $start_date = SalaryRules::paidStart($rules, $start_date);
        $result['daily_rate'] = round($this->dailyRateForUser($user, $business_id, $start_date), 2);

        $sessions = EssentialsAttendance::with('shift')
            ->where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->whereNotNull('clock_out_time')
            ->whereDate('clock_in_time', '>=', $start_date)
            ->whereDate('clock_in_time', '<=', $end_date)
            ->orderBy('clock_in_time')
            ->get()
            ->groupBy(function ($row) {
                return \Carbon::parse($row->clock_in_time)->toDateString();
            });

        if ($sessions->isEmpty()) {
            return $result;
        }

        $assignments = EssentialsUserShift::join('essentials_shifts as s', 's.id', '=', 'essentials_user_shifts.essentials_shift_id')
            ->where('essentials_user_shifts.user_id', $user_id)
            ->where('s.business_id', $business_id)
            ->select(
                'essentials_user_shifts.start_date',
                'essentials_user_shifts.end_date',
                's.name',
                's.type',
                's.start_time',
                's.end_time',
                's.half_day_time',
                's.short_time_deduction',
                's.late_grace_minutes',
                's.holidays',
                's.working_days'
            )
            ->get();

        $holidayLookup = $this->holidayLookupForUser($business_id, $user_id, $start_date, $end_date);
        $leaveLookup = $this->approvedLeaveDates($business_id, $user_id, $start_date, $end_date);

        $shortDays = 0;
        foreach ($sessions as $date => $rows) {
            if (isset($holidayLookup[$date]) || isset($leaveLookup[$date])) {
                continue;
            }

            $clock_in = \Carbon::parse($rows->first()->clock_in_time);
            $clock_out = \Carbon::parse($rows->max('clock_out_time'));
            $weekday = strtolower($clock_in->format('l'));

            $dayShift = $this->shiftForDate($assignments, $clock_in);
            if ($clock_in->isSunday()) {
                continue; // Work on a Sunday is paid by the hour, never a deduction.
            }
            $shift = $dayShift ?: ($rows->first()->shift ?: $this->activeShiftOnDate($assignments, $date));
            if (empty($shift) || $shift->type !== 'fixed_shift' || empty($shift->start_time) || empty($shift->end_time)) {
                continue;
            }
            if (! $this->shiftAppliesOnDay($shift, $weekday)) {
                continue; // The shift's weekly off day.
            }

            $halfFixed = $rules['half_day_amount'];
            $hasHalfDay = $halfFixed === null ? ! empty($shift->half_day_time) : $halfFixed > 0;
            $shiftShort = ! empty($shift->short_time_deduction);
            $lateOn = $rules['late_rate_per_hour'] === null ? $shiftShort : $rules['late_rate_per_hour'] > 0;
            $earlyOn = $rules['early_rate_per_hour'] === null ? $shiftShort : $rules['early_rate_per_hour'] > 0;
            if (! $hasHalfDay && ! $lateOn && ! $earlyOn) {
                continue;
            }

            $shiftStart = $this->shiftStartDateTime($clock_in, $shift->start_time);
            $shiftEnd = $this->shiftEndDateTime($clock_in, $shift->start_time, $shift->end_time);
            $shiftMinutes = $shiftStart->diffInMinutes($shiftEnd, false);
            if ($shiftMinutes <= 0) {
                continue;
            }

            $type = 'full';
            $windowStart = $shiftStart;
            $windowEnd = $shiftEnd;
            $halfMark = null;
            if ($hasHalfDay && empty($shift->half_day_time)) {
                $halfMark = $shiftStart->copy()->addMinutes(intdiv($shiftMinutes, 2));
            } elseif ($hasHalfDay) {
                $halfMark = \Carbon::parse($shiftStart->toDateString().' '.\Carbon::parse($shift->half_day_time)->format('H:i:s'));
                if ($halfMark->lte($shiftStart)) {
                    $halfMark->addDay(); // Overnight shift: the mark is after midnight.
                }
                if ($halfMark->gte($shiftEnd)) {
                    $halfMark = null; // Mark outside the shift: ignore it.
                }
            }
            if ($halfMark) {
                if ($clock_out->lt($halfMark)) {
                    $type = 'half_morning';
                    $windowEnd = $halfMark;
                } elseif ($clock_in->gte($halfMark)) {
                    $type = 'half_afternoon';
                    $windowStart = $halfMark;
                }
            }

            $windowMinutes = $windowStart->diffInMinutes($windowEnd);
            $grace = (int) ($shift->late_grace_minutes ?? 0);
            $late = $clock_in->gt($windowStart) ? min($windowMinutes, $windowStart->diffInMinutes($clock_in)) : 0;
            $early = $clock_out->lt($windowEnd) ? min($windowMinutes, $clock_out->diffInMinutes($windowEnd)) : 0;
            if ($late <= $grace) {
                $late = 0;
            }
            if ($early <= $grace) {
                $early = 0;
            }
            $early = min($early, $windowMinutes - $late);
            $missed = ($lateOn ? $late : 0) + ($earlyOn ? $early : 0);

            $dailyRate = $this->dailyRateForUser($user, $business_id, $date);
            $hourlyRate = $dailyRate / ($shiftMinutes / 60);
            $isHalf = $type !== 'full';
            $halfAmount = $isHalf ? ($halfFixed ?? $dailyRate * 0.5) : 0.0;
            $shortAmount = ($lateOn ? $late / 60 * ($rules['late_rate_per_hour'] ?? $hourlyRate) : 0.0)
                + ($earlyOn ? $early / 60 * ($rules['early_rate_per_hour'] ?? $hourlyRate) : 0.0);
            // One day can never cost more than that day's pay.
            $halfAmount = min($halfAmount, $dailyRate);
            $shortAmount = min($shortAmount, $dailyRate - $halfAmount);

            if (! $isHalf && $missed <= 0) {
                continue;
            }

            if ($isHalf) {
                $result['half_days']++;
                $result['half_day_amount'] += $halfAmount;
            }
            if ($missed > 0) {
                $result['short_minutes'] += $missed;
                $result['short_amount'] += $shortAmount;
                $shortDays++;
            }

            $result['days'][] = [
                'date' => $date,
                'shift' => $shift->name ?? '',
                'shift_time' => $shiftStart->format('h:i A').' – '.$shiftEnd->format('h:i A'),
                'half_day_mark' => $halfMark ? $halfMark->format('h:i A') : '',
                'clock_in' => $clock_in->format('h:i A'),
                'clock_out' => $clock_out->format('h:i A'),
                'type' => $type,
                'type_label' => $type === 'half_morning' ? 'Half day (left early)'
                    : ($type === 'half_afternoon' ? 'Half day (came late)' : 'Full day'),
                'late_minutes' => $late,
                'early_minutes' => $early,
                'short_minutes' => $missed,
                'half_amount' => round($halfAmount, 2),
                'short_amount' => round($shortAmount, 2),
                'amount' => round($halfAmount + $shortAmount, 2),
            ];
        }

        $result['half_day_amount'] = round($result['half_day_amount'], 2);
        $result['short_amount'] = round($result['short_amount'], 2);
        $result['short_hours'] = number_format($result['short_minutes'] / 60, 2);
        $result['short_days'] = $shortDays;
        $result['amount'] = round($result['half_day_amount'] + $result['short_amount'], 2);

        return $result;
    }

    /** Half-day / short-time deductions for every employee (HRM → Attendance → Deductions tab). */
    public function getAllEmployeesDeductionBoard($business_id, $start_date, $end_date)
    {
        $users = User::where('business_id', $business_id)
            ->where('user_type', 'user')
            ->where('is_cmmsn_agnt', 0)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'surname']);

        $rows = [];
        $totals = ['half_days' => 0, 'half_day_amount' => 0.0, 'short_minutes' => 0, 'short_amount' => 0.0, 'amount' => 0.0];

        foreach ($users as $user) {
            $d = $this->getAttendanceDeductionsForPeriod($user->id, $business_id, $start_date, $end_date);
            if (empty($d['days'])) {
                continue;
            }

            $name = trim(implode(' ', array_filter([$user->surname, $user->first_name, $user->last_name])));
            $rows[] = $d + [
                'user_id' => $user->id,
                'name' => $name !== '' ? $name : 'User #'.$user->id,
                'daily_rate_label' => $this->num_f($d['daily_rate'], true),
                'half_day_amount_label' => $this->num_f($d['half_day_amount'], true),
                'short_amount_label' => $this->num_f($d['short_amount'], true),
                'amount_label' => $this->num_f($d['amount'], true),
            ];
            foreach ($totals as $key => $value) {
                $totals[$key] += $d[$key];
            }
        }

        return [
            'rows' => $rows,
            'totals' => [
                'half_days' => $totals['half_days'],
                'half_day_amount_label' => $this->num_f($totals['half_day_amount'], true),
                'short_hours' => number_format($totals['short_minutes'] / 60, 2),
                'short_amount_label' => $this->num_f($totals['short_amount'], true),
                'amount_label' => $this->num_f($totals['amount'], true),
            ],
            'days_per_month' => $this->deductionDaysPerMonth($business_id),
            'start_date' => $start_date,
            'end_date' => $end_date,
        ];
    }

    /** Daily pay used for half-day and short-time deductions, in the month of $date. */
    public function dailyRateForUser($user, $business_id, $date = null)
    {
        $salary = (float) $user->essentials_salary;
        if ($salary <= 0) {
            return 0.0;
        }

        switch ($user->essentials_pay_period) {
            case 'day':
                return $salary;
            case 'week':
                return $salary / 6;
            default:
                return $salary / ($this->deductionDaysPerMonth($business_id) ?: (int) date('t', strtotime($date ?: 'now')));
        }
    }

    /**
     * Settings → Payroll → "One day's salary": 0 = monthly salary ÷ the days in that month,
     * otherwise the fixed number of days to divide by.
     */
    public function deductionDaysPerMonth($business_id)
    {
        if (! array_key_exists($business_id, $this->daysPerMonth)) {
            $json = DB::table('business')->where('id', $business_id)->value('essentials_settings');
            $settings = ! empty($json) ? json_decode($json, true) : [];
            $days = (int) ($settings['deduction_days_per_month'] ?? 0);
            $fixed = ($settings['salary_days_basis'] ?? 'month') === 'fixed';
            $this->daysPerMonth[$business_id] = $fixed ? ($days >= 1 && $days <= 31 ? $days : 30) : 0;
        }

        return $this->daysPerMonth[$business_id];
    }

    private $daysPerMonth = [];

    /**
     * Basic salary, OT and deductions of one employee for a period, with the reason for every day.
     * See SalarySheet for the rules. ['sheet' => ..., 'ot' => ..., 'cuts' => ...]
     */
    public function salarySheet($user, $business_id, $start_date, $end_date)
    {
        $start = substr((string) $start_date, 0, 10);
        $end = substr((string) $end_date, 0, 10);
        $ot = $this->getOvertimeBreakdownForPeriod($user->id, $business_id, $start, $end);
        $cuts = $this->getAttendanceDeductionsForPeriod($user->id, $business_id, $start, $end);

        $attendance = [];
        $rows = EssentialsAttendance::where('business_id', $business_id)
            ->where('user_id', $user->id)
            ->whereDate('clock_in_time', '>=', $start)
            ->whereDate('clock_in_time', '<=', $end)
            ->orderBy('clock_in_time')
            ->get(['clock_in_time', 'clock_out_time']);
        foreach ($rows as $row) {
            $date = substr((string) $row->clock_in_time, 0, 10);
            $out = ! empty($row->clock_out_time) ? date('h:i A', strtotime($row->clock_out_time)) : '';
            if (! isset($attendance[$date])) {
                $attendance[$date] = ['in' => date('h:i A', strtotime($row->clock_in_time)), 'out' => '', 'open' => false];
            }
            $attendance[$date]['out'] = $out ?: $attendance[$date]['out'];
            $attendance[$date]['open'] = $attendance[$date]['open'] || $out === '';
        }

        $sheet = SalarySheet::build([
            'start' => $start,
            'end' => $end,
            'today' => \Carbon::today()->toDateString(),
            'salary' => (float) $user->essentials_salary,
            'pay_period' => $user->essentials_pay_period ?: 'month',
            'days_per_month' => $this->deductionDaysPerMonth($business_id),
            'rules' => SalaryRules::of($business_id, $user->id),
            'holidays' => $this->holidayLookupForUser($business_id, $user->id, $start, $end),
            'weekly_off' => $this->weeklyOffDates($business_id, $user->id, $start, $end),
            'leaves' => $this->approvedLeaveDates($business_id, $user->id, $start, $end),
            'attendance' => $attendance,
            'ot_days' => $ot['days'],
            'deduction_days' => $cuts['days'],
        ]);

        return ['sheet' => $sheet, 'ot' => $ot, 'cuts' => $cuts];
    }

    /** The same working in the form shown behind "Why?" in payroll and kept with the payslip. */
    public function salaryWorking(array $result)
    {
        $sheet = $result['sheet'];
        $ot = $result['ot'];
        $cuts = $result['cuts'];
        $sheet['ot'] = [];
        foreach (['normal', 'sunday', 'holiday'] as $type) {
            $sheet['ot'][$type] = ['hours' => $ot[$type.'_hours'], 'days' => $ot[$type.'_days'], 'amount' => $ot[$type.'_amount']];
        }
        $sheet['cuts'] = [
            'half_days' => $cuts['half_days'],
            'half_amount' => $cuts['half_day_amount'],
            'short_hours' => $cuts['short_hours'],
            'short_amount' => $cuts['short_amount'],
        ];

        return $sheet;
    }

    /** date => true for days on which the employee has shifts but none of them applies (e.g. Saturday off). */
    public function weeklyOffDates($business_id, $user_id, $start_date, $end_date)
    {
        $assignments = EssentialsUserShift::join('essentials_shifts as s', 's.id', '=', 'essentials_user_shifts.essentials_shift_id')
            ->where('essentials_user_shifts.user_id', $user_id)
            ->where('s.business_id', $business_id)
            ->select('essentials_user_shifts.start_date', 'essentials_user_shifts.end_date', 's.holidays', 's.working_days')
            ->get();

        $lookup = [];
        for ($d = \Carbon::parse($start_date)->startOfDay(); $d->toDateString() <= $end_date; $d->addDay()) {
            $date = $d->toDateString();
            $active = 0;
            $applies = false;
            foreach ($assignments as $shift) {
                $from = substr((string) $shift->start_date, 0, 10);
                $to = substr((string) $shift->end_date, 0, 10);
                if ($from === '' || $from > $date || ($to !== '' && $to < $date)) {
                    continue;
                }
                $active++;
                $applies = $applies || $this->shiftAppliesOnDay($shift, strtolower($d->format('l')));
            }
            if ($active > 0 && ! $applies) {
                $lookup[$date] = true;
            }
        }

        return $lookup;
    }

    /** date => true for days covered by the employee's approved leave. */
    public function approvedLeaveDates($business_id, $user_id, $start_date, $end_date)
    {
        $leaves = EssentialsLeave::where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $end_date)
            ->whereDate('end_date', '>=', $start_date)
            ->get(['start_date', 'end_date']);

        $rangeStart = \Carbon::parse($start_date)->startOfDay();
        $rangeEnd = \Carbon::parse($end_date)->startOfDay();
        $lookup = [];
        foreach ($leaves as $leave) {
            $from = \Carbon::parse($leave->start_date)->startOfDay()->max($rangeStart);
            $to = \Carbon::parse($leave->end_date)->startOfDay()->min($rangeEnd);
            for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
                $lookup[$d->toDateString()] = true;
            }
        }

        return $lookup;
    }

    /**
     * date => holiday name, for holidays (HRM → Holidays) that apply to this employee:
     * business-wide holidays, or holidays for the employee's work location.
     */
    public function holidayLookupForUser($business_id, $user_id, $start_date, $end_date)
    {
        $locationId = User::where('id', $user_id)->value('location_id');

        $holidays = EssentialsHoliday::where('business_id', $business_id)
            ->whereDate('start_date', '<=', $end_date)
            ->whereDate('end_date', '>=', $start_date)
            ->where(function ($q) use ($locationId) {
                $q->whereNull('location_id');
                if (! empty($locationId)) {
                    $q->orWhere('location_id', $locationId);
                }
            })
            ->get();

        $rangeStart = \Carbon::parse($start_date)->startOfDay();
        $rangeEnd = \Carbon::parse($end_date)->startOfDay();
        $lookup = [];
        foreach ($holidays as $holiday) {
            $from = \Carbon::parse($holiday->start_date)->startOfDay()->max($rangeStart);
            $to = \Carbon::parse($holiday->end_date)->startOfDay()->min($rangeEnd);
            for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
                $lookup[$d->toDateString()] = $holiday->name ?: 'Holiday';
            }
        }

        return $lookup;
    }

    /**
     * The employee's shift assignment active on a date, ignoring which weekdays it covers.
     * Prefers the everyday shift, then the broadest day-specific one.
     */
    private function activeShiftOnDate($assignments, $date)
    {
        $active = [];
        foreach ($assignments as $shift) {
            $start = substr((string) $shift->start_date, 0, 10);
            $end = substr((string) $shift->end_date, 0, 10);
            if ($start === '' || $start > $date) {
                continue;
            }
            if ($end !== '' && $end < $date) {
                continue;
            }
            $active[] = $shift;
        }

        if (empty($active)) {
            return null;
        }

        usort($active, function ($a, $b) {
            return $this->workingDaySpecificity($b) <=> $this->workingDaySpecificity($a);
        });

        return $active[0];
    }

    /**
     * OT board for everyone — HRM users with all-attendance access.
     */
    public function getAllEmployeesOvertimeBoard($business_id, $start_date, $end_date, $include_open = true)
    {
        $users = User::where('business_id', $business_id)
            ->where('user_type', 'user')
            ->where('is_cmmsn_agnt', 0)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'surname']);

        $rows = [];
        $sumKeys = ['early_hours', 'after_hours', 'normal_hours', 'sunday_hours', 'holiday_hours', 'hours',
            'normal_amount', 'sunday_amount', 'holiday_amount', 'amount'];
        $sums = array_fill_keys($sumKeys, 0.0);

        foreach ($users as $user) {
            $ot = $this->getOvertimeBreakdownForPeriod($user->id, $business_id, $start_date, $end_date, $include_open);
            if ((float) $ot['hours'] <= 0) {
                continue;
            }

            $name = trim(implode(' ', array_filter([$user->surname, $user->first_name, $user->last_name])));
            $rows[] = [
                'user_id' => $user->id,
                'name' => $name !== '' ? $name : 'User #'.$user->id,
                'early_hours' => $ot['early_hours'],
                'after_hours' => $ot['after_hours'],
                'early_days' => $ot['early_days'],
                'after_days' => $ot['after_days'],
                'normal_hours' => $ot['normal_hours'],
                'normal_days' => $ot['normal_days'],
                'normal_amount_label' => $this->num_f($ot['normal_amount'], true),
                'sunday_hours' => $ot['sunday_hours'],
                'sunday_days' => $ot['sunday_days'],
                'sunday_amount_label' => $this->num_f($ot['sunday_amount'], true),
                'holiday_hours' => $ot['holiday_hours'],
                'holiday_days' => $ot['holiday_days'],
                'holiday_amount_label' => $this->num_f($ot['holiday_amount'], true),
                'total_hours' => $ot['hours'],
                'amount' => $ot['amount'],
                'amount_label' => $this->num_f($ot['amount'], true),
                'days' => $ot['days'],
            ];
            foreach ($sumKeys as $key) {
                $sums[$key] += (float) $ot[$key];
            }
        }

        return [
            'rows' => $rows,
            'totals' => [
                'early_hours' => number_format($sums['early_hours'], 2),
                'after_hours' => number_format($sums['after_hours'], 2),
                'normal_hours' => number_format($sums['normal_hours'], 2),
                'sunday_hours' => number_format($sums['sunday_hours'], 2),
                'holiday_hours' => number_format($sums['holiday_hours'], 2),
                'total_hours' => number_format($sums['hours'], 2),
                'normal_amount_label' => $this->num_f($sums['normal_amount'], true),
                'sunday_amount_label' => $this->num_f($sums['sunday_amount'], true),
                'holiday_amount_label' => $this->num_f($sums['holiday_amount'], true),
                'amount' => round($sums['amount'], 2),
                'amount_label' => $this->num_f($sums['amount'], true),
            ],
            'start_date' => $start_date,
            'end_date' => $end_date,
        ];
    }

    /**
     * This month's OT for one employee, including time before today's shift start and after its end.
     */
    public function myOvertimeSummary($user_id, $business_id)
    {
        $today = \Carbon::today()->toDateString();
        $month_start = \Carbon::now()->startOfMonth()->toDateString();
        $month = $this->getOvertimeForPeriod($user_id, $business_id, $month_start, $today, true);
        $today_ot = $this->getOvertimeForPeriod($user_id, $business_id, $today, $today, true);

        return [
            'month_label' => \Carbon::now()->format('F Y'),
            'hours' => $month['hours'],
            'amount' => $month['amount'],
            'amount_label' => $this->num_f($month['amount'], true),
            'today_hours' => $today_ot['hours'],
            'today_amount_label' => $this->num_f($today_ot['amount'], true),
        ];
    }

    /**
     * Home card: today's running work time, week, month, and leave days.
     * The timer is based on the saved clock-in, so it continues after the browser is closed.
     */
    public function myHomeAttendance($user_id, $business_id)
    {
        $now = \Carbon::now();
        $today = $now->toDateString();
        $week_start = $now->copy()->startOfWeek()->toDateString();
        $month_start = $now->copy()->startOfMonth()->toDateString();
        $month_end = $now->copy()->endOfMonth()->toDateString();

        $today_row = EssentialsAttendance::where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->whereDate('clock_in_time', $today)
            ->orderByDesc('clock_in_time')
            ->first();

        $clock_in = ! empty($today_row) ? \Carbon::parse($today_row->clock_in_time) : null;
        $clock_out = ! empty($today_row) && ! empty($today_row->clock_out_time) ? \Carbon::parse($today_row->clock_out_time) : null;
        if ($clock_in && empty($clock_out)) {
            $status = 'in';
        } elseif ($clock_in) {
            $status = 'out';
        } else {
            $status = 'absent';
        }

        return [
            'status' => $status,
            'clock_in' => $clock_in ? $clock_in->format('Y-m-d H:i:s') : '',
            'clock_out' => $clock_out ? $clock_out->format('Y-m-d H:i:s') : '',
            'arrived_label' => $clock_in ? $clock_in->format('h:i A') : '',
            'week_closed_seconds' => $this->closedWorkSeconds($business_id, $user_id, $week_start, $today),
            'month_closed_seconds' => $this->closedWorkSeconds($business_id, $user_id, $month_start, $today),
            'leaves' => $this->leaveDaysOverlapping($business_id, $user_id, $month_start, $month_end),
        ];
    }

    private function closedWorkSeconds($business_id, $user_id, $start_date, $end_date)
    {
        $sum = EssentialsAttendance::where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->whereNotNull('clock_out_time')
            ->whereDate('clock_in_time', '>=', $start_date)
            ->whereDate('clock_in_time', '<=', $end_date)
            ->select(DB::raw('SUM(TIMESTAMPDIFF(SECOND, clock_in_time, clock_out_time)) as seconds'))
            ->first();

        return (int) ($sum->seconds ?? 0);
    }

    private function leaveDaysOverlapping($business_id, $user_id, $start_date, $end_date)
    {
        $range_start = \Carbon::parse($start_date)->startOfDay();
        $range_end = \Carbon::parse($end_date)->endOfDay();
        $leaves = EssentialsLeave::where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $end_date)
            ->whereDate('end_date', '>=', $start_date)
            ->get();

        $days = 0;
        foreach ($leaves as $leave) {
            $start = \Carbon::parse($leave->start_date)->startOfDay();
            $end = \Carbon::parse($leave->end_date)->startOfDay();
            if ($start->lt($range_start)) {
                $start = $range_start->copy();
            }
            if ($end->gt($range_end)) {
                $end = $range_end->copy()->startOfDay();
            }
            $days += $start->diffInDays($end) + 1;
        }

        return $days;
    }

    /**
     * Shift start on the attendance day. Time worked before this counts as OT.
     */
    private function shiftStartDateTime($clock_in, $start_time)
    {
        $day = $clock_in->format('Y-m-d');

        return \Carbon::parse($day.' '.\Carbon::parse($start_time)->format('H:i:s'));
    }

    /**
     * Shift end on the attendance day. Overnight shifts (end earlier than start) end the next day
     * when the employee clocked in on the evening side of the shift.
     */
    private function shiftEndDateTime($clock_in, $start_time, $end_time)
    {
        $day = $clock_in->format('Y-m-d');
        $start = \Carbon::parse($day.' '.\Carbon::parse($start_time)->format('H:i:s'));
        $end = \Carbon::parse($day.' '.\Carbon::parse($end_time)->format('H:i:s'));

        if ($end->lte($start) && $clock_in->gte($end)) {
            $end->addDay();
        }

        return $end;
    }

    /**
     * Day-specific assigned shift for this date, such as a Saturday-only shift.
     * A shift with no working days is the everyday shift and is not returned here.
     */
    private function shiftForDate($assignments, $clock_in)
    {
        $day = strtolower($clock_in->format('l'));
        $date = $clock_in->format('Y-m-d');
        $matches = [];

        foreach ($assignments as $shift) {
            $start = substr((string) $shift->start_date, 0, 10);
            $end = substr((string) $shift->end_date, 0, 10);
            if ($start === '' || $start > $date) {
                continue;
            }
            if ($end !== '' && $end < $date) {
                continue;
            }
            if (! $this->shiftAppliesOnDay($shift, $day)) {
                continue;
            }
            if (count($this->dayList($shift->working_days)) === 0) {
                continue;
            }
            $matches[] = $shift;
        }

        if (empty($matches)) {
            return null;
        }

        usort($matches, function ($a, $b) {
            return $this->workingDaySpecificity($a) <=> $this->workingDaySpecificity($b);
        });

        return $matches[0];
    }

    private function shiftAppliesOnDay($shift, $day_string)
    {
        $holidays = $this->dayList($shift->holidays);
        if (in_array($day_string, $holidays, true)) {
            return false;
        }

        $working = $this->dayList($shift->working_days);
        if (count($working) > 0 && ! in_array($day_string, $working, true)) {
            return false;
        }

        return true;
    }

    private function workingDaySpecificity($shift)
    {
        $count = count($this->dayList($shift->working_days));

        return $count > 0 ? $count : 7;
    }

    private function dayList($value)
    {
        if (is_array($value)) {
            return $value;
        }
        if ($value === null || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Parses month and year from date
     *
     * @param  string  $month_year
     */
    public function getDateFromMonthYear($month_year)
    {
        $month_year_arr = explode('/', $month_year);
        $month = $month_year_arr[0];
        $year = $month_year_arr[1];

        $transaction_date = $year.'-'.$month.'-01';

        return $transaction_date;
    }

    /**
     * Retrieves all allowances and deductions of an employeee
     *
     * @param  int  $business_id
     * @param  int  $user_id
     * @param  string  $start_date = null
     * @param  string  $end_date = null
     */
    public function getEmployeeAllowancesAndDeductions($business_id, $user_id, $start_date = null, $end_date = null)
    {
        $query = EssentialsAllowanceAndDeduction::join('essentials_user_allowance_and_deductions as euad', 'euad.allowance_deduction_id', '=', 'essentials_allowances_and_deductions.id')
                ->where('business_id', $business_id)
                ->where('euad.user_id', $user_id);

        //Filter if applicable one
        if (! empty($start_date) && ! empty($end_date)) {
            $query->where(function ($q) use ($start_date, $end_date) {
                $q->whereNull('applicable_date')
                    ->orWhereBetween('applicable_date', [$start_date, $end_date]);
            });
        }
        $allowances_and_deductions = $query->get();

        return $allowances_and_deductions;
    }

    /**
     * Validates user clock in and returns available shift id
     */
    public function checkUserShift($user_id, $settings, $clock_in_time = null)
    {
        $shift_id = null;
        $shift_date = ! empty($clock_in_time) ? \Carbon::parse($clock_in_time) : \Carbon::now();
        $shift_datetime = $shift_date->format('Y-m-d');
        $day_string = strtolower($shift_date->format('l'));
        $grace_before_checkin = ! empty($settings['grace_before_checkin']) ? (int) $settings['grace_before_checkin'] : 0;
        $grace_after_checkin = ! empty($settings['grace_after_checkin']) ? (int) $settings['grace_after_checkin'] : 0;
        $clock_in_start = ! empty($clock_in_time) ? \Carbon::parse($clock_in_time)->subMinutes($grace_before_checkin) : \Carbon::now()->subMinutes($grace_before_checkin);
        $clock_in_end = ! empty($clock_in_time) ? \Carbon::parse($clock_in_time)->addMinutes($grace_after_checkin) : \Carbon::now()->addMinutes($grace_after_checkin);

        $user_shifts = EssentialsUserShift::join('essentials_shifts as s', 's.id', '=', 'essentials_user_shifts.essentials_shift_id')
                    ->where('user_id', $user_id)
                    ->where('start_date', '<=', $shift_datetime)
                    ->where(function ($q) use ($shift_datetime) {
                        $q->whereNull('end_date')
                        ->orWhere('end_date', '>=', $shift_datetime);
                    })
                    ->select('essentials_user_shifts.*', 's.holidays', 's.working_days', 's.start_time', 's.end_time', 's.type')
                    ->get();

        $matches = [];
        foreach ($user_shifts as $shift) {
            if (! $this->shiftAppliesOnDay($shift, $day_string)) {
                continue;
            }

            //Check allocated shift time
            if ((! empty($shift->start_time) && \Carbon::parse($shift->start_time)->between($clock_in_start, $clock_in_end)) || $shift->type == 'flexible_shift') {
                $matches[] = $shift;
            }
        }

        if (empty($matches)) {
            return $shift_id;
        }

        usort($matches, function ($a, $b) {
            return $this->workingDaySpecificity($a) <=> $this->workingDaySpecificity($b);
        });

        return $matches[0]->essentials_shift_id;
    }

    /**
     * Validates user clock out
     */
    public function canClockOut($clock_in, $settings, $clock_out_time = null)
    {
        $shift = Shift::find($clock_in->essentials_shift_id);
        if (empty($shift->end_time)) {
            return true;
        }

        $grace_before_checkout = ! empty($settings['grace_before_checkout']) ? (int) $settings['grace_before_checkout'] : 0;
        $grace_after_checkout = ! empty($settings['grace_after_checkout']) ? (int) $settings['grace_after_checkout'] : 0;
        $clock_out_start = empty($clock_out_time) ? \Carbon::now()->subMinutes($grace_before_checkout) : \Carbon::parse($clock_out_time)->subMinutes($grace_before_checkout);

        $clock_out_end = empty($clock_out_time) ? \Carbon::now()->addMinutes($grace_after_checkout) : \Carbon::parse($clock_out_time)->addMinutes($grace_after_checkout);

        if ((\Carbon::parse($shift->end_time)->between($clock_out_start, $clock_out_end)) || $shift->type == 'flexible_shift') {
            return true;
        } else {
            return false;
        }
    }

    public function clockin($data, $essentials_settings)
    {
        //Check user can clockin
        $clock_in_time = is_object($data['clock_in_time']) ? $data['clock_in_time']->toDateTimeString() : $data['clock_in_time'];

        $shift = $this->checkUserShift($data['user_id'], $essentials_settings, $clock_in_time);

        if (empty($shift)) {
            $available_shifts = $this->getAllAvailableShiftsForGivenUser($data['business_id'], $data['user_id']);

            $available_shifts_html = view('essentials::attendance.avail_shifts')
                                        ->with(compact('available_shifts'))
                                        ->render();

            $output = ['success' => false,
                'msg' => __('essentials::lang.shift_not_allocated'),
                'type' => 'clock_in',
                'shift_details' => $available_shifts_html,
            ];

            return $output;
        }

        $data['essentials_shift_id'] = $shift;

        //Check if already clocked in
        $count = EssentialsAttendance::where('business_id', $data['business_id'])
                                ->where('user_id', $data['user_id'])
                                ->whereNull('clock_out_time')
                                ->count();
        if ($count == 0) {
            EssentialsAttendance::create($data);

            $shift_info = Shift::getGivenShiftInfo($data['business_id'], $shift);
            $current_shift_html = view('essentials::attendance.current_shift')
                                    ->with(compact('shift_info'))
                                    ->render();

            $output = ['success' => true,
                'msg' => __('essentials::lang.clock_in_success'),
                'type' => 'clock_in',
                'current_shift' => $current_shift_html,
            ];
        } else {
            $output = ['success' => false,
                'msg' => __('essentials::lang.already_clocked_in'),
                'type' => 'clock_in',
            ];
        }

        return $output;
    }

    public function clockout($data, $essentials_settings)
    {

        //Get clock in
        $clock_in = EssentialsAttendance::where('business_id', $data['business_id'])
                                ->where('user_id', $data['user_id'])
                                ->whereNull('clock_out_time')
                                ->first();
        $clock_out_time = is_object($data['clock_out_time']) ? $data['clock_out_time']->toDateTimeString() : $data['clock_out_time'];

        if (! empty($clock_in)) {
            $can_clockout = $this->canClockOut($clock_in, $essentials_settings, $clock_out_time);
            if (! $can_clockout) {
                $output = ['success' => false,
                    'msg' => __('essentials::lang.shift_not_over'),
                    'type' => 'clock_out',
                ];

                return $output;
            }

            $clock_in->clock_out_time = $data['clock_out_time'];
            $clock_in->clock_out_note = $data['clock_out_note'];
            $clock_in->clock_out_location = $data['clock_out_location'] ?? '';
            $clock_in->save();

            $output = ['success' => true,
                'msg' => __('essentials::lang.clock_out_success'),
                'type' => 'clock_out',
            ];
        } else {
            $output = ['success' => false,
                'msg' => __('essentials::lang.not_clocked_in'),
                'type' => 'clock_out',
            ];
        }

        return $output;
    }

    public function getAllAvailableShiftsForGivenUser($business_id, $user_id)
    {
        $available_user_shifts = EssentialsUserShift::join('essentials_shifts as s', 's.id', '=',
                                    'essentials_user_shifts.essentials_shift_id')
                                    ->where('user_id', $user_id)
                                    ->where('s.business_id', $business_id)
                                    ->whereDate('start_date', '<=', \Carbon::today())
                                    ->whereDate('end_date', '>=', \Carbon::today())
                                    ->select('essentials_user_shifts.start_date', 'essentials_user_shifts.end_date',
                                        's.name', 's.type', 's.start_time', 's.end_time', 's.holidays')
                                    ->get();

        return $available_user_shifts;
    }

    /**
     * get total leaves of and employee for given date
     *
     * @param  int  $business_id
     * @param  int  $employee_id
     * @param  string  $start_date
     * @param  string  $end_date
     */
    public function getTotalLeavesForGivenDateOfAnEmployee($business_id, $employee_id, $start_date, $end_date)
    {
        $leaves = EssentialsLeave::where('business_id', $business_id)
                        ->where('user_id', $employee_id)
                        ->whereDate('start_date', '>=', $start_date)
                        ->whereDate('end_date', '<=', $end_date)
                        ->get();

        $total_leaves = 0;
        foreach ($leaves as $key => $leave) {
            $start_date = \Carbon::parse($leave->start_date);
            $end_date = \Carbon::parse($leave->end_date);

            $diff = $start_date->diffInDays($end_date);
            $diff += 1;
            $total_leaves += $diff;
        }

        return $total_leaves;
    }

    public function getTotalDaysWorkedForGivenDateOfAnEmployee($business_id, $employee_id, $start_date, $end_date)
    {
        $attendances = EssentialsAttendance::where('business_id', $business_id)
                        ->where('user_id', $employee_id)
                        ->whereNotNull('clock_out_time')
                        ->whereDate('clock_in_time', '>=', $start_date)
                        ->whereDate('clock_in_time', '<=', $end_date)
                        ->get()
                        ->groupBy(function ($attendance, $key) {
                            return \Carbon::parse($attendance->clock_in_time)->format('Y-m-d');
                        });

        return count($attendances);
    }

    public function getPayrollQuery($business_id)
    {
        $payrolls = Transaction::where('transactions.business_id', $business_id)
                    ->where('type', 'payroll')
                    ->join('users as u', 'u.id', '=', 'transactions.expense_for')
                    ->leftJoin('categories as dept', 'u.essentials_department_id', '=', 'dept.id')
                    ->leftJoin('categories as dsgn', 'u.essentials_designation_id', '=', 'dsgn.id')
                    ->leftJoin('essentials_payroll_group_transactions as epgt', 'transactions.id', '=', 'epgt.transaction_id')
                    ->leftJoin('essentials_payroll_groups as epg', 'epgt.payroll_group_id', '=', 'epg.id')
                    ->select([
                        'transactions.id',
                        DB::raw("CONCAT(COALESCE(u.surname, ''), ' ', COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as user"),
                        'final_total',
                        'transaction_date',
                        'ref_no',
                        'transactions.payment_status',
                        'dept.name as department',
                        'dsgn.name as designation',
                        'epgt.payroll_group_id',
                    ]);

        return $payrolls;
    }

    public function getEssentialsSettings()
    {
        $settings = request()->session()->get('business.essentials_settings');
        $settings = ! empty($settings) ? json_decode($settings, true) : [];

        return $settings;
    }

    /**
     * Today's attendance board: present, absent, late, and a live row per employee.
     */
    public function todayAttendanceBoard($business_id, $only_user_id = null)
    {
        $now = \Carbon::now();
        $date = $now->toDateString();
        $users = User::where('business_id', $business_id)
            ->where('user_type', 'user')
            ->where('is_cmmsn_agnt', 0)
            ->when($only_user_id, function ($query) use ($only_user_id) {
                $query->where('id', $only_user_id);
            })
            ->orderBy('first_name')
            ->get();

        $attendance = EssentialsAttendance::with('shift')
            ->where('business_id', $business_id)
            ->whereDate('clock_in_time', $date)
            ->get()
            ->keyBy('user_id');

        $rows = [];
        $present = 0;
        $absent = 0;
        $late = 0;
        $still_in = 0;
        $offByUser = $this->offDayNames($business_id, $date);

        foreach ($users as $user) {
            $row = $attendance->get($user->id);
            $offName = $offByUser[(string) $user->location_id] ?? $offByUser[''];
            $shift = ! empty($row) && ! empty($row->shift) ? $row->shift : $this->resolveShiftForUser($user->id, $now);
            $expected = ! empty($shift) && $offName === null;
            $clock_in = ! empty($row) ? \Carbon::parse($row->clock_in_time) : null;
            $clock_out = ! empty($row) && ! empty($row->clock_out_time) ? \Carbon::parse($row->clock_out_time) : null;
            $late_minutes = 0;
            if ($clock_in && $offName === null && ! empty($shift) && ! empty($shift->start_time)) {
                $shift_start = \Carbon::parse($date.' '.\Carbon::parse($shift->start_time)->format('H:i:s'));
                if ($clock_in->gt($shift_start)) {
                    $late_minutes = $shift_start->diffInMinutes($clock_in);
                }
            }

            if ($clock_in) {
                $present++;
                if ($late_minutes > 0) {
                    $late++;
                }
                if (empty($clock_out)) {
                    $still_in++;
                    $status = 'in';
                } else {
                    $status = 'out';
                }
            } else {
                if ($expected) {
                    $absent++;
                }
                $status = 'absent';
            }

            $rows[] = [
                'user_id' => $user->id,
                'name' => trim($user->user_full_name ?: ($user->first_name.' '.$user->last_name)),
                'shift' => $offName !== null ? $offName : (! empty($shift) ? $shift->name : ''),
                'status' => $status,
                'expected' => $expected,
                'clock_in' => $clock_in ? $clock_in->format('Y-m-d H:i:s') : '',
                'clock_out' => $clock_out ? $clock_out->format('Y-m-d H:i:s') : '',
                'clock_in_label' => $clock_in ? $clock_in->format('h:i A') : '',
                'clock_out_label' => $clock_out ? $clock_out->format('h:i A') : '',
                'late_minutes' => $late_minutes,
                'attendance_id' => ! empty($row) ? $row->id : null,
            ];
        }

        return [
            'date_label' => $now->format('l, d M Y'),
            'present' => $present,
            'absent' => $absent,
            'late' => $late,
            'still_in' => $still_in,
            'rows' => $rows,
        ];
    }

    /**
     * Name of the off day ("Sunday", or the holiday) on a date, per location id; '' = any other
     * location. NULL = a working day. Sunday is a holiday for everyone.
     */
    private function offDayNames($business_id, $date)
    {
        $names = ['' => \Carbon::parse($date)->isSunday() ? 'Sunday — holiday' : null];
        $holidays = EssentialsHoliday::where('business_id', $business_id)
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->get();
        foreach ($holidays->whereNull('location_id') as $holiday) {
            $names[''] = 'Holiday: '.($holiday->name ?: 'Holiday');
        }
        foreach ($holidays->whereNotNull('location_id') as $holiday) {
            $names[(string) $holiday->location_id] = $names[''] ?? 'Holiday: '.($holiday->name ?: 'Holiday');
        }

        return $names;
    }

    public function markArrivalNow($business_id, $user_id, $location = null)
    {
        $now = \Carbon::now();
        $already = EssentialsAttendance::where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->whereDate('clock_in_time', $now->toDateString())
            ->first();
        if ($already) {
            return ['success' => false, 'msg' => 'Already marked for today.'];
        }

        $shift = $this->resolveShiftForUser($user_id, $now);
        EssentialsAttendance::create([
            'business_id' => $business_id,
            'user_id' => $user_id,
            'clock_in_time' => $now->toDateTimeString(),
            'essentials_shift_id' => ! empty($shift) ? $shift->shift_id : null,
            'ip_address' => request()->ip(),
            'clock_in_note' => 'Attend mark',
            'clock_in_location' => $location,
        ]);

        return ['success' => true, 'msg' => 'Attendance marked at '.$now->format('h:i A')];
    }

    public function markOutNow($business_id, $user_id, $location = null)
    {
        $open = EssentialsAttendance::where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->whereNull('clock_out_time')
            ->orderByDesc('clock_in_time')
            ->first();
        if (empty($open)) {
            return ['success' => false, 'msg' => 'Not marked in.'];
        }

        $now = \Carbon::now();
        $open->clock_out_time = $now->toDateTimeString();
        $open->clock_out_note = 'Out';
        if (! empty($location)) {
            $open->clock_out_location = $location;
        }
        $open->save();

        return ['success' => true, 'msg' => 'Out at '.$now->format('h:i A')];
    }

    public function endToday($business_id)
    {
        $now = \Carbon::now();
        $open = EssentialsAttendance::where('business_id', $business_id)
            ->whereDate('clock_in_time', $now->toDateString())
            ->whereNull('clock_out_time')
            ->get();
        foreach ($open as $row) {
            $row->clock_out_time = $now->toDateTimeString();
            $row->clock_out_note = 'End day';
            $row->save();
        }

        $board = $this->todayAttendanceBoard($business_id);

        return [
            'success' => true,
            'msg' => 'Day finished.',
            'present' => $board['present'],
            'absent' => $board['absent'],
            'late' => $board['late'],
            'closed' => $open->count(),
            'rows' => $board['rows'],
        ];
    }

    /**
     * Shift that applies to this user on this date. Day-specific shifts win over everyday shifts.
     */
    public function resolveShiftForUser($user_id, $moment)
    {
        $day = strtolower($moment->format('l'));
        $date = $moment->format('Y-m-d');
        $assignments = EssentialsUserShift::join('essentials_shifts as s', 's.id', '=', 'essentials_user_shifts.essentials_shift_id')
            ->where('essentials_user_shifts.user_id', $user_id)
            ->where('start_date', '<=', $date)
            ->where(function ($query) use ($date) {
                $query->whereNull('end_date')
                    ->orWhere('end_date', '>=', $date);
            })
            ->select(
                's.id as shift_id',
                's.name',
                's.type',
                's.start_time',
                's.end_time',
                's.holidays',
                's.working_days'
            )
            ->get();

        $matches = [];
        foreach ($assignments as $shift) {
            if ($this->shiftAppliesOnDay($shift, $day)) {
                $matches[] = $shift;
            }
        }
        if (empty($matches)) {
            return null;
        }
        usort($matches, function ($a, $b) {
            return $this->workingDaySpecificity($a) <=> $this->workingDaySpecificity($b);
        });

        return $matches[0];
    }

    public function attendanceReportRows($business_id, $start_date, $end_date, $employee_id = null)
    {
        $start = \Carbon::parse($start_date)->startOfDay();
        $end = \Carbon::parse($end_date)->endOfDay();
        $users = User::where('business_id', $business_id)
            ->where('user_type', 'user')
            ->where('is_cmmsn_agnt', 0)
            ->when($employee_id, function ($query) use ($employee_id) {
                $query->where('id', $employee_id);
            })
            ->orderBy('first_name')
            ->get();

        $attendance = EssentialsAttendance::with('shift')
            ->where('business_id', $business_id)
            ->whereDate('clock_in_time', '>=', $start->toDateString())
            ->whereDate('clock_in_time', '<=', $end->toDateString())
            ->when($employee_id, function ($query) use ($employee_id) {
                $query->where('user_id', $employee_id);
            })
            ->orderBy('clock_in_time')
            ->get()
            ->groupBy(function ($row) {
                return \Carbon::parse($row->clock_in_time)->toDateString().'-'.$row->user_id;
            });

        $leaves = EssentialsLeave::with('leave_type')
            ->where('business_id', $business_id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->when($employee_id, function ($query) use ($employee_id) {
                $query->where('user_id', $employee_id);
            })
            ->get();

        $leaveLookup = [];
        foreach ($leaves as $leave) {
            $leaveName = ! empty($leave->leave_type) ? $leave->leave_type->leave_type : 'Leave';
            $leaveStart = \Carbon::parse($leave->start_date)->max($start);
            $leaveEnd = \Carbon::parse($leave->end_date)->min($end);
            for ($d = $leaveStart->copy(); $d->lte($leaveEnd); $d->addDay()) {
                $leaveLookup[$d->toDateString().'-'.$leave->user_id] = $leaveName;
            }
        }

        $holidays = EssentialsHoliday::where('business_id', $business_id)
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->get();

        $holidayLookup = [];
        foreach ($holidays as $holiday) {
            $holidayStart = \Carbon::parse($holiday->start_date)->max($start);
            $holidayEnd = \Carbon::parse($holiday->end_date)->min($end);
            for ($d = $holidayStart->copy(); $d->lte($holidayEnd); $d->addDay()) {
                $holidayLookup[$d->toDateString()] = $holiday->name ?: 'Holiday';
            }
        }

        $rows = [];
        $present = 0;
        $absent = 0;
        $late = 0;
        $include_absent = $start->diffInDays($end) <= 31;
        $shiftCache = [];

        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $date = $day->toDateString();
            $weekday = $day->format('l');
            $holidayName = $holidayLookup[$date] ?? ($day->isSunday() ? 'Sunday' : null);
            foreach ($users as $user) {
                $key = $date.'-'.$user->id;
                $record = $attendance->get($key);
                $record = $record ? $record->first() : null;
                $cacheKey = $user->id.'-'.$weekday;
                if (! array_key_exists($cacheKey, $shiftCache)) {
                    $shiftCache[$cacheKey] = $this->resolveShiftForUser($user->id, $day->copy());
                }
                $shift = ! empty($record) && ! empty($record->shift) ? $record->shift : $shiftCache[$cacheKey];
                $expected = ! empty($shift);
                if (empty($record)) {
                    if ($holidayName) {
                        $rows[] = $this->reportRow($user, $date, $shift, null, null, 0, 'Holiday: '.$holidayName);

                        continue;
                    }

                    $leaveType = $leaveLookup[$key] ?? null;
                    if ($leaveType) {
                        $rows[] = $this->reportRow($user, $date, $shift, null, null, 0, $leaveType);

                        continue;
                    }

                    if ($include_absent && $expected) {
                        $absent++;
                        $rows[] = $this->reportRow($user, $date, $shift, null, null, 0, 'Absent');
                    } elseif ($expected) {
                        $absent++;
                    }

                    continue;
                }

                $clock_in = \Carbon::parse($record->clock_in_time);
                $clock_out = ! empty($record->clock_out_time) ? \Carbon::parse($record->clock_out_time) : null;
                $late_minutes = 0;
                if (! $holidayName && ! empty($shift) && ! empty($shift->start_time)) {
                    $shift_start = \Carbon::parse($date.' '.\Carbon::parse($shift->start_time)->format('H:i:s'));
                    if ($clock_in->gt($shift_start)) {
                        $late_minutes = $shift_start->diffInMinutes($clock_in);
                    }
                }
                $present++;
                if ($late_minutes > 0) {
                    $late++;
                }
                $rows[] = $this->reportRow($user, $date, $shift, $clock_in, $clock_out, $late_minutes, empty($clock_out) ? 'In' : 'Out');
            }
        }

        return [
            'rows' => $rows,
            'present' => $present,
            'absent' => $absent,
            'late' => $late,
        ];
    }

    private function reportRow($user, $date, $shift, $clock_in, $clock_out, $late_minutes, $status)
    {
        $worked = '';
        if ($clock_in && $clock_out) {
            $minutes = $clock_in->diffInMinutes($clock_out);
            $worked = intdiv($minutes, 60).'h '.($minutes % 60).'m';
        } elseif ($clock_in) {
            $worked = 'Running';
        }

        return [
            'date' => \Carbon::parse($date)->format('d M Y'),
            'employee' => trim($user->user_full_name ?: ($user->first_name.' '.$user->last_name)),
            'shift' => ! empty($shift) ? $shift->name : '',
            'in' => $clock_in ? $clock_in->format('h:i A') : '',
            'out' => $clock_out ? $clock_out->format('h:i A') : '',
            'worked' => $worked,
            'late' => $late_minutes > 0 ? $late_minutes.' min' : '',
            'status' => $status,
        ];
    }
}
