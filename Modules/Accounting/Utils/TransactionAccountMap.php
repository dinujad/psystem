<?php

namespace Modules\Accounting\Utils;

use App\Transaction;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\ChartOfAccount;

class TransactionAccountMap
{
    public function categoryFromMapping(string $mappingFor): ?string
    {
        if (in_array($mappingFor, ['invoice', 'payment', 'sale'], true)) {
            return 'sale';
        }
        if (in_array($mappingFor, ['purchase_payment', 'purchase'], true)) {
            return 'purchase';
        }
        if ($mappingFor === 'purchase_order') {
            return 'purchase_order';
        }
        if (in_array($mappingFor, ['expense', 'expense_refund'], true)) {
            return 'expense';
        }

        return null;
    }

    public function categoryFromType(?string $type): ?string
    {
        if (in_array($type, ['sell', 'sell_return'], true)) {
            return 'sale';
        }
        if (in_array($type, ['expense', 'expense_refund'], true)) {
            return 'expense';
        }
        if (in_array($type, ['purchase', 'purchase_return'], true)) {
            return 'purchase';
        }
        if ($type === 'purchase_order') {
            return 'purchase_order';
        }

        return null;
    }

    public function remember(int $businessId, string $category, string $mapType, int $accountId): void
    {
        $row = DB::table('business')->where('id', $businessId)->first();
        $settings = [];
        if ($row && ! empty($row->accounting_settings)) {
            $decoded = json_decode($row->accounting_settings, true);
            $settings = is_array($decoded) ? $decoded : [];
        }

        $settings['transaction_map'][$category] = [
            'chart_of_account_id' => $accountId,
            'map_type' => $mapType,
        ];

        DB::table('business')->where('id', $businessId)->update([
            'accounting_settings' => json_encode($settings),
        ]);
    }

    /**
     * Post a new or changed transaction. Posting happens after the request through
     * the PostingQueue (model events normally queue it already).
     */
    public function mapNew($transaction): void
    {
        if (! empty($transaction->id)) {
            app(\Modules\Accounting\Services\Posting\PostingQueue::class)->transaction($transaction->id);
        }
    }

