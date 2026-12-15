<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Contact;
use App\InventoryCategory;
use App\InventoryMaterial;
use App\InventoryPurchase;
use App\InventoryPurchaseLine;
use App\InventoryPurchasePayment;
use App\InventoryUnit;
use App\Services\PaidFrom;
use App\TaxRate;
use App\Utils\ChequeRegister;
use App\Utils\ModuleUtil;
use App\Utils\RawMaterialAccounting;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Services\AccountProvisioner;
use Modules\Accounting\Services\Cheques\ChequePoster;
use Modules\Accounting\Services\LedgerService;
use Yajra\DataTables\Facades\DataTables;

class InventoryPurchaseController extends Controller
{
    private function checkAccess(): void
    {
        if (
            auth()->user()->can('purchase.create')
            || auth()->user()->can('purchase.view')
            || auth()->user()->can('send_notifications')
            || auth()->user()->can('production.access')
            || $this->hasAccountingAccess()
        ) {
            return;
        }

        abort(403, 'Unauthorized.');
    }

    private function hasAccountingAccess(): bool
    {
        $user = auth()->user();

        return $user->can('accounting.map_transactions')
            || $user->can('accounting.manage_accounts')
            || $user->can('accounting.chart_of_accounts.index')
            || $user->can('accounting.journal_entries.index');
    }

    private function canCreate(): bool
    {
        return auth()->user()->can('purchase.create')
            || auth()->user()->can('send_notifications')
            || auth()->user()->can('production.access');
    }

    public function index()
    {
        $this->checkAccess();

        $businessId = request()->session()->get('user.business_id');
        if (! request()->ajax()) {
            try {
                RawMaterialAccounting::backfill((int) $businessId);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if (request()->ajax()) {
            $this->ensurePaymentDetailColumns();
            // Same rules as InventoryPurchase::amountPaid() / amountPendingCheques().
            $sumSql = 'SELECT COALESCE(SUM(amount),0) FROM inventory_purchase_payments WHERE inventory_purchase_id = inventory_purchases.id';
            $paidSql = '('.$sumSql." AND (method != 'cheque' OR cheque_cleared_at IS NOT NULL))";
            $pendingSql = '('.$sumSql." AND method = 'cheque' AND cheque_cleared_at IS NULL AND cheque_cancelled_at IS NULL)";
            $materialsSql = "(SELECT GROUP_CONCAT(im.name ORDER BY im.name SEPARATOR ', ') FROM inventory_purchase_lines ipl INNER JOIN inventory_materials im ON im.id = ipl.material_id WHERE ipl.inventory_purchase_id = inventory_purchases.id)";

            $purchases = InventoryPurchase::query()
                ->leftJoin('contacts', 'contacts.id', '=', 'inventory_purchases.contact_id')
                ->where('inventory_purchases.business_id', $businessId)
                ->select([
                    'inventory_purchases.id',
                    'inventory_purchases.ref_no',
                    'inventory_purchases.purchase_date',
                    'inventory_purchases.status',
                    'inventory_purchases.payment_status',
                    'inventory_purchases.total_amount',
                    DB::raw("COALESCE(contacts.supplier_business_name, contacts.name, '—') as supplier_name"),
                    DB::raw($paidSql.' as amount_paid'),
                    DB::raw($pendingSql.' as amount_pending'),
                    DB::raw($materialsSql.' as material_names'),
                ])
                ->with(['payments' => function ($query) {
                    // A returned cheque paid nothing.
                    $query->whereNull('cheque_cancelled_at');
                }]);

            $paidFrom = app(PaidFrom::class);
            $account = request()->input('paid_from');
            if (! empty($account)) {
                $purchases->whereHas('payments', function ($query) use ($account) {
                    $query->where('method', '!=', 'advance')->whereNull('cheque_cancelled_at');
                    $account === 'not_set' ? $query->whereNull('account_id') : $query->where('account_id', $account);
                });
            }

            if (! empty(request()->supplier_id)) {
                $purchases->where('inventory_purchases.contact_id', request()->supplier_id);
            }
            if (! empty(request()->status)) {
                $purchases->where('inventory_purchases.status', request()->status);
            }
            if (! empty(request()->payment_status)) {
                $purchases->where('inventory_purchases.payment_status', request()->payment_status);
            }
            $startDate = trim((string) request()->start_date);
            $endDate = trim((string) request()->end_date);
            if ($startDate !== '' && $endDate !== '') {
                $purchases->whereDate('inventory_purchases.purchase_date', '>=', $startDate)
                    ->whereDate('inventory_purchases.purchase_date', '<=', $endDate);
            }

            $keyword = request()->input('search.value');
            if ($keyword !== null && $keyword !== '') {
                $like = '%'.$keyword.'%';
                $purchases->where(function ($q) use ($like) {
                    $q->where('inventory_purchases.ref_no', 'like', $like)
                        ->orWhere('contacts.name', 'like', $like)
                        ->orWhere('contacts.supplier_business_name', 'like', $like)
                        ->orWhereRaw('exists (select 1 from inventory_purchase_lines ipl inner join inventory_materials im on im.id = ipl.material_id where ipl.inventory_purchase_id = inventory_purchases.id and im.name like ?)', [$like]);
                });
            }

            return DataTables::of($purchases)
                ->filter(function () {
                }, false)
                ->editColumn('purchase_date', function ($row) {
                    return $row->purchase_date ? \Carbon\Carbon::parse($row->purchase_date)->format('d M Y') : '';
                })
                ->editColumn('material_names', function ($row) {
                    return e($row->material_names ?: '—');
                })
                ->editColumn('status', function ($row) {
                    return '<span class="rmp-badge '.$row->status.'">'.e($row->status).'</span>';
                })
                ->editColumn('payment_status', function ($row) {
                    $label = $row->payment_status ?: 'due';

                    return '<span class="rmp-badge pay-'.$label.'">'.e($label).'</span>';
                })
                ->editColumn('total_amount', function ($row) {
                    return 'Rs. '.number_format((float) $row->total_amount, 2);
                })
                ->addColumn('paid', function ($row) {
                    return 'Rs. '.number_format((float) $row->amount_paid, 2);
                })
                ->addColumn('payment_method', function ($row) use ($paidFrom, $businessId) {
                    return $paidFrom->methodLabel($this->forLabels($row->payments), (int) $businessId);
                })
                ->addColumn('paid_from', function ($row) use ($paidFrom, $businessId) {
                    return $paidFrom->label($this->forLabels($row->payments), (int) $businessId);
                })
                ->removeColumn('payments')
                ->addColumn('due', function ($row) {
                    $due = max(0, (float) $row->total_amount - (float) $row->amount_paid);

                    return 'Rs. '.number_format($due, 2);
                })
                ->addColumn('action', function ($row) {
                    // Pending cheques already cover part of the bill, so they are not payable again.
                    $due = max(0, (float) $row->total_amount - (float) $row->amount_paid - (float) $row->amount_pending);
                    $html = '<a href="'.route('inventory.purchases.show', $row->id).'">View</a>';
                    if ($this->canCreate()) {
                        $html .= ' · <a href="'.route('inventory.purchases.edit', $row->id).'">Edit</a>';
                    }
                    if ($due > 0.009) {
                        $html .= ' · <a href="#" class="rmp-add-pay" data-id="'.$row->id.'" data-ref="'.e($row->ref_no).'" data-due="'.number_format($due, 2, '.', '').'">Add payment</a>';
                    }
                    $html .= ' · <a href="#" class="rmp-view-pay" data-id="'.$row->id.'" data-ref="'.e($row->ref_no).'">Payments</a>';

                    return $html;
                })
                ->rawColumns(['status', 'payment_status', 'action'])
                ->make(true);
        }

        $suppliers = Contact::suppliersDropdown($businessId, false);

        $accounts = app(ModuleUtil::class)->accountsDropdown($businessId, true);

        $accountFilter = app(PaidFrom::class)->filterOptions((int) $businessId);
        $payDefaults = app(PaidFrom::class)->defaults((int) $businessId, $this->firstLocationId($businessId));

        return view('inventory.purchases.index', compact('suppliers', 'accounts', 'accountFilter', 'payDefaults'));
    }

    public function create()
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }

        $businessId = request()->session()->get('user.business_id');
        $suppliers = Contact::suppliersDropdown($businessId, false);
        $categories = InventoryCategory::orderBy('name')->get();
        $units = InventoryUnit::orderBy('name')->get();
        $materials = InventoryMaterial::with('unit')->orderBy('name')->get();
        $materialsJson = $materials->map(function ($m) {
            return [
                'id' => $m->id,
                'name' => $m->name,
                'sku' => $m->sku,
                'unit' => optional($m->unit)->abbreviation ?: '',
                'price' => (float) $m->price_per_unit,
                'stock' => (float) $m->current_stock,
            ];
        })->values();
        $taxes = TaxRate::where('business_id', $businessId)->get();
        $accounts = app(ModuleUtil::class)->accountsDropdown($businessId, true);
        $supplierBalances = Contact::where('business_id', $businessId)
            ->whereIn('type', ['supplier', 'both'])
            ->pluck('balance', 'id');
        $payDefaults = app(PaidFrom::class)->defaults((int) $businessId, $this->firstLocationId($businessId));

        return view('inventory.purchases.create', compact(
            'payDefaults', 'suppliers', 'materials', 'materialsJson', 'categories', 'units', 'taxes', 'accounts', 'supplierBalances'
        ));
    }

