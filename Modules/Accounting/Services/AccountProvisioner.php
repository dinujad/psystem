<?php

namespace Modules\Accounting\Services;

use App\Account;
use Modules\Accounting\Entities\AccountDetailType;
use Modules\Accounting\Entities\AccountSubtype;
use Modules\Accounting\Entities\ChartOfAccount;

/**
 * Finds or creates the chart-of-accounts entries the system itself posts to
 * (receivables, payables, cash, opening balance equity, suspense, ...).
 *
 * Accounts are matched by business + type + name (case-insensitive), so an
 * account the business already created with the same name is reused.
 */
class AccountProvisioner
{
    public const ACCOUNTS_RECEIVABLE = 'Accounts Receivable';
    public const ACCOUNTS_PAYABLE = 'Accounts Payable';
    public const CHEQUES_PAYABLE = 'Cheques Payable';
    public const CASH_ON_HAND = 'Cash on Hand';
    public const OPENING_BALANCE_EQUITY = 'Opening Balance Equity';
    public const SUSPENSE = 'Suspense (needs review)';
    public const RECONCILIATION_DIFFERENCES = 'Reconciliation Differences';

    /** name => [type, subtype name, detail type name, notes] */
    private const SYSTEM_ACCOUNTS = [
        self::ACCOUNTS_RECEIVABLE => ['asset', 'Accounts Receivable(A/R)', 'Accounts Receivable(A/R)', 'Money customers owe for sales. Posted automatically from sales and customer payments.'],
        self::ACCOUNTS_PAYABLE => ['liability', 'Accounts Payable (A/P)', 'Accounts Payable (A/P)', 'Money owed to suppliers. Posted automatically from purchases, expenses and their payments.'],
        self::CHEQUES_PAYABLE => ['liability', 'Current Liabilities', 'Other current liabilities', 'Cheques given to others that the bank has not paid yet. Posted automatically from Purchase cheques.'],
        self::CASH_ON_HAND => ['asset', 'Cash and Cash Equivalents (CCE)', 'Cash on hand', 'Used for payments whose payment account is not linked to a chart account.'],
        self::OPENING_BALANCE_EQUITY => ['equity', "Owner's Equity", 'Opening balance equity', 'Offset for balances that existed before they were entered in the system.'],
        self::SUSPENSE => ['liability', 'Current Liabilities', 'Other current liabilities', 'Holds the difference of old one-sided journal entries. Review each line and move it to the right account.'],
        self::RECONCILIATION_DIFFERENCES => ['expense', 'Other Expense', 'Other Miscellaneous Expense', 'Differences found when reconciling an account with its statement.'],
    ];

    private const GL_BASE = [
        'asset' => 1900,
        'liability' => 2900,
        'equity' => 3900,
        'income' => 4900,
        'expense' => 6900,
    ];

    /** Per-request cache: "business|name" => account */
    private $cache = [];

    public function system(int $businessId, int $currencyId, string $name): ChartOfAccount
    {
        if (! isset(self::SYSTEM_ACCOUNTS[$name])) {
            throw new \InvalidArgumentException('Unknown system account '.$name);
        }

        $key = $businessId.'|'.$name;
        if (isset($this->cache[$key]) && $this->cache[$key]->exists) {
            return $this->cache[$key];
        }

        [$type, $subtype, $detail, $notes] = self::SYSTEM_ACCOUNTS[$name];

        return $this->cache[$key] = $this->findOrCreate($businessId, $currencyId, $name, $type, $subtype, $detail, null, $notes);
    }

    /**
     * Chart account for a payment account (bank / cash). Uses the linked account, then one
     * with the same name, and otherwise creates a linked one so the bank always moves.
     */
    public function forPaymentAccount(int $businessId, int $currencyId, ?int $paymentAccountId): ChartOfAccount
    {
        $account = $paymentAccountId
            ? Account::where('business_id', $businessId)->where('id', $paymentAccountId)->first()
            : null;
        if (! $account) {
            return $this->system($businessId, $currencyId, self::CASH_ON_HAND);
        }

        $linked = ChartOfAccount::where('business_id', $businessId)
            ->where('account_type', 'asset')
            ->where('payment_account_id', $account->id)
            ->orderByDesc('active')
            ->first();
        if ($linked) {
            return $linked;
        }

        $chart = $this->findOrCreate($businessId, $currencyId, $account->name, 'asset',
            'Cash and Cash Equivalents (CCE)', 'Bank', null, 'Linked to the payment account with the same name.');
        if (empty($chart->payment_account_id)) {
            $chart->payment_account_id = $account->id;
            $chart->save();
        }

        return $chart;
    }

    public function findOrCreate(int $businessId, int $currencyId, string $name, string $type,
        string $subtypeName, string $detailName, ?int $parentId, string $notes): ChartOfAccount
    {
        $existing = ChartOfAccount::where('business_id', $businessId)
            ->where('account_type', $type)
            ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower(trim($name))])
            ->orderBy('id')
            ->first();

        if ($existing) {
            if (! $existing->active) {
                $existing->active = 1;
                $existing->save();
            }

            return $existing;
        }

        return $this->create($businessId, $currencyId, $name, $type, $subtypeName, $detailName, $parentId, $notes);
    }

    public function create(int $businessId, int $currencyId, string $name, string $type,
        string $subtypeName, string $detailName, ?int $parentId, string $notes): ChartOfAccount
    {
        $subtypeId = $this->subtypeId($businessId, $type, $subtypeName);

        $account = new ChartOfAccount();
        $account->business_id = $businessId;
        $account->name = $name;
        $account->parent_id = $parentId;
        $account->gl_code = $this->nextGlCode($businessId, $type);
        $account->account_type = $type;
        $account->allow_manual = 1;
        $account->active = 1;
        $account->notes = $notes;
        $account->opening_balance = 0;
        $account->currency_id = $currencyId;
        $account->payment_type_id = 1;
        $account->account_subtype_id = $subtypeId;
        $account->detail_type_id = $this->detailTypeId($businessId, $subtypeId, $detailName);
        $account->save();

        return $account;
    }

    private function subtypeId(int $businessId, string $type, string $name): ?int
    {
        $base = AccountSubtype::where('account_type', $type)
            ->whereIn('business_id', [0, $businessId]);

        $match = (clone $base)->where('name', $name)->orderBy('business_id')->first()
            ?: $base->orderBy('business_id')->orderBy('id')->first();

        return $match ? (int) $match->id : null;
    }

    private function detailTypeId(int $businessId, ?int $subtypeId, string $name): ?int
    {
        $base = AccountDetailType::whereIn('business_id', [0, $businessId]);

        $match = (clone $base)->where('name', $name)->orderBy('business_id')->first();
        if (! $match && $subtypeId) {
            $match = (clone $base)->where('account_subtype_id', $subtypeId)->orderBy('id')->first();
        }

        return $match ? (int) $match->id : null;
    }

    /** Next free GL code for this type within the business. */
    public function nextGlCode(int $businessId, string $type): int
    {
        $code = self::GL_BASE[$type] ?? 9000;

        while (ChartOfAccount::where('business_id', $businessId)->where('gl_code', $code)->exists()) {
            $code++;
        }

        return $code;
    }
}
