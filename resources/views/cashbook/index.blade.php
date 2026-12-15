@extends('layouts.app')
@section('title', $books[$book])

@section('css')
@include('delivery._styles')
@include('cashbook._styles')
@endsection

@section('content')
@php
    $money = function ($amount) { return number_format((float) $amount, 2); };
    $link = function (array $change) use ($book, $query) { return route('cashbook.index', ['book' => $book] + array_merge($query, $change)); };
    $step = function ($date) use ($link) { return $link(['date' => $date]); };
    $notes = [
        'daily' => 'All money that came in and went out',
        'sales' => 'Money received from customers, and refunds',
        'petty' => 'Small cash spending from the petty cash box',
        'expenses' => 'Expenses, salaries and purchases that are paid',
        'advances' => 'Advances from customers, to suppliers and to staff',
    ];
    $isRange = $period['type'] === 'range';
    // Going from a month or week to one day: today, when it is in the period.
    $today = date('Y-m-d');
    $focus = $today >= $period['from'] && $today <= $period['to'] ? $today : $period['from'];
@endphp
<div class="dlv cb">
    <div class="dlv-head">
        <div>
            <h1>{{ $books[$book] }}</h1>
            <div class="dlv-muted">{{ $notes[$book] }}</div>
        </div>
        <div class="dlv-actions no-print">
            <a href="{{ $link(['export' => 'csv']) }}" class="dlv-btn">Download for Excel</a>
            <button type="button" class="dlv-btn" onclick="window.print()">Print</button>
        </div>
    </div>

    @if($errors->any())
        <div class="dlv-note bad no-print">{{ implode(' ', $errors->all()) }}</div>
    @endif

    @include('cashbook._tabs', ['keep' => ['period' => $period['type'], 'date' => $focus, 'from' => $period['from'], 'to' => $period['to']]])

    @if($book === 'petty')
        @include('cashbook._petty')
    @endif

    <div class="dlv-card cb-filter no-print">
        <div class="cb-period">
            @foreach(['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly', 'range' => 'Date range'] as $key => $label)
                <a href="{{ $link(['period' => $key, 'date' => $focus, 'from' => $period['from'], 'to' => $period['to']]) }}" class="{{ $period['type'] === $key ? 'on' : '' }}">{{ $label }}</a>
            @endforeach
        </div>
        <form method="GET" action="{{ route('cashbook.index', $book) }}" class="cb-form">
            <input type="hidden" name="period" value="{{ $period['type'] }}">
            @if($isRange)
                <label>From <input type="date" name="from" value="{{ $period['from'] }}"></label>
                <label>To <input type="date" name="to" value="{{ $period['to'] }}"></label>
            @else
                <label>Date <input type="date" name="date" value="{{ $focus }}"></label>
            @endif
            @if(! in_array($book, ['petty', 'advances'], true))
                <label>Account
                    <select name="account">
                        <option value="">All accounts</option>
                        @foreach($accounts as $id => $name)
                            <option value="{{ $id }}" {{ $filter['account'] === (string) $id ? 'selected' : '' }}>{{ $name }}</option>
                        @endforeach
                        <option value="none" {{ $filter['account'] === 'none' ? 'selected' : '' }}>No account chosen</option>
                    </select>
                </label>
            @endif
            @if($book === 'expenses')
                <label>Category
                    <select name="category">
                        <option value="">All categories</option>
                        @foreach($categories as $name => $amount)
                            <option value="{{ $name }}" {{ $filter['category'] === (string) $name ? 'selected' : '' }}>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            @if($book === 'advances')
                <label>Advance type
                    <select name="type">
                        @foreach(['' => 'All advances', 'customer' => 'Customers', 'supplier' => 'Suppliers', 'staff' => 'Staff'] as $key => $label)
                            <option value="{{ $key }}" {{ $filter['type'] === $key ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            @if($book !== 'petty')
                <label>Method
                    <select name="method">
                        <option value="">All methods</option>
                        @foreach($methods as $key => $label)
                            <option value="{{ $key }}" {{ $filter['method'] === (string) $key ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label>Search <input type="search" name="q" value="{{ $filter['q'] }}" placeholder="Name, invoice or note"></label>
            <button type="submit" class="dlv-btn main">Show</button>
        </form>
    </div>

    <div class="cb-title">
        @if($period['prev'])
            <a href="{{ $step($period['prev']) }}" class="dlv-btn no-print" aria-label="Earlier">‹</a>
        @endif
        <h2>{{ $period['label'] }}</h2>
        @if($period['next'])
            <a href="{{ $step($period['next']) }}" class="dlv-btn no-print" aria-label="Later">›</a>
        @endif
    </div>

    <div class="cb-sums">
        @if($opening !== null)
            <div><span>Opening balance</span><b>{{ $money($opening) }}</b></div>
        @endif
        <div class="in"><span>{{ $book === 'advances' ? 'Received' : 'Cash in' }}</span><b>{{ $money($totals['in']) }}</b></div>
        <div class="out"><span>{{ $book === 'advances' ? 'Given' : 'Cash out' }}</span><b>{{ $money($totals['out']) }}</b></div>
        @if($opening !== null)
            <div class="final"><span>Closing balance</span><b>{{ $money($opening + $totals['in'] - $totals['out']) }}</b></div>
        @elseif($book === 'sales')
            <div class="final"><span>Net received</span><b>{{ $money($totals['in'] - $totals['out']) }}</b></div>
        @elseif($book === 'expenses')
            <div class="final"><span>Net spent</span><b>{{ $money($totals['out'] - $totals['in']) }}</b></div>
        @endif
    </div>

    @if($noAccountCount > 0 && $filter['account'] !== 'none' && $book !== 'advances')
        <div class="dlv-note no-print">
            Payments with no account: {{ $noAccountCount }}. They are counted here but not in any account's balance.
            <a href="{{ $link(['account' => 'none']) }}">Show them</a>
        </div>
    @endif

    @if($canAssign && $noAccountCount > 0)
        <form method="POST" action="{{ route('cashbook.assign') }}" id="cb-assign" class="dlv-card cb-assign no-print">
            @csrf
            <strong>Link old payments to their bank or cash account</strong>
            <div class="dlv-muted">Tick the payments with no account in the list below, pick the account they were really paid from or into, and save. The account balance changes by these amounts.</div>
            <div class="cb-inline">
                <label class="cb-check"><input type="checkbox" data-all> Tick all in this list</label>
                <select name="account_id" required aria-label="Account">
                    <option value="">Account</option>
                    @foreach($accounts as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
                <button type="submit" class="dlv-btn main" disabled>Link <span data-count>0</span> payments</button>
            </div>
        </form>
    @endif

    @if($categories)
        <div class="dlv-card">
            <h2>By category</h2>
            <table class="dlv-facts">
                @foreach($categories as $name => $amount)
                    <tr>
                        <td><a href="{{ $link(['category' => $name]) }}">{{ $name }}</a></td>
                        <td>{{ $money($amount) }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    <div class="dlv-card cb-book">
        @include('cashbook._table')
    </div>

    @if($bills)
        @include('cashbook._bills')
    @endif

    @if($book === 'advances')
        @include('cashbook._advances')
    @endif
</div>
@endsection

@section('javascript')
<script>
(function () {
    // One click, one entry.
    document.querySelectorAll('.cb form[method=POST]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.ask && ! confirm(form.dataset.ask)) { event.preventDefault(); return; }
            form.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; });
        });
    });

    // Link payments that have no account.
    var assign = document.getElementById('cb-assign');
    if (assign) {
        var ticks = Array.prototype.slice.call(document.querySelectorAll('input[form=cb-assign]'));
        var all = assign.querySelector('[data-all]');
        var count = function () {
            var n = ticks.filter(function (t) { return t.checked; }).length;
            assign.querySelector('[data-count]').textContent = n;
            assign.querySelector('button').disabled = n === 0;
            all.checked = n > 0 && n === ticks.length;
        };
        all.addEventListener('change', function () { ticks.forEach(function (t) { t.checked = all.checked; }); count(); });
        ticks.forEach(function (t) { t.addEventListener('change', count); });
        count();
    }

    var type = document.getElementById('cb-staff-type');
    if (type) {
        var account = document.getElementById('cb-staff-account');
        var toggle = function () {
            var salary = type.value === 'salary';
            account.style.display = salary ? 'none' : '';
            account.querySelector('select').disabled = salary;
        };
        type.addEventListener('change', toggle);
        toggle();
    }

    // Link a production job: jobs with the same phone number come first.
    var box = document.getElementById('cb-job');
    if (box) {
        var select = box.querySelector('select');
        var options = Array.prototype.slice.call(select.options, 1);
        document.querySelectorAll('[data-link-sale]').forEach(function (button) {
            button.addEventListener('click', function () {
                box.querySelector('[name=sale_id]').value = button.dataset.linkSale;
                box.querySelector('[data-invoice]').textContent = button.dataset.invoice;
                var same = options.filter(function (o) { return button.dataset.phone && o.dataset.phone === button.dataset.phone; });
                same.concat(options.filter(function (o) { return same.indexOf(o) < 0; })).forEach(function (o) { select.appendChild(o); });
                select.value = same.length === 1 ? same[0].value : '';
                box.style.display = '';
                box.scrollIntoView({ behavior: 'smooth', block: 'center' });
                select.focus();
            });
        });
        box.querySelector('[data-close]').addEventListener('click', function () { box.style.display = 'none'; });
    }
})();
</script>
@endsection
