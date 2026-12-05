@extends('accounting::layouts.app')
@section('title', 'Business Loans')

@section('content')
    @include('accounting::layouts.nav')

    @component('accounting::components.section_header')
        @slot('title')
            {{ trans_choice('accounting::general.accounting', 1) }}
        @endslot
        @slot('subtitle')
            Business Loans
        @endslot
    @endcomponent

    <section class="content no-print">
        <div class="row" style="margin-bottom:15px;">
            @foreach ([
                ['Active loans', $summary['active_count'], '#3c8dbc', false],
                ['Total still owed', $summary['outstanding'], '#991b1b', true],
                ['Expected monthly installments', $summary['monthly_commitment'], '#b45309', true],
                ['Interest paid this year', $summary['interest_this_year'], '#1d4ed8', true],
            ] as [$label, $value, $color, $money])
                <div class="col-md-3 col-xs-6">
                    <div style="background:#fff;border:1px solid #e5e7eb;border-left:4px solid {{ $color }};border-radius:10px;padding:14px 16px;margin-bottom:10px;">
                        <div style="font-size:12px;color:#6b7280;font-weight:700;">{{ $label }}</div>
                        <div style="font-size:22px;font-weight:800;color:{{ $color }};">
                            @if ($money)
                                @format_currency($value)
                            @else
                                {{ $value }}
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="row">
            @component('accounting::components.box')
                @slot('title')
                    Loans
                @endslot
                @slot('header')
                    <div class="box-tools">
                        <div class="btn-group" style="margin-right:8px;">
                            @foreach (['active' => 'Active', 'closed' => 'Closed / paid off', 'all' => 'All'] as $key => $label)
                                <a href="{{ url('accounting/loans?status=' . $key) }}"
                                    class="btn btn-sm {{ $status === $key ? 'btn-primary' : 'btn-default' }}">{{ $label }}</a>
                            @endforeach
                        </div>
                        @can('accounting.loans.create')
                            <a href="{{ url('accounting/loans/create') }}" class="btn btn-sm btn-primary">
                                <i class="fa fa-plus"></i> Add loan
                            </a>
                        @endcan
                    </div>
                @endslot
                @slot('body')
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped">
                            <thead>
                                <tr>
                                    <th>Loan No</th>
                                    <th>Lender</th>
                                    <th>Received on</th>
                                    <th class="text-right">Loan amount</th>
                                    <th class="text-right">Rate</th>
                                    <th class="text-right">Monthly installment</th>
                                    <th class="text-right">Principal repaid</th>
                                    <th class="text-right">Interest paid</th>
                                    <th class="text-right">Still owed</th>
                                    <th>Last payment</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($rows as $row)
                                    <tr>
                                        <td><a href="{{ url('accounting/loans/' . $row->loan->id) }}"><b>{{ $row->loan->loan_no }}</b></a></td>
                                        <td>
                                            {{ $row->loan->lender_name }}
                                            <div class="text-muted small">{{ $row->loan->lenderTypeLabel() }}@if ($row->loan->facility_ref) · {{ $row->loan->facility_ref }}@endif</div>
                                        </td>
                                        <td>{{ optional($row->loan->start_date)->format('Y-m-d') }}</td>
                                        <td class="text-right">@format_currency($row->loan->principal_amount)</td>
                                        <td class="text-right">{{ rtrim(rtrim(number_format($row->loan->interest_rate, 2), '0'), '.') }}%</td>
                                        <td class="text-right">
                                            @if ($row->installment > 0)
                                                @format_currency($row->installment)
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="text-right">@format_currency($row->principal_paid)</td>
                                        <td class="text-right">@format_currency($row->interest_paid)</td>
                                        <td class="text-right"><b>@format_currency($row->outstanding)</b></td>
                                        <td>{{ $row->last_paid ?: '—' }}</td>
                                        <td>
                                            @if ($row->loan->isClosed())
                                                <span class="label label-success">Paid off</span>
                                            @else
                                                <span class="label label-warning">Active</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="11" class="text-center text-muted" style="padding:25px;">
                                            No loans here yet.
                                            @can('accounting.loans.create')
                                                <a href="{{ url('accounting/loans/create') }}">Add the first loan</a>.
                                            @endcan
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <p class="text-muted small" style="margin:8px 0 0;">
                        Each loan has its own account under <b>Loans Payable</b> in the Chart of Accounts, so balances also appear in the
                        Balance Sheet, Trial Balance and Ledger.
                    </p>
                @endslot
            @endcomponent
        </div>
    </section>
@endsection
