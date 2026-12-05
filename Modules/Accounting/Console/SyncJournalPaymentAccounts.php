<?php

namespace Modules\Accounting\Console;

use Illuminate\Console\Command;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Services\JournalPaymentAccountSync;

class SyncJournalPaymentAccounts extends Command
{
    protected $signature = 'accounting:sync-journal-payment-accounts
                            {--dry-run : Show what would sync without writing}
                            {--business_id= : Limit to one business id}';

    protected $description = 'Backfill Payment Account ledger rows from matching manual journal entry lines';

    public function handle(JournalPaymentAccountSync $sync): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $businessId = $this->option('business_id');

        $query = JournalEntry::query()
            ->with('chart_of_account')
            ->whereIn('transaction_type', \Modules\Accounting\Services\JournalPaymentAccountSync::SYNCABLE_TYPES)
            ->orderBy('id');

        if (! empty($businessId)) {
            $query->whereHas('chart_of_account', function ($q) use ($businessId) {
                $q->where('business_id', $businessId);
            });
        }

        $total = (clone $query)->count();
        $this->info(($dryRun ? '[DRY-RUN] ' : '')."Scanning {$total} manual journal lines...");

        $synced = 0;
        $skipped = 0;
        $errors = 0;

        $query->chunkById(200, function ($entries) use ($sync, $dryRun, &$synced, &$skipped, &$errors) {
            $result = $sync->syncMany($entries, $dryRun);
            $synced += $result['synced'];
            $skipped += $result['skipped'];
            $errors += $result['errors'];
        });

        $this->table(
            ['Synced', 'Skipped', 'Errors'],
            [[$synced, $skipped, $errors]]
        );

        if ($dryRun) {
            $this->comment('Dry-run only — no account_transactions were written.');
        }

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
