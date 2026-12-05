<?php

namespace Modules\Accounting\Http\Controllers;

use Modules\Accounting\Entities\PaymentType;
use Modules\Accounting\Entities\Currency;
use Modules\Accounting\Services\FlashService;
use Modules\Accounting\Entities\PaymentDetail;
use App\Utils\Util;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Accounting\Entities\BusinessLocation;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Services\LedgerRepairService;
use Modules\Accounting\Services\LedgerService;
use Yajra\DataTables\Facades\DataTables;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Accounting\Entities\AccountDetailType;
use Modules\Accounting\Entities\AccountSubtype;
use Modules\Accounting\Entities\AccountType;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Exports\AccountingTableExport;
use PDF;

class ChartOfAccountController extends Controller
{
    private $commonUtil;

    public function __construct(Util $commonUtil)
    {
        $this->commonUtil = $commonUtil;
    }

    /**
     * Display a listing of the resource.
     * @return Response
     */
    public function index(Request $request)
    {
        $this->authorizeAny(['accounting.chart_of_accounts.index', 'accounting.manage_accounts']);

        $data = $this->get_account_chart_data($request);

        // One query for every balance instead of one per account.
        $balances = app(LedgerService::class)->balancesFor((int) session('business.id'), $data->pluck('id')->all());
        foreach ($data as $account) {
            $account->setAttribute('current_balance', $balances[$account->id] ?? 0.0);
        }

        return view('accounting::chart_of_account.index', compact('data'));
    }

    private function get_account_chart_data(Request $request)
    {
        $orderBy = $request->order_by;
        $orderByDir = $request->order_by_dir ?: 'asc';
        $search = $request->s;

        $query = ChartOfAccount::with(['parent', 'account_detail_type', 'account_subtype', 'currency'])
            ->forBusiness(session('business.id'))
            ->when($orderBy, function (Builder $query) use ($orderBy, $orderByDir) {
                $query->orderBy($orderBy, $orderByDir);
            }, function (Builder $query) {
                $query->orderBy('name');
            })
            ->when($search, function (Builder $query) use ($search) {
                $query->where(function (Builder $inner) use ($search) {
                    $inner->where('chart_of_accounts.name', 'like', '%'.$search.'%')
                        ->orWhere('chart_of_accounts.gl_code', 'like', '%'.$search.'%');
                });
            });

        return $query->get();
    }

    /**Export the account data to file*/
    public function export(Request $request)
    {
        $this->authorizeAny(['accounting.chart_of_accounts.index', 'accounting.manage_accounts']);

        $fileName = trans_choice('accounting::general.chart_of_accounts_sheet', 1) . " (" . date('d-m-Y') . ")";

        switch ($request->type) {
            case 'csv':
                return Excel::download(new AccountingTableExport, $fileName . '.csv');
                break;

            case 'excel':
                return Excel::download(new AccountingTableExport, $fileName . '.xlsx');
                break;

            case 'excel_2007':
                return Excel::download(new AccountingTableExport, $fileName . '.xls');
                break;

            case 'pdf':
                $data = $this->get_account_chart_data($request);
                $pdf = PDF::loadView(theme_view_file('accounting::chart_of_account.accounts_chart_pdf'), compact('data'));
                return $pdf->download($fileName . '.pdf');
                break;

            default:
                return back()->with('error', 'An unsupported format was chosen');
                break;
        }
    }

