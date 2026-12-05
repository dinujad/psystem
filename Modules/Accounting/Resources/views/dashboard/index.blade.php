@extends('accounting::layouts.app')
@section('title', __('accounting::lang.accounting') . ' ' . __('business.dashboard'))

@section('content')
    @include('accounting::layouts.nav')
    @php
        $money = function ($v) {
            return currency_code() . ' ' . number_format((float) $v, 2);
        };
        $typeLabels = [
            'asset' => 'Assets',
            'liability' => 'Liabilities',
            'equity' => 'Equity',
            'income' => 'Income',
            'expense' => 'Expenses',
        ];
    @endphp

    <section class="content-header no-print">
        <h1>
            @lang('accounting::lang.accounting')
            <small>@lang('business.dashboard')</small>
        </h1>
    </section>

    <section class="content no-print">

        @if ($unbalanced > 0)
            <div class="alert alert-warning">
                <i class="fa fa-exclamation-triangle"></i>
                {{ $unbalanced }} journal(s) do not balance, so reports may be off.
                <a href="{{ url('accounting/settings/ledger_health') }}"><strong>Open Ledger health</strong></a> to repair them.
            </div>
        @endif

        <div class="row">
            <div class="col-lg-3 col-sm-6">
                <div class="small-box bg-green">
                    <div class="inner">
                        <h4><strong>{{ $money($cash_balance) }}</strong></h4>
                        <p>Cash &amp; bank balance</p>
                    </div>
                    <div class="icon"><i class="fa fa-university"></i></div>
                    <a href="{{ url('report/accounting/cash_flow') }}" class="small-box-footer">@lang('accounting::lang.more_info') <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>
            <div class="col-lg-3 col-sm-6">
                <div class="small-box bg-aqua">
                    <div class="inner">
                        <h4><strong>{{ $money($receivables) }}</strong></h4>
                        <p>Receivables (customers owe)</p>
                    </div>
                    <div class="icon"><i class="fa fa-arrow-down"></i></div>
                    <a href="{{ url('report/accounting/balance_sheet') }}" class="small-box-footer">@lang('accounting::lang.more_info') <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>
            <div class="col-lg-3 col-sm-6">
                <div class="small-box bg-yellow">
                    <div class="inner">
                        <h4><strong>{{ $money($payables) }}</strong></h4>
                        <p>Payables (we owe suppliers)</p>
                    </div>
                    <div class="icon"><i class="fa fa-arrow-up"></i></div>
                    <a href="{{ url('report/accounting/balance_sheet') }}" class="small-box-footer">@lang('accounting::lang.more_info') <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>
            <div class="col-lg-3 col-sm-6">
                <div class="small-box bg-red">
                    <div class="inner">
                        <h4><strong>{{ $money($loans_outstanding) }}</strong></h4>
                        <p>Loans outstanding ({{ $active_loans }} active)</p>
                    </div>
                    <div class="icon"><i class="fa fa-handshake-o"></i></div>
                    <a href="{{ url('accounting/loans') }}" class="small-box-footer">@lang('accounting::lang.more_info') <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-sm-4">
                <div class="info-box">
                    <span class="info-box-icon bg-green"><i class="fa fa-line-chart"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Income (this financial year)</span>
                        <span class="info-box-number">{{ $money($fy_income) }}</span>
                    </div>
                </div>
            </div>
            <div class="col-sm-4">
                <div class="info-box">
                    <span class="info-box-icon bg-red"><i class="fa fa-money"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Expenses (this financial year)</span>
                        <span class="info-box-number">{{ $money($fy_expense) }}</span>
                    </div>
                </div>
            </div>
            <div class="col-sm-4">
                <div class="info-box">
                    <span class="info-box-icon {{ $fy_profit >= 0 ? 'bg-aqua' : 'bg-yellow' }}"><i class="fa fa-balance-scale"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Net {{ $fy_profit >= 0 ? 'profit' : 'loss' }} (since {{ \Carbon\Carbon::parse($fy_start)->format('d M Y') }})</span>
                        <span class="info-box-number">{{ $money(abs($fy_profit)) }}</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-md-8">
                @component('accounting::components.box')
                    @slot('title')
                        Income vs expenses — last 12 months
                    @endslot
                    @slot('body')
                        <div class="col-md-12">
                            <canvas id="income_expense_chart" height="110"></canvas>
                        </div>
                    @endslot
                @endcomponent
            </div>
            <div class="col-md-4">
                @component('accounting::components.box')
                    @slot('title')
                        {{ trans('lang_v1.balance') }} {{ trans('accounting::lang.by') }} {{ trans('account.account_type') }}
                    @endslot
                    @slot('body')
                        <div class="col-md-12">
                            <table class="table table-striped table-condensed">
                                <tbody>
                                    @foreach ($by_type as $type => $amount)
                                        <tr>
                                            <td>{{ $typeLabels[$type] ?? ucfirst($type) }}</td>
                                            <td class="text-right">{{ $money($amount) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            <p class="text-muted small">
                                {{ $counts['accounts'] }} active accounts · {{ $counts['journals'] }} journals.
                                <a href="{{ url('accounting/chart_of_account') }}">Chart of accounts</a> ·
                                <a href="{{ url('accounting/journal_entry') }}">Journal entries</a>
                            </p>
                        </div>
                    @endslot
                @endcomponent
            </div>
        </div>

        <div class="row">
            <div class="col-md-12">
                @component('accounting::components.box')
                    @slot('title')
                        Top expenses — this financial year
                    @endslot
                    @slot('body')
                        <div class="col-md-12">
                            @if ($top_expenses->isEmpty())
                                <p class="text-muted">No expenses posted in this financial year yet.</p>
                            @else
                                <table class="table table-condensed">
                                    <thead>
                                        <tr>
                                            <th>Account</th>
                                            <th class="text-right">Amount</th>
                                            <th style="width:40%">Share</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($top_expenses as $expense)
                                            @php $share = $fy_expense > 0 ? min(100, round($expense->balance / $fy_expense * 100, 1)) : 0; @endphp
                                            <tr>
                                                <td>
                                                    <a href="{{ url('report/accounting/ledger?account_id=' . $expense->id) }}">
                                                        {{ $expense->gl_code ? $expense->gl_code . ' — ' : '' }}{{ $expense->name }}
                                                    </a>
                                                </td>
                                                <td class="text-right">{{ $money($expense->balance) }}</td>
                                                <td>
                                                    <div class="progress progress-xs" style="margin:6px 0 0">
                                                        <div class="progress-bar progress-bar-red" style="width: {{ $share }}%"></div>
                                                    </div>
                                                    <small class="text-muted">{{ $share }}%</small>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                    @endslot
                @endcomponent
            </div>
        </div>

    </section>
@stop

@section('javascript')
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        (function () {
            var months = @json($months);
            var canvas = document.getElementById('income_expense_chart');
            if (!canvas || typeof Chart === 'undefined') {
                return;
            }
            new Chart(canvas, {
                type: 'bar',
                data: {
                    labels: months.map(function (m) { return m.label; }),
                    datasets: [
                        { label: 'Income', data: months.map(function (m) { return m.income; }), backgroundColor: '#00a65a' },
                        { label: 'Expenses', data: months.map(function (m) { return m.expense; }), backgroundColor: '#dd4b39' }
                    ]
                },
                options: {
                    responsive: true,
                    scales: { y: { beginAtZero: true } }
                }
            });
        })();
    </script>
@endsection
