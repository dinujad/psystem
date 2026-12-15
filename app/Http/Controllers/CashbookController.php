<?php

namespace App\Http\Controllers;

use App\Account;
use App\BusinessLocation;
use App\Events\ExpenseCreatedOrModified;
use App\ExpenseCategory;
use App\ProductionJob;
use App\Services\CashBook;
use App\Services\CashDays;
use App\Services\ProductionCostService;
use App\StaffAdvance;
use App\Transaction;
use App\User;
use App\Utils\RawMaterialAccounting;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Accounting\Services\CashbookPoster;

class CashbookController extends Controller
{
    private $transactionUtil;
    private $poster;

    public function __construct(TransactionUtil $transactionUtil, CashbookPoster $poster)
    {
        $this->transactionUtil = $transactionUtil;
        $this->poster = $poster;
    }

    public function index(Request $request, string $book = 'daily')
    {
        $this->checkAccess();
        $businessId = $this->businessId();
        $text = function (string $key) use ($request): string {
            $value = $request->query($key);

            return is_string($value) ? trim($value) : '';
        };

        try {
            RawMaterialAccounting::backfill($businessId); // purchases saved before they were linked to payments
        } catch (\Throwable $e) {
            report($e);
        }

        $cashBook = new CashBook($businessId);
        $period = CashBook::period($text('period') ?: 'day', $text('date'), $text('from'), $text('to'));
        $accounts = Account::forDropdown($businessId, false);
        $petty = Account::where('business_id', $businessId)->where('is_petty_cash', 1)->where('is_closed', 0)->first();
        $filter = [
            'account' => $text('account'), 'method' => $text('method'), 'q' => $text('q'),
            'category' => $text('category'), 'type' => $text('type'),
        ];

        $opening = null;
        if ($book === 'advances') {
            $rows = $cashBook->advances($period['from'], $period['to']);
        } else {
            $accountIds = $book === 'petty' ? ($petty ? [(int) $petty->id] : []) : $this->accountIds($filter['account'], $accounts);
            $rows = $cashBook->rows($book, $period['from'], $period['to'], $accountIds);
            if (in_array($book, ['daily', 'petty'], true)) {
                $opening = $cashBook->opening($period['from'], $accountIds);
            }
        }

        $noAccount = array_filter($rows, function ($row) {
            return ! $row->account && $row->in + $row->out > 0;
        });
        $categories = [];
        foreach ($book === 'expenses' ? $rows : [] as $row) {
            $categories[$row->category] = ($categories[$row->category] ?? 0) + $row->out - $row->in;
        }
        arsort($categories);

        $filtered = array_values(array_filter($rows, function ($row) use ($filter, $book) {
            return $this->matches($row, $filter, $book);
        }));
        $isFiltered = count($filtered) !== count($rows);
        $rows = $filtered;

        if ($book === 'sales') {
            $stages = $cashBook->saleStages(array_column($rows, 'sale_id'))['stage'];
            foreach ($rows as $row) {
                $row->stage = $row->kind === 'sale' ? ($stages[$row->id] ?? null) : null;
            }
        }
        $jobs = in_array($book, ['sales', 'advances'], true) ? $this->jobsOfSales(array_column($rows, 'sale_id')) : [];

        $totals = [
            'in' => round(array_sum(array_column($rows, 'in')), 2),
            'out' => round(array_sum(array_column($rows, 'out')), 2),
        ];
        // A running balance only means something when every movement is listed.
        $opening = $isFiltered ? null : $opening;
        $days = CashBook::byDay($rows, $opening);
        $methods = $this->transactionUtil->payment_types(null, false, $businessId);

        if ($text('export') === 'csv') {
            return $this->csv($book, $period, $opening, $days, $methods, $jobs);
        }

        return view('cashbook.index', [
            'book' => $book,
            'books' => CashBook::BOOKS,
            'period' => $period,
            'filter' => $filter,
            'query' => array_filter($filter) + ($period['type'] === 'range'
                ? ['period' => 'range', 'from' => $period['from'], 'to' => $period['to']]
                : ['period' => $period['type'], 'date' => $period['from']]),
            'days' => $days,
            'totals' => $totals,
            'opening' => $opening,
            'noAccountCount' => count($noAccount),
            // Same rule as the Start / End Day pages: only for users who see every location.
            'canAssign' => $book !== 'advances' && auth()->user()->permitted_locations() == 'all',
            'bills' => in_array($book, ['daily', 'expenses'], true) && ! $isFiltered && $filter['account'] === ''
                ? $cashBook->bills($period['from'], $period['to']) : [],
            'categories' => $categories,
            'accounts' => $accounts,
            'methods' => $methods,
            'jobs' => $jobs,
            'petty' => $petty,
            'pettyBalance' => $book === 'petty' && $petty ? $this->pettyBalance($petty) : 0.0,
            'canAddExpense' => auth()->user()->can('expense.add'),
            'expenseCategories' => $book === 'petty'
                ? ExpenseCategory::where('business_id', $businessId)->whereNull('parent_id')->orderBy('name')->pluck('name', 'id') : [],
            'locations' => $book === 'petty' ? BusinessLocation::forDropdown($businessId) : [],
            'staff' => $book === 'advances' ? User::forDropdown($businessId, false) : [],
            'staffBalances' => $book === 'advances' ? $cashBook->staffBalances() : [],
            'openJobs' => $book === 'advances' ? ProductionJob::whereNull('sale_id')->whereNull('parent_job_id')->notCancelled()->orderByDesc('id')->limit(300)
                ->get(['id', 'job_number', 'title', 'customer_name', 'customer_phone']) : [],
        ]);
    }