    public function get_chart_of_accounts()
    {
        $this->authorizeAny(['accounting.chart_of_accounts.index', 'accounting.manage_accounts']);

        $query = ChartOfAccount::forBusiness(session('business.id'))->where('active', 1)->orderBy('gl_code');
        return DataTables::of($query)->editColumn('user', function ($data) {
            return $data->first_name . ' ' . $data->last_name;
        })->editColumn('action', function ($data) {
            $action = '<div class="btn-group"><button type="button" class="btn btn-info btn-xs dropdown-toggle" data-toggle="dropdown" aria-expanded="true"><i class="fa fa-navicon"></i></button> <ul class="dropdown-menu dropdown-menu-right" role="menu">';
            $action .= '<li><a href="' . url('accounting/chart_of_account/' . $data->id . '/show') . '" class="">' . trans_choice('accounting::lang.detail', 2) . '</a></li>';
            if (Auth::user()->hasPermissionTo('accounting.chart_of_accounts.edit')) {
                $action .= '<li><a href="' . url('accounting/chart_of_account/' . $data->id . '/edit') . '" class="">' . trans_choice('accounting::lang.edit', 2) . '</a></li>';
            }
            if (Auth::user()->hasPermissionTo('accounting.chart_of_accounts.destroy')) {
                $action .= '<li><form method="post" action="' . url('accounting/chart_of_account/' . $data->id . '/destroy') . '" onsubmit="return confirm(&quot;Delete this account?&quot;);" style="margin:0;"><input type="hidden" name="_token" value="' . csrf_token() . '"><button type="submit" class="btn btn-link" style="padding:3px 20px;">' . trans_choice('accounting::lang.delete', 2) . '</button></form></li>';
            }
            $action .= "</ul></li></div>";
            return $action;
        })->editColumn('id', function ($data) {
            return '<a href="' . url('accounting/chart_of_account/' . $data->id . '/show') . '">' . $data->id . '</a>';
        })->editColumn('name', function ($data) {
            return '<a href="' . url('accounting/chart_of_account/' . $data->id . '/show') . '">' . $data->name . ' ' . $data->last_name . '</a>';
        })->editColumn('account_type', function ($data) {
            if ($data->account_type == "asset") {
                return trans_choice('accounting::general.asset', 1);
            }
            if ($data->account_type == "expense") {
                return trans_choice('accounting::general.expense', 1);
            }
            if ($data->account_type == "equity") {
                return trans_choice('accounting::general.equity', 1);
            }
            if ($data->account_type == "liability") {
                return trans_choice('accounting::general.liability', 1);
            }
            if ($data->account_type == "income") {
                return trans_choice('accounting::general.income', 1);
            }
        })->editColumn('allow_manual', function ($data) {
            if ($data->allow_manual == "1") {
                return trans_choice('accounting::lang.yes', 1);
            }
            if ($data->account_type == "0") {
                return trans_choice('accounting::lang.no', 1);
            }
        })->editColumn('active', function ($data) {
            if ($data->active == "1") {
                return trans_choice('accounting::lang.yes', 1);
            }
            if ($data->active == "0") {
                return trans_choice('accounting::lang.no', 1);
            }
        })->rawColumns(['id', 'name', 'action'])->make(true);
    }

