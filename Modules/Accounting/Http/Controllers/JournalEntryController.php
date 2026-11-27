<?php

namespace Modules\Accounting\Http\Controllers;

use Modules\Accounting\Entities\PaymentType;
use Modules\Accounting\Entities\BusinessLocation;
use Modules\Accounting\Entities\Currency;
use Modules\Accounting\Entities\PaymentDetail;
use Modules\Accounting\Services\FlashService;
use App\Utils\Util;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\ChartOfAccount;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Services\JournalPaymentAccountSync;
use Yajra\DataTables\Facades\DataTables;

class JournalEntryController extends Controller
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
        $perPage = $request->per_page ?: 20;
        $orderBy = $request->order_by;
        $orderByDir = $request->order_by_dir;
        $search = $request->s;
        $start_date = $request->start_date;
        $end_date = $request->end_date;
        $location_id = $request->location_id;
        $chart_of_account_id = $request->chart_of_account_id;
        $data = JournalEntry::leftJoin("business_locations", "business_locations.id", "journal_entries.location_id")
            ->where('business_locations.business_id', session('business.id'))
            ->leftJoin("chart_of_accounts", "chart_of_accounts.id", "journal_entries.chart_of_account_id")
            ->leftJoin("account_subtypes", "account_subtypes.id", "chart_of_accounts.account_subtype_id")
            ->leftJoin("account_detail_types", "account_detail_types.id", "chart_of_accounts.detail_type_id")
            ->leftJoin("users", "users.id", "journal_entries.created_by_id")
            ->when($orderBy, function (Builder $query) use ($orderBy, $orderByDir) {
                $query->orderBy($orderBy, $orderByDir);
            }, function (Builder $query) {
                $query->orderBy('journal_entries.date', 'desc')
                    ->orderBy('journal_entries.id', 'desc');
            })
            ->when($end_date, function ($query) use ($start_date, $end_date) {
                $query->whereBetween("journal_entries.date", [$start_date, $end_date]);
            })
            ->when($location_id, function ($query) use ($location_id) {
                $query->where("journal_entries.location_id", $location_id);
            })
            ->when($chart_of_account_id, function ($query) use ($chart_of_account_id) {
                $query->where("journal_entries.chart_of_account_id", $chart_of_account_id);
            })
            ->when($search, function (Builder $query) use ($search) {
                $query->where('journal_entries.name', 'like', "%$search%");
                $query->orWhere('journal_entries.id', 'like', "%$search%");
                $query->orWhere('journal_entries.transaction_number', 'like', "%$search%");
                $query->orWhere('business_locations.name', 'like', "%$search%");
                $query->orWhere('users.first_name', 'like', "%$search%");
                $query->orWhere('users.last_name', 'like', "%$search%");
            })
            ->selectRaw("journal_entries.id,
                journal_entries.created_by_id,
                journal_entries.location_id,
                journal_entries.date,
                journal_entries.debit,
                journal_entries.credit,
                journal_entries.transaction_number,
                journal_entries.reversed,
                journal_entries.reversible,
                journal_entries.manual_entry,
                business_locations.name business_location,
                chart_of_accounts.account_type,
                chart_of_accounts.name account_name,
                concat(users.first_name,' ',users.last_name) created_by,
                account_subtypes.name account_subtype,
                account_detail_types.name account_detail_type
                ")
            ->get();

        $chart_of_accounts = ChartOfAccount::all(['id', 'name']);

        return view('accounting::journal_entry.index', compact('data', 'chart_of_accounts'));
    }

    public function get_journal_entries(Request $request)
    {
        $start_date = $request->start_date;
        $end_date = $request->end_date;
        $location_id = $request->location_id;
        $chart_of_account_id = $request->chart_of_account_id;

        $query = DB::table("journal_entries")
            ->leftJoin("business_locations", "business_locations.id", "journal_entries.location_id")
            ->leftJoin("chart_of_accounts", "chart_of_accounts.id", "journal_entries.chart_of_account_id")
            ->leftJoin("users", "users.id", "journal_entries.created_by_id")
            ->when($end_date, function ($query) use ($start_date, $end_date) {
                $query->whereBetween("journal_entries.date", [$start_date, $end_date]);
            })
            ->when($location_id, function ($query) use ($location_id) {
                $query->where("journal_entries.location_id", $location_id);
            })
            ->when($chart_of_account_id, function ($query) use ($chart_of_account_id) {
                $query->where("journal_entries.chart_of_account_id", $chart_of_account_id);
            })
            ->where('business_locations.business_id', session('business.id'))
            ->selectRaw("journal_entries.id,journal_entries.date,journal_entries.debit,journal_entries.credit,journal_entries.transaction_number,business_locations.name business_location,chart_of_accounts.account_type,chart_of_accounts.name account_name,concat(users.first_name,' ',users.last_name) created_by");
        return DataTables::of($query)->editColumn('debit', function ($data) {
            if (!empty($data->debit)) {
                return number_format($data->debit, 2);
            }
        })->editColumn('credit', function ($data) {
            if (!empty($data->credit)) {
                return number_format($data->credit, 2);
            }
        })->editColumn('account_type', function ($data) {
            if ($data->account_type == 'asset') {
                return trans_choice('accounting::general.asset', 1);
            }
            if ($data->account_type == 'expense') {
                return trans_choice('accounting::general.expense', 1);
            }
            if ($data->account_type == 'equity') {
                return trans_choice('accounting::general.equity', 1);
            }
            if ($data->account_type == 'liability') {
                return trans_choice('accounting::general.liability', 1);
            }
            if ($data->account_type == 'income') {
                return trans_choice('accounting::general.income', 1);
            }
        })->editColumn('action', function ($data) {
            $action = '<div class="btn-group"><button type="button" class="btn btn-info btn-xs dropdown-toggle" data-toggle="dropdown" aria-expanded="true"><i class="fa fa-navicon"></i></button> <ul class="dropdown-menu dropdown-menu-right" role="menu">';
            $action .= '<li><a href="' . url('accounting/journal_entry/' . $data->transaction_number . '/show') . '" class="">' . trans_choice('accounting::lang.detail', 2) . '</a></li>';
            $action .= "</ul></li></div>";
            return $action;
        })->editColumn('id', function ($data) {
            return '<a href="' . url('accounting/journal_entry/' . $data->transaction_number . '/show') . '">' . $data->id . '</a>';
        })->rawColumns(['id', 'action'])->make(true);
    }

    /**
     * Show the form for creating a new resource.
     * @return Response
     */
    public function create()
    {
        $chart_of_accounts = ChartOfAccount::forBusiness()->where('active', 1)->orderBy('gl_code')->get();
        $payment_types = PaymentType::getTypesCollection();
        $business_locations = BusinessLocation::getDropdownCollection(session('business.id'));
        $currencies = Currency::all();

        return view('accounting::journal_entry.create', compact('chart_of_accounts', 'payment_types', 'business_locations', 'currencies'));
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Response
     */
    public function store(Request $request)
    {
        $request->validate([
            'location_id' => ['required'],
            'currency_id' => ['required'],
            'journal_entry_data' => ['required', 'array'], // {'debit', 'credit', 'amount', 'notes'}
            'date' => ['required', 'date'],
        ]);

        foreach ($request->journal_entry_data as $data) {
            try {
                DB::beginTransaction();

                $payment_detail = new PaymentDetail();
                $payment_detail->created_by_id = Auth::id();
                $payment_detail->payment_type_id = $request->payment_type_id;
                $payment_detail->transaction_type = 'journal_manual_entry';
                $payment_detail->save();

                //debit account
                $transaction_number = get_uniqid();
                $journal_entry = new JournalEntry();
                $journal_entry->created_by_id = Auth::id();
                $journal_entry->payment_detail_id = $payment_detail->id;
                $journal_entry->transaction_number = $transaction_number;
                $journal_entry->location_id = $request->location_id;
                $journal_entry->currency_id = $request->currency_id;
                $journal_entry->chart_of_account_id = $data['debit'];
                $journal_entry->transaction_type = 'manual_entry';
                $journal_entry->date = $request->date;
                $date = explode('-', $request->date);
                $journal_entry->month = $date[1];
                $journal_entry->year = $date[0];
                $journal_entry->debit = $data['amount'];
                $journal_entry->manual_entry = 1;
                $journal_entry->reversed = 0;
                $journal_entry->reversible = 1;
                $journal_entry->notes = $data['notes'];
                $journal_entry->save();
                $debitEntry = $journal_entry;

                //credit account
                $journal_entry = new JournalEntry();
                $journal_entry->created_by_id = Auth::id();
                $journal_entry->transaction_number = $transaction_number;
                $journal_entry->payment_detail_id = $payment_detail->id;
                $journal_entry->location_id = $request->location_id;
                $journal_entry->currency_id = $request->currency_id;
                $journal_entry->chart_of_account_id = $data['credit'];
                $journal_entry->transaction_type = 'manual_entry';
                $journal_entry->date = $request->date;
                $date = explode('-', $request->date);
                $journal_entry->month = $date[1];
                $journal_entry->year = $date[0];
                $journal_entry->credit = $data['amount'];
                $journal_entry->manual_entry = 1;
                $journal_entry->reversed = 0;
                $journal_entry->reversible = 1;
                $journal_entry->notes = $data['notes'];
                $journal_entry->save();
                $creditEntry = $journal_entry;

                $sync = app(JournalPaymentAccountSync::class);
                $sync->syncEntry($debitEntry);
                $sync->syncEntry($creditEntry);

                activity()
                    ->on($journal_entry)
                    ->withProperties(['id' => $journal_entry->id])
                    ->log('Create Journal Entry');

                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                return (new FlashService())->onException($e)->redirectBackWithInput();
            }
        }

        (new FlashService())->onSave();
        return redirect('accounting/journal_entry');
    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Response
     */
    public function show($id)
    {
        $data = JournalEntry::where('transaction_number', $id)
            ->with('chart_of_account')
            ->with('business_location') //Filtered by business_id session
            ->get();
        return view('accounting::journal_entry.show', compact('data'));
    }

    /**
     * Show the form for editing the specified resource.
     * @param string $transaction_number
     * @return Response
     */
    public function edit($transaction_number)
    {
        if (! auth()->user()->can('accounting.journal_entries.edit')) {
            abort(403, 'Unauthorized action.');
        }

        [$debitEntry, $creditEntry] = $this->findEditableEntries($transaction_number);

        $chart_of_accounts = ChartOfAccount::forBusiness()->where('active', 1)->orderBy('gl_code')->get();
        $business_locations = BusinessLocation::getDropdownCollection(session('business.id'));

        return view('accounting::journal_entry.edit', compact('debitEntry', 'creditEntry', 'chart_of_accounts', 'business_locations'));
    }

    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param string $transaction_number
     * @return Response
     */
    public function update(Request $request, $transaction_number)
    {
        if (! auth()->user()->can('accounting.journal_entries.edit')) {
            abort(403, 'Unauthorized action.');
        }

        $request->validate([
            'location_id' => ['required'],
            'debit' => ['required', 'different:credit'],
            'credit' => ['required'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'date' => ['required', 'date'],
        ]);

        [$debitEntry, $creditEntry] = $this->findEditableEntries($transaction_number);

        try {
            DB::beginTransaction();

            $date = explode('-', $request->date);

            $debitEntry->location_id = $request->location_id;
            $debitEntry->chart_of_account_id = $request->debit;
            $debitEntry->date = $request->date;
            $debitEntry->month = $date[1];
            $debitEntry->year = $date[0];
            $debitEntry->debit = $request->amount;
            $debitEntry->notes = $request->notes;
            $debitEntry->save();

            $creditEntry->location_id = $request->location_id;
            $creditEntry->chart_of_account_id = $request->credit;
            $creditEntry->date = $request->date;
            $creditEntry->month = $date[1];
            $creditEntry->year = $date[0];
            $creditEntry->credit = $request->amount;
            $creditEntry->notes = $request->notes;
            $creditEntry->save();

            $sync = app(JournalPaymentAccountSync::class);
            $sync->syncEntry($debitEntry);
            $sync->syncEntry($creditEntry);

            activity()
                ->on($debitEntry)
                ->withProperties(['id' => $debitEntry->id, 'transaction_number' => $transaction_number])
                ->log('Edit Journal Entry');

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        (new FlashService())->onUpdate();
        return redirect('accounting/journal_entry/'.$transaction_number.'/show');
    }

    /**
     * Remove the specified resource from storage.
     * @param string $transaction_number
     * @return Response
     */
    public function destroy($transaction_number)
    {
        if (! auth()->user()->can('accounting.journal_entries.edit')) {
            abort(403, 'Unauthorized action.');
        }

        $entries = $this->findEditableEntries($transaction_number);

        try {
            DB::beginTransaction();

            $sync = app(JournalPaymentAccountSync::class);
            foreach ($entries as $entry) {
                $sync->removeEntry($entry);
            }

            activity()
                ->withProperties(['transaction_number' => $transaction_number])
                ->log('Delete Journal Entry');

            JournalEntry::whereIn('id', collect($entries)->pluck('id'))->delete();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        (new FlashService())->onDelete();
        return redirect('accounting/journal_entry');
    }

    /**
     * Fetch the debit and credit lines of a manual, non-reversed journal entry
     * for the current business, or abort if it can't be edited/deleted.
     * @param string $transaction_number
     * @return array{0: JournalEntry, 1: JournalEntry}
     */
    private function findEditableEntries($transaction_number)
    {
        $businessId = session('business.id') ?: session('user.business_id');

        $entries = JournalEntry::query()
            ->join('business_locations', 'business_locations.id', '=', 'journal_entries.location_id')
            ->where('journal_entries.transaction_number', $transaction_number)
            ->where('business_locations.business_id', $businessId)
            ->select('journal_entries.*')
            ->get();

        if ($entries->isEmpty()) {
            abort(404, 'Journal entry not found.');
        }

        if ((int) $entries->first()->manual_entry !== 1) {
            abort(403, 'Only manually created journal entries can be edited or deleted.');
        }

        if ((int) $entries->first()->reversed === 1) {
            abort(403, 'This journal entry has already been reversed and cannot be edited or deleted.');
        }

        $debitEntry = $entries->firstWhere(fn ($e) => (float) $e->debit > 0);
        $creditEntry = $entries->firstWhere(fn ($e) => (float) $e->credit > 0);

        if (! $debitEntry || ! $creditEntry) {
            abort(422, 'This journal entry is missing its debit or credit line and cannot be edited here.');
        }

        return [$debitEntry, $creditEntry];
    }

    public function reverse($old_transaction_number)
    {
        if (
            ! auth()->user()->can('accounting.journal_entries.reverse')
            && ! auth()->user()->can('accounting.journal_entries.create')
        ) {
            abort(403, 'Unauthorized action.');
        }

        $businessId = session('business.id') ?: session('user.business_id');

        $entries = JournalEntry::query()
            ->join('business_locations', 'business_locations.id', '=', 'journal_entries.location_id')
            ->where('journal_entries.transaction_number', $old_transaction_number)
            ->where('business_locations.business_id', $businessId)
            ->select('journal_entries.*')
            ->get();

        if ($entries->isEmpty()) {
            (new FlashService())->onWarning('Journal entry not found.');

            return redirect()->back();
        }

        if ((int) $entries->first()->reversed === 1 || (int) $entries->first()->reversible !== 1) {
            (new FlashService())->onWarning('This journal entry is already reversed or cannot be reversed.');

            return redirect()->back();
        }

        $newTransactionNumber = get_uniqid();
        $today = date('Y-m-d');
        $dateParts = explode('-', $today);
        $savedEntry = null;

        try {
            DB::beginTransaction();

            JournalEntry::whereIn('id', $entries->pluck('id'))
                ->update(['reversed' => 1, 'reversible' => 0]);

            foreach ($entries as $key) {
                $reversal = new JournalEntry();
                $reversal->created_by_id = Auth::id();
                $reversal->transaction_number = $newTransactionNumber;
                $reversal->payment_detail_id = $key->payment_detail_id;
                $reversal->location_id = $key->location_id;
                $reversal->currency_id = $key->currency_id;
                $reversal->chart_of_account_id = $key->chart_of_account_id;
                $reversal->transaction_type = $key->transaction_type;
                $reversal->date = $today;
                $reversal->month = $dateParts[1];
                $reversal->year = $dateParts[0];
                $reversal->reference = $key->reference ?: $old_transaction_number;
                $reversal->manual_entry = $key->manual_entry;
                $reversal->reversed = 0;
                $reversal->reversible = 0;
                $reversal->notes = trim('Reversal of '.$old_transaction_number.($key->notes ? ' — '.$key->notes : ''));

                if (! empty($key->debit) && (float) $key->debit > 0) {
                    $reversal->credit = $key->debit;
                } else {
                    $reversal->debit = $key->credit;
                }

                $reversal->save();
                $savedEntry = $reversal;

                // Opposite payment-account line keeps history (net zero with original)
                app(JournalPaymentAccountSync::class)->syncEntry($reversal);
            }

            if ($savedEntry) {
                activity()
                    ->on($savedEntry)
                    ->withProperties([
                        'id' => $savedEntry->id,
                        'reversed_transaction_number' => $old_transaction_number,
                        'new_transaction_number' => $newTransactionNumber,
                    ])
                    ->log('Reverse Journal Entry');
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return (new FlashService())->onException($e)->redirectBackWithInput();
        }

        (new FlashService())->onSuccess('Journal entry reversed successfully.');

        return redirect('accounting/journal_entry/'.$newTransactionNumber.'/show')
            ->with('transaction_number', $newTransactionNumber);
    }
}
