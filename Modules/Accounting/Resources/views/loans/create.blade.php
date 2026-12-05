@extends('accounting::layouts.app')
@section('title', 'Add Business Loan')

@section('content')
    @include('accounting::layouts.nav')

    @component('accounting::components.section_header')
        @slot('title')
            {{ trans_choice('accounting::general.accounting', 1) }}
        @endslot
        @slot('subtitle')
            Add Business Loan
        @endslot
    @endcomponent

    <section class="content no-print">
        <div class="row">
            @component('accounting::components.box')
                @slot('title')
                    New loan
                @endslot
                @slot('body')
                    <p class="text-muted">
                        Saving creates the loan's own account under <b>Loans Payable</b> in the Chart of Accounts and records the
                        money received (bank/cash up, loan owed up). Repayments are recorded from the loan's page.
                    </p>
                    <form method="post" action="{{ url('accounting/loans/store') }}">
                        @include('accounting::loans._form')
                        <div class="text-right">
                            <a href="{{ url('accounting/loans') }}" class="btn btn-default">Cancel</a>
                            <button type="submit" class="btn btn-primary">Save loan</button>
                        </div>
                    </form>
                @endslot
            @endcomponent
        </div>
    </section>
@endsection
