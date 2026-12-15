<?php

namespace App\Services;

use App\Account;
use App\BusinessLocation;
use App\TransactionPayment;
use App\Utils\ModuleUtil;
use App\Utils\TransactionUtil;
use DB;

/**
 * Which bank / cash account an expense or purchase is paid from.
 *
 * Choosing the account is what makes the money leave it: the payment listener
 * debits the payment's account_id, and the accounting journal credits the same one.
 */
class PaidFrom
{
    /** Transactions that must say where the money came from. */
    public const TYPES = ['expense', 'expense_refund', 'purchase'];

    /** What label() and methodLabel() need from payment_lines. */
    public const COLUMNS = 'payment_lines:id,transaction_id,parent_id,method,amount,account_id';

    private $moduleUtil;

    private $util;

    private $names = [];

    private $methods = [];

    private $parents = [];

    public function __construct(ModuleUtil $moduleUtil, TransactionUtil $util)
    {
        $this->moduleUtil = $moduleUtil;
        $this->util = $util;
    }

    public function enabled(): bool
    {
        return (bool) $this->moduleUtil->isModuleEnabled('account');
    }

    /** Open accounts this user may pay from: id => name. */
    public function selectable(int $businessId): array
    {
        return $this->enabled() ? Account::forDropdown($businessId, false) : [];
    }

    /**
     * The account a payment must be debited from.
     *
     * @param  int|null  $current  account already saved on the payment being edited
     * @return array [account id or null, error message or null]
     */
    public function resolve(int $businessId, $locationId, ?string $method, $accountId, ?int $current = null): array
    {
        if ($method === 'advance' || ! $this->enabled()) {
            return [$accountId ? (int) $accountId : null, null];
        }

        $method = $method === 'bank' ? 'bank_transfer' : $method; // raw material purchases call it "bank"
        $accounts = $this->selectable($businessId);

        if (! empty($accountId)) {
            $accountId = (int) $accountId;
            $allowed = isset($accounts[$accountId]) || ($current && $accountId === $current);

            return $allowed ? [$accountId, null] : [null, __('expense.paid_from_not_allowed')];
        }

        $default = $this->defaultFor($businessId, $locationId, $method);
        if ($default && isset($accounts[$default])) {
            return [$default, null];
        }

        // Nothing this user could choose: do not block the entry.
        return [null, empty($accounts) ? null : __('expense.paid_from_required')];
    }

    /**
     * Fill in the account of every payment sent with a new expense or purchase.
     *
     * @return array [payments, error message or null]
     */
    public function resolveAll(int $businessId, $locationId, array $payments): array
    {
        foreach ($payments as $i => $payment) {
            if ($this->util->num_uf($payment['amount'] ?? 0) == 0) {
                continue;
            }

            [$accountId, $error] = $this->resolve($businessId, $locationId, $payment['method'] ?? null, $payment['account_id'] ?? null);
            if ($error) {
                return [$payments, $error];
            }
            $payments[$i]['account_id'] = $accountId;
        }

        return [$payments, null];
    }

    /** Account set for this payment method in Business Locations. */
    private function defaultFor(int $businessId, $locationId, ?string $method): ?int
    {
        $defaults = $this->defaults($businessId, $locationId);

        return ! empty($defaults[$method]['account']) ? (int) $defaults[$method]['account'] : null;
    }

    /** Payment method => ['account' => id], as set in Business Locations. */
    public function defaults(int $businessId, $locationId): array
    {
        $json = $locationId
            ? BusinessLocation::where('business_id', $businessId)->where('id', $locationId)->value('default_payment_accounts')
            : null;

        return json_decode((string) $json, true) ?: [];
    }

    /** Names and balances for the note on the payment form. Balances only for users who may see accounts. */
    public function forForm(int $businessId): array
    {
        $names = $this->selectable($businessId);
        if (empty($names)) {
            return [];
        }

        $seeBalance = auth()->user()->can('account.access');
        $balances = ! $seeBalance ? [] : DB::table('account_transactions')
            ->whereIn('account_id', array_keys($names))
            ->whereNull('deleted_at')
            ->groupBy('account_id')
            ->selectRaw("account_id, SUM(IF(type = 'credit', amount, -1 * amount)) as balance")
            ->pluck('balance', 'account_id')
            ->all();

        $out = [];
        foreach ($names as $id => $name) {
            $out[$id] = [
                'name' => $name,
                'balance' => $seeBalance ? round((float) ($balances[$id] ?? 0), 4) : null,
            ];
        }

        return $out;
    }