    public function storeMaterial(Request $request)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'sku' => ['nullable', 'string', 'max:40', 'unique:inventory_materials,sku'],
            'category_id' => ['nullable', 'integer', 'exists:inventory_categories,id'],
            'unit_id' => ['required', 'integer', 'exists:inventory_units,id'],
            'price_per_unit' => ['required', 'numeric', 'min:0'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $data['reorder_level'] = $data['reorder_level'] ?? 0;
        $data['current_stock'] = 0;
        if (empty($data['sku'])) {
            unset($data['sku']);
        }

        $material = InventoryMaterial::create($data);
        $material->load('unit');

        return response()->json([
            'success' => true,
            'material' => [
                'id' => $material->id,
                'name' => $material->name,
                'sku' => $material->sku,
                'unit' => optional($material->unit)->abbreviation ?: '',
                'price' => (float) $material->price_per_unit,
                'stock' => (float) $material->current_stock,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }

        $this->ensurePurchaseExtraColumns();

        $data = $request->validate([
            'contact_id' => ['nullable', 'integer', 'exists:contacts,id'],
            'purchase_date' => ['required', 'date'],
            'pay_term_number' => ['nullable', 'integer', 'min:0'],
            'pay_term_type' => ['nullable', 'in:days,months'],
            'status' => ['required', 'in:ordered,received'],
            'ref_no' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'paid_on' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'in:cash,card,cheque,bank,advance'],
            'account_id' => ['nullable', 'integer'],
            'cheque_number' => ['nullable', 'string', 'max:60'],
            'cheque_date' => ['nullable', 'date'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'payment_attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'accounting_deposit_to' => ['nullable', 'integer'],
            'accounting_payment_account' => ['nullable', 'integer'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.material_id' => ['required', 'integer', 'exists:inventory_materials,id'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ]);

        $businessId = $request->session()->get('user.business_id');
        $paidNowCheck = round((float) ($data['amount_paid'] ?? 0), 4);
        $paymentMethod = $data['payment_method'] ?? 'cash';
        $paymentFile = null;
        if ($paidNowCheck > 0) {
            $this->assertPaymentDetails(
                $paymentMethod,
                $data['cheque_number'] ?? null,
                $data['reference_no'] ?? null,
                $data['cheque_date'] ?? null
            );
            $data['account_id'] = $this->paidFrom($businessId, $paymentMethod, $data['account_id'] ?? null);
            if ($paymentMethod === 'bank') {
                $paymentFile = $this->storePaymentFile($request);
            }
            if ($paymentMethod === 'advance') {
                if (empty($data['contact_id'])) {
                    throw ValidationException::withMessages([
                        'contact_id' => 'Select a supplier to use advance balance.',
                    ]);
                }
                $balance = (float) (Contact::where('id', $data['contact_id'])->value('balance') ?? 0);
                if ($paidNowCheck > $balance + 0.009) {
                    throw ValidationException::withMessages([
                        'amount_paid' => 'Advance balance is only Rs. '.number_format($balance, 2).'.',
                    ]);
                }
            }
        }

        $linkedAccounts = [
            'deposit_to' => $data['accounting_deposit_to'] ?? null,
            'payment_account' => $data['accounting_payment_account'] ?? null,
        ];

        $purchase = DB::transaction(function () use ($data, $businessId, $paymentMethod, $paymentFile, $linkedAccounts) {
            $subtotal = 0;
            foreach ($data['lines'] as $line) {
                $subtotal += ((float) $line['quantity']) * ((float) $line['unit_cost']);
            }
            $subtotal = round($subtotal, 4);

            $discountType = $data['discount_type'] ?? null;
            $discountAmount = round((float) ($data['discount_amount'] ?? 0), 4);
            $discount = 0.0;
            if ($discountAmount > 0) {
                if ($discountType === 'percentage') {
                    $discount = round($subtotal * ($discountAmount / 100), 4);
                } else {
                    $discountType = 'fixed';
                    $discount = min($discountAmount, $subtotal);
                }
            }
            $totalBeforeTax = round(max(0, $subtotal - $discount), 4);

            $taxAmount = 0.0;
            $taxId = $data['tax_id'] ?? null;
            if (! empty($taxId)) {
                $tax = TaxRate::where('business_id', $businessId)->where('id', $taxId)->first();
                if ($tax) {
                    $taxAmount = round($totalBeforeTax * ((float) $tax->amount / 100), 4);
                } else {
                    $taxId = null;
                }
            }
            $total = round($totalBeforeTax + $taxAmount, 4);

            $ref = trim((string) ($data['ref_no'] ?? ''));
            if ($ref === '') {
                $count = InventoryPurchase::where('business_id', $businessId)->count() + 1;
                $ref = 'RMP-'.date('Y').'-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
            }

            $payload = [
                'business_id' => $businessId,
                'ref_no' => $ref,
                'contact_id' => $data['contact_id'] ?? null,
                'purchase_date' => $data['purchase_date'],
                'status' => $data['status'],
                'total_amount' => $total,
                'payment_status' => 'due',
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ];
            if (Schema::hasColumn('inventory_purchases', 'pay_term_number')) {
                $payload['pay_term_number'] = $data['pay_term_number'] ?? null;
                $payload['pay_term_type'] = ! empty($data['pay_term_number']) ? ($data['pay_term_type'] ?? 'days') : null;
            }
            if (Schema::hasColumn('inventory_purchases', 'discount_type')) {
                $payload['discount_type'] = $discount > 0 ? $discountType : null;
                $payload['discount_amount'] = $discountAmount;
                $payload['tax_id'] = $taxId;
                $payload['tax_amount'] = $taxAmount;
                $payload['total_before_tax'] = $totalBeforeTax;
            }

            $purchase = InventoryPurchase::create($payload);

            foreach ($data['lines'] as $line) {
                $qty = (float) $line['quantity'];
                $cost = (float) $line['unit_cost'];
                $lineTotal = $qty * $cost;

                InventoryPurchaseLine::create([
                    'inventory_purchase_id' => $purchase->id,
                    'material_id' => (int) $line['material_id'],
                    'quantity' => $qty,
                    'unit_cost' => $cost,
                    'line_total' => $lineTotal,
                ]);

                if ($data['status'] === 'received') {
                    $this->applyStock((int) $line['material_id'], $qty, $cost);
                }
            }

            $paidNow = round((float) ($data['amount_paid'] ?? 0), 4);
            if ($paidNow > $total + 0.009) {
                throw ValidationException::withMessages([
                    'amount_paid' => 'Paid amount cannot be more than the purchase total.',
                ]);
            }
            RawMaterialAccounting::syncPurchase($purchase, $linkedAccounts);
            if ($paidNow > 0) {
                $paidOn = $data['paid_on'] ?? $data['purchase_date'];
                $this->recordPayment($purchase, $paidNow, $paidOn, $paymentMethod, 'Paid when purchase was saved', [
                    'cheque_number' => $paymentMethod === 'cheque' ? ($data['cheque_number'] ?? null) : null,
                    'cheque_date' => $paymentMethod === 'cheque' ? ($data['cheque_date'] ?? null) : null,
                    'reference_no' => $paymentMethod === 'bank' ? ($data['reference_no'] ?? null) : null,
                    'attachment' => $paymentFile,
                    'account_id' => $paymentMethod === 'advance' ? null : ($data['account_id'] ?? null),
                ]);
            }

            return $purchase;
        });

        return redirect()
            ->route('inventory.purchases.show', $purchase)
            ->with($this->swalFlash('success', 'Purchase saved', 'Raw material purchase saved. Stock updated in Raw Materials.'));
    }

    public function show(InventoryPurchase $purchase)
    {
        $this->checkAccess();

        $businessId = request()->session()->get('user.business_id');
        if ((int) $purchase->business_id !== (int) $businessId) {
            abort(404);
        }

        $this->ensurePurchaseExtraColumns();
        $purchase->load(['supplier', 'creator', 'lines.material.unit', 'payments', 'tax']);
        $accounts = app(ModuleUtil::class)->accountsDropdown($businessId, true);
        $advanceBalance = (float) ($purchase->supplier?->balance ?? 0);
        $canEdit = $this->canCreate();

        $location = BusinessLocation::where('business_id', $businessId)->orderBy('id')->first();
        $otherDue = empty($purchase->contact_id) ? collect() : InventoryPurchase::where('business_id', $businessId)
            ->where('contact_id', $purchase->contact_id)
            ->where('id', '!=', $purchase->id)
            ->whereIn('payment_status', ['due', 'partial'])
            ->orderBy('purchase_date')
            ->limit(20)
            ->get();

        // Names for the payment list, closed accounts too.
        $paidFromNames = [];
        foreach ($purchase->payments as $payment) {
            $paidFromNames[$payment->id] = app(PaidFrom::class)->label($this->forLabels(collect([$payment])), (int) $businessId);
        }
        $payDefaults = app(PaidFrom::class)->defaults((int) $businessId, $location->id ?? null);

        return view('inventory.purchases.show', compact(
            'paidFromNames', 'payDefaults', 'purchase', 'accounts', 'advanceBalance', 'canEdit', 'location', 'otherDue'
        ));
    }

    public function edit(InventoryPurchase $purchase)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }

        $businessId = request()->session()->get('user.business_id');
        if ((int) $purchase->business_id !== (int) $businessId) {
            abort(404);
        }

        $this->ensurePurchaseExtraColumns();
        $purchase->load(['lines.material.unit', 'payments', 'tax']);

        $suppliers = Contact::suppliersDropdown($businessId, false);
        $categories = InventoryCategory::orderBy('name')->get();
        $units = InventoryUnit::orderBy('name')->get();
        $materials = InventoryMaterial::with('unit')->orderBy('name')->get();
        $materialsJson = $materials->map(function ($m) {
            return [
                'id' => $m->id,
                'name' => $m->name,
                'sku' => $m->sku,
                'unit' => optional($m->unit)->abbreviation ?: '',
                'price' => (float) $m->price_per_unit,
                'stock' => (float) $m->current_stock,
            ];
        })->values();
        $taxes = TaxRate::where('business_id', $businessId)->get();
        $supplierBalances = Contact::where('business_id', $businessId)
            ->whereIn('type', ['supplier', 'both'])
            ->pluck('balance', 'id');
        $existingLines = $purchase->lines->map(function ($line) {
            return [
                'material_id' => (int) $line->material_id,
                'quantity' => (float) $line->quantity,
                'unit_cost' => (float) $line->unit_cost,
            ];
        })->values();
        $amountPaid = $purchase->amountPaid();

        return view('inventory.purchases.edit', compact(
            'purchase', 'suppliers', 'materials', 'materialsJson', 'categories', 'units',
            'taxes', 'supplierBalances', 'existingLines', 'amountPaid'
        ));
    }

    public function update(Request $request, InventoryPurchase $purchase)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }
        $this->assertPurchaseBusiness($purchase);
        $this->ensurePurchaseExtraColumns();

        $data = $request->validate([
            'contact_id' => ['nullable', 'integer', 'exists:contacts,id'],
            'purchase_date' => ['required', 'date'],
            'pay_term_number' => ['nullable', 'integer', 'min:0'],
            'pay_term_type' => ['nullable', 'in:days,months'],
            'status' => ['required', 'in:ordered,received'],
            'ref_no' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_id' => ['nullable', 'integer', 'exists:tax_rates,id'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.material_id' => ['required', 'integer', 'exists:inventory_materials,id'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ]);

        $businessId = $request->session()->get('user.business_id');

        DB::transaction(function () use ($data, $businessId, $purchase) {
            $purchase->load('lines');
            $oldStatus = $purchase->status;
            $oldLines = $purchase->lines->map(function ($line) {
                return [
                    'material_id' => (int) $line->material_id,
                    'quantity' => (float) $line->quantity,
                    'unit_cost' => (float) $line->unit_cost,
                ];
            })->all();

            $subtotal = 0;
            foreach ($data['lines'] as $line) {
                $subtotal += ((float) $line['quantity']) * ((float) $line['unit_cost']);
            }
            $subtotal = round($subtotal, 4);

            $discountType = $data['discount_type'] ?? null;
            $discountAmount = round((float) ($data['discount_amount'] ?? 0), 4);
            $discount = 0.0;
            if ($discountAmount > 0) {
                if ($discountType === 'percentage') {
                    $discount = round($subtotal * ($discountAmount / 100), 4);
                } else {
                    $discountType = 'fixed';
                    $discount = min($discountAmount, $subtotal);
                }
            }
            $totalBeforeTax = round(max(0, $subtotal - $discount), 4);

            $taxAmount = 0.0;
            $taxId = $data['tax_id'] ?? null;
            if (! empty($taxId)) {
                $tax = TaxRate::where('business_id', $businessId)->where('id', $taxId)->first();
                if ($tax) {
                    $taxAmount = round($totalBeforeTax * ((float) $tax->amount / 100), 4);
                } else {
                    $taxId = null;
                }
            }
            $total = round($totalBeforeTax + $taxAmount, 4);

            $alreadyPaid = $purchase->amountPaid() + $purchase->amountPendingCheques();
            if ($alreadyPaid > $total + 0.009) {
                throw ValidationException::withMessages([
                    'lines' => 'New total (Rs. '.number_format($total, 2).') is less than already paid, including pending cheques (Rs. '.number_format($alreadyPaid, 2).'). Reduce payments first, or keep the total at least that high.',
                ]);
            }

            $ref = trim((string) ($data['ref_no'] ?? ''));
            if ($ref === '') {
                $ref = $purchase->ref_no;
            }

            // Reverse stock that this purchase previously added.
            if ($oldStatus === 'received') {
                foreach ($oldLines as $line) {
                    $this->reverseStock((int) $line['material_id'], (float) $line['quantity']);
                }
            }

            InventoryPurchaseLine::where('inventory_purchase_id', $purchase->id)->delete();

            foreach ($data['lines'] as $line) {
                $qty = (float) $line['quantity'];
                $cost = (float) $line['unit_cost'];
                InventoryPurchaseLine::create([
                    'inventory_purchase_id' => $purchase->id,
                    'material_id' => (int) $line['material_id'],
                    'quantity' => $qty,
                    'unit_cost' => $cost,
                    'line_total' => $qty * $cost,
                ]);
            }

            $payload = [
                'ref_no' => $ref,
                'contact_id' => $data['contact_id'] ?? null,
                'purchase_date' => $data['purchase_date'],
                'status' => $data['status'],
                'total_amount' => $total,
                'notes' => $data['notes'] ?? null,
            ];
            if (Schema::hasColumn('inventory_purchases', 'pay_term_number')) {
                $payload['pay_term_number'] = $data['pay_term_number'] ?? null;
                $payload['pay_term_type'] = ! empty($data['pay_term_number']) ? ($data['pay_term_type'] ?? 'days') : null;
            }
            if (Schema::hasColumn('inventory_purchases', 'discount_type')) {
                $payload['discount_type'] = $discount > 0 ? $discountType : null;
                $payload['discount_amount'] = $discountAmount;
                $payload['tax_id'] = $taxId;
                $payload['tax_amount'] = $taxAmount;
                $payload['total_before_tax'] = $totalBeforeTax;
            }

            $purchase->update($payload);

            if ($data['status'] === 'received') {
                foreach ($data['lines'] as $line) {
                    $this->applyStock((int) $line['material_id'], (float) $line['quantity'], (float) $line['unit_cost']);
                }
            }

            $purchase->refreshPaymentStatus();
            RawMaterialAccounting::syncPurchase($purchase->fresh());
        });

        return redirect()
            ->route('inventory.purchases.show', $purchase)
            ->with($this->swalFlash('success', 'Purchase updated', 'Purchase updated.'));
    }

    public function payments(InventoryPurchase $purchase)
    {
        $this->checkAccess();
        $this->assertPurchaseBusiness($purchase);

        $purchase->load('payments');

        return response()->json([
            'ref_no' => $purchase->ref_no,
            'total' => round((float) $purchase->total_amount, 2),
            'paid' => round($purchase->amountPaid(), 2),
            'due' => round($purchase->amountDue(), 2),
            'payments' => $purchase->payments->map(function ($payment) {
                return [
                    'paid_on' => $payment->paid_on ? $payment->paid_on->format('d M Y') : '',
                    'method' => $payment->methodLabel(),
                    'paid_from' => app(PaidFrom::class)->label($this->forLabels(collect([$payment])), (int) $purchase->business_id),
                    'cheque_number' => $payment->cheque_number,
                    'cheque_date' => $payment->cheque_date ? $payment->cheque_date->format('d M Y') : '',
                    'reference_no' => $payment->reference_no,
                    'attachment' => $payment->attachment ? asset('uploads/raw-material-payments/'.$payment->attachment) : null,
                    'amount' => number_format((float) $payment->amount, 2),
                    'note' => $payment->note,
                ];
            })->values(),
        ]);
    }

    public function dueCheques()
    {
        $this->checkAccess();
        $this->ensurePaymentDetailColumns();

        $businessId = (int) request()->session()->get('user.business_id');
        $filter = request()->get('filter', 'overdue');
        if ($filter === 'due') {
            $filter = 'due_soon'; // old links
        }
        if (! in_array($filter, ['overdue', 'due_soon', 'upcoming', 'all', 'cleared', 'returned'], true)) {
            $filter = 'overdue';
        }
        $search = trim((string) request()->get('q', ''));

        $cheques = ChequeRegister::rows($businessId, $filter, $search);
        $overdueCount = ChequeRegister::count($businessId, 'overdue');
        $dueSoonCount = ChequeRegister::count($businessId, 'due_soon');
        $canClear = $this->canCreate();
        $accounts = app(ModuleUtil::class)->accountsDropdown($businessId, false);

        // "Add cheque" form
        $canAdd = $canClear && Schema::hasTable('issued_cheques');
        $suppliers = [];
        $chargeAccounts = collect();
        if ($canAdd) {
            $suppliers = Contact::suppliersDropdown($businessId, false);
            $chargeAccounts = ChartOfAccount::where('business_id', $businessId)
                ->where('active', 1)
                ->whereNotIn('id', app(LedgerService::class)->cashAccountIds($businessId))
                ->where('name', '!=', AccountProvisioner::CHEQUES_PAYABLE)
                ->orderByRaw("FIELD(account_type, 'expense','liability','asset','equity','income')")
                ->orderBy('name')
                ->get(['id', 'name', 'account_type'])
                ->groupBy('account_type');
        }

        return view('inventory.purchases.due_cheques', compact(
            'cheques', 'filter', 'overdueCount', 'dueSoonCount', 'canClear', 'canAdd', 'search',
            'accounts', 'suppliers', 'chargeAccounts'
        ));
    }

    /**
     * Manually mark a purchase cheque as paid/cleared.
     */
    public function markChequePaid(Request $request, InventoryPurchase $purchase, InventoryPurchasePayment $payment)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }
        $this->assertPurchaseBusiness($purchase);
        $this->ensurePaymentDetailColumns();

        if ((int) $payment->inventory_purchase_id !== (int) $purchase->id) {
            abort(404);
        }
        if ($payment->method !== 'cheque') {
            return back()->with($this->swalFlash('error', 'Cannot mark paid', 'Only cheque payments can be marked paid this way.'));
        }
        if ($payment->isChequeCancelled()) {
            return back()->with($this->swalFlash('error', 'Cannot mark paid', 'This cheque was returned. Reopen it first.'));
        }
        if (! empty($payment->cheque_cleared_at)) {
            return back()->with($this->swalFlash('success', 'Already paid', 'Cheque already marked as paid.'));
        }

        $data = $request->validate([
            'cleared_on' => ['nullable', 'date', 'before_or_equal:today'],
            'account_id' => ['nullable', 'integer'],
        ], [
            'cleared_on.before_or_equal' => 'The paid date cannot be in the future.',
        ]);
        // Older cheques were saved without a bank account; the money could not leave any account.
        if (empty($payment->account_id)) {
            [$accountId, $error] = app(PaidFrom::class)->resolve(
                (int) $purchase->business_id, $this->firstLocationId($purchase->business_id), 'cheque', $data['account_id'] ?? null
            );
            if ($error) {
                return redirect()->route('inventory.purchases.show', $purchase)
                    ->with($this->swalFlash('error', 'Choose the bank account', 'This cheque has no bank account. Choose the account next to Mark paid.'));
            }
            $payment->account_id = $accountId;
        }
        // Keep the time of day: exactly midnight means "closed by the system" (see wasAutoCleared).
        $clearedAt = empty($data['cleared_on'])
            ? now()
            : Carbon::parse($data['cleared_on'])->setTime(12, 0);

        DB::transaction(function () use ($purchase, $payment, $clearedAt) {
            $payment->cheque_cleared_at = $clearedAt;
            $payment->save();
            $purchase->refreshPaymentStatus();
            RawMaterialAccounting::syncPayment($purchase->fresh(), $payment->fresh());
        });

        return back()->with($this->swalFlash('success', 'Cheque paid', 'Cheque marked as paid. Purchase payment status updated.'));
    }

