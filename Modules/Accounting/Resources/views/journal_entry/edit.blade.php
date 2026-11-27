@extends('accounting::layouts.app')
@section('title')
    {{ trans_choice('accounting::lang.edit', 1) }} {{ trans_choice('accounting::general.journal', 1) }}
    {{ trans_choice('accounting::lang.entry', 1) }}
@endsection

@section('content')

    @include('accounting::layouts.nav')
    <!-- Content Header (Page header) -->
    @component('accounting::components.section_header')
        @slot('title')
            {{ trans_choice('accounting::general.accounting', 1) }}
        @endslot
        @slot('subtitle')
            {{ trans_choice('accounting::lang.edit', 1) }} {{ trans_choice('accounting::general.journal', 1) }}
            {{ trans_choice('accounting::lang.entry', 1) }}
        @endslot
    @endcomponent

    <!-- Main content -->
    <section class="content no-print" id="vue-app">
        @can('accounting.journal_entries.edit')
            <div class="row">

                @component('accounting::components.box')
                    @slot('body')
                        <section class="content">
                            <form method="post"
                                action="{{ url('accounting/journal_entry/' . $debitEntry->transaction_number . '/update') }}">
                                {{ csrf_field() }}
                                <div class="card card-bordered card-preview">
                                    <div class="card-body">
                                        @if (count($errors) > 0)
                                            <div class="form-group has-feedback">
                                                <div class="alert alert-danger">
                                                    <ul>
                                                        @foreach ($errors->all() as $error)
                                                            <li>{{ $error }}</li>
                                                        @endforeach
                                                    </ul>
                                                </div>
                                            </div>
                                        @endif
                                        <div class="row gy-4">

                                            <div class="col-md-4">
                                                <div class="form-group">
                                                    <label for="location_id"
                                                        class="control-label">{{ trans_choice('accounting::lang.business_location', 1) }}</label>
                                                    <select class="form-control @error('location_id') is-invalid @enderror"
                                                        name="location_id" id="location_id" required>
                                                        <option value="" disabled>{{ trans_choice('accounting::lang.select', 1) }}
                                                        </option>
                                                        @foreach ($business_locations as $location)
                                                            <option value="{{ $location->id }}"
                                                                @selected(old('location_id', $debitEntry->location_id) == $location->id)>
                                                                {{ $location->name }}</option>
                                                        @endforeach
                                                    </select>
                                                    @error('location_id')
                                                        <span class="invalid-feedback" role="alert">
                                                            <strong>{{ $message }}</strong>
                                                        </span>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-4">
                                                <div class="form-group">
                                                    <label for="date" class="control-label">{{ trans_choice('accounting::lang.date', 1) }}</label>
                                                    <input type="text"
                                                        class="form-control datepicker @error('date') is-invalid @enderror" name="date"
                                                        value="{{ old('date', $debitEntry->date) }}" required>
                                                    @error('date')
                                                        <span class="invalid-feedback" role="alert">
                                                            <strong>{{ $message }}</strong>
                                                        </span>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-4">
                                                <div class="form-group">
                                                    <label for="amount"
                                                        class="control-label">{{ trans_choice('accounting::lang.amount', 1) }}</label>
                                                    <input type="number" step="0.01" min="0.01" name="amount"
                                                        class="form-control @error('amount') is-invalid @enderror"
                                                        value="{{ old('amount', (float) $debitEntry->debit) }}" required>
                                                    @error('amount')
                                                        <span class="invalid-feedback" role="alert">
                                                            <strong>{{ $message }}</strong>
                                                        </span>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label for="debit"
                                                        class="control-label">{{ trans_choice('accounting::lang.debit', 1) }}
                                                        {{ trans_choice('accounting::general.chart_of_account', 1) }}</label>
                                                    <select class="form-control @error('debit') is-invalid @enderror" name="debit"
                                                        required>
                                                        <option value="" disabled>{{ trans_choice('accounting::lang.select', 1) }}
                                                        </option>
                                                        @foreach ($chart_of_accounts as $account)
                                                            <option value="{{ $account->id }}"
                                                                @selected(old('debit', $debitEntry->chart_of_account_id) == $account->id)>
                                                                {{ $account->name }}</option>
                                                        @endforeach
                                                    </select>
                                                    @error('debit')
                                                        <span class="invalid-feedback" role="alert">
                                                            <strong>{{ $message }}</strong>
                                                        </span>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label for="credit"
                                                        class="control-label">{{ trans_choice('accounting::lang.credit', 1) }}
                                                        {{ trans_choice('accounting::general.chart_of_account', 1) }}</label>
                                                    <select class="form-control @error('credit') is-invalid @enderror" name="credit"
                                                        required>
                                                        <option value="" disabled>{{ trans_choice('accounting::lang.select', 1) }}
                                                        </option>
                                                        @foreach ($chart_of_accounts as $account)
                                                            <option value="{{ $account->id }}"
                                                                @selected(old('credit', $creditEntry->chart_of_account_id) == $account->id)>
                                                                {{ $account->name }}</option>
                                                        @endforeach
                                                    </select>
                                                    @error('credit')
                                                        <span class="invalid-feedback" role="alert">
                                                            <strong>{{ $message }}</strong>
                                                        </span>
                                                    @enderror
                                                </div>
                                            </div>

                                            <div class="col-md-12">
                                                <div class="form-group">
                                                    <label for="notes"
                                                        class="control-label">{{ trans_choice('accounting::lang.note', 2) }}</label>
                                                    <textarea name="notes" class="form-control @error('notes') is-invalid @enderror">{{ old('notes', $debitEntry->notes) }}</textarea>
                                                    @error('notes')
                                                        <span class="invalid-feedback" role="alert">
                                                            <strong>{{ $message }}</strong>
                                                        </span>
                                                    @enderror
                                                </div>
                                            </div>

                                        </div>
                                    </div>

                                    <div class="card-footer btn-group float-right">
                                        <a href="{{ url('accounting/journal_entry/' . $debitEntry->transaction_number . '/show') }}"
                                            class="btn btn-danger confirm">{{ trans_choice('accounting::lang.cancel', 1) }}</a>
                                        <button type="submit"
                                            class="btn btn-primary">{{ trans_choice('accounting::lang.save', 1) }}</button>
                                    </div>
                                </div><!-- .card-preview -->
                            </form>
                        </section>
                    @endslot
                @endcomponent

            </div>
        @endcan
    </section>

@stop
@section('javascript')
@endsection
