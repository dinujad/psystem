@extends('accounting::layouts.app')
@section('title', 'Edit Loan ' . $loan->loan_no)

@section('content')
    @include('accounting::layouts.nav')

    @component('accounting::components.section_header')
        @slot('title')
            {{ trans_choice('accounting::general.accounting', 1) }}
        @endslot
        @slot('subtitle')
            Edit Loan {{ $loan->loan_no }}
        @endslot
    @endcomponent

    <section class="content no-print">
        <div class="row">
            @component('accounting::components.box')
                @slot('title')
                    {{ $loan->loan_no }} — {{ $loan->lender_name }}
                @endslot
                @slot('body')
                    <form method="post" action="{{ url('accounting/loans/' . $loan->id . '/update') }}">
                        @include('accounting::loans._form')
                        <div class="text-right">
                            <a href="{{ url('accounting/loans/' . $loan->id) }}" class="btn btn-default">Cancel</a>
                            <button type="submit" class="btn btn-primary">Save changes</button>
                        </div>
                    </form>
                @endslot
            @endcomponent
        </div>
    </section>
@endsection