    /** Post every not-yet-posted transaction of a category now; returns how many were posted. */
    public function mapUnmapped(int $businessId, string $category, string $mapType, int $accountId, ?string $notes): int
    {
        $engine = app(\Modules\Accounting\Services\Posting\AutoPostingService::class);
        $count = 0;

        $this->unmappedQuery($businessId, $category)
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($engine, &$count) {
                foreach ($rows as $row) {
                    try {
                        $engine->syncTransaction((int) $row->id);
                        if (! empty(Transaction::where('id', $row->id)->value('journal_entry_id'))) {
                            $count++;
                        }
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }

    public function linkedAccount(int $businessId, string $category): array
    {
        $default = $this->defaultFor($businessId, $category);
        if (empty($default['chart_of_account_id'])) {
            return ['id' => null, 'name' => null];
        }

        return [
            'id' => (int) $default['chart_of_account_id'],
            'name' => ChartOfAccount::where('id', $default['chart_of_account_id'])->value('name'),
        ];
    }

    public function mappingCell($row): string
    {
        $id = (int) ($row->id ?? 0);
        if ($id < 1) {
            return '';
        }

        if (empty($row->journal_entry_id)) {
            return '<button type="button" class="btn btn-xs btn-success" onclick="setTransactionId('.$id.')" data-toggle="modal" data-target="#mapTransactionsModal">MAP <span class="fas fa-share"></span></button>';
        }

        $action = url('accounting/transactions/unmap/'.$id);

        return '<span class="label label-success">'.e(trans('accounting::general.has_been_mapped')).'</span>'
            .' <form method="POST" action="'.e($action).'" style="display:inline-block;margin-left:4px;" onsubmit="return confirm(\'Reverse this mapping?\');">'
            .'<input type="hidden" name="_token" value="'.e(csrf_token()).'">'
            .'<button type="submit" class="btn btn-xs btn-warning">Reverse</button>'
            .'</form>';
    }

    public function forget(int $businessId, string $category): void
    {
        $row = DB::table('business')->where('id', $businessId)->first();
        $settings = [];
        if ($row && ! empty($row->accounting_settings)) {
            $decoded = json_decode($row->accounting_settings, true);
            $settings = is_array($decoded) ? $decoded : [];
        }

        if (isset($settings['transaction_map'][$category])) {
            unset($settings['transaction_map'][$category]);
            DB::table('business')->where('id', $businessId)->update([
                'accounting_settings' => json_encode($settings),
            ]);
        }
    }

    /** Remove the automatic journal lines of one transaction (and its payments). */
    public function unmapOne($transaction): bool
    {
        $id = $transaction instanceof Transaction ? $transaction->id : ($transaction->id ?? $transaction);
        $row = Transaction::find($id);
        if (empty($row) || empty($row->journal_entry_id)) {
            return false;
        }

        app(\Modules\Accounting\Services\Posting\AutoPostingService::class)->removeTransaction((int) $row->id);

        return true;
    }

    public function unmapCategory(int $businessId, string $category): int
    {
        $count = 0;
        $this->mappedQuery($businessId, $category)
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$count) {
                foreach ($rows as $row) {
                    if ($this->unmapOne($row)) {
                        $count++;
                    }
                }
            });

        $this->forget($businessId, $category);

        return $count;
    }

    /**
     * Post one transaction to a chosen account (the account is kept for it on later edits).
     * $mapType is ignored: the debit/credit side follows the transaction type.
     */
    public function mapOne($transaction, int $accountId, string $mapType, ?string $notes, string $category): void
    {
        $id = $transaction instanceof Transaction ? $transaction->id : ($transaction->id ?? null);
        if (empty($id) || $category === 'purchase_order') {
            return;
        }

        $account = ChartOfAccount::find($accountId);
        $row = Transaction::find($id);
        if (empty($account) || empty($row) || (int) $account->business_id !== (int) $row->business_id) {
            return;
        }

        app(\Modules\Accounting\Services\Posting\AutoPostingService::class)->syncTransaction((int) $id, $accountId);
    }

    public function defaultFor(int $businessId, string $category): ?array
    {
        $raw = DB::table('business')->where('id', $businessId)->value('accounting_settings');
        $settings = json_decode($raw ?? '', true);
        if (! is_array($settings) || empty($settings['transaction_map'][$category]['chart_of_account_id'])) {
            return null;
        }

        return $settings['transaction_map'][$category];
    }

    public function mapRefund($sellReturn): void
    {
        if (! empty($sellReturn->id)) {
            app(\Modules\Accounting\Services\Posting\PostingQueue::class)->transaction($sellReturn->id);
        }
    }

    public function unmapRefund($sellReturn): void
    {
        if (! empty($sellReturn->id)) {
            app(\Modules\Accounting\Services\Posting\PostingQueue::class)->transaction($sellReturn->id);
        }
    }

    private function unmappedQuery(int $businessId, string $category)
    {
        return $this->typedQuery($businessId, $category)->whereNull('journal_entry_id');
    }

    private function mappedQuery(int $businessId, string $category)
    {
        return $this->typedQuery($businessId, $category)->whereNotNull('journal_entry_id');
    }

    private function typedQuery(int $businessId, string $category)
    {
        $query = Transaction::where('business_id', $businessId)
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhereNotIn('status', ['draft', 'quotation']);
            });

        if ($category === 'sale') {
            $query->whereIn('type', ['sell', 'sell_return']);
        } elseif ($category === 'expense') {
            $query->whereIn('type', ['expense', 'expense_refund']);
        } elseif ($category === 'purchase') {
            $query->whereIn('type', ['purchase', 'purchase_return']);
        } else {
            // Purchase orders (and unknown categories) are never posted.
            $query->whereRaw('1 = 0');
        }

        return $query;
    }
}
