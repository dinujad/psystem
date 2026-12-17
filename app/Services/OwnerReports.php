<?php

namespace App\Services;

use App\ProductionJob;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What the owner reads: the week in one message, a monthly card per employee, the phone page and profit per job with staff time. */
class OwnerReports
{
    private int $businessId;

    private ProductionPerformance $performance;

    public function __construct(int $businessId)
    {
        $this->businessId = $businessId;
        $this->performance = new ProductionPerformance($businessId);
    }

    // ── Week ─────────────────────────────────────────────────────────────────

    /** The last 7 days against the 7 before: the best three, late jobs, OT, free time, deletes and discounts. */
    public function weekMessage(): ?string
    {
        $to = now()->copy()->subDay()->startOfDay();
        $from = $to->copy()->subDays(6);
        $rows = array_filter($this->performance->ranking($from, $to), fn ($r) => $r['attended'] > 0);
        if (! $rows) {
            return null;
        }
        $before = $this->performance->ranking($from->copy()->subDays(7), $from->copy()->subDay());
        $d = fn ($m) => \App\ProductionJobStage::duration((int) $m);
        $sum = fn ($list, $key) => array_sum(array_column($list, $key));
        $change = function ($now, $was) {
            if ($was <= 0) {
                return '';
            }
            $p = (int) round(100 * ($now - $was) / $was);

            return ' ('.($p >= 0 ? '+' : '').$p.'%)';
        };
        $lines = ['📈 *The week, '.$from->format('d M').' to '.$to->format('d M').'*', ''];
        $lines[] = '*Best:*';
        $place = 0;
        foreach ($rows as $row) {
            if ($row['rank'] && $place < 3) {
                $lines[] = (++$place).'. '.$row['name'].', '.$row['score'].' points';
            }
        }
        $lines[] = '';
        $lines[] = 'Work '.$d($sum($rows, 'worked')).$change($sum($rows, 'worked'), $sum($before, 'worked'));
        $lines[] = 'In the system '.$d($sum($rows, 'system'));
        $lines[] = 'Free '.$d($sum($rows, 'free')).$change($sum($rows, 'free'), $sum($before, 'free'));
        $lines[] = 'Jobs finished '.$sum($rows, 'jobs_done').$change($sum($rows, 'jobs_done'), $sum($before, 'jobs_done'));
        $lines[] = 'To-dos finished '.$sum($rows, 'todos_done').', overdue '.$sum($rows, 'overdue');
        $lines[] = 'Sent back (mistakes) '.$sum($rows, 'faults').($sum($rows, 'loss') > 0 ? ', loss Rs. '.number_format($sum($rows, 'loss'), 2) : '');
        $lines[] = 'Left unfinished without saying '.$sum($rows, 'left_silent');

        $late = ProductionJob::where('current_stage', '!=', 'completed')->notCancelled()->whereNotNull('due_date')->where('due_date', '<', now()->toDateString())->count();
        $lines[] = 'Jobs past the due date now '.$late;

        $ot = (new Overtime())->board($this->businessId, $from->toDateString(), $to->toDateString());
        if ($ot) {
            $lines[] = '';
            $lines[] = '*OT:* '.$d(array_sum(array_column($ot, 'minutes'))).', most: '.implode(', ', array_map(fn ($r) => $r['name'].' '.$d($r['minutes']), array_slice($ot, 0, 3)));
        }
        if (SensitiveActions::ready()) {
            $totals = (new SensitiveActions())->totals($this->businessId, $from->toDateString(), $to->toDateString());
            $count = [];
            foreach ($totals as $kinds) {
                foreach ($kinds as $kind => $v) {
                    $count[$kind] = ($count[$kind] ?? 0) + $v['n'];
                }
            }
            $words = array_filter(array_map(fn ($kind) => ! empty($count[$kind]) ? $count[$kind].' '.mb_strtolower(SensitiveActions::KINDS[$kind]) : '', ['sale_delete', 'refund', 'discount', 'price', 'stock']));
            if ($words) {
                $lines[] = '*Watch:* '.implode(', ', $words);
            }
        }
        $lines[] = '';
        $lines[] = route('production.performance', ['tab' => 'scorecard', 'period' => 'last_week']);

        return implode("\n", $lines);
    }

    // ── Monthly card ─────────────────────────────────────────────────────────

