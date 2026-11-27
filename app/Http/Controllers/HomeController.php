<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Charts\CommonChart;
use App\Currency;
use App\EmployeeWeeklyPlan;
use App\InventoryPurchasePayment;
use App\Media;
use App\ProductionJob;
use App\ProductionStageEmployee;
use App\Services\EmployeeTodoPerformance;
use App\Transaction;
use App\User;
use App\Utils\BusinessUtil;
use App\Utils\ModuleUtil;
use App\Utils\RestaurantUtil;
use App\Utils\TransactionUtil;
use App\Utils\ProductUtil;
use App\Utils\Util;
use App\VariationLocationDetails;
use Illuminate\Support\Facades\Schema;
use Datatables;
use DB;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class HomeController extends Controller
{
    /**
     * All Utils instance.
     */
    protected $businessUtil;

    protected $transactionUtil;

    protected $moduleUtil;

    protected $commonUtil;

    protected $restUtil;
    protected $productUtil;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        BusinessUtil $businessUtil,
        TransactionUtil $transactionUtil,
        ModuleUtil $moduleUtil,
        Util $commonUtil,
        RestaurantUtil $restUtil,
        ProductUtil $productUtil,
    ) {
        $this->businessUtil = $businessUtil;
        $this->transactionUtil = $transactionUtil;
        $this->moduleUtil = $moduleUtil;
        $this->commonUtil = $commonUtil;
        $this->restUtil = $restUtil;
        $this->productUtil = $productUtil;
    }

    /**
     * Show the application dashboard.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $user = auth()->user();
        if ($user->user_type == 'user_customer') {
            return redirect()->action([\Modules\Crm\Http\Controllers\DashboardController::class, 'index']);
        }

        if (ProductionStageEmployee::isSectionOnlyUser($user)) {
            $sectionUrl = ProductionStageEmployee::dashboardUrl($user->id);
            if ($sectionUrl) {
                return redirect($sectionUrl);
            }
        }

        $business_id = request()->session()->get('user.business_id');

        $is_admin = $this->businessUtil->is_admin(auth()->user());
        $todoWidget = null;
        try {
            $todoWidget = $this->buildTodoWidget($user, (int) $business_id);
        } catch (\Throwable $e) {
            \Log::warning('home todo widget failed: '.$e->getMessage());
        }
        $attendanceToday = null;
        if ($is_admin) {
            try {
                $attendanceToday = app(\Modules\Essentials\Utils\EssentialsUtil::class)->todayAttendanceBoard((int) $business_id);
            } catch (\Throwable $e) {
                \Log::warning('home attendance widget failed: '.$e->getMessage());
            }
        }
        $myOt = null;
        try {
            $myOt = app(\Modules\Essentials\Utils\EssentialsUtil::class)->myOvertimeSummary((int) $user->id, (int) $business_id);
        } catch (\Throwable $e) {
            \Log::warning('home ot widget failed: '.$e->getMessage());
        }
        $myWork = null;
        try {
            $myWork = app(\Modules\Essentials\Utils\EssentialsUtil::class)->myHomeAttendance((int) $user->id, (int) $business_id);
            $myWork['require_location'] = (! $user->can('essentials.crud_all_attendance') && ! $is_admin) ? 1 : 0;
            $myWork['can_self_mark'] = true;
        } catch (\Throwable $e) {
            \Log::warning('home work widget failed: '.$e->getMessage());
        }

        $canSeeDueCheques = $this->canSeeDueCheques($user, $is_admin);
        $overdueChequeCount = $canSeeDueCheques ? $this->countPendingPurchaseCheques((int) $business_id, 'overdue') : 0;
        $dueSoonChequeCount = $canSeeDueCheques ? $this->countPendingPurchaseCheques((int) $business_id, 'due_soon') : 0;
        $dueChequeCount = $overdueChequeCount; // legacy card alias
        $rawPurchaseDueCount = $canSeeDueCheques ? $this->countRawPurchaseDue((int) $business_id) : 0;
        $overdueCheques = $canSeeDueCheques ? $this->listPendingPurchaseCheques((int) $business_id, 'overdue', 8) : collect();
        $dueSoonCheques = $canSeeDueCheques ? $this->listPendingPurchaseCheques((int) $business_id, 'due_soon', 8) : collect();

        $canSeeOutstandingPayments = $is_admin || $user->can('sell.view') || $user->can('access_all_sells') || $user->can('view_due_sells_only') || $user->can('view_partial_sells_only');
        $outstandingPayments = $canSeeOutstandingPayments ? $this->listOutstandingSalePayments((int) $business_id, 8) : collect();
        $outstandingPaymentsCount = $canSeeOutstandingPayments ? $this->countOutstandingSalePayments((int) $business_id) : 0;
        $outstandingPaymentsTotal = $canSeeOutstandingPayments ? $this->sumOutstandingSalePayments((int) $business_id) : 0;

        if (! auth()->user()->can('dashboard.data')) {
            return view('home.index', compact(
                'is_admin', 'todoWidget', 'attendanceToday', 'myOt', 'myWork',
                'canSeeDueCheques', 'dueChequeCount', 'overdueChequeCount', 'dueSoonChequeCount',
                'rawPurchaseDueCount', 'overdueCheques', 'dueSoonCheques',
                'canSeeOutstandingPayments', 'outstandingPayments', 'outstandingPaymentsCount', 'outstandingPaymentsTotal'
            ));
        }

        $fy = $this->businessUtil->getCurrentFinancialYear($business_id);

        $currency = Currency::where('id', request()->session()->get('business.currency_id'))->first();
        //ensure start date starts from at least 30 days before to get sells last 30 days
        $least_30_days = \Carbon::parse($fy['start'])->subDays(30)->format('Y-m-d');

        //get all sells
        $sells_this_fy = $this->transactionUtil->getSellsCurrentFy($business_id, $least_30_days, $fy['end']);

        $all_locations = BusinessLocation::forDropdown($business_id)->toArray();

        //Chart for sells last 30 days
        $labels = [];
        $all_sell_values = [];
        $dates = [];
        for ($i = 29; $i >= 0; $i--) {
            $date = \Carbon::now()->subDays($i)->format('Y-m-d');
            $dates[] = $date;

            $labels[] = date('j M Y', strtotime($date));

            $total_sell_on_date = $sells_this_fy->where('date', $date)->sum('total_sells');

            if (! empty($total_sell_on_date)) {
                $all_sell_values[] = (float) $total_sell_on_date;
            } else {
                $all_sell_values[] = 0;
            }
        }

        //Group sells by location
        $location_sells = [];
        foreach ($all_locations as $loc_id => $loc_name) {
            $values = [];
            foreach ($dates as $date) {
                $total_sell_on_date_location = $sells_this_fy->where('date', $date)->where('location_id', $loc_id)->sum('total_sells');

                if (! empty($total_sell_on_date_location)) {
                    $values[] = (float) $total_sell_on_date_location;
                } else {
                    $values[] = 0;
                }
            }
            $location_sells[$loc_id]['loc_label'] = $loc_name;
            $location_sells[$loc_id]['values'] = $values;
        }

        $sells_chart_1 = new CommonChart;

        $sells_chart_1->labels($labels)
                        ->options($this->__chartOptions(__(
                            'home.total_sells',
                            ['currency' => $currency->code]
                            )));

        if (! empty($location_sells)) {
            foreach ($location_sells as $location_sell) {
                $sells_chart_1->dataset($location_sell['loc_label'], 'line', $location_sell['values']);
            }
        }

        if (count($all_locations) > 1) {
            $sells_chart_1->dataset(__('report.all_locations'), 'line', $all_sell_values);
        }

        $labels = [];
        $values = [];
        $date = strtotime($fy['start']);
        $last = date('m-Y', strtotime($fy['end']));
        $fy_months = [];
        do {
            $month_year = date('m-Y', $date);
            $fy_months[] = $month_year;

            $labels[] = \Carbon::createFromFormat('m-Y', $month_year)
                            ->format('M-Y');
            $date = strtotime('+1 month', $date);

            $total_sell_in_month_year = $sells_this_fy->where('yearmonth', $month_year)->sum('total_sells');

            if (! empty($total_sell_in_month_year)) {
                $values[] = (float) $total_sell_in_month_year;
            } else {
                $values[] = 0;
            }
        } while ($month_year != $last);

        $fy_sells_by_location_data = [];

        foreach ($all_locations as $loc_id => $loc_name) {
            $values_data = [];
            foreach ($fy_months as $month) {
                $total_sell_in_month_year_location = $sells_this_fy->where('yearmonth', $month)->where('location_id', $loc_id)->sum('total_sells');

                if (! empty($total_sell_in_month_year_location)) {
                    $values_data[] = (float) $total_sell_in_month_year_location;
                } else {
                    $values_data[] = 0;
                }
            }
            $fy_sells_by_location_data[$loc_id]['loc_label'] = $loc_name;
            $fy_sells_by_location_data[$loc_id]['values'] = $values_data;
        }

        $sells_chart_2 = new CommonChart;
        $sells_chart_2->labels($labels)
                    ->options($this->__chartOptions(__(
                        'home.total_sells',
                        ['currency' => $currency->code]
                            )));
        if (! empty($fy_sells_by_location_data)) {
            foreach ($fy_sells_by_location_data as $location_sell) {
                $sells_chart_2->dataset($location_sell['loc_label'], 'line', $location_sell['values']);
            }
        }
        if (count($all_locations) > 1) {
            $sells_chart_2->dataset(__('report.all_locations'), 'line', $values);
        }

        //Get Dashboard widgets from module
        $module_widgets = $this->moduleUtil->getModuleData('dashboard_widget');

        $widgets = [];

        foreach ($module_widgets as $widget_array) {
            if (! empty($widget_array['position'])) {
                $widgets[$widget_array['position']][] = $widget_array['widget'];
            }
        }

        $common_settings = ! empty(session('business.common_settings')) ? session('business.common_settings') : [];

        $productionStages = [];
        $activeJobs       = collect();
        $stageCounts      = [];
        $showProduction   = false;

        if ($this->canViewProductionDashboard()) {
            $showProduction = true;
            $productionStages = ProductionJob::allStages();
            $activeStages = array_keys(array_filter(
                $productionStages,
                fn ($label, $key) => $key !== 'completed',
                ARRAY_FILTER_USE_BOTH
            ));

            $jobsQuery = ProductionJob::with('creator')
                ->whereIn('current_stage', $activeStages)
                ->orderByRaw("FIELD(current_stage,'design','printing','production','quality','dispatch')")
                ->orderByDesc('updated_at');

            if (! auth()->user()->can('send_notifications') && ! auth()->user()->can('production.access')) {
                $allowed = ProductionStageEmployee::stagesForUser(auth()->id());
                $jobsQuery->whereIn('current_stage', $allowed ?: ['__none__']);
            }

            $activeJobs = $jobsQuery->limit(12)->get();

            foreach ($activeStages as $stageKey) {
                $isFullAccess = auth()->user()->can('send_notifications') || auth()->user()->can('production.access');
                if (! $isFullAccess) {
                    $allowed = ProductionStageEmployee::stagesForUser(auth()->id());
                    if (! in_array($stageKey, $allowed, true)) {
                        $stageCounts[$stageKey] = 0;
                        continue;
                    }
                }
                $stageCounts[$stageKey] = ProductionJob::where('current_stage', $stageKey)->count();
            }
        }

        return view('home.index', compact(
            'sells_chart_1', 'sells_chart_2', 'widgets', 'all_locations',
            'common_settings', 'is_admin', 'showProduction', 'productionStages',
            'activeJobs', 'stageCounts', 'todoWidget', 'attendanceToday', 'myOt', 'myWork',
            'canSeeDueCheques', 'dueChequeCount', 'overdueChequeCount', 'dueSoonChequeCount',
            'rawPurchaseDueCount', 'overdueCheques', 'dueSoonCheques',
            'canSeeOutstandingPayments', 'outstandingPayments', 'outstandingPaymentsCount', 'outstandingPaymentsTotal'
        ));
    }

    private function canSeeDueCheques($user, bool $isAdmin): bool
    {
        if ($isAdmin) {
            return true;
        }

        return $user->can('accounting.map_transactions')
            || $user->can('accounting.manage_accounts')
            || $user->can('accounting.chart_of_accounts.index')
            || $user->can('accounting.journal_entries.index')
            || $user->can('purchase.view')
            || $user->can('purchase.create');
    }

    private function pendingChequeBaseQuery(int $businessId)
    {
        $query = InventoryPurchasePayment::query()
            ->join('inventory_purchases', 'inventory_purchases.id', '=', 'inventory_purchase_payments.inventory_purchase_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'inventory_purchases.contact_id')
            ->where('inventory_purchases.business_id', $businessId)
            ->where('inventory_purchase_payments.method', 'cheque')
            ->whereNotNull('inventory_purchase_payments.cheque_date');

        if (Schema::hasColumn('inventory_purchase_payments', 'cheque_cleared_at')) {
            $query->whereNull('inventory_purchase_payments.cheque_cleared_at');
        }

        return $query;
    }

    private function applyChequeHorizon($query, string $horizon)
    {
        $today = now()->toDateString();
        if ($horizon === 'overdue') {
            return $query->whereDate('inventory_purchase_payments.cheque_date', '<', $today);
        }
        if ($horizon === 'due_soon') {
            return $query->whereDate('inventory_purchase_payments.cheque_date', '>=', $today)
                ->whereDate('inventory_purchase_payments.cheque_date', '<=', now()->addDays(7)->toDateString());
        }

        return $query;
    }

    private function countPendingPurchaseCheques(int $businessId, string $horizon): int
    {
        try {
            if (
                ! Schema::hasTable('inventory_purchase_payments')
                || ! Schema::hasColumn('inventory_purchase_payments', 'cheque_date')
            ) {
                return 0;
            }

            $query = $this->pendingChequeBaseQuery($businessId);
            $this->applyChequeHorizon($query, $horizon);

            return (int) $query->count();
        } catch (\Throwable $e) {
            \Log::warning('home pending cheque count failed: '.$e->getMessage());

            return 0;
        }
    }

    private function listPendingPurchaseCheques(int $businessId, string $horizon, int $limit = 8)
    {
        try {
            if (
                ! Schema::hasTable('inventory_purchase_payments')
                || ! Schema::hasColumn('inventory_purchase_payments', 'cheque_date')
            ) {
                return collect();
            }

            $query = $this->pendingChequeBaseQuery($businessId);
            $this->applyChequeHorizon($query, $horizon);

            return $query
                ->select([
                    'inventory_purchase_payments.id',
                    'inventory_purchase_payments.amount',
                    'inventory_purchase_payments.cheque_number',
                    'inventory_purchase_payments.cheque_date',
                    'inventory_purchases.id as purchase_id',
                    'inventory_purchases.ref_no',
                    DB::raw("COALESCE(contacts.supplier_business_name, contacts.name, '—') as supplier_name"),
                ])
                ->orderBy('inventory_purchase_payments.cheque_date')
                ->limit($limit)
                ->get();
        } catch (\Throwable $e) {
            \Log::warning('home pending cheque list failed: '.$e->getMessage());

            return collect();
        }
    }

    private function countDuePurchaseCheques(int $businessId): int
    {
        return $this->countPendingPurchaseCheques($businessId, 'overdue');
    }

    private function countRawPurchaseDue(int $businessId): int
    {
        try {
            if (
                ! Schema::hasTable('inventory_purchases')
                || ! Schema::hasColumn('inventory_purchases', 'pay_term_number')
            ) {
                return 0;
            }

            $today = \Carbon\Carbon::today();
            $count = 0;
            $rows = \App\InventoryPurchase::query()
                ->where('business_id', $businessId)
                ->whereIn('payment_status', ['due', 'partial'])
                ->whereNotNull('pay_term_number')
                ->whereNotNull('pay_term_type')
                ->get();

            foreach ($rows as $purchase) {
                if ($purchase->amountDue() <= 0.009) {
                    continue;
                }
                $dueDate = $purchase->dueDate();
                if (! $dueDate) {
                    continue;
                }
                $days = $today->diffInDays($dueDate, false);
                if ($dueDate->lt($today) || $days <= 7) {
                    $count++;
                }
            }

            return $count;
        } catch (\Throwable $e) {
            \Log::warning('home raw purchase due count failed: '.$e->getMessage());

            return 0;
        }
    }

    private function outstandingSalesBaseQuery(int $businessId)
    {
        return Transaction::query()
            ->where('transactions.business_id', $businessId)
            ->where('transactions.type', 'sell')
            ->where('transactions.status', 'final')
            ->whereIn('transactions.payment_status', ['due', 'partial']);
    }

    private function listOutstandingSalePayments(int $businessId, int $limit = 8)
    {
        try {
            return $this->outstandingSalesBaseQuery($businessId)
                ->leftJoin('contacts', 'contacts.id', '=', 'transactions.contact_id')
                ->leftJoin('transaction_payments', 'transaction_payments.transaction_id', '=', 'transactions.id')
                ->groupBy(
                    'transactions.id',
                    'transactions.invoice_no',
                    'transactions.transaction_date',
                    'transactions.final_total',
                    'contacts.name',
                    'contacts.mobile',
                    'contacts.supplier_business_name'
                )
                ->orderBy('transactions.transaction_date')
                ->limit($limit)
                ->select([
                    'transactions.id',
                    'transactions.invoice_no',
                    'transactions.transaction_date',
                    'transactions.final_total',
                    DB::raw('COALESCE(SUM(transaction_payments.amount), 0) as total_paid'),
                    DB::raw("COALESCE(contacts.supplier_business_name, contacts.name, '—') as customer_name"),
                    'contacts.mobile',
                ])
                ->get();
        } catch (\Throwable $e) {
            \Log::warning('home outstanding sale payments list failed: '.$e->getMessage());

            return collect();
        }
    }

    private function countOutstandingSalePayments(int $businessId): int
    {
        try {
            return (int) $this->outstandingSalesBaseQuery($businessId)->count();
        } catch (\Throwable $e) {
            \Log::warning('home outstanding sale payments count failed: '.$e->getMessage());

            return 0;
        }
    }

    private function sumOutstandingSalePayments(int $businessId): float
    {
        try {
            $rows = $this->outstandingSalesBaseQuery($businessId)
                ->leftJoin('transaction_payments', 'transaction_payments.transaction_id', '=', 'transactions.id')
                ->groupBy('transactions.id', 'transactions.final_total')
                ->select([
                    'transactions.final_total',
                    DB::raw('COALESCE(SUM(transaction_payments.amount), 0) as total_paid'),
                ])
                ->get();

            return (float) $rows->sum(function ($row) {
                return (float) $row->final_total - (float) $row->total_paid;
            });
        } catch (\Throwable $e) {
            \Log::warning('home outstanding sale payments sum failed: '.$e->getMessage());

            return 0;
        }
    }

    private function buildTodoWidget($user, int $businessId): ?array
    {
        if (! $user || $user->user_type !== 'user' || $user->is_cmmsn_agnt) {
            return null;
        }
        if ((int) $user->business_id !== $businessId) {
            return null;
        }

        $weekStart = EmployeeWeeklyPlan::normalizeWeekStart();
        $plan = EmployeeWeeklyPlan::where('business_id', $businessId)
            ->where('employee_id', $user->id)
            ->where('week_start_date', $weekStart->toDateString())
            ->with('items')
            ->first();

        if (! $plan) {
            return [
                'today'   => 0,
                'overdue' => 0,
                'badges'  => ['stars' => 0, 'super' => 0, 'great' => 0],
                'status'  => ['color' => 'green', 'label' => 'On Track', 'key' => 'on_track'],
                'total'   => 0,
                'done'    => 0,
            ];
        }

        $perf = app(EmployeeTodoPerformance::class);
        $perf->refreshOverdueForPlan($plan);
        $items = $plan->items()->get();
        $todayDow = (int) now()->dayOfWeekIso;

        return [
            'today'   => $items->where('day_of_week', $todayDow)->where('is_completed', false)->count(),
            'overdue' => $items->where('status', 'overdue')->count(),
            'badges'  => $perf->weekBadgeStats($items),
            'status'  => $perf->myStatus($items),
            'total'   => $items->count(),
            'done'    => $items->where('is_completed', true)->count(),
        ];
    }

    private function canViewProductionDashboard(): bool
    {
        $user = auth()->user();

        if ($user->can('send_notifications') || $user->can('production.access')) {
            return true;
        }

        return ProductionStageEmployee::where('user_id', $user->id)->exists();
    }

    /**
     * Retrieves purchase and sell details for a given time period.
     *
     * @return \Illuminate\Http\Response
     */
    public function getTotals()
    {
        if (request()->ajax()) {
            $start = request()->start;
            $end = request()->end;
            $location_id = request()->location_id;
            $business_id = request()->session()->get('user.business_id');

            // get user id parameter
            $created_by = request()->user_id;

            $purchase_details = $this->transactionUtil->getPurchaseTotals($business_id, $start, $end, $location_id, $created_by);

            $sell_details = $this->transactionUtil->getSellTotals($business_id, $start, $end, $location_id, $created_by);

            $total_ledger_discount = $this->transactionUtil->getTotalLedgerDiscount($business_id, $start, $end);

            $purchase_details['purchase_due'] = $purchase_details['purchase_due'] - $total_ledger_discount['total_purchase_discount'];

            $transaction_types = [
                'purchase_return', 'sell_return', 'expense',
            ];

            $transaction_totals = $this->transactionUtil->getTransactionTotals(
                $business_id,
                $transaction_types,
                $start,
                $end,
                $location_id,
                $created_by
            );

            $total_purchase_inc_tax = ! empty($purchase_details['total_purchase_inc_tax']) ? $purchase_details['total_purchase_inc_tax'] : 0;
            $total_purchase_return_inc_tax = $transaction_totals['total_purchase_return_inc_tax'];

            $output = $purchase_details;
            $output['total_purchase'] = $total_purchase_inc_tax;
            $output['total_purchase_return'] = $total_purchase_return_inc_tax;
            $output['total_purchase_return_paid'] = $this->transactionUtil->getTotalPurchaseReturnPaid($business_id, $start, $end, $location_id);

            $total_sell_inc_tax = ! empty($sell_details['total_sell_inc_tax']) ? $sell_details['total_sell_inc_tax'] : 0;
            $total_sell_return_inc_tax = ! empty($transaction_totals['total_sell_return_inc_tax']) ? $transaction_totals['total_sell_return_inc_tax'] : 0;
            $output['total_sell_return_paid'] = $this->transactionUtil->getTotalSellReturnPaid($business_id, $start, $end, $location_id);

            $output['total_sell'] = $total_sell_inc_tax;
            $output['total_sell_return'] = $total_sell_return_inc_tax;

            $output['invoice_due'] = $sell_details['invoice_due'] - $total_ledger_discount['total_sell_discount'];
            $output['total_expense'] = $transaction_totals['total_expense'];

            //NET = TOTAL SALES - INVOICE DUE - EXPENSE
            $output['net'] = $output['total_sell'] - $output['invoice_due'] - $output['total_expense'];

            return $output;
        }
    }

    /**
     * Retrieves sell products whose available quntity is less than alert quntity.
     *
     * @return \Illuminate\Http\Response
     */
    public function getProductStockAlert()
    {
        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $permitted_locations = auth()->user()->permitted_locations();
            $products = $this->productUtil->getProductAlert($business_id, $permitted_locations);

            return Datatables::of($products)
                ->editColumn('product', function ($row) {
                    if ($row->type == 'single') {
                        return $row->product.' ('.$row->sku.')';
                    } else {
                        return $row->product.' - '.$row->product_variation.' - '.$row->variation.' ('.$row->sub_sku.')';
                    }
                })
                ->editColumn('stock', function ($row) {
                    $stock = $row->stock ? $row->stock : 0;

                    return '<span data-is_quantity="true" data-orig-value="'.(float) $stock.'" class="display_currency" data-currency_symbol=false>'.(float) $stock.'</span> '.$row->unit;
                })
                ->removeColumn('sku')
                ->removeColumn('sub_sku')
                ->removeColumn('unit')
                ->removeColumn('type')
                ->removeColumn('product_variation')
                ->removeColumn('variation')
                ->rawColumns([2])
                ->make(false);
        }
    }

    /**
     * Retrieves payment dues for the purchases.
     *
     * @return \Illuminate\Http\Response
     */
    public function getPurchasePaymentDues()
    {
        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $today = \Carbon::now()->format('Y-m-d H:i:s');

            $query = Transaction::join(
                'contacts as c',
                'transactions.contact_id',
                '=',
                'c.id'
            )
                    ->leftJoin(
                        'transaction_payments as tp',
                        'transactions.id',
                        '=',
                        'tp.transaction_id'
                    )
                    ->where('transactions.business_id', $business_id)
                    ->where('transactions.type', 'purchase')
                    ->where('transactions.payment_status', '!=', 'paid')
                    ->whereRaw("DATEDIFF( DATE_ADD( transaction_date, INTERVAL IF(transactions.pay_term_type = 'days', transactions.pay_term_number, 30 * transactions.pay_term_number) DAY), '$today') <= 7");

            //Check for permitted locations of a user
            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $query->whereIn('transactions.location_id', $permitted_locations);
            }

            if (! empty(request()->input('location_id'))) {
                $query->where('transactions.location_id', request()->input('location_id'));
            }

            $dues = $query->select(
                'transactions.id as id',
                'c.name as supplier',
                'c.supplier_business_name',
                'ref_no',
                'final_total',
                DB::raw('SUM(tp.amount) as total_paid')
            )
                        ->groupBy('transactions.id');

            return Datatables::of($dues)
                ->addColumn('due', function ($row) {
                    $total_paid = ! empty($row->total_paid) ? $row->total_paid : 0;
                    $due = $row->final_total - $total_paid;

                    return '<span class="display_currency" data-currency_symbol="true">'.
                    $due.'</span>';
                })
                ->addColumn('action', '@can("purchase.create") <a href="{{action([\App\Http\Controllers\TransactionPaymentController::class, \'addPayment\'], [$id])}}" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-accent add_payment_modal"><i class="fas fa-money-bill-alt"></i> @lang("purchase.add_payment")</a> @endcan')
                ->removeColumn('supplier_business_name')
                ->editColumn('supplier', '@if(!empty($supplier_business_name)) {{$supplier_business_name}}, <br> @endif {{$supplier}}')
                ->editColumn('ref_no', function ($row) {
                    if (auth()->user()->can('purchase.view')) {
                        return  '<a href="#" data-href="'.action([\App\Http\Controllers\PurchaseController::class, 'show'], [$row->id]).'"
                                    class="btn-modal" data-container=".view_modal">'.$row->ref_no.'</a>';
                    }

                    return $row->ref_no;
                })
                ->removeColumn('id')
                ->removeColumn('final_total')
                ->removeColumn('total_paid')
                ->rawColumns([0, 1, 2, 3])
                ->make(false);
        }
    }

    /**
     * Retrieves payment dues for the purchases.
     *
     * @return \Illuminate\Http\Response
     */
    public function getSalesPaymentDues()
    {
        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $today = \Carbon::now()->format('Y-m-d H:i:s');

            $query = Transaction::join(
                'contacts as c',
                'transactions.contact_id',
                '=',
                'c.id'
            )
                    ->leftJoin(
                        'transaction_payments as tp',
                        'transactions.id',
                        '=',
                        'tp.transaction_id'
                    )
                    ->where('transactions.business_id', $business_id)
                    ->where('transactions.type', 'sell')
                    ->where('transactions.payment_status', '!=', 'paid')
                    ->whereNotNull('transactions.pay_term_number')
                    ->whereNotNull('transactions.pay_term_type')
                    ->whereRaw("DATEDIFF( DATE_ADD( transaction_date, INTERVAL IF(transactions.pay_term_type = 'days', transactions.pay_term_number, 30 * transactions.pay_term_number) DAY), '$today') <= 7");

            //Check for permitted locations of a user
            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $query->whereIn('transactions.location_id', $permitted_locations);
            }

            if (! empty(request()->input('location_id'))) {
                $query->where('transactions.location_id', request()->input('location_id'));
            }

            $dues = $query->select(
                'transactions.id as id',
                'c.name as customer',
                'c.supplier_business_name',
                'transactions.invoice_no',
                'final_total',
                DB::raw('SUM(tp.amount) as total_paid')
            )
                        ->groupBy('transactions.id');

            return Datatables::of($dues)
                ->addColumn('due', function ($row) {
                    $total_paid = ! empty($row->total_paid) ? $row->total_paid : 0;
                    $due = $row->final_total - $total_paid;

                    return '<span class="display_currency" data-currency_symbol="true">'.
                    $due.'</span>';
                })
                ->editColumn('invoice_no', function ($row) {
                    if (auth()->user()->can('sell.view')) {
                        return  '<a href="#" data-href="'.action([\App\Http\Controllers\SellController::class, 'show'], [$row->id]).'"
                                    class="btn-modal" data-container=".view_modal">'.$row->invoice_no.'</a>';
                    }

                    return $row->invoice_no;
                })
                ->addColumn('action', '@if(auth()->user()->can("sell.create") || auth()->user()->can("direct_sell.access")) <a href="{{action([\App\Http\Controllers\TransactionPaymentController::class, \'addPayment\'], [$id])}}" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-accent add_payment_modal"><i class="fas fa-money-bill-alt"></i> @lang("purchase.add_payment")</a> @endif')
                ->editColumn('customer', '@if(!empty($supplier_business_name)) {{$supplier_business_name}}, <br> @endif {{$customer}}')
                ->removeColumn('supplier_business_name')
                ->removeColumn('id')
                ->removeColumn('final_total')
                ->removeColumn('total_paid')
                ->rawColumns([0, 1, 2, 3])
                ->make(false);
        }
    }

    public function loadMoreNotifications()
    {
        $notifications = auth()->user()->notifications()->orderBy('created_at', 'DESC')->paginate(10);

        if (request()->input('page') == 1) {
            auth()->user()->unreadNotifications->markAsRead();
        }
        $notifications_data = $this->commonUtil->parseNotifications($notifications);

        return view('layouts.partials.notification_list', compact('notifications_data'));
    }

    /**
     * Function to count total number of unread notifications
     *
     * @return json
     */
    public function getTotalUnreadNotifications()
    {
        $unread_notifications = auth()->user()->unreadNotifications;
        $total_unread = $unread_notifications->count();

        $notification_html = '';
        $modal_notifications = [];
        foreach ($unread_notifications as $unread_notification) {
            if (isset($data['show_popup'])) {
                $modal_notifications[] = $unread_notification;
                $unread_notification->markAsRead();
            }
        }
        if (! empty($modal_notifications)) {
            $notification_html = view('home.notification_modal')->with(['notifications' => $modal_notifications])->render();
        }

        return [
            'total_unread' => $total_unread,
            'notification_html' => $notification_html,
        ];
    }

    private function __chartOptions($title)
    {
        return [
            'yAxis' => [
                'title' => [
                    'text' => $title,
                ],
            ],
            'legend' => [
                'align' => 'right',
                'verticalAlign' => 'top',
                'floating' => true,
                'layout' => 'vertical',
                'padding' => 20,
            ],
        ];
    }

    public function getCalendar()
    {
        $business_id = request()->session()->get('user.business_id');
        $is_admin = $this->restUtil->is_admin(auth()->user(), $business_id);
        $is_superadmin = auth()->user()->can('superadmin');
        if (request()->ajax()) {
            $data = [
                'start_date' => request()->start,
                'end_date' => request()->end,
                'user_id' => ($is_admin || $is_superadmin) && ! empty(request()->user_id) ? request()->user_id : auth()->user()->id,
                'location_id' => ! empty(request()->location_id) ? request()->location_id : null,
                'business_id' => $business_id,
                'events' => request()->events ?? [],
                'color' => '#007FFF',
            ];
            $events = [];

            if (in_array('bookings', $data['events'])) {
                $events = $this->restUtil->getBookingsForCalendar($data);
            }

            $module_events = $this->moduleUtil->getModuleData('calendarEvents', $data);

            foreach ($module_events as $module_event) {
                $events = array_merge($events, $module_event);
            }

            return $events;
        }

        $all_locations = BusinessLocation::forDropdown($business_id)->toArray();
        $users = [];
        if ($is_admin) {
            $users = User::forDropdown($business_id, false);
        }

        $event_types = [
            'bookings' => [
                'label' => __('restaurant.bookings'),
                'color' => '#007FFF',
            ],
        ];
        $module_event_types = $this->moduleUtil->getModuleData('eventTypes');
        foreach ($module_event_types as $module_event_type) {
            $event_types = array_merge($event_types, $module_event_type);
        }

        return view('home.calendar')->with(compact('all_locations', 'users', 'event_types'));
    }

    public function showNotification($id)
    {
        $notification = DatabaseNotification::find($id);

        $data = $notification->data;

        $notification->markAsRead();

        return view('home.notification_modal')->with([
            'notifications' => [$notification],
        ]);
    }

    public function attachMediasToGivenModel(Request $request)
    {
        if ($request->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');

                $model_id = $request->input('model_id');
                $model = $request->input('model_type');
                $model_media_type = $request->input('model_media_type');

                DB::beginTransaction();

                //find model to which medias are to be attached
                $model_to_be_attached = $model::where('business_id', $business_id)
                                        ->findOrFail($model_id);

                Media::uploadMedia($business_id, $model_to_be_attached, $request, 'file', false, $model_media_type);

                DB::commit();

                $output = [
                    'success' => true,
                    'msg' => __('lang_v1.success'),
                ];
            } catch (Exception $e) {
                DB::rollBack();

                \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

                $output = [
                    'success' => false,
                    'msg' => __('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }

    public function getUserLocation($latlng)
    {
        $latlng_array = explode(',', $latlng);

        $response = $this->moduleUtil->getLocationFromCoordinates($latlng_array[0], $latlng_array[1]);

        return ['address' => $response];
    }
}
