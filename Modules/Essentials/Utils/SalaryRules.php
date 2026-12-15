<?php

namespace Modules\Essentials\Utils;

use DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salary settings (HRM → Salary settings).
 *
 * A value is looked up in this order: the employee's own setting, the "Default for everyone"
 * row (user_id 0), then — for OT and deductions — the employee's shift. NULL means "not set".
 */
class SalaryRules
{
    const TABLE = 'essentials_salary_settings';

    const RATES = [
        'late_rate_per_hour',
        'early_rate_per_hour',
        'half_day_amount',
        'ot_rate_per_hour',
        'sunday_ot_rate_per_hour',
        'holiday_ot_rate_per_hour',
    ];

    const CHOICES = ['salary_by', 'pay_off_days', 'pay_leave'];

    private static $ready = null;

    private static $rows = [];

    /** False until the migration has run; everything then works the way it did before. */
    public static function ready()
    {
        if (self::$ready === null) {
            self::$ready = Schema::hasTable(self::TABLE);
        }

        return self::$ready;
    }

    /** The saved row of one employee, or of the default (user 0). NULL when nothing is saved. */
    public static function row($business_id, $user_id)
    {
        if (! self::ready()) {
            return null;
        }
        if (! isset(self::$rows[$business_id])) {
            self::$rows[$business_id] = DB::table(self::TABLE)->where('business_id', $business_id)->get()->keyBy('user_id');
        }

        return self::$rows[$business_id]->get((int) $user_id);
    }

    /** The settings that apply to one employee. Rates stay NULL when the shift should decide. */
    public static function of($business_id, $user_id)
    {
        $rules = [
            'salary_by' => self::ready() ? 'attendance' : 'full',
            'pay_off_days' => 1,
            'pay_leave' => 1,
            'joined_on' => null,
            'no_pay_days' => 0,
            'pay_from' => null,
        ] + array_fill_keys(self::RATES, null);

        $own = self::row($business_id, $user_id);
        foreach ([self::row($business_id, 0), $own] as $row) {
            foreach (array_merge(self::CHOICES, self::RATES) as $key) {
                if ($row && $row->$key !== null && $row->$key !== '') {
                    $rules[$key] = $key === 'salary_by' ? $row->$key
                        : (in_array($key, self::RATES, true) ? (float) $row->$key : (int) $row->$key);
                }
            }
        }

        if ($own && ! empty($own->joined_on)) {
            $rules['joined_on'] = substr((string) $own->joined_on, 0, 10);
            $rules['no_pay_days'] = (int) $own->no_pay_days;
            $rules['pay_from'] = date('Y-m-d', strtotime($rules['joined_on'].' +'.$rules['no_pay_days'].' days'));
        }

        return $rules;
    }

    /** First day of a period that can earn pay: not before the join date or inside the no-pay days. */
    public static function paidStart(array $rules, $start_date)
    {
        $start = substr((string) $start_date, 0, 10);

        return ! empty($rules['pay_from']) && $rules['pay_from'] > $start ? $rules['pay_from'] : $start;
    }

    public static function save($business_id, $user_id, array $values, $by = null)
    {
        if (! self::ready()) {
            return false;
        }
        $allowed = array_merge(['joined_on', 'no_pay_days'], self::CHOICES, self::RATES);
        $values = array_intersect_key($values, array_flip($allowed));
        $now = date('Y-m-d H:i:s');
        $key = ['business_id' => $business_id, 'user_id' => (int) $user_id];
        if (! DB::table(self::TABLE)->where($key)->exists()) {
            $values['created_at'] = $now;
        }
        DB::table(self::TABLE)->updateOrInsert($key, $values + ['updated_by' => $by, 'updated_at' => $now]);
        unset(self::$rows[$business_id]);

        return true;
    }

    /** '' = not set (NULL), anything else is an amount of 0 or more. */
    public static function amount($value)
    {
        $value = str_replace([',', ' '], '', (string) $value);

        return $value === '' ? null : max(0, round((float) $value, 4));
    }
}
