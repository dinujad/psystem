<?php

namespace App\Utils;

use App\InventoryPurchasePayment;
use App\IssuedCheque;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One list of every cheque we issued: purchase cheques and cheques added on their own.
 * The dashboard and the Purchase cheques page both read from here, so they always agree.
 *
 * Filters: overdue, due_soon (today + 7 days), upcoming, all (every pending one),
 *          cleared (paid), returned (returned / cancelled).
 */
class ChequeRegister
{
    public static function rows(int $businessId, string $filter, string $search = '', ?int $limit = null): Collection
    {
        $descending = in_array($filter, ['cleared', 'returned'], true);
        $sources = [
            'inventory_purchase_payments.cheque_date' => self::purchaseQuery($businessId, $filter, $search),
            'issued_cheques.cheque_date' => self::issuedQuery($businessId, $filter, $search),
        ];

        $rows = collect();
        foreach ($sources as $dateColumn => $query) {
            if (! $query) {
                continue;
            }
            $query->orderBy($dateColumn, $descending ? 'desc' : 'asc');
            if ($limit) {
                $query->limit($limit);
            }
            foreach ($query->get() as $cheque) {
                $rows->push(self::present($cheque));
            }
        }

        $rows = $rows->sortBy(function ($row) {
            return $row->cheque_date ? $row->cheque_date->format('Y-m-d') : '';
        }, SORT_REGULAR, $descending)->values();

        return $limit ? $rows->take($limit) : $rows;
    }

    public static function count(int $businessId, string $filter): int
    {
        $purchase = self::purchaseQuery($businessId, $filter);
        $issued = self::issuedQuery($businessId, $filter);

        return ($purchase ? $purchase->count() : 0) + ($issued ? $issued->count() : 0);
    }

    /** True when this cheque number from this bank account is already recorded. */
    public static function exists(int $businessId, string $chequeNumber, int $accountId): bool
    {
        $purchase = InventoryPurchasePayment::query()
            ->where('method', 'cheque')
            ->where('cheque_number', $chequeNumber)
            ->where(function ($q) use ($accountId) {
                $q->where('account_id', $accountId)->orWhereNull('account_id');
            })
            ->whereHas('purchase', function ($q) use ($businessId) {
                $q->where('business_id', $businessId);
            })
            ->exists();

        return $purchase || IssuedCheque::where('business_id', $businessId)
            ->where('cheque_number', $chequeNumber)
            ->where('account_id', $accountId)
            ->where('status', '!=', IssuedCheque::VOID)
            ->exists();
    }

