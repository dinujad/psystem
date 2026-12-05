<?php

namespace Modules\Accounting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Services\LedgerRepairService;

class RepairLedger extends Command
{
    protected $signature = 'accounting:repair-ledger {business_id? : Only this business} {--check : Only show the health check}';

    protected $description = 'Check the accounting ledger and re-post one-sided opening balances, sales, purchases, expenses and payments as balanced entries.';

    public function handle(LedgerRepairService $repair)
    {
        $ids = $this->argument('business_id')
            ? [(int) $this->argument('business_id')]
            : DB::table('chart_of_accounts')->distinct()->pluck('business_id')->filter()->all();

        foreach ($ids as $businessId) {
            $this->info('Business #'.$businessId);
            $before = $repair->check($businessId);
            $this->table(['Check', 'Value'], collect($before)->map(function ($v, $k) {
                return [$k, is_bool($v) ? ($v ? 'yes' : 'no') : $v];
            })->values()->all());

            if ($this->option('check')) {
                continue;
            }

            $result = $repair->repair($businessId, function ($count) {
                $this->line('  re-posted '.$count.' transactions...');
            });
            $this->line('Repair: '.json_encode($result));

            $after = $repair->check($businessId);
            $this->line('Difference after repair: '.$after['difference'].' (unbalanced journals: '.$after['unbalanced_count'].')');
        }

        return 0;
    }
}
