<?php

namespace Modules\Accounting\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\BusinessLocation;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Entities\Currency;
use Modules\Accounting\Entities\PaymentType;
use Modules\Accounting\Entities\Transfer;
use Modules\Accounting\Services\JournalPoster;
use Yajra\DataTables\Facades\DataTables;

/**
 * Transfers between chart accounts (e.g. bank to cash).
 * The old report actions here were duplicates of ReportController; their
 * URLs now redirect there (see routes).
 */
class AccountingController extends Controller
{
    public function transfers()
    {
        $this->authorizeAny(['accounting.view_transfer', 'accounting.add_transfer', 'account.access']);

        $business_id = session()->get('user.business_id');

        if (request()->ajax()) {
            $transfers = Transfer::with(['transfer_from', 'transfer_to', 'transfer_by'])
                ->forBusiness()
                ->orderByDesc('id')
                ->get();

            return DataTables::of($transfers)
                ->editColumn('journal_entry', function ($row) {
                    return '<a href="'.url('accounting/journal_entry/'.$row->journal_transaction_number.'/show').'">'.e($row->journal_transaction_number).'</a>';
                })
                ->editColumn('transfer_from', function ($row) {
                    return '<a href="'.url('accounting/chart_of_account/'.$row->transfer_from_id.'/show').'">'.e($row->transfer_from->name).'</a>';
                })
                ->editColumn('transfer_to', function ($row) {
                    return '<a href="'.url('accounting/chart_of_account/'.$row->transfer_to_id.'/show').'">'.e($row->transfer_to->name).'</a>';
                })
                ->editColumn('transfer_by', function ($row) {
                    return e($row->transfer_by->user_full_name ?? '');
                })
                ->editColumn('amount', function ($row) {
                    return number_format((float) $row->amount, 2);
                })
                ->editColumn('arrow_right', function () {
                    return '<i class="fa fa-arrow-right" aria-hidden="true"></i>';
                })
                ->rawColumns(['journal_entry', 'transfer_from', 'transfer_to', 'arrow_right'])
                ->make(true);
        }

        return view('accounting::transfers.index')->with(compact('business_id'));
    }

    public function create_transfer()
    {
        $this->authorizeAny(['accounting.add_transfer', 'account.access']);

        $chart_of_accounts = ChartOfAccount::forBusiness()->where('active', 1)->orderBy('gl_code')->get();
        $currencies = Currency::all();
        $payment_types = PaymentType::getTypesCollection();
        $business_locations = BusinessLocation::getDropdownCollection(session('business.id'));

        return view('accounting::transfers.create', compact('chart_of_accounts', 'currencies', 'payment_types', 'business_locations'));
    }

    /**
     * Form fields: "debit" = Transfer FROM, "credit" = Transfer TO (legacy names).
     * Money leaves the FROM account (credit) and arrives in the TO account (debit).
     */
    public function store_transfer(Request $request, JournalPoster $poster)
    {
        $this->authorizeAny(['accounting.add_transfer', 'account.access']);

        $businessId = (int) session('business.id');
        $fromId = (int) $request->input('debit');
        $toId = (int) $request->input('credit');
        $amount = round((float) str_replace(',', '', (string) $request->input('amount')), 4);
        $date = $request->input('date') ? date('Y-m-d', strtotime($request->input('date'))) : null;

        $error = null;
        if ($amount <= 0) {
            $error = 'Enter an amount greater than zero.';
        } elseif (! $fromId || ! $toId) {
            $error = 'Choose both the "from" and the "to" account.';
        } elseif ($fromId === $toId) {
            $error = 'The "from" and "to" accounts must be different.';
        } elseif (ChartOfAccount::where('business_id', $businessId)->whereIn('id', [$fromId, $toId])->count() !== 2) {
            $error = 'Account not found.';
        } elseif (! BusinessLocation::where('business_id', $businessId)->where('id', $request->input('location_id'))->exists()) {
            $error = 'Choose a business location.';
        } elseif (! $date) {
            $error = 'Enter the transfer date.';
        }

        if ($error) {
            return response()->json(['success' => false, 'msg' => $error]);
        }

        try {
            DB::beginTransaction();

            $transactionNumber = $poster->post([
                'location_id' => (int) $request->input('location_id'),
                'currency_id' => $request->input('currency_id') ?: session('business.currency_id'),
                'date' => $date,
                'transaction_type' => 'transfer_entry',
                'reference' => $request->input('reference'),
                'notes' => $request->input('notes') ?: 'Transfer',
                'payment_type_id' => $request->input('payment_type_id'),
            ], [
                ['account_id' => $toId, 'debit' => $amount],
                ['account_id' => $fromId, 'credit' => $amount],
            ]);

            $transfer = Transfer::create([
                'journal_transaction_number' => $transactionNumber,
                'transfer_from_id' => $fromId,
                'transfer_to_id' => $toId,
                'transfer_by_id' => Auth::id(),
                'amount' => $amount,
            ]);

            activity()->on($transfer)->withProperties(['id' => $transfer->id])->log('Create Transfer');

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);

            return response()->json(['success' => false, 'msg' => trans('accounting::core.an_error_occurred')]);
        }

        return response()->json(['success' => true, 'msg' => trans_choice('accounting::lang.successfully_saved', 1)]);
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