    /**
     * Show the form for creating a new resource.
     * @return Response
     */
    public function create()
    {
        $this->authorizeAny(['accounting.chart_of_accounts.create', 'accounting.manage_accounts']);

        $payment_types = PaymentType::getTypesCollection();
        $currencies = Currency::orderBy('currency')->get();
        $account_types = AccountType::getTypes();
        $account_subtypes = AccountSubtype::forBusiness()->active()->get();
        $account_detail_types = AccountDetailType::forBusiness()->active()->get();
        $chart_of_accounts = ChartOfAccount::forBusiness()->where('active', 1)->orderBy('gl_code')->get();
        $payment_accounts = \App\Account::where('business_id', session('business.id'))
            ->where('is_closed', 0)
            ->orderBy('name')
            ->get(['id', 'name', 'account_number']);

        return view('accounting::chart_of_account.create', compact('payment_types', 'currencies', 'account_types', 'account_subtypes', 'account_detail_types', 'chart_of_accounts', 'payment_accounts'));
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Response
     */
    public function store(Request $request)
    {
        $this->authorizeAny(['accounting.chart_of_accounts.create', 'accounting.manage_accounts']);
        $businessId = (int) session('business.id');

        $request->validate($this->rules($businessId));

        try {
            DB::transaction(function () use ($request, $businessId) {
                $chart_of_account = new ChartOfAccount();
                $this->fill($chart_of_account, $request, $businessId);
                $chart_of_account->save();

                $this->syncOpeningBalance($chart_of_account, $request, $businessId);

                activity()->on($chart_of_account)
                    ->withProperties(['id' => $chart_of_account->id])
                    ->log('Create Chart Of Account');
            });
        } catch (\Exception $e) {
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        (new FlashService())->onSave();
        return redirect('accounting/chart_of_account');
    }

    /** Validation shared by store and update. GL codes are unique within the business. */
    private function rules(int $businessId, ?int $ignoreId = null): array
    {
        $unique = Rule::unique('chart_of_accounts', 'gl_code')->where('business_id', $businessId);
        if ($ignoreId) {
            $unique->ignore($ignoreId);
        }

        return [
            'name' => ['required', 'string', 'max:191'],
            'gl_code' => ['required', 'numeric', $unique],
            'account_type' => ['required', Rule::in(['asset', 'expense', 'equity', 'liability', 'income'])],
            'currency_id' => ['required'],
            'opening_balance' => ['nullable', 'numeric'],
            'account_subtype_id' => ['required'],
            'detail_type_id' => ['required'],
            'parent_id' => ['nullable', Rule::exists('chart_of_accounts', 'id')->where('business_id', $businessId)],
            'payment_account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('business_id', $businessId)],
            'date' => ['nullable', 'date'],
        ];
    }

    private function fill(ChartOfAccount $chart_of_account, Request $request, int $businessId): void
    {
        $chart_of_account->name = $request->name;
        $chart_of_account->parent_id = $request->parent_id ?: null;
        $chart_of_account->gl_code = $request->gl_code;
        $chart_of_account->account_type = $request->account_type;
        $chart_of_account->allow_manual = $request->allow_manual ? 1 : 0;
        $chart_of_account->active = $request->has('active') ? ($request->active ? 1 : 0) : 1;
        $chart_of_account->notes = $request->notes;
        $chart_of_account->business_id = $businessId;
        $chart_of_account->opening_balance = $request->opening_balance ?: 0;
        $chart_of_account->currency_id = $request->currency_id;
        $chart_of_account->payment_type_id = $request->payment_type_id ?: 1;
        $chart_of_account->payment_account_id = $request->payment_account_id ?: null;
        $chart_of_account->account_subtype_id = $request->account_subtype_id;
        $chart_of_account->detail_type_id = $request->detail_type_id;
    }

    /**
     * Post the opening balance as a balanced journal (account on its normal side,
     * Opening Balance Equity on the other). Re-posted when the amount or type changes.
     */
    private function syncOpeningBalance(ChartOfAccount $account, Request $request, int $businessId): void
    {
        $locationId = BusinessLocation::where('business_id', $businessId)->orderBy('id')->value('id');
        if (empty($locationId)) {
            return;
        }

        $existingDate = JournalEntry::where('chart_of_account_id', $account->id)
            ->where('transaction_type', 'opening_balance_entry')
            ->min('date');
        $date = $existingDate ?: ($request->date ? date('Y-m-d', strtotime($request->date)) : date('Y-m-d'));

        app(LedgerRepairService::class)->postOpeningBalance(
            $account,
            (float) ($account->opening_balance ?: 0),
            (int) ($account->currency_id ?: session('business.currency_id')),
            (int) $locationId,
            $businessId,
            $date
        );
    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Response
     */
    public function show($id)
    {
        $this->authorizeAny(['accounting.chart_of_accounts.index', 'accounting.manage_accounts']);
        $chart_of_account = ChartOfAccount::with(['journal_entries' => function ($q) {
            $q->where('reversed', 0)->orderBy('date')->orderBy('id');
        }])->forBusiness()->findOrFail($id);
        return view('accounting::chart_of_account.show', compact('chart_of_account'));
    }

    /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Response
     */
    public function edit($id)
    {
        $this->authorizeAny(['accounting.chart_of_accounts.edit', 'accounting.manage_accounts']);
        // Inactive accounts can be edited too (that is how they are re-activated).
        $chart_of_account = ChartOfAccount::forBusiness()->findOrFail($id);
        $payment_types = PaymentType::getTypesCollection();
        $currencies = Currency::orderBy('currency')->get();
        $account_types = AccountType::getTypes();
        $account_subtypes = AccountSubtype::forBusiness()->active()->get();
        $account_detail_types = AccountDetailType::forBusiness()->active()->get();
        $chart_of_accounts = ChartOfAccount::forBusiness()->where('active', 1)->where('id', '!=', $id)->orderBy('gl_code')->get();
        $payment_accounts = \App\Account::where('business_id', session('business.id'))
            ->where('is_closed', 0)
            ->orderBy('name')
            ->get(['id', 'name', 'account_number']);

        return view('accounting::chart_of_account.edit', compact('chart_of_account', 'payment_types', 'currencies', 'account_types', 'account_subtypes', 'account_detail_types', 'chart_of_accounts', 'payment_accounts'));
    }

    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param int $id
     * @return Response
     */
    public function update(Request $request, $id)
    {
        $this->authorizeAny(['accounting.chart_of_accounts.edit', 'accounting.manage_accounts']);
        $businessId = (int) session('business.id');

        $chart_of_account = ChartOfAccount::forBusiness()->findOrFail($id);
        $request->validate($this->rules($businessId, (int) $chart_of_account->id));

        if ((int) $request->parent_id === (int) $chart_of_account->id) {
            return back()->withInput()->withErrors(['parent_id' => 'An account cannot be its own parent.']);
        }

        try {
            DB::transaction(function () use ($request, $chart_of_account, $businessId) {
                $oldOpening = round((float) $chart_of_account->opening_balance, 4);
                $oldType = $chart_of_account->account_type;

                $this->fill($chart_of_account, $request, $businessId);
                $chart_of_account->save();

                if ($oldOpening !== round((float) $chart_of_account->opening_balance, 4) || $oldType !== $chart_of_account->account_type) {
                    $this->syncOpeningBalance($chart_of_account, $request, $businessId);
                }

                activity()->on($chart_of_account)
                    ->withProperties(['id' => $chart_of_account->id])
                    ->log('Update Chart Of Account');
            });
        } catch (\Exception $e) {
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        (new FlashService())->onUpdate();
        return redirect('accounting/chart_of_account');
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Response
     */
    public function destroy($id)
    {
        $this->authorizeAny(['accounting.chart_of_accounts.destroy', 'accounting.manage_accounts']);
        $chart_of_account = ChartOfAccount::forBusiness()->findOrFail($id);

        // Only the opening balance journal may exist; anything else means the account is in use.
        $inUse = JournalEntry::where('chart_of_account_id', $chart_of_account->id)
            ->where('transaction_type', '!=', 'opening_balance_entry')
            ->exists();
        $hasChildren = ChartOfAccount::where('parent_id', $chart_of_account->id)->exists();
        $isLoan = \Illuminate\Support\Facades\Schema::hasTable('accounting_loans')
            && DB::table('accounting_loans')->where('liability_account_id', $chart_of_account->id)->exists();

        if ($inUse || $hasChildren || $isLoan) {
            (new FlashService())->onWarning('"'.$chart_of_account->name.'" has journal entries, sub-accounts or a loan, so it cannot be deleted. Edit it and untick Active instead.');

            return redirect()->back();
        }

        DB::transaction(function () use ($chart_of_account) {
            app(LedgerRepairService::class)->postOpeningBalance(
                $chart_of_account, 0, (int) session('business.currency_id'), 0, (int) session('business.id')
            );
            $chart_of_account->delete();
        });

        activity()->on($chart_of_account)
            ->withProperties(['id' => $chart_of_account->id])
            ->log('Delete Chart Of Account');
        (new FlashService())->onDelete();
        return redirect()->back();
    }

    private function authorizeAny(array $permissions): void
    {
        foreach ($permissions as $permission) {
            if (auth()->user()->can($permission)) {
                return;
            }
        }
        abort(403, 'Unauthorized action.');
    }
}