    private static function purchaseQuery(int $businessId, string $filter, string $search = '')
    {
        if (
            ! Schema::hasTable('inventory_purchase_payments')
            || ! Schema::hasColumn('inventory_purchase_payments', 'cheque_date')
            || ! Schema::hasColumn('inventory_purchase_payments', 'cheque_cleared_at')
        ) {
            return null;
        }

        $query = InventoryPurchasePayment::query()
            ->join('inventory_purchases', 'inventory_purchases.id', '=', 'inventory_purchase_payments.inventory_purchase_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'inventory_purchases.contact_id')
            ->where('inventory_purchases.business_id', $businessId)
            ->where('inventory_purchase_payments.method', 'cheque')
            ->select([
                'inventory_purchase_payments.*',
                'inventory_purchases.ref_no',
                DB::raw("COALESCE(contacts.supplier_business_name, contacts.name, '—') as supplier_name"),
            ]);

        if ($filter === 'cleared') {
            // Includes old cheques saved without a cheque date, so they can be reopened too.
            $query->whereNotNull('inventory_purchase_payments.cheque_cleared_at');
        } elseif ($filter === 'returned') {
            if (! InventoryPurchasePayment::tracksReturns()) {
                return null;
            }
            $query->whereNotNull('inventory_purchase_payments.cheque_cancelled_at');
        } else {
            $query->pendingCheques();
            self::applyHorizon($query, 'inventory_purchase_payments.cheque_date', $filter);
        }

        return self::applySearch($query, $search, [
            'inventory_purchase_payments.cheque_number', 'inventory_purchases.ref_no',
            'contacts.name', 'contacts.supplier_business_name',
        ]);
    }

    private static function issuedQuery(int $businessId, string $filter, string $search = '')
    {
        if (! Schema::hasTable('issued_cheques')) {
            return null;
        }

        $query = IssuedCheque::where('business_id', $businessId);

        if ($filter === 'cleared') {
            $query->whereIn('status', [IssuedCheque::CLEARED, IssuedCheque::SETTLED]);
        } elseif ($filter === 'returned') {
            $query->whereIn('status', [IssuedCheque::RETURNED, IssuedCheque::VOID]);
        } else {
            $query->where('status', IssuedCheque::PENDING);
            self::applyHorizon($query, 'cheque_date', $filter);
        }

        return self::applySearch($query, $search, ['cheque_number', 'payee', 'note']);
    }

    private static function applyHorizon($query, string $column, string $filter): void
    {
        $today = now()->toDateString();
        $soon = now()->addDays(7)->toDateString();

        if ($filter === 'overdue') {
            $query->whereDate($column, '<', $today);
        } elseif ($filter === 'due_soon') {
            $query->whereDate($column, '>=', $today)->whereDate($column, '<=', $soon);
        } elseif ($filter === 'upcoming') {
            $query->whereDate($column, '>', $soon);
        }
    }

    private static function applySearch($query, string $search, array $columns)
    {
        if ($search === '') {
            return $query;
        }

        return $query->where(function ($q) use ($search, $columns) {
            foreach ($columns as $column) {
                $q->orWhere($column, 'like', '%'.$search.'%');
            }
        });
    }

    /** Same shape for both kinds of cheque. */
    private static function present($cheque): object
    {
        return $cheque instanceof InventoryPurchasePayment
            ? self::presentPurchaseCheque($cheque)
            : self::presentIssuedCheque($cheque);
    }

    private static function presentPurchaseCheque(InventoryPurchasePayment $cheque): object
    {
        if ($cheque->isChequePending()) {
            $state = 'pending';
            $detail = '';
            [$badge, $label] = self::pendingBadge($cheque->cheque_date);
        } elseif ($cheque->isChequeCancelled()) {
            $state = 'returned';
            $detail = self::joinDetail($cheque->cheque_cancelled_at, $cheque->cheque_return_reason);
            [$badge, $label] = ['overdue', 'Returned'];
        } else {
            $state = 'cleared';
            $detail = self::joinDetail($cheque->cheque_cleared_at, $cheque->wasAutoCleared() ? 'closed by system' : null);
            [$badge, $label] = ['paid', 'Paid'];
        }

        return (object) [
            'id' => $cheque->id,
            'purchase_id' => $cheque->inventory_purchase_id,
            'state' => $state,
            'badge' => $badge,
            'label' => $label,
            'detail' => $detail,
            'cheque_number' => $cheque->cheque_number,
            'cheque_date' => $cheque->cheque_date,
            'issued_on' => $cheque->paid_on,
            'amount' => (float) $cheque->amount,
            'ref_no' => $cheque->ref_no,
            'supplier_name' => $cheque->supplier_name,
            'url' => route('inventory.purchases.show', $cheque->inventory_purchase_id),
        ];
    }

    private static function presentIssuedCheque(IssuedCheque $cheque): object
    {
        $detail = '';
        $page = 'all';
        switch ($cheque->status) {
            case IssuedCheque::CLEARED:
                [$badge, $label] = ['paid', 'Paid'];
                $detail = self::joinDetail($cheque->settled_on);
                $page = 'cleared';
                break;
            case IssuedCheque::SETTLED:
                [$badge, $label] = ['paid', 'Paid by '.($cheque->settle_method === 'bank' ? 'transfer' : $cheque->settle_method)];
                $detail = self::joinDetail($cheque->settled_on, $cheque->settle_reference);
                $page = 'cleared';
                break;
            case IssuedCheque::RETURNED:
                [$badge, $label] = ['overdue', 'Returned, still owed'];
                $detail = self::joinDetail($cheque->returned_on, $cheque->return_reason);
                $page = 'returned';
                break;
            case IssuedCheque::VOID:
                [$badge, $label] = ['upcoming', 'Cancelled'];
                $detail = self::joinDetail($cheque->returned_on, $cheque->return_reason);
                $page = 'returned';
                break;
            default:
                [$badge, $label] = self::pendingBadge($cheque->cheque_date);
        }

        return (object) [
            'id' => $cheque->id,
            'purchase_id' => null,
            'state' => $cheque->status,
            'badge' => $badge,
            'label' => $label,
            'detail' => $detail,
            'cheque_number' => $cheque->cheque_number,
            'cheque_date' => $cheque->cheque_date,
            'issued_on' => $cheque->issue_date,
            'amount' => (float) $cheque->amount,
            'ref_no' => $cheque->note ?: 'No purchase',
            'supplier_name' => $cheque->payee,
            'url' => route('inventory.purchases.due_cheques', ['filter' => $page, 'q' => $cheque->cheque_number]),
        ];
    }

    private static function joinDetail($date, ?string $text = null): string
    {
        return implode(' · ', array_filter([$date ? $date->format('d M Y') : null, $text]));
    }

    private static function pendingBadge($chequeDate): array
    {
        if (! $chequeDate) {
            return ['upcoming', 'No date'];
        }
        $day = $chequeDate->toDateString();
        if ($day < now()->toDateString()) {
            return ['overdue', 'Overdue'];
        }

        return $day <= now()->addDays(7)->toDateString() ? ['due_soon', 'Due soon'] : ['upcoming', 'Later'];
    }
}
