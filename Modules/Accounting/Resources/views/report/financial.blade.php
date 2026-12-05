{{--
    Shared screen layout for the financial statements.
    Expects: $report_title, $report_key, $table_view, $business_locations, $location_id,
             $end_date, optional $start_date (period reports), optional $accounts / $account_id (ledger).
--}}
@extends('accounting::layouts.app')
@section('title', $report_title)

@section('content')
    @include('accounting::layouts.nav')

    @component('accounting::components.section_header')
        @slot('title')
            {{ trans_choice('accounting::general.accounting', 1) }} {{ trans_choice('accounting::lang.report', 2) }}
        @endslot
        @slot('subtitle')
            {{ $report_title }}
        @endslot
    @endcomponent

    @php
        $filter_query = http_build_query(array_filter([
            'start_date' => $start_date ?? null,
            'end_date' => $end_date,
            'location_id' => $location_id,
            'account_id' => $account_id ?? null,
        ]));
    @endphp

    <section class="content no-print">
        <div class="row">
            @component('accounting::components.box')
                @slot('header')
                    <div class="box-tools">
                        <a href="{{ url('report/accounting') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> All reports</a>
                        @component('accounting::components.download_action_button', [
                            'url' => 'report/accounting/' . $report_key,
                            'filters' => $filter_query,
                        ])
                        @endcomponent
                    </div>
                @endslot
                @slot('body')
                    <form method="get" action="{{ url('report/accounting/' . $report_key) }}">
                        <div class="row">
                            @if (isset($accounts))
                                <div class="col-md-3">
                                    <div class="form-group">
                                        <label>Account</label>
                                        <select name="account_id" class="form-control select2" style="width:100%;">
                                            <option value="">All accounts (summary)</option>
                                            @foreach ($accounts as $acc)
                                                <option value="{{ $acc->id }}" {{ (int) ($account_id ?? 0) === (int) $acc->id ? 'selected' : '' }}>
                                                    {{ $acc->name }}{{ $acc->gl_code ? ' (' . $acc->gl_code . ')' : '' }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            @endif
                            <div class="col-md-3">
                                <div class="form-group">
                                    <label>{{ trans_choice('accounting::lang.business_location', 1) }}</label>
                                    <select name="location_id" class="form-control">
                                        <option value="">All locations</option>
                                        @foreach ($business_locations as $loc)
                                            <option value="{{ $loc->id }}" {{ (string) $location_id === (string) $loc->id ? 'selected' : '' }}>{{ $loc->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            @if (isset($start_date))
                                <div class="col-md-2">
                                    <div class="form-group">
                                        <label>From</label>
                                        <input type="date" name="start_date" class="form-control" value="{{ $start_date }}" required>
                                    </div>
                                </div>
                            @endif
                            <div class="col-md-2">
                                <div class="form-group">
                                    <label>{{ isset($start_date) ? 'To' : 'As at' }}</label>
                                    <input type="date" name="end_date" class="form-control" value="{{ $end_date }}" required>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <label>&nbsp;</label>
                                <div>
                                    <button type="submit" class="btn btn-primary">Show</button>
                                    <a href="{{ url('report/accounting/' . $report_key) }}" class="btn btn-default">Reset</a>
                                </div>
                            </div>
                        </div>
                    </form>
                @endslot
            @endcomponent

            @component('accounting::components.box')
                @slot('body')
                    <div style="text-align:center;margin-bottom:12px;">
                        <h3 style="margin:0;">{{ $report_title }}</h3>
                        <div class="text-muted">
                            @if (isset($start_date))
                                {{ readable_date($start_date) }} — {{ readable_date($end_date) }}
                            @else
                                As at {{ readable_date($end_date) }}
                            @endif
                            · {{ $location_name ?? 'All locations' }}
                        </div>
                    </div>
                    <div class="table-responsive">
                        @include($table_view)
                    </div>
                @endslot
            @endcomponent
        </div>
    </section>
@endsection
