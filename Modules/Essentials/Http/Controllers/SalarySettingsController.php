<?php

namespace Modules\Essentials\Http\Controllers;

use App\User;
use App\Utils\ModuleUtil;
use DB;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Essentials\Entities\EssentialsUserShift;
use Modules\Essentials\Utils\EssentialsUtil;
use Modules\Essentials\Utils\SalaryRules;

/**
 * HRM → Salary settings: pay rules for everyone, and for each employee.
 * Open to admins and to roles that can add payroll.
 */
class SalarySettingsController extends Controller
{
    protected $moduleUtil;

    protected $essentialsUtil;

    public function __construct(ModuleUtil $moduleUtil, EssentialsUtil $essentialsUtil)
    {
        $this->moduleUtil = $moduleUtil;
        $this->essentialsUtil = $essentialsUtil;
    }

    public function index()
    {
        $business_id = $this->businessOrAbort();

        $employees = User::where('business_id', $business_id)
            ->user()
            ->where('is_cmmsn_agnt', 0)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'surname', 'first_name', 'last_name', 'essentials_salary', 'essentials_pay_period', 'allow_login']);

        $shifts = $this->currentShifts($business_id);
        $rows = [];
        foreach ($employees as $employee) {
            $own = SalaryRules::row($business_id, $employee->id);
            $rows[] = [
                'id' => $employee->id,
                'name' => trim(implode(' ', array_filter([$employee->surname, $employee->first_name, $employee->last_name]))),
                'salary' => $employee->essentials_salary !== null ? (float) $employee->essentials_salary : null,
                'pay_period' => $employee->essentials_pay_period ?: 'month',
                'allow_login' => (int) $employee->allow_login,
                'own' => $this->plain($own),
                'rules' => SalaryRules::of($business_id, $employee->id),
                'shift' => $shifts[$employee->id] ?? null,
            ];
        }

        $default = $this->plain(SalaryRules::row($business_id, 0));
        $ready = SalaryRules::ready();
        $days_per_month = $this->essentialsUtil->deductionDaysPerMonth($business_id);

        return view('essentials::salary_settings.index')->with(compact('rows', 'default', 'ready', 'days_per_month'));
    }

    public function store(Request $request)
    {
        $business_id = $this->businessOrAbort();

        $request->validate([
            'user_id' => 'required|integer|min:0',
            'essentials_salary' => 'nullable|numeric|min:0',
            'essentials_pay_period' => 'nullable|in:month,week,day',
            'joined_on' => 'nullable|date_format:Y-m-d|required_if:no_pay_first,1',
            'no_pay_days' => 'nullable|integer|min:1|max:92|required_if:no_pay_first,1',
            'salary_by' => 'nullable|in:attendance,full',
            'pay_off_days' => 'nullable|in:0,1',
            'pay_leave' => 'nullable|in:0,1',
        ] + array_fill_keys(SalaryRules::RATES, 'nullable|numeric|min:0'), [
            'joined_on.required_if' => 'Choose the join date, so the first days without pay can be counted.',
            'no_pay_days.required_if' => 'Enter how many first days have no pay.',
        ]);

        $user_id = (int) $request->input('user_id');
        $values = [];
        foreach (SalaryRules::CHOICES as $key) {
            $values[$key] = $request->filled($key) ? $request->input($key) : null;
        }
        foreach (SalaryRules::RATES as $key) {
            $values[$key] = SalaryRules::amount($request->input($key));
        }

        if ($user_id > 0) {
            $employee = User::where('business_id', $business_id)->user()->findOrFail($user_id);
            $values['joined_on'] = $request->input('joined_on') ?: null;
            $values['no_pay_days'] = $request->input('no_pay_first') ? (int) $request->input('no_pay_days') : 0;
        }

        DB::transaction(function () use ($business_id, $user_id, $values, $request, &$employee) {
            SalaryRules::save($business_id, $user_id, $values, auth()->user()->id);
            if ($user_id > 0) {
                $employee->essentials_salary = SalaryRules::amount($request->input('essentials_salary'));
                $employee->essentials_pay_period = $request->input('essentials_pay_period') ?: 'month';
                $employee->save();
            }
        });

        return redirect()->action([self::class, 'index'])->with('status', [
            'success' => 1,
            'msg' => $user_id > 0 ? 'Salary settings saved for '.trim($employee->first_name.' '.$employee->last_name) : 'Default salary settings saved',
        ]);
    }

    /** May this user see and change salary settings? Also used by the HRM menu. */
    public static function allowed()
    {
        $user = auth()->user();
        $business_id = request()->session()->get('user.business_id');

        return $user->can('superadmin') || $user->can('essentials.create_payroll')
            || (new ModuleUtil())->is_admin($user, $business_id);
    }

    private function businessOrAbort()
    {
        $business_id = request()->session()->get('user.business_id');
        $subscribed = auth()->user()->can('superadmin')
            || $this->moduleUtil->hasThePermissionInSubscription($business_id, 'essentials_module');
        if (! $subscribed || ! self::allowed()) {
            abort(403, 'Unauthorized action.');
        }

        return $business_id;
    }

    /** Only the fields the form needs; NULL stays NULL ("not set"). */
    private function plain($row)
    {
        $out = ['joined_on' => null, 'no_pay_days' => 0] + array_fill_keys(array_merge(SalaryRules::CHOICES, SalaryRules::RATES), null);
        if ($row) {
            foreach ($out as $key => $value) {
                $out[$key] = $row->$key;
            }
            $out['joined_on'] = $row->joined_on ? substr((string) $row->joined_on, 0, 10) : null;
            foreach (SalaryRules::RATES as $key) {
                $out[$key] = $row->$key !== null ? (float) $row->$key : null;
            }
        }

        return $out;
    }

    /** user_id => today's everyday shift, for the amounts used when nothing is set here. */
    private function currentShifts($business_id)
    {
        $today = \Carbon::today()->toDateString();
        $rows = EssentialsUserShift::join('essentials_shifts as s', 's.id', '=', 'essentials_user_shifts.essentials_shift_id')
            ->where('s.business_id', $business_id)
            ->where('essentials_user_shifts.start_date', '<=', $today)
            ->where(function ($q) use ($today) {
                $q->whereNull('essentials_user_shifts.end_date')->orWhere('essentials_user_shifts.end_date', '>=', $today);
            })
            ->select('essentials_user_shifts.user_id', 's.name', 's.type', 's.ot_rate_per_hour', 's.sunday_ot_rate_per_hour',
                's.holiday_ot_rate_per_hour', 's.half_day_time', 's.short_time_deduction', 's.working_days')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            // The everyday shift (no fixed weekdays) wins over e.g. a Saturday-only shift.
            if (isset($out[$row->user_id]) && ! empty($row->working_days) && $row->working_days !== '[]') {
                continue;
            }
            $fixed = $row->type === 'fixed_shift';
            $ot = $fixed ? (float) $row->ot_rate_per_hour : 0.0;
            // NULL = the shift has no special rate, so the OT rate is used.
            $special = function ($value) use ($fixed) {
                return $fixed && $value !== null && $value !== '' ? (float) $value : null;
            };
            $out[$row->user_id] = [
                'name' => $row->name,
                'ot_rate_per_hour' => $ot,
                'sunday_ot_rate_per_hour' => $special($row->sunday_ot_rate_per_hour),
                'holiday_ot_rate_per_hour' => $special($row->holiday_ot_rate_per_hour),
                'half_day' => $fixed && ! empty($row->half_day_time),
                'short_time' => $fixed && ! empty($row->short_time_deduction),
            ];
        }

        return $out;
    }
}
