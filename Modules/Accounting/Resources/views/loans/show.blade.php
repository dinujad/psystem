@extends('accounting::layouts.app')
@section('title', 'Loan ' . $loan->loan_no)

@section('content')
    @include('accounting::layouts.nav')

    @component('accounting::components.section_header')
        @slot('title')
            {{ trans_choice('accounting::general.accounting', 1) }}
        @endslot
        @slot('subtitle')
            Loan {{ $loan->loan_no }}
        @endslot
    @endcomponent

    <section class="content no-print">
        <div class="row">
            @component('accounting::components.box')
                @slot('title')
                    {{ $loan->loan_no }} — {{ $loan->lender_name }}
                    @if ($loan->isClosed())
                        <span class="label label-success" style="margin-left:6px;">Paid off {{ optional($loan->closed_at)->format('Y-m-d') }}</span>
                    @else
                        <span class="label label-warning" style="margin-left:6px;">Active</span>
                    @endif
                @endslot
                @slot('header')
                    <div class="box-tools">
                        <a href="{{ url('accounting/loans') }}" class="btn btn-sm btn-default"><i class="fa fa-arrow-left"></i> All loans</a>
                        @if ($loan->liabilityAccount->id)
                            <a href="{{ url('accounting/chart_of_account/' . $loan->liability_account_id . '/show') }}" class="btn btn-sm btn-default">
                                <i class="fa fa-book"></i> Loan account ledger
                            </a>
                        @endif
                        @can('accounting.loans.edit')
                            <a href="{{ url('accounting/loans/' . $loan->id . '/edit') }}" class="btn btn-sm btn-default"><i class="fa fa-edit"></i> Edit</a>
                        @endcan
                        @can('accounting.loans.delete')
                            @if ($loan->payments->isEmpty())
                                <form method="post" action="{{ url('accounting/loans/' . $loan->id . '/destroy') }}" style="display:inline;"
                                    onsubmit="return confirm('Delete this loan? Its journal entry and its own account will be removed.');">
                                    {{ csrf_field() }}
                                    <button type="submit" class="btn btn-sm btn-danger"><i class="fa fa-trash"></i> Delete</button>
                                </form>
                            @endif
                        @endcan
                    </div>
                @endslot
                @slot('body')
                    <div class="row" style="margin-bottom:10px;">
                        @foreach ([
                            [$loan->is_existing_loan ? 'Balance brought in' : 'Loan amount', $loan->principal_amount, '#3c8dbc'],
                            ['Principal repaid', $totals['principal'], '#059669'],
                            ['Interest paid', $totals['interest'], '#1d4ed8'],
                            ['Charges paid', $totals['charges'], '#6b7280'],
                            ['Still owed', $outstanding, '#991b1b'],
                        ] as [$label, $value, $color])
                            <div class="col-md-2 col-sm-4 col-xs-6">
                                <div style="background:#fff;border:1px solid #e5e7eb;border-left:4px solid {{ $color }};border-radius:10px;padding:12px 14px;margin-bottom:10px;">
                                    <div style="font-size:12px;color:#6b7280;font-weight:700;">{{ $label }}</div>
                                    <div style="font-size:19px;font-weight:800;color:{{ $color }};">@format_currency($value)</div>
                                </div>
                            </div>
                        @endforeach
                        @if ($installment > 0)
                            <div class="col-md-2 col-sm-4 col-xs-6">
                                <div style="background:#fff;border:1px solid #e5e7eb;border-left:4px solid #b45309;border-radius:10px;padding:12px 14px;margin-bottom:10px;">
                                    <div style="font-size:12px;color:#6b7280;font-weight:700;">Monthly installment</div>
                                    <div style="font-size:19px;font-weight:800;color:#b45309;">@format_currency($installment)</div>
                                </div>
                            </div>
                        @endif
                    </div>

                    <table class="table table-condensed" style="max-width:900px;">
                        <tr>
                            <th style="width:22%;">Lender</th>
                            <td>{{ $loan->lender_name }} <span class="text-muted">({{ $loan->lenderTypeLabel() }})</span></td>
                            <th style="width:22%;">Lender's loan no.</th>
                            <td>{{ $loan->facility_ref ?: '—' }}</td>
                        </tr>
                        <tr>
                            <th>{{ $loan->is_existing_loan ? 'Balance as at' : 'Received on' }}</th>
                            <td>{{ optional($loan->start_date)->format('Y-m-d') }}</td>
                            <th>{{ $loan->is_existing_loan ? 'Brought in against' : 'Received into' }}</th>
                            <td>{{ $loan->receivedAccount->name ?: '—' }}</td>
                        </tr>
                        <tr>
                            <th>Interest</th>
                            <td>{{ rtrim(rtrim(number_format($loan->interest_rate, 4), '0'), '.') }}% per year,
                                {{ $loan->interest_method === 'flat' ? 'flat rate' : 'reducing balance' }}</td>
                            <th>Term</th>
                            <td>{{ $loan->term_months ? $loan->term_months . ' months' : 'No fixed term' }}</td>
                        </tr>
                        <tr>
                            <th>Loan account</th>
                            <td>{{ $loan->liabilityAccount->name ?: '—' }}</td>
                            <th>Location</th>
                            <td>{{ $loan->location->name ?: '—' }}</td>
                        </tr>
                        @if ($loan->is_existing_loan && $loan->original_amount)
                            <tr>
                                <th>Original loan amount</th>
                                <td colspan="3">@format_currency($loan->original_amount)</td>
                            </tr>
                        @endif
                        @if ($loan->notes)
                            <tr>
                                <th>Notes</th>
                                <td colspan="3">{!! nl2br(e($loan->notes)) !!}</td>
                            </tr>
                        @endif
                    </table>
                @endslot
            @endcomponent
        </div>

        @can('accounting.loans.record_payment')
            @if (!$loan->isClosed())
                <div class="row">
                    @component('accounting::components.box')
                        @slot('title')
                            Record a repayment
                        @endslot
                        @slot('body')
                            <p class="text-muted small" style="margin-top:0;">
                                Pre-filled with the expected split for this month. Change it to match the bank statement —
                                principal reduces what is owed; interest and charges are business expenses.
                            </p>
                            <form method="post" action="{{ url('accounting/loans/' . $loan->id . '/payments') }}" id="loan_payment_form">
                                {{ csrf_field() }}
                                <div class="row">
                                    <div class="col-md-2">
                                        <div class="form-group">
                                            <label>Date paid *</label>
                                            <input type="date" name="payment_date" class="form-control" required
                                                value="{{ old('payment_date', now()->format('Y-m-d')) }}">
                                        </div>
                                    </div>
                                    <div class="col-md-2">
                                        <div class="form-group">
                                            <label>Principal</label>
                                            <input type="number" step="0.01" min="0" name="principal_amount" class="form-control lp-part"
                                                value="{{ old('principal_amount', $suggested['principal']) }}">
                                            <p class="help-block small">Owed: @format_currency($outstanding)</p>
                                        </div>
                                    </div>
                                    <div class="col-md-2">
                                        <div class="form-group">
                                            <label>Interest</label>
                                            <input type="number" step="0.01" min="0" name="interest_amount" class="form-control lp-part"
                                                value="{{ old('interest_amount', $suggested['interest']) }}">
                                        </div>
                                    </div>
                                    <div class="col-md-2">
                                        <div class="form-group">
                                            <label>Charges / penalty</label>
                                            <input type="number" step="0.01" min="0" name="charges_amount" class="form-control lp-part"
                                                value="{{ old('charges_amount', 0) }}">
                                        </div>
                                    </div>
                                    <div class="col-md-2">
                                        <div class="form-group">
                                            <label>Total paid</label>
                                            <input type="text" id="lp_total" class="form-control" readonly style="font-weight:700;">
                                        </div>
                                    </div>
                                    <div class="col-md-2">
                                        <div class="form-group">
                                            <label>Paid from *</label>
                                            <select name="paid_from_account_id" class="form-control" required>
                                                <option value="">— Select —</option>
                                                @foreach ($bankAccounts as $account)
                                                    <option value="{{ $account->id }}"
                                                        {{ (old('paid_from_account_id', $loan->is_existing_loan ? null : $loan->received_account_id) == $account->id) ? 'selected' : '' }}>
                                                        {{ $account->name }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-3">
                                        <div class="form-group">
                                            <label>Reference (cheque / slip no.)</label>
                                            <input type="text" name="reference" class="form-control" maxlength="191" value="{{ old('reference') }}">
                                        </div>
                                    </div>
                                    <div class="col-md-7">
                                        <div class="form-group">
                                            <label>Notes</label>
                                            <input type="text" name="notes" class="form-control" maxlength="2000" value="{{ old('notes') }}">
                                        </div>
                                    </div>
                                    <div class="col-md-2">
                                        <label>&nbsp;</label>
                                        <button type="submit" class="btn btn-primary btn-block">Record repayment</button>
                                    </div>
                                </div>
                            </form>
                        @endslot
                    @endcomponent
                </div>
            @endif
        @endcan

        <div class="row">
            @component('accounting::components.box')
                @slot('title')
                    Repayments
                @endslot
                @slot('body')
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th class="text-right">Principal</th>
                                    <th class="text-right">Interest</th>
                                    <th class="text-right">Charges</th>
                                    <th class="text-right">Total paid</th>
                                    <th>Paid from</th>
                                    <th>Reference</th>
                                    <th>Notes</th>
                                    <th>Journal</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($loan->payments as $payment)
                                    <tr>
                                        <td>{{ optional($payment->payment_date)->format('Y-m-d') }}</td>
                                        <td class="text-right">@format_currency($payment->principal_amount)</td>
                                        <td class="text-right">@format_currency($payment->interest_amount)</td>
                                        <td class="text-right">@format_currency($payment->charges_amount)</td>
                                        <td class="text-right"><b>@format_currency($payment->total_amount)</b></td>
                                        <td>{{ $payment->paidFromAccount->name ?: '—' }}</td>
                                        <td>{{ $payment->reference }}</td>
                                        <td>{{ $payment->notes }}</td>
                                        <td>
                                            @if ($payment->journal_txn_no)
                                                <a href="{{ url('accounting/journal_entry/' . $payment->journal_txn_no . '/show') }}">{{ $payment->journal_txn_no }}</a>
                                            @endif
                                        </td>
                                        <td>
                                            @can('accounting.loans.record_payment')
                                                <form method="post" style="display:inline;"
                                                    action="{{ url('accounting/loans/' . $loan->id . '/payments/' . $payment->id . '/destroy') }}"
                                                    onsubmit="return confirm('Delete this repayment? Its journal entry will be removed and the balance owed goes back up.');">
                                                    {{ csrf_field() }}
                                                    <button type="submit" class="btn btn-xs btn-danger"><i class="fa fa-trash"></i></button>
                                                </form>
                                            @endcan
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="10" class="text-center text-muted">No repayments recorded yet.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                            @if ($loan->payments->isNotEmpty())
                                <tfoot>
                                    <tr style="font-weight:700;">
                                        <td>Total</td>
                                        <td class="text-right">@format_currency($totals['principal'])</td>
                                        <td class="text-right">@format_currency($totals['interest'])</td>
                                        <td class="text-right">@format_currency($totals['charges'])</td>
                                        <td class="text-right">@format_currency($totals['total'])</td>
                                        <td colspan="5"></td>
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </div>

                    @if ($adjustments->isNotEmpty())
                        <h5 style="margin-top:15px;"><b>Other journal entries on this loan's account</b>
                            <small>(posted manually — included in "Still owed")</small></h5>
                        <table class="table table-condensed table-bordered">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Journal</th>
                                    <th class="text-right">Increase owed</th>
                                    <th class="text-right">Decrease owed</th>
                                    <th>Notes</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($adjustments as $entry)
                                    <tr>
                                        <td>{{ $entry->date }}</td>
                                        <td><a href="{{ url('accounting/journal_entry/' . $entry->transaction_number . '/show') }}">{{ $entry->transaction_number }}</a></td>
                                        <td class="text-right">@format_currency((float) $entry->credit)</td>
                                        <td class="text-right">@format_currency((float) $entry->debit)</td>
                                        <td>{{ $entry->notes }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                @endslot
            @endcomponent
        </div>

        @if (!empty($schedule))
            <div class="row">
                @component('accounting::components.box')
                    @slot('title')
                        Expected repayment schedule
                    @endslot
                    @slot('body')
                        <p class="text-muted small" style="margin-top:0;">
                            Calculated from the rate and term — a guide only. The lender's statement is what counts; record
                            actual amounts above.
                        </p>
                        <details>
                            <summary style="cursor:pointer;font-weight:600;margin-bottom:8px;">Show {{ count($schedule) }} installments</summary>
                            <div class="table-responsive">
                                <table class="table table-condensed table-bordered table-striped">
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>Due date</th>
                                            <th class="text-right">Opening balance</th>
                                            <th class="text-right">Installment</th>
                                            <th class="text-right">Interest</th>
                                            <th class="text-right">Principal</th>
                                            <th class="text-right">Closing balance</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($schedule as $line)
                                            <tr>
                                                <td>{{ $line['no'] }}</td>
                                                <td>{{ $line['due_date']->format('Y-m-d') }}</td>
                                                <td class="text-right">@format_currency($line['opening'])</td>
                                                <td class="text-right">@format_currency($line['installment'])</td>
                                                <td class="text-right">@format_currency($line['interest'])</td>
                                                <td class="text-right">@format_currency($line['principal'])</td>
                                                <td class="text-right">@format_currency($line['closing'])</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @endslot
                @endcomponent
            </div>
        @endif
    </section>

    <script>
        (function () {
            var form = document.getElementById('loan_payment_form');
            if (!form) { return; }
            var parts = form.querySelectorAll('.lp-part');
            var total = document.getElementById('lp_total');
            function update() {
                var sum = 0;
                parts.forEach(function (el) { sum += parseFloat(el.value) || 0; });
                total.value = sum.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            }
            parts.forEach(function (el) { el.addEventListener('input', update); });
            update();
        })();
    </script>
@endsection