    /** "Commercial Bank", or "Commercial Bank (5,000.00), Cash Drawer (2,000.00)" when split. */
    public function label($payments, int $businessId): string
    {
        $totals = [];
        foreach ($payments as $payment) {
            $accountId = $payment->account_id ?: $this->parentAccount($payment->parent_id ?? null);
            if ($payment->method === 'advance') {
                $name = __('lang_v1.advance');
            } elseif ($accountId) {
                $name = $this->accountNames($businessId)[$accountId] ?? '#'.$accountId;
            } else {
                $name = $this->enabled() ? __('expense.paid_from_not_set') : '';
            }
            $totals[$name] = ($totals[$name] ?? 0) + (float) $payment->amount;
        }

        return $this->join($totals);
    }

    /** "Bank Transfer", or "Cash (2,000.00), Bank Transfer (5,000.00)" when split. */
    public function methodLabel($payments, int $businessId): string
    {
        if (! isset($this->methods[$businessId])) {
            $this->methods[$businessId] = $this->util->payment_types(null, true, $businessId);
        }

        $totals = [];
        foreach ($payments as $payment) {
            $name = $this->methods[$businessId][$payment->method] ?? (string) $payment->method;
            $totals[$name] = ($totals[$name] ?? 0) + (float) $payment->amount;
        }

        return $this->join($totals);
    }

    /** Keep only transactions with a payment from this account ('not_set' = no account) and / or by this method. */
    public function filter($query, $paidFrom, $method)
    {
        if (empty($paidFrom) && empty($method)) {
            return $query;
        }

        return $query->whereExists(function ($query) use ($paidFrom, $method) {
            $query->select(DB::raw(1))
                ->from('transaction_payments as tpf')
                ->leftJoin('transaction_payments as tpp', 'tpp.id', '=', 'tpf.parent_id')
                ->whereColumn('tpf.transaction_id', 'transactions.id');
            if ($paidFrom == 'not_set') {
                $query->whereRaw('COALESCE(tpf.account_id, tpp.account_id) IS NULL')->where('tpf.method', '!=', 'advance');
            } elseif (! empty($paidFrom)) {
                $query->whereRaw('COALESCE(tpf.account_id, tpp.account_id) = ?', [$paidFrom]);
            }
            if (! empty($method)) {
                $query->where('tpf.method', $method);
            }
        });
    }

    /** Accounts to filter a list by, closed ones too. */
    public function filterOptions(int $businessId): array
    {
        return $this->enabled()
            ? Account::forDropdown($businessId, false, true) + ['not_set' => __('expense.paid_from_not_set')]
            : [];
    }

    /** One payment split over several bills: only the parent row has the account. */
    private function parentAccount($parentId): ?int
    {
        if (! $parentId) {
            return null;
        }
        if (! array_key_exists($parentId, $this->parents)) {
            $this->parents[$parentId] = TransactionPayment::where('id', $parentId)->value('account_id');
        }

        return $this->parents[$parentId] ? (int) $this->parents[$parentId] : null;
    }

    private function join(array $totals): string
    {
        if (count($totals) < 2) {
            return (string) (array_key_first($totals) ?? '');
        }

        $parts = [];
        foreach ($totals as $name => $amount) {
            $parts[] = trim($name.' ('.$this->util->num_f($amount).')');
        }

        return implode(', ', $parts);
    }

    /** Closed and deleted accounts too, so that old expenses keep their account name. */
    private function accountNames(int $businessId): array
    {
        if (! isset($this->names[$businessId])) {
            $this->names[$businessId] = Account::withTrashed()->where('business_id', $businessId)->pluck('name', 'id')->all();
        }

        return $this->names[$businessId];
    }
}