    /** Everything about each person for one period, on one card, with a bonus guide. */
    public function scorecards(Carbon $from, Carbon $to): array
    {
        $rows = $this->performance->ranking($from, $to);
        $ot = (new Overtime())->board($this->businessId, $from->toDateString(), $to->toDateString());
        $late = $this->attendance($from->toDateString(), $to->toDateString());
        $watch = SensitiveActions::ready() ? (new SensitiveActions())->totals($this->businessId, $from->toDateString(), $to->toDateString()) : [];
        $out = [];
        foreach ($rows as $id => $row) {
            if ($row['attended'] <= 0 && $row['credit'] <= 0) {
                continue;
            }
            $onTime = $late[$id]['days'] ?? 0 ? (int) round(100 * (1 - $late[$id]['late'] / $late[$id]['days'])) : null;
            $grade = $row['score'] >= 80 ? 'A' : ($row['score'] >= 60 ? 'B' : ($row['score'] >= 40 ? 'C' : 'D'));
            $out[$id] = $row + [
                'ot' => $ot[$id]['minutes'] ?? 0, 'ot_counted' => $ot[$id]['counted'] ?? 0,
                'came' => $late[$id]['days'] ?? 0, 'late_days' => $late[$id]['late'] ?? 0, 'late_minutes' => $late[$id]['minutes'] ?? 0, 'on_time' => $onTime,
                'discounts' => $watch[$id]['discount']['n'] ?? 0, 'deletes' => ($watch[$id]['sale_delete']['n'] ?? 0) + ($watch[$id]['delete']['n'] ?? 0),
                'grade' => $grade, 'bonus' => ['A' => 'Bonus', 'B' => 'Small bonus', 'C' => 'No bonus, talk', 'D' => 'Needs a plan to improve'][$grade],
            ];
        }

        return $out;
    }