    /** Which account is the petty cash box: an existing one, or a new one. */
    public function setPettyAccount(Request $request)
    {
        $this->checkAccess();
        $businessId = $this->businessId();
        $data = $request->validate([
            'account_id' => ['nullable', 'required_without:name', 'integer', $this->accountRule()],
            'name' => ['nullable', 'string', 'max:100'],
        ], ['account_id.required_without' => 'Pick an account, or type a name for a new one.']);

        DB::transaction(function () use ($data, $businessId) {
            $account = ! empty($data['account_id'])
                ? Account::findOrFail($data['account_id'])
                : Account::create([
                    'business_id' => $businessId, 'name' => $data['name'], 'account_number' => 'PETTY', 'created_by' => auth()->id(),
                ]);
            Account::where('business_id', $businessId)->where('is_petty_cash', 1)->update(['is_petty_cash' => 0]);
            Account::where('id', $account->id)->update(['is_petty_cash' => 1]);
        });

        return $this->done('petty', date('Y-m-d'), 'Petty cash account saved.');
    }

    public function topUpPetty(Request $request)
    {
        $this->checkAccess();
        $petty = $this->pettyAccount();
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'from_account' => ['required', 'integer', 'not_in:'.$petty->id, $this->accountRule()],
            'note' => ['nullable', 'string', 'max:150'],
        ], ['from_account.required' => 'Pick the account the money came from.']);

        if ($this->dayIsClosed($data['date'])) {
            return $this->refuse('That day is ended in the cashbook. Reopen it first.');
        }

        DB::transaction(function () use ($data, $petty) {
            $this->poster->transfer($this->businessId(), (int) $data['from_account'], (int) $petty->id,
                round((float) $data['amount'], 2), $data['date'], 'Petty cash top-up', $data['note'] ?? null);
        });

        return $this->done('petty', $data['date'], 'Petty cash topped up.');
    }

    /** Saved as a normal expense paid from the petty cash account. */
    public function addPettyExpense(Request $request)
    {
        $this->checkAccess();
        abort_unless(auth()->user()->can('expense.add'), 403, 'Unauthorized action.');
        $businessId = $this->businessId();
        $petty = $this->pettyAccount();
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('business_id', $businessId)],
            'location_id' => ['required', 'integer', Rule::exists('business_locations', 'id')->where('business_id', $businessId)],
            'note' => ['required', 'string', 'max:190'],
            'document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.(config('constants.document_size_limit') / 1000)],
        ], [
            'note.required' => 'Write what the money was spent on.',
            'expense_category_id.required' => 'Pick an expense category.',
        ]);

        if ($this->dayIsClosed($data['date'])) {
            return $this->refuse('That day is ended in the cashbook. Reopen it first.');
        }

        $amount = round((float) $data['amount'], 2);
        $balance = $this->pettyBalance($petty);
        if ($amount > $balance + 0.005) {
            return $this->refuse('Petty cash has only Rs. '.number_format($balance, 2).'. Top it up first.');
        }

        $paidOn = $data['date'].' '.date('H:i:s');
        $request->merge(['transaction_date' => $paidOn, 'final_total' => $amount, 'additional_notes' => $data['note'], 'payment' => []]);

        DB::transaction(function () use ($request, $businessId, $petty, $amount, $paidOn, $data) {
            $expense = $this->transactionUtil->createExpense($request, $businessId, auth()->id(), false);
            $this->transactionUtil->createOrUpdatePaymentLines($expense, [[
                'amount' => $amount, 'method' => 'cash', 'paid_on' => $paidOn, 'account_id' => $petty->id, 'note' => $data['note'],
            ]], $businessId, null, false);
            $this->transactionUtil->updatePaymentStatus($expense->id, $expense->final_total);
            $this->transactionUtil->activityLog($expense, 'added');
            event(new ExpenseCreatedOrModified($expense));
        });

        return $this->done('petty', $data['date'], 'Petty cash expense saved.');
    }

    public function addStaffAdvance(Request $request)
    {
        $this->checkAccess();
        $businessId = $this->businessId();
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('business_id', $businessId)],
            'type' => ['required', Rule::in([StaffAdvance::GIVEN, StaffAdvance::RETURNED, StaffAdvance::SALARY])],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'account_id' => ['nullable', 'required_unless:type,'.StaffAdvance::SALARY, 'integer', $this->accountRule()],
            'note' => ['nullable', 'string', 'max:150'],
        ], [
            'user_id.required' => 'Pick the staff member.',
            'account_id.required_unless' => 'Pick the account the money moved through.',
        ]);

        if ($this->dayIsClosed($data['date'])) {
            return $this->refuse('That day is ended in the cashbook. Reopen it first.');
        }

        $amount = round((float) $data['amount'], 2);
        if ($data['type'] !== StaffAdvance::GIVEN) {
            $owes = StaffAdvance::outstanding($businessId, (int) $data['user_id']);
            if ($amount > $owes + 0.005) {
                return $this->refuse('This person owes only Rs. '.number_format($owes, 2).'.');
            }
        }

        DB::transaction(function () use ($data, $businessId, $amount) {
            $advance = StaffAdvance::create([
                'business_id' => $businessId,
                'user_id' => $data['user_id'],
                'type' => $data['type'],
                'date' => $data['date'],
                'amount' => $amount,
                'account_id' => $data['type'] === StaffAdvance::SALARY ? null : $data['account_id'],
                'note' => $data['note'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $this->poster->staffAdvance($advance, trim($advance->employee->user_full_name));
        });

        return $this->done('advances', $data['date'], 'Staff advance saved.');
    }

    public function deleteStaffAdvance(int $id)
    {
        $this->checkAccess();
        $advance = StaffAdvance::where('business_id', $this->businessId())->findOrFail($id);
        $date = $advance->date->format('Y-m-d');
        if ($this->dayIsClosed($date)) {
            return $this->refuse('That day is ended in the cashbook. Reopen it first.');
        }

        if ($advance->type === StaffAdvance::GIVEN
            && StaffAdvance::outstanding($this->businessId(), (int) $advance->user_id) < $advance->amount - 0.005) {
            return $this->refuse('Part of this advance is already paid back. Delete those entries first.');
        }

        DB::transaction(function () use ($advance) {
            $this->poster->removeStaffAdvance($advance);
        });

        return $this->done('advances', $date, 'Entry deleted.');
    }

    /** Which invoice a production job is for. */
    public function linkJob(Request $request)
    {
        $this->checkAccess();
        $data = $request->validate([
            'sale_id' => ['required', 'integer'],
            'job_id' => ['required', 'integer'],
        ], ['job_id.required' => 'Pick the production job.']);

        $sale = Transaction::where('business_id', $this->businessId())->whereIn('type', ['sell', 'sales_order'])->findOrFail($data['sale_id']);
        $job = ProductionJob::whereNull('sale_id')->findOrFail($data['job_id']);
        $job->sale_id = $sale->id;
        $job->save();

        return back()->with('status', ['success' => 1, 'msg' => $job->job_number.' linked to invoice '.$sale->invoice_no.'.']);
    }

    public function unlinkJob(int $id)
    {
        $this->checkAccess();
        $job = ProductionJob::findOrFail($id);
        abort_unless(Transaction::where('business_id', $this->businessId())->where('id', $job->sale_id)->exists(), 404);
        $job->sale_id = null;
        $job->no_auto_link = true;
        $job->save();

        return back()->with('status', ['success' => 1, 'msg' => $job->job_number.' is no longer linked to an invoice.']);
    }

    /** sale id => jobs with their stage and what they have cost so far. */
    private function jobsOfSales(array $saleIds): array
    {
        $saleIds = array_unique(array_filter($saleIds));
        if (! $saleIds) {
            return [];
        }
        $costs = app(ProductionCostService::class);
        $result = [];
        $jobs = ProductionJob::with(['materials', 'stageHistory', 'parent'])->notCancelled()
            ->where(function ($q) use ($saleIds) {
                $q->whereIn('sale_id', $saleIds)->orWhereHas('parent', fn ($main) => $main->whereIn('sale_id', $saleIds));
            })->get();
        foreach ($jobs as $job) {
            $result[$job->sale_id ?: $job->parent->sale_id][] = (object) [
                'id' => $job->id,
                'number' => $job->job_number,
                'stage' => ProductionJob::allStages()[$job->current_stage] ?? $job->current_stage,
                'done' => $job->current_stage === 'completed',
                'cost' => round($costs->totalCost($job), 2),
            ];
        }

        return $result;
    }

    /** null = everything. Users limited to some locations only see the accounts of those locations. */
    private function accountIds(string $chosen, array $accounts): ?array
    {
        $limited = auth()->user()->permitted_locations() !== 'all';
        if ($chosen === 'none' && ! $limited) {
            return [0];
        }
        if ($chosen !== '' && isset($accounts[$chosen])) {
            return [(int) $chosen];
        }

        return $limited ? array_map('intval', array_keys($accounts)) : null;
    }

    private function matches(object $row, array $filter, string $book): bool
    {
        if ($filter['method'] !== '' && $row->method !== $filter['method']) {
            return false;
        }
        if ($filter['category'] !== '' && $book === 'expenses' && $row->category !== $filter['category']) {
            return false;
        }
        if ($filter['type'] !== '' && $book === 'advances' && $row->kind !== $filter['type']) {
            return false;
        }

        return $filter['q'] === ''
            || mb_stripos(implode(' ', [$row->title, $row->party, $row->ref, $row->note, $row->cheque]), $filter['q']) !== false;
    }

    private function csv(string $book, array $period, ?float $opening, array $days, array $methods, array $jobs)
    {
        // A leading = + - @ would run as a formula in Excel.
        $safe = function ($value) {
            $value = (string) $value;

            return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
        };
        $name = 'cashbook-'.$book.'-'.$period['from'].($period['to'] !== $period['from'] ? '-to-'.$period['to'] : '').'.csv';

        return response()->streamDownload(function () use ($opening, $days, $methods, $jobs, $safe) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF"); // so Excel reads Sinhala text correctly
            fputcsv($file, ['Date', 'Details', 'Name', 'Reference', 'Note', 'Production job', 'Category', 'Method', 'Account', 'Cash in', 'Cash out', 'Balance']);
            if ($opening !== null) {
                fputcsv($file, ['', 'Opening balance', '', '', '', '', '', '', '', '', '', number_format($opening, 2, '.', '')]);
            }
            foreach ($days as $day) {
                foreach ($day->rows as $row) {
                    $job = implode(', ', array_map(function ($job) {
                        return $job->number.' ('.$job->stage.')';
                    }, $jobs[$row->sale_id] ?? []));
                    fputcsv($file, array_merge(
                        array_map($safe, [$day->date, $row->title, $row->party, $row->ref, $row->note, $job, $row->category,
                            $methods[$row->method] ?? $row->method, $row->account]),
                        [number_format($row->in, 2, '.', ''), number_format($row->out, 2, '.', ''),
                            $row->balance === null ? '' : number_format($row->balance, 2, '.', '')]
                    ));
                }
            }
            fclose($file);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function pettyAccount(): Account
    {
        return Account::where('business_id', $this->businessId())->where('is_petty_cash', 1)->where('is_closed', 0)->firstOrFail();
    }

    /** In the box now (everything up to the end of today). */
    private function pettyBalance(Account $petty): float
    {
        return (new CashBook($this->businessId()))->opening(date('Y-m-d', strtotime('+1 day')), [(int) $petty->id]);
    }

    private function dayIsClosed(string $date): bool
    {
        return (new CashDays($this->businessId(), new CashBook($this->businessId())))->isClosed($date);
    }

    private function accountRule()
    {
        return Rule::exists('accounts', 'id')->where('business_id', $this->businessId())->where('is_closed', 0)->whereNull('deleted_at');
    }

    private function refuse(string $message)
    {
        return back()->withInput()->with('status', ['success' => 0, 'msg' => $message]);
    }

    private function done(string $book, string $date, string $message)
    {
        return redirect()->route('cashbook.index', ['book' => $book, 'period' => 'month', 'date' => $date])
            ->with('status', ['success' => 1, 'msg' => $message]);
    }

    private function checkAccess(): void
    {
        abort_unless(auth()->user()->can('account.access'), 403, 'Unauthorized action.');
    }

    private function businessId(): int
    {
        return (int) session('user.business_id');
    }
}
