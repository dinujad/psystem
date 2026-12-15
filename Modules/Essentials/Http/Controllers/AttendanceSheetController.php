<?php

namespace Modules\Essentials\Http\Controllers;

use App\Transaction;
use App\User;
use App\Utils\ModuleUtil;
use DB;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Essentials\Entities\EssentialsAttendance;
use Modules\Essentials\Utils\EssentialsUtil;
use Modules\Essentials\Utils\SalaryRules;

/**
 * HRM → Attendance sheet: one employee's month on one page, typed in by an admin or HR manager.
 * For new staff who have no login yet, and for days somebody forgot to mark.
 */
class AttendanceSheetController extends Controller
{
    protected $moduleUtil;

    protected $essentialsUtil;

    public function __construct(ModuleUtil $moduleUtil, EssentialsUtil $essentialsUtil)
    {
        $this->moduleUtil = $moduleUtil;
        $this->essentialsUtil = $essentialsUtil;
    }

    public function index(Request $request)
    {
        $business_id = $this->businessOrAbort();
        $employees = User::forDropdown($business_id, false);
        $month = $this->month($request->input('month'));
        $employee = $request->filled('employee_id')
            ? User::where('business_id', $business_id)->user()->findOrFail($request->input('employee_id')) : null;

        $days = [];
        $payroll_made = false;
        $rules = null;
        if ($employee) {
            $rules = SalaryRules::of($business_id, $employee->id);
            $days = $this->days($business_id, $employee, $month, $rules);
            $payroll_made = Transaction::where('business_id', $business_id)->where('type', 'payroll')
                ->where('expense_for', $employee->id)->whereDate('transaction_date', $month.'-01')->exists();
        }

        return view('essentials::attendance.sheet')->with(compact('employees', 'employee', 'month', 'days', 'payroll_made', 'rules'));
    }

    public function store(Request $request)
    {
        $business_id = $this->businessOrAbort();
        $employee = User::where('business_id', $business_id)->user()->findOrFail($request->input('employee_id'));
        $month = $this->month($request->input('month'));
        [$done, $problems] = $this->save($business_id, $employee, $month, (array) $request->input('days', []));

        $msg = 'Attendance saved: '.$done['added'].' added, '.$done['changed'].' changed, '.$done['removed'].' removed.';
        if ($problems) {
            $msg .= ' Not saved — '.implode('; ', $problems).'.';
        }

        return redirect()->action([self::class, 'index'], ['employee_id' => $employee->id, 'month' => $month])
            ->with('status', ['success' => $problems ? 0 : 1, 'msg' => $msg]);
    }

    /** The "Manual attendance" box on the Attendance page: one employee, one day. A time left empty keeps what is already saved. */
    public function storeOneDay(Request $request)
    {
        $business_id = $this->businessOrAbort();
        $employee = User::where('business_id', $business_id)->user()->find($request->input('employee_id'));
        if (! $employee) {
            return ['success' => false, 'msg' => 'Select the employee'];
        }
        $date = (string) $request->input('date');
        if (! preg_match('/^20\d{2}-(0[1-9]|1[0-2])-\d{2}$/', $date) || date('Y-m-d', strtotime($date)) !== $date) {
            return ['success' => false, 'msg' => 'Select the date'];
        }
        if ($date > \Carbon::today()->toDateString()) {
            return ['success' => false, 'msg' => 'This date has not come yet'];
        }
        $in = $this->time($request->input('in'));
        $out = $this->time($request->input('out'));
        if ($in === '' && $out === '') {
            return ['success' => false, 'msg' => 'Enter the in time or the out time'];
        }
        $month = substr($date, 0, 7);
        $rows = $this->sessions($business_id, $employee->id, $month)[$date] ?? [];
        if (count($rows) > 1) {
            return ['success' => false, 'msg' => 'This employee has '.count($rows).' clock-ins on this day. Edit them in All attendance.'];
        }
        if ($rows) {
            $in = $in ?: $this->hm($rows[0]->clock_in_time);
            $out = $out ?: $this->hm($rows[0]->clock_out_time);
        }
        [, $problems] = $this->save($business_id, $employee, $month, [$date => ['in' => $in, 'out' => $out]]);

        return $problems
            ? ['success' => false, 'msg' => 'Not saved — '.implode('; ', $problems)]
            : ['success' => true, 'msg' => 'Attendance saved for '.$employee->user_full_name.', '.date('d M', strtotime($date))];
    }