    /** Days at work and late arrivals per person, from HRM attendance and the shift start. */
    private function attendance(string $from, string $to): array
    {
        $out = [];
        try {
            $util = app(\Modules\Essentials\Utils\EssentialsUtil::class);
            $first = DB::table('essentials_attendances')->where('business_id', $this->businessId)
                ->whereBetween('clock_in_time', [$from.' 00:00:00', $to.' 23:59:59'])
                ->selectRaw('user_id, DATE(clock_in_time) AS day, MIN(clock_in_time) AS came')->groupBy('user_id', DB::raw('DATE(clock_in_time)'))->get();
            foreach ($first as $row) {
                $id = (int) $row->user_id;
                $out[$id] = $out[$id] ?? ['days' => 0, 'late' => 0, 'minutes' => 0];
                $out[$id]['days']++;
                $shift = $util->resolveShiftForUser($id, Carbon::parse($row->came));
                if ($shift && ($shift->type ?? 'fixed_shift') === 'fixed_shift' && ! empty($shift->start_time)) {
                    $late = intdiv(strtotime($row->came) - strtotime($row->day.' '.$shift->start_time), 60);
                    if ($late > 5) {
                        $out[$id]['late']++;
                        $out[$id]['minutes'] += $late;
                    }
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Scorecard attendance: '.$e->getMessage());
        }

        return $out;
    }

    // ── Phone page ───────────────────────────────────────────────────────────

    /** The few numbers the owner wants on the phone. */
    public function phone(): array
    {
        $live = $this->performance->live();
        $today = now()->toDateString();
        $sales = DB::table('transactions')->where('business_id', $this->businessId)->where('type', 'sell')->where('status', 'final')
            ->whereDate('transaction_date', $today)->selectRaw('COUNT(*) AS n, COALESCE(SUM(final_total), 0) AS total')->first();
        $paid = DB::table('transaction_payments as p')->join('transactions as t', 't.id', '=', 'p.transaction_id')
            ->where('t.business_id', $this->businessId)->where('t.type', 'sell')->whereDate('p.paid_on', $today)->sum('p.amount');
        $expenses = DB::table('transactions')->where('business_id', $this->businessId)->where('type', 'expense')->whereDate('transaction_date', $today)->sum('final_total');
        $jobs = [
            'open' => ProductionJob::where('current_stage', '!=', 'completed')->notCancelled()->count(),
            'late' => ProductionJob::where('current_stage', '!=', 'completed')->notCancelled()->whereNotNull('due_date')->where('due_date', '<', $today)->count(),
            'due' => ProductionJob::where('current_stage', '!=', 'completed')->notCancelled()->whereDate('due_date', $today)->count(),
            'done' => DB::table('production_job_stages')->where('stage', 'completed')->whereDate('started_at', $today)->distinct()->count('job_id'),
            'hold' => ProductionJob::where('current_stage', '!=', 'completed')->where('status', 'hold')->count(),
        ];
        $watch = SensitiveActions::ready() ? (new SensitiveActions())->list($this->businessId, $today, $today)->where('kind', '!=', 'login')->take(8) : collect();

        return [
            'live' => $live, 'sales' => ['n' => (int) $sales->n, 'total' => (float) $sales->total, 'paid' => (float) $paid, 'expenses' => (float) $expenses],
            'jobs' => $jobs, 'watch' => $watch, 'help' => (new HelpRequests($this->businessId))->open(),
            'left' => WorkLeftovers::ready() ? \App\WorkLeftover::where('business_id', $this->businessId)->where('status', 'open')->count() : 0,
        ];
    }

    // ── Profit per job ───────────────────────────────────────────────────────

    /**
     * Jobs finished between two dates: what the customer paid, materials and waste, section charges,
     * and the cost of the staff time spent on it (salary per hour × hours on the timer).
     */
    public function jobProfit(string $from, string $to): array
    {
        $costs = app(ProductionCostService::class);
        $ids = DB::table('production_job_stages')->where('stage', 'completed')->whereBetween('started_at', [$from.' 00:00:00', $to.' 23:59:59'])->distinct()->pluck('job_id')->all();
        $jobs = ProductionJob::with(['materials.material', 'stageHistory', 'sale', 'inquiry'])->whereIn('id', $ids)->notCancelled()->orderByDesc('id')->get();
        $sessions = DB::table('production_work_sessions')->whereIn('job_id', $jobs->pluck('id')->all())->whereNotNull('ended_at')->get()->groupBy('job_id');
        $rates = [];
        $util = app(\Modules\Essentials\Utils\EssentialsUtil::class);
        $rate = function ($userId, $date) use (&$rates, $util) {
            $key = $userId.'|'.substr($date, 0, 7);
            if (! array_key_exists($key, $rates)) {
                $user = User::find($userId);
                $rates[$key] = $user ? (float) $util->dailyRateForUser($user, $this->businessId, substr($date, 0, 10)) / 8 : 0.0;
            }

            return $rates[$key];
        };
        $waste = Schema::hasColumn('production_job_materials', 'waste_quantity');
        $rows = [];
        $totals = ['revenue' => 0, 'material' => 0, 'waste' => 0, 'stage' => 0, 'labour' => 0, 'hours' => 0, 'profit' => 0, 'real' => 0];
        foreach ($jobs as $job) {
            $labour = 0.0;
            $minutes = 0;
            foreach ($sessions->get($job->id) ?: [] as $s) {
                $m = max(0, (strtotime($s->ended_at) - strtotime($s->started_at)) / 60);
                if ($m > 12 * 60) {
                    continue; // forgotten timer
                }
                $minutes += $m;
                $labour += $m / 60 * $rate($s->user_id, $s->started_at);
            }
            $row = $costs->buildJobCostRow($job);
            $wasteCost = $waste ? (float) $job->materials->sum(fn ($m) => (float) $m->waste_quantity * (float) $m->unit_price) : 0.0;
            $real = $row['revenue'] - $row['material_cost'] - $row['stage_cost'] - $labour;
            $rows[] = [
                'job' => $job, 'revenue' => $row['revenue'], 'material' => $row['material_cost'], 'waste' => round($wasteCost, 2), 'stage' => $row['stage_cost'],
                'hours' => round($minutes / 60, 1), 'labour' => round($labour, 2), 'profit' => $row['profit'], 'real' => round($real, 2),
                'margin' => $row['revenue'] > 0 ? (int) round(100 * $real / $row['revenue']) : null,
            ];
            foreach (['revenue', 'material', 'waste', 'stage', 'labour', 'hours', 'profit', 'real'] as $k) {
                $totals[$k] += end($rows)[$k];
            }
        }
        usort($rows, fn ($a, $b) => $a['real'] <=> $b['real']);

        return ['rows' => $rows, 'totals' => $totals];
    }

    /** Material used and spoilt per material between two dates. */
    public function waste(string $from, string $to): array
    {
        if (! Schema::hasColumn('production_job_materials', 'waste_quantity')) {
            return [];
        }

        return DB::table('production_job_materials as u')->join('inventory_materials as m', 'm.id', '=', 'u.material_id')
            ->whereBetween('u.created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('m.name, SUM(u.quantity) AS used, SUM(u.waste_quantity) AS waste, SUM(u.waste_quantity * u.unit_price) AS cost')
            ->groupBy('m.id', 'm.name')->orderByDesc('cost')->get()->all();
    }
}