    /**
     * Reopen a cheque that was marked paid/cleared by mistake (including cheques the
     * cheque-tracking migration auto-cleared retroactively), so it shows up as pending again.
     * The cheque number and date are required because old cheques were saved without them,
     * and a cheque without a date cannot be listed as overdue or due soon.
     */
    public function reopenCheque(Request $request, InventoryPurchase $purchase, InventoryPurchasePayment $payment)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }
        $this->assertPurchaseBusiness($purchase);
        $this->ensurePaymentDetailColumns();

        if ((int) $payment->inventory_purchase_id !== (int) $purchase->id) {
            abort(404);
        }
        if ($payment->method !== 'cheque') {
            return back()->with($this->swalFlash('error', 'Cannot reopen', 'Only cheque payments can be reopened.'));
        }
        if ($payment->isChequePending()) {
            return back()->with($this->swalFlash('success', 'Already pending', 'Cheque is already pending.'));
        }

        $data = $request->validate([
            'cheque_number' => ['required', 'string', 'max:60'],
            'cheque_date' => ['required', 'date'],
        ], [
            'cheque_number.required' => 'Enter the cheque number.',
            'cheque_date.required' => 'Enter the cheque date.',
        ]);

        DB::transaction(function () use ($purchase, $payment, $data) {
            $this->setChequePending($purchase, $payment->id, $data['cheque_number'], $data['cheque_date']);
        });

        $chequeDay = Carbon::parse($data['cheque_date'])->startOfDay();
        if ($chequeDay->lt(Carbon::today())) {
            $where = 'Overdue cheques';
        } elseif ($chequeDay->lte(Carbon::today()->addDays(7))) {
            $where = 'Cheques due soon';
        } else {
            $where = 'the Later tab of Purchase cheques';
        }

        return back()->with($this->swalFlash('success', 'Cheque reopened', 'The cheque is pending again and is listed under '.$where.'. The purchase shows this amount as due until you mark the cheque paid.'));
    }

    /**
     * The bank returned a purchase cheque, or it must be cancelled. Then either:
     *  rebank  the supplier banks it again / gets a new cheque -> pending
     *  pay     paid another way -> cheque cancelled, new payment recorded
     *  owe     nothing paid yet -> cheque cancelled, purchase is due again
     */
    public function returnCheque(Request $request, InventoryPurchase $purchase, InventoryPurchasePayment $payment)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }
        $this->assertPurchaseBusiness($purchase);
        $this->ensurePaymentDetailColumns();

        if ((int) $payment->inventory_purchase_id !== (int) $purchase->id || $payment->method !== 'cheque') {
            abort(404);
        }

        $businessId = (int) $purchase->business_id;
        $data = $request->validate(
            IssuedChequeController::returnRules($businessId, ['rebank', 'pay', 'owe']),
            IssuedChequeController::returnMessages()
        );

        DB::transaction(function () use ($purchase, $payment, $data, $businessId) {
            // Locked, so a double click cannot record the replacement payment twice.
            $cheque = InventoryPurchasePayment::lockForUpdate()->findOrFail($payment->id);
            if ($cheque->isChequeCancelled()) {
                throw ValidationException::withMessages(['outcome' => 'This cheque is already marked as returned.']);
            }
            $number = (string) $cheque->cheque_number;
            $reason = $data['return_reason'] ?? null;

            if ($data['outcome'] === 'rebank') {
                $this->setChequePending($purchase, $cheque->id, $data['cheque_number'], $data['cheque_date']);
            } else {
                $cheque->cheque_cleared_at = null;
                $cheque->cheque_cancelled_at = Carbon::parse($data['returned_on'])->setTime(12, 0);
                $cheque->cheque_return_reason = $reason;
                $cheque->save();
                $purchase->refreshPaymentStatus();
                // Takes it back out of the bank account and ledger if it had been marked paid.
                RawMaterialAccounting::syncPayment($purchase->fresh(), $cheque->fresh());

                if ($data['outcome'] === 'pay') {
                    $this->recordPayment($purchase->fresh(), (float) $cheque->amount, $data['returned_on'], $data['pay_method'],
                        'In place of returned cheque '.$number, [
                            'account_id' => $data['pay_account_id'],
                            'reference_no' => $data['pay_reference'] ?? null,
                        ]);
                }
            }

            $charge = round((float) ($data['bank_charge'] ?? 0), 2);
            if ($charge > 0) {
                app(ChequePoster::class)->postBankCharge($businessId, (int) $cheque->account_id, $charge, $data['returned_on'], $number);
            }

            activity()->performedOn($purchase)
                ->withProperties(['cheque_number' => $number, 'amount' => $cheque->amount, 'outcome' => $data['outcome'],
                    'reason' => $reason, 'bank_charge' => $charge])
                ->log('Purchase cheque returned');
        });

        $messages = [
            'rebank' => 'The cheque is pending again with the date you entered.',
            'pay' => 'The cheque is cancelled and the new payment is recorded on this purchase.',
            'owe' => 'The cheque is cancelled. The amount is due on the purchase again.',
        ];

        return back()->with($this->swalFlash('success', 'Cheque updated', $messages[$data['outcome']]));
    }

    /**
     * Put a paid or cancelled cheque back to pending. Call inside a DB transaction.
     */
    private function setChequePending(InventoryPurchase $purchase, int $paymentId, string $number, string $date): void
    {
        $payment = InventoryPurchasePayment::lockForUpdate()->findOrFail($paymentId);
        if ($payment->isChequeCancelled() && (float) $payment->amount > $purchase->amountAvailableToAllocate() + 0.009) {
            throw ValidationException::withMessages([
                'cheque_number' => 'This purchase has since been paid another way, so the cheque cannot be reopened.',
            ]);
        }

        $payment->cheque_number = $number;
        $payment->cheque_date = $date;
        $payment->cheque_cleared_at = null;
        $payment->cheque_cancelled_at = null;
        $payment->cheque_return_reason = null;
        $payment->save();
        $purchase->refreshPaymentStatus();
        // Pending: takes the payment back out of the bank account and ledger.
        RawMaterialAccounting::syncPayment($purchase->fresh(), $payment->fresh());
    }

    public function storePayment(Request $request, InventoryPurchase $purchase)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }
        $this->assertPurchaseBusiness($purchase);

        $this->ensurePurchaseExtraColumns();

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'paid_on' => ['required', 'date'],
            'method' => ['required', 'in:cash,card,cheque,bank,advance'],
            'account_id' => ['nullable', 'integer'],
            'cheque_number' => ['nullable', 'string', 'max:60'],
            'cheque_date' => ['nullable', 'date'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'payment_attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $this->assertPaymentDetails(
            $data['method'],
            $data['cheque_number'] ?? null,
            $data['reference_no'] ?? null,
            $data['cheque_date'] ?? null
        );

        $available = $purchase->amountAvailableToAllocate();
        if ((float) $data['amount'] > $available + 0.009) {
            throw ValidationException::withMessages([
                'amount' => 'Payment cannot be more than the amount still open (Rs. '.number_format($available, 2).'), including pending cheques.',
            ]);
        }

        if ($data['method'] === 'advance') {
            if (empty($purchase->contact_id)) {
                throw ValidationException::withMessages([
                    'method' => 'This purchase has no supplier, so advance cannot be used.',
                ]);
            }
            $balance = (float) (Contact::where('id', $purchase->contact_id)->value('balance') ?? 0);
            if ((float) $data['amount'] > $balance + 0.009) {
                throw ValidationException::withMessages([
                    'amount' => 'Advance balance is only Rs. '.number_format($balance, 2).'.',
                ]);
            }
        }

        $data['account_id'] = $this->paidFrom($purchase->business_id, $data['method'], $data['account_id'] ?? null);

        $this->recordPayment($purchase, (float) $data['amount'], $data['paid_on'], $data['method'], $data['note'] ?? null, [
            'cheque_number' => $data['method'] === 'cheque' ? ($data['cheque_number'] ?? null) : null,
            'cheque_date' => $data['method'] === 'cheque' ? ($data['cheque_date'] ?? null) : null,
            'reference_no' => $data['method'] === 'bank' ? ($data['reference_no'] ?? null) : null,
            'attachment' => $data['method'] === 'bank' ? $this->storePaymentFile($request) : null,
            'account_id' => $data['method'] === 'advance' ? null : ($data['account_id'] ?? null),
        ]);

        if ($request->expectsJson()) {
            $purchase->refresh();

            return response()->json([
                'success' => true,
                'paid' => round($purchase->amountPaid(), 2),
                'due' => round($purchase->amountDue(), 2),
                'payment_status' => $purchase->payment_status,
            ]);
        }

        return back()->with($this->swalFlash('success', 'Payment saved', 'Payment saved.'));
    }

    public function markReceived(InventoryPurchase $purchase)
    {
        $this->checkAccess();
        if (! $this->canCreate()) {
            abort(403);
        }

        $businessId = request()->session()->get('user.business_id');
        if ((int) $purchase->business_id !== (int) $businessId) {
            abort(404);
        }

        if ($purchase->status === 'received') {
            return back()->with($this->swalFlash('success', 'Already received', 'This purchase is already marked as received.'));
        }

        DB::transaction(function () use ($purchase) {
            $purchase->load('lines');
            foreach ($purchase->lines as $line) {
                $this->applyStock((int) $line->material_id, (float) $line->quantity, (float) $line->unit_cost);
            }
            $purchase->update(['status' => 'received']);
            RawMaterialAccounting::syncPurchase($purchase->fresh());
        });

        return back()->with($this->swalFlash('success', 'Received', 'Marked as received — raw material stock updated.'));
    }

    private function assertPurchaseBusiness(InventoryPurchase $purchase): void
    {
        $businessId = request()->session()->get('user.business_id');
        if ((int) $purchase->business_id !== (int) $businessId) {
            abort(404);
        }
    }

    /**
     * Flash a SweetAlert popup only (no toastr duplicate).
     *
     * @return array{swal_popup: array{type: string, title: string, text: string}}
     */
    private function swalFlash(string $type, string $title, string $text): array
    {
        return [
            'swal_popup' => [
                'type' => $type,
                'title' => $title,
                'text' => $text,
            ],
        ];
    }

    private function assertPaymentDetails(string $method, ?string $chequeNumber, ?string $referenceNo, ?string $chequeDate = null): void
    {
        if ($method === 'cheque') {
            $errors = [];
            if (trim((string) $chequeNumber) === '') {
                $errors['cheque_number'] = 'Enter the cheque number.';
            }
            if (trim((string) $chequeDate) === '') {
                $errors['cheque_date'] = 'Enter the cheque date.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }
        if ($method === 'bank' && trim((string) $referenceNo) === '') {
            throw ValidationException::withMessages([
                'reference_no' => 'Enter the transfer id or reference number.',
            ]);
        }
    }

    /** The bank / cash account a payment is debited from. Stops the save when none is chosen. */
    private function paidFrom($businessId, string $method, $accountId): ?int
    {
        if ($method === 'advance') {
            return null;
        }

        [$accountId, $error] = app(PaidFrom::class)->resolve((int) $businessId, $this->firstLocationId($businessId), $method, $accountId);
        if ($error) {
            throw ValidationException::withMessages(['account_id' => $error]);
        }

        return $accountId;
    }

    /** Raw material purchases belong to the first location. */
    private function firstLocationId($businessId)
    {
        return BusinessLocation::where('business_id', $businessId)->orderBy('id')->value('id');
    }

    /** bank => bank_transfer, so that the method gets the same name as everywhere else. */
    private function forLabels($payments)
    {
        return $payments->map(function ($payment) {
            return (object) [
                'method' => $payment->method === 'bank' ? 'bank_transfer' : $payment->method,
                'account_id' => $payment->account_id,
                'amount' => $payment->amount,
            ];
        });
    }

    private function storePaymentFile(Request $request): ?string
    {
        if (! $request->hasFile('payment_attachment')) {
            return null;
        }

        $file = $request->file('payment_attachment');
        $dir = public_path('uploads/raw-material-payments');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $name = time().'_'.preg_replace('/[^A-Za-z0-9._-]/', '_', $file->getClientOriginalName());
        $file->move($dir, $name);

        return $name;
    }

    private function recordPayment(InventoryPurchase $purchase, float $amount, $paidOn, string $method, ?string $note, array $extra = []): void
    {
        $this->ensurePaymentDetailColumns();

        $payload = [
            'inventory_purchase_id' => $purchase->id,
            'amount' => round($amount, 4),
            'paid_on' => $paidOn,
            'method' => $method,
            'note' => $note,
            'created_by' => auth()->id(),
        ];

        if (Schema::hasColumn('inventory_purchase_payments', 'cheque_number')) {
            $payload['cheque_number'] = $extra['cheque_number'] ?? null;
        }
        if (Schema::hasColumn('inventory_purchase_payments', 'cheque_date')) {
            $payload['cheque_date'] = $extra['cheque_date'] ?? null;
        }
        // New cheques stay uncleared until manually marked paid.
        if (Schema::hasColumn('inventory_purchase_payments', 'cheque_cleared_at')) {
            $payload['cheque_cleared_at'] = $method === 'cheque' ? null : null;
        }
        if (Schema::hasColumn('inventory_purchase_payments', 'reference_no')) {
            $payload['reference_no'] = $extra['reference_no'] ?? null;
        }
        if (Schema::hasColumn('inventory_purchase_payments', 'attachment')) {
            $payload['attachment'] = $extra['attachment'] ?? null;
        }
        if (Schema::hasColumn('inventory_purchase_payments', 'account_id')) {
            $payload['account_id'] = $extra['account_id'] ?? null;
        }

        $payment = InventoryPurchasePayment::create($payload);

        if ($method === 'advance' && ! empty($purchase->contact_id)) {
            Contact::where('id', $purchase->contact_id)->decrement('balance', round($amount, 4));
        }

        $purchase->refreshPaymentStatus();

        // Cheques are not posted to the accounts until they are marked paid (syncPayment skips them).
        RawMaterialAccounting::syncPayment($purchase->fresh(), $payment);
    }

    /**
     * Production may not have run the cheque/bank payment migration yet.
     */
    private function ensurePaymentDetailColumns(): void
    {
        if (! Schema::hasTable('inventory_purchase_payments')) {
            return;
        }

        if (! Schema::hasColumn('inventory_purchase_payments', 'cheque_number')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                $table->string('cheque_number', 60)->nullable()->after('method');
            });
        }
        if (! Schema::hasColumn('inventory_purchase_payments', 'cheque_date')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                $table->date('cheque_date')->nullable()->after('cheque_number');
            });
        }
        if (! Schema::hasColumn('inventory_purchase_payments', 'cheque_cleared_at')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                $after = Schema::hasColumn('inventory_purchase_payments', 'cheque_date') ? 'cheque_date' : 'cheque_number';
                $table->timestamp('cheque_cleared_at')->nullable()->after($after);
            });
            // Existing cheques were already counted as paid — keep them cleared.
            DB::table('inventory_purchase_payments')
                ->where('method', 'cheque')
                ->whereNull('cheque_cleared_at')
                ->update([
                    'cheque_cleared_at' => DB::raw('COALESCE(paid_on, created_at, NOW())'),
                ]);
        }
        if (! Schema::hasColumn('inventory_purchase_payments', 'cheque_cancelled_at')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                $table->dateTime('cheque_cancelled_at')->nullable();
            });
        }
        if (! Schema::hasColumn('inventory_purchase_payments', 'cheque_return_reason')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                $table->string('cheque_return_reason')->nullable();
            });
        }
        if (! Schema::hasColumn('inventory_purchase_payments', 'reference_no')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                $after = Schema::hasColumn('inventory_purchase_payments', 'cheque_date') ? 'cheque_date' : 'cheque_number';
                $table->string('reference_no', 80)->nullable()->after($after);
            });
        }
        if (! Schema::hasColumn('inventory_purchase_payments', 'attachment')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                $table->string('attachment')->nullable()->after('reference_no');
            });
        }
        if (! Schema::hasColumn('inventory_purchase_payments', 'account_id')) {
            Schema::table('inventory_purchase_payments', function (Blueprint $table) {
                $table->unsignedInteger('account_id')->nullable()->after('method');
            });
        }
    }

    private function ensurePurchaseExtraColumns(): void
    {
        $this->ensurePaymentDetailColumns();
        if (! Schema::hasTable('inventory_purchases')) {
            return;
        }
        if (! Schema::hasColumn('inventory_purchases', 'pay_term_number')) {
            Schema::table('inventory_purchases', function (Blueprint $table) {
                $table->integer('pay_term_number')->nullable()->after('purchase_date');
                $table->string('pay_term_type', 20)->nullable()->after('pay_term_number');
            });
        }
        if (! Schema::hasColumn('inventory_purchases', 'discount_type')) {
            Schema::table('inventory_purchases', function (Blueprint $table) {
                $table->string('discount_type', 20)->nullable()->after('status');
                $table->decimal('discount_amount', 22, 4)->default(0)->after('discount_type');
                $table->unsignedInteger('tax_id')->nullable()->after('discount_amount');
                $table->decimal('tax_amount', 22, 4)->default(0)->after('tax_id');
                $table->decimal('total_before_tax', 22, 4)->nullable()->after('tax_amount');
            });
        }
    }

    public function duePurchases()
    {
        $this->checkAccess();
        $this->ensurePurchaseExtraColumns();

        $businessId = (int) request()->session()->get('user.business_id');
        $filter = request()->get('filter', 'due'); // due | overdue | upcoming | all
        $today = Carbon::today();

        $purchases = InventoryPurchase::query()
            ->with('supplier')
            ->where('business_id', $businessId)
            ->whereIn('payment_status', ['due', 'partial'])
            ->whereNotNull('pay_term_number')
            ->whereNotNull('pay_term_type')
            ->orderByDesc('purchase_date')
            ->get()
            ->map(function ($purchase) use ($today) {
                $dueDate = $purchase->dueDate();
                $purchase->computed_due_date = $dueDate;
                $purchase->days_to_due = $dueDate ? $today->diffInDays($dueDate, false) : null;
                $purchase->computed_overdue = $dueDate ? $dueDate->lt($today) : false;
                $purchase->remaining_due = $purchase->amountDue();

                return $purchase;
            })
            ->filter(function ($purchase) use ($filter) {
                if ($purchase->remaining_due <= 0.009) {
                    return false;
                }
                if ($filter === 'overdue') {
                    return $purchase->computed_overdue;
                }
                if ($filter === 'upcoming') {
                    return ! $purchase->computed_overdue && $purchase->days_to_due !== null && $purchase->days_to_due <= 7;
                }
                if ($filter === 'due') {
                    return $purchase->computed_overdue || ($purchase->days_to_due !== null && $purchase->days_to_due <= 7);
                }

                return true;
            })
            ->values();

        $bySupplier = $purchases->groupBy(function ($p) {
            return $p->supplier?->supplier_business_name ?: ($p->supplier?->name ?: 'No supplier');
        })->map(function ($rows) {
            return [
                'contact_id' => $rows->first()->contact_id,
                'count' => $rows->count(),
                'due' => round($rows->sum('remaining_due'), 2),
                'overdue' => $rows->where('computed_overdue', true)->count(),
            ];
        });

        return view('inventory.purchases.due', compact('purchases', 'filter', 'bySupplier', 'today'));
    }

    public function supplierStatement(Request $request)
    {
        $this->checkAccess();
        $this->ensurePurchaseExtraColumns();

        $businessId = (int) $request->session()->get('user.business_id');
        $suppliers = Contact::suppliersDropdown($businessId, false);
        $supplierId = (int) $request->get('supplier_id');
        $supplier = null;
        $purchases = collect();
        $payments = collect();
        $advanceBalance = 0.0;
        $purchaseTotal = 0.0;
        $paymentTotal = 0.0;
        $purchaseDue = 0.0;

        if ($supplierId > 0) {
            $supplier = Contact::where('business_id', $businessId)->where('id', $supplierId)->firstOrFail();
            $advanceBalance = (float) ($supplier->balance ?? 0);
            $paidFrom = app(PaidFrom::class);
            $purchases = InventoryPurchase::with('payments')
                ->where('business_id', $businessId)
                ->where('contact_id', $supplierId)
                ->orderBy('purchase_date')
                ->orderBy('id')
                ->get();
            foreach ($purchases as $purchase) {
                $purchaseTotal += (float) $purchase->total_amount;
                $purchaseDue += $purchase->amountDue();
                foreach ($purchase->payments as $payment) {
                    $payments->push([
                        'date' => $payment->paid_on,
                        'ref' => $purchase->ref_no,
                        'method' => $payment->methodLabel(),
                        'paid_from' => $paidFrom->label($this->forLabels(collect([$payment])), $businessId),
                        'amount' => (float) $payment->amount,
                        'note' => $payment->note,
                        'purchase_id' => $purchase->id,
                    ]);
                    if ($payment->isChequeCleared()) {
                        $paymentTotal += (float) $payment->amount;
                    }
                }
            }
            $payments = $payments->sortBy('date')->values();
        }

        return view('inventory.purchases.supplier_statement', compact(
            'suppliers', 'supplierId', 'supplier', 'purchases', 'payments',
            'advanceBalance', 'purchaseTotal', 'paymentTotal', 'purchaseDue'
        ));
    }

    /**
     * Increase stock and set weighted-average purchase cost (no sell price).
     */
    private function applyStock(int $materialId, float $qty, float $unitCost): void
    {
        $material = InventoryMaterial::lockForUpdate()->findOrFail($materialId);
        $oldStock = (float) $material->current_stock;
        $oldCost = (float) $material->price_per_unit;
        $newStock = $oldStock + $qty;

        $newCost = $newStock > 0
            ? ((($oldStock * $oldCost) + ($qty * $unitCost)) / $newStock)
            : $unitCost;

        $material->update([
            'current_stock' => $newStock,
            'price_per_unit' => round($newCost, 4),
        ]);
    }

    /**
     * Undo stock previously added by a received purchase line.
     */
    private function reverseStock(int $materialId, float $qty): void
    {
        $material = InventoryMaterial::lockForUpdate()->findOrFail($materialId);
        $newStock = max(0, (float) $material->current_stock - $qty);
        $material->update([
            'current_stock' => $newStock,
        ]);
    }
}