    /** Save typed times; returns [counts, problems]. */
    private function save($business_id, $employee, $month, array $posted)
    {
        $existing = $this->sessions($business_id, $employee->id, $month);
        $today = \Carbon::today()->toDateString();

        $done = ['added' => 0, 'changed' => 0, 'removed' => 0];
        $problems = [];
        DB::transaction(function () use ($business_id, $employee, $month, $posted, $existing, $today, &$done, &$problems) {
            foreach ($posted as $date => $value) {
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || substr($date, 0, 7) !== $month || $date > $today || ! is_array($value)) {
                    continue;
                }
                $rows = $existing[$date] ?? [];
                if (count($rows) > 1) {
                    continue; // Several clock-ins on one day are edited one by one in All attendance.
                }
                $row = $rows[0] ?? null;
                $in = $this->time($value['in'] ?? '');
                $out = $this->time($value['out'] ?? '');
                $label = date('d M', strtotime($date));

                if ($in === '') {
                    if ($out !== '') {
                        $problems[] = $label.': enter the in time too';
                    } elseif ($row && ! empty($value['had'])) {
                        EssentialsAttendance::where('business_id', $business_id)->where('id', $row->id)->delete();
                        $done['removed']++;
                    }

                    continue;
                }
                if ($row && $this->hm($row->clock_in_time) === $in && $this->hm($row->clock_out_time) === $out) {
                    continue;
                }
                if ($out === $in) {
                    $problems[] = $label.': in and out are the same time';

                    continue;
                }
                if ($out === '' && $date < $today) {
                    $problems[] = $label.': enter the out time';

                    continue;
                }
                // An out time before the in time is after midnight.
                $outDate = $out !== '' && $out < $in ? date('Y-m-d', strtotime($date.' +1 day')) : $date;
                $times = [
                    'clock_in_time' => $date.' '.$in.':00',
                    'clock_out_time' => $out !== '' ? $outDate.' '.$out.':00' : null,
                ];
                if ($row) {
                    $row->update($times);
                    $done['changed']++;

                    continue;
                }
                $shift = $this->essentialsUtil->resolveShiftForUser($employee->id, \Carbon::parse($date));
                EssentialsAttendance::create($times + [
                    'business_id' => $business_id,
                    'user_id' => $employee->id,
                    'essentials_shift_id' => ! empty($shift) ? $shift->shift_id : null,
                    'ip_address' => $this->moduleUtil->getUserIpAddr(),
                    'clock_in_note' => 'Entered by '.trim(auth()->user()->first_name.' '.auth()->user()->last_name),
                ]);
                $done['added']++;
            }
        });

        return [$done, $problems];
    }

    private function days($business_id, $employee, $month, array $rules)
    {
        $start = $month.'-01';
        $end = date('Y-m-t', strtotime($start));
        $sessions = $this->sessions($business_id, $employee->id, $month);
        $holidays = $this->essentialsUtil->holidayLookupForUser($business_id, $employee->id, $start, $end);
        $leaves = $this->essentialsUtil->approvedLeaveDates($business_id, $employee->id, $start, $end);
        $weeklyOff = $this->essentialsUtil->weeklyOffDates($business_id, $employee->id, $start, $end);
        $today = \Carbon::today()->toDateString();

        $days = [];
        for ($d = \Carbon::parse($start); $d->toDateString() <= $end; $d->addDay()) {
            $date = $d->toDateString();
            $rows = $sessions[$date] ?? [];
            $shift = $this->essentialsUtil->resolveShiftForUser($employee->id, $d->copy());
            if (isset($holidays[$date])) {
                $off = 'Holiday: '.$holidays[$date];
            } elseif ($d->isSunday()) {
                $off = 'Sunday — holiday';
            } elseif (isset($leaves[$date])) {
                $off = 'Approved leave';
            } else {
                $off = isset($weeklyOff[$date]) ? 'Weekly off day' : '';
            }
            $note = '';
            if (! empty($rules['joined_on']) && $date < $rules['joined_on']) {
                $note = 'Before the join date';
            } elseif (! empty($rules['pay_from']) && $date < $rules['pay_from']) {
                $note = 'No pay';
            }
            $days[] = [
                'date' => $date,
                'off' => $off,
                'note' => $note,
                'future' => $date > $today,
                'in' => $rows ? $this->hm($rows[0]->clock_in_time) : '',
                'out' => $rows ? $this->hm(end($rows)->clock_out_time) : '',
                'many' => count($rows) > 1 ? count($rows) : 0,
                'shift' => ! empty($shift) ? $shift->name : '',
                'shift_in' => ! empty($shift->start_time) ? $this->hm($shift->start_time) : '',
                'shift_out' => ! empty($shift->end_time) ? $this->hm($shift->end_time) : '',
            ];
        }

        return $days;
    }

    /** date => [attendance rows], in clock-in order. */
    private function sessions($business_id, $user_id, $month)
    {
        $out = [];
        $rows = EssentialsAttendance::where('business_id', $business_id)
            ->where('user_id', $user_id)
            ->whereDate('clock_in_time', '>=', $month.'-01')
            ->whereDate('clock_in_time', '<=', date('Y-m-t', strtotime($month.'-01')))
            ->orderBy('clock_in_time')
            ->get();
        foreach ($rows as $row) {
            $out[substr((string) $row->clock_in_time, 0, 10)][] = $row;
        }

        return $out;
    }

    private function month($value)
    {
        return preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', (string) $value) ? $value : date('Y-m');
    }

    /** 'HH:MM', or '' when empty or not a time. */
    private function time($value)
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d/', trim((string) $value), $m) ? substr($m[0], 0, 5) : '';
    }

    private function hm($value)
    {
        return empty($value) ? '' : date('H:i', strtotime((string) $value));
    }

    private function businessOrAbort()
    {
        $business_id = request()->session()->get('user.business_id');
        $user = auth()->user();
        $subscribed = $user->can('superadmin') || $this->moduleUtil->hasThePermissionInSubscription($business_id, 'essentials_module');
        if (! $subscribed || ! ($user->can('essentials.crud_all_attendance') || $this->moduleUtil->is_admin($user, $business_id))) {
            abort(403, 'Unauthorized action.');
        }

        return $business_id;
    }
}
