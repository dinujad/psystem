@extends('layouts.app')
@section('title', 'Send a parcel')

@php
    $val = function ($field) use ($form) {
        return old($field, $form[$field] ?? '');
    };
    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $hasOld = old('recipient_name') !== null;
@endphp

@section('css')
@include('delivery._styles')
<style>
.dlv-cols { display:grid; grid-template-columns:minmax(0,1fr) 330px; gap:16px; align-items:start; }
.dlv-side { position:sticky; top:14px; }
.dlv-collect { background:#eff6ff; border:1px solid #bfdbfe; border-radius:10px; padding:12px 14px; margin:14px 0; }
.dlv-collect input { font-size:20px !important; font-weight:800 !important; }
.dlv-pick { display:flex; justify-content:space-between; gap:12px; padding:10px 4px; border-bottom:1px solid #eef0f3; color:#111827; text-decoration:none; }
.dlv-pick:hover { background:#f9fafb; color:#111827; text-decoration:none; }
.dlv-dims { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; }
@media (max-width:900px) { .dlv-cols { grid-template-columns:minmax(0,1fr); } .dlv-side { position:static; } }
</style>
@endsection

@section('content')
<div class="dlv">
    <div class="dlv-head">
        <div>
            <h1>Send a parcel</h1>
            <div class="dlv-muted">Fardar Express Domestic</div>
        </div>
        <a href="{{ route('delivery.index') }}" class="dlv-btn">All deliveries</a>
    </div>

    @if(! $fardarConfigured)
        <div class="dlv-note bad">Fardar is not connected. FARDAR_CLIENT_ID and FARDAR_API_KEY must be set on the server before parcels can be sent.</div>
    @endif
    @if($errors->any())
        <div class="dlv-note bad">{{ implode(' ', $errors->all()) }}</div>
    @endif
    @if($retry)
        <div class="dlv-note">This parcel was not accepted by Fardar. Correct the details and send it again.</div>
    @endif

    @if($job)
        <div class="dlv-note">For production job <a href="{{ route('production.show', $job) }}">{{ $job->job_number }}</a>, {{ $job->title }}.</div>
    @endif

    @if(! $transaction && ! $retry && ! $job)
        <div class="dlv-card">
            <h2>Which invoice is this for?</h2>
            <input type="search" id="saleSearch" placeholder="Search by invoice no., customer name or phone" autocomplete="off" style="margin-top:0;">
            <div id="saleResults" style="margin-top:8px;">
                @forelse($recentSales as $sale)
                    <a class="dlv-pick" href="{{ route('delivery.create', ['transaction_id' => $sale->id]) }}">
                        <span><strong>{{ $sale->invoice_no ?: '#'.$sale->id }}</strong> · {{ optional($sale->contact)->name ?: 'Walk-in' }}</span>
                        <span>Rs. {{ number_format((float) $sale->final_total, 2) }}</span>
                    </a>
                @empty
                    <div class="dlv-muted">No invoices waiting to be sent.</div>
                @endforelse
            </div>
            <div class="dlv-muted" style="margin-top:10px;">Without an invoice, fill in the details below.</div>
        </div>
    @endif

    <form method="POST" action="{{ route('delivery.store') }}" id="parcelForm">
        @csrf
        <input type="hidden" name="transaction_id" value="{{ optional($transaction)->id }}">
        <input type="hidden" name="production_job_id" value="{{ optional($job)->id }}">
        <input type="hidden" name="retry_id" value="{{ optional($retry)->id }}">

        <div class="dlv-cols">
            <div>
                @if($existingParcel)
                    <div class="dlv-note">
                        This invoice already has waybill
                        <a href="{{ route('delivery.show', $existingParcel->id) }}"><strong>{{ $existingParcel->waybill_no }}</strong></a>
                        ({{ $existingParcel->current_status ?: 'Pending' }}).
                        <label style="display:flex;gap:8px;align-items:center;margin:8px 0 0;font-weight:700;">
                            <input type="checkbox" name="send_again" value="1" style="margin:0;" {{ old('send_again') ? 'checked' : '' }}> Send another parcel for this invoice
                        </label>
                    </div>
                @endif

                <div class="dlv-card">
                    <h2>Receiver</h2>
                    <div class="dlv-grid">
                        <label class="dlv-field">Name
                            <input type="text" name="recipient_name" value="{{ $val('recipient_name') }}" maxlength="191" required>
                        </label>
                        <label class="dlv-field">Phone
                            <input type="text" name="recipient_contact_1" value="{{ $val('recipient_contact_1') }}" maxlength="30" inputmode="tel" required>
                        </label>
                        <label class="dlv-field">Second phone (optional)
                            <input type="text" name="recipient_contact_2" value="{{ $val('recipient_contact_2') }}" maxlength="30" inputmode="tel">
                        </label>
                        <label class="dlv-field wide">Address
                            <textarea name="recipient_address" maxlength="2000" required>{{ $val('recipient_address') }}</textarea>
                        </label>
                        <label class="dlv-field">City
                            <input type="text" name="recipient_city" id="city" list="cityList" value="{{ $val('recipient_city') }}" maxlength="100" autocomplete="off" required>
                            <small>Use the city name as Fardar spells it.</small>
                        </label>
                        <label class="dlv-field">Delivery area
                            <select name="zone" id="zone" required>
                                <option value="">Select</option>
                                @foreach(\App\Services\DeliverySettings::ZONES as $key => $label)
                                    <option value="{{ $key }}" {{ $val('zone') === $key ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                            <small id="zoneHint"></small>
                        </label>
                    </div>
                    <datalist id="cityList">
                        @foreach(array_keys($settings['cities']) as $city)
                            <option value="{{ $city }}"></option>
                        @endforeach
                    </datalist>
                </div>

                <div class="dlv-card">
                    <h2>Parcel</h2>
                    <div class="dlv-grid">
                        <label class="dlv-field">Weight (kg)
                            <input type="number" name="weight" id="weight" value="{{ $val('weight') }}" min="0.01" max="1000" step="0.01" required>
                        </label>
                        <div class="dlv-field">Box size in cm (for large, light parcels)
                            <div class="dlv-dims">
                                <input type="number" name="length" id="length" value="{{ $val('length') }}" min="0" step="0.1" placeholder="L" aria-label="Length in cm">
                                <input type="number" name="width" id="width" value="{{ $val('width') }}" min="0" step="0.1" placeholder="W" aria-label="Width in cm">
                                <input type="number" name="height" id="height" value="{{ $val('height') }}" min="0" step="0.1" placeholder="H" aria-label="Height in cm">
                            </div>
                        </div>
                        <label class="dlv-field wide">What is inside
                            <input type="text" name="parcel_description" value="{{ $val('parcel_description') }}" maxlength="1000" required>
                        </label>
                        <label class="dlv-field">Sent by
                            <select name="brand">
                                @foreach(\App\Services\DeliverySettings::BRANDS as $key => $label)
                                    <option value="{{ $key }}" {{ $val('brand') === $key ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                            <small>Sets the packing slip and the WhatsApp message.</small>
                        </label>
                        <label class="dlv-field">Order number
                            <input type="text" name="order_id" value="{{ $val('order_id') }}" maxlength="100" inputmode="numeric">
                            <small>Fardar accepts digits only.</small>
                        </label>
                        <label class="dlv-field">Parcel type
                            <select name="exchange">
                                <option value="0" {{ (string) $val('exchange') !== '1' ? 'selected' : '' }}>Normal</option>
                                <option value="1" {{ (string) $val('exchange') === '1' ? 'selected' : '' }}>Exchange</option>
                            </select>
                        </label>
                        <label class="dlv-field">Waybill
                            <select name="waybill_mode" id="waybillMode">
                                <option value="new" {{ $val('waybill_mode') !== 'existing' ? 'selected' : '' }}>Get a new number from Fardar</option>
                                <option value="existing" {{ $val('waybill_mode') === 'existing' ? 'selected' : '' }}>Use a printed waybill</option>
                            </select>
                        </label>
                        <label class="dlv-field" id="waybillBox">Printed waybill number
                            <input type="text" name="waybill_id" id="waybillId" value="{{ $val('waybill_id') }}" maxlength="50">
                        </label>
                    </div>
                </div>
            </div>

            <div class="dlv-side">
                <div class="dlv-card">
                    <h2>Cost and collection</h2>

                    @if($transaction)
                        <table class="dlv-facts" style="margin-bottom:12px;">
                            <tr><td>Invoice {{ $transaction->invoice_no }}</td><td>Rs. {{ number_format((float) $transaction->final_total, 2) }}</td></tr>
                            <tr><td>Already paid</td><td>Rs. {{ number_format((float) $transaction->final_total - $balanceDue, 2) }}</td></tr>
                            <tr class="sum"><td>Balance due</td><td>Rs. {{ number_format($balanceDue, 2) }}</td></tr>
                        </table>
                    @else
                        <label class="dlv-field" style="margin-bottom:12px;">Amount the customer owes (Rs.)
                            <input type="number" name="goods_due" id="goodsDue" value="{{ old('goods_due', $retry ? max(0, (float) $retry->amount - (float) $retry->customer_charge) : 0) }}" min="0" step="0.01">
                        </label>
                    @endif

                    <table class="dlv-facts" aria-live="polite">
                        <tr><td id="feeFirstLabel">First kg</td><td id="feeFirst">—</td></tr>
                        <tr><td id="feeExtraLabel">Extra kg</td><td id="feeExtra">—</td></tr>
                        <tr id="commissionRow"><td>COD commission ({{ (float) $settings['cod_percent'] }}%)</td><td id="feeCommission">—</td></tr>
                        <tr class="sum"><td>Fardar charges us</td><td id="feeTotal">—</td></tr>
                    </table>
                    <div class="dlv-muted" id="feeHint" style="margin-top:4px;"></div>

                    <div style="margin-top:14px;">
                        @if($invoiceDelivery > 0)
                            <input type="hidden" name="charge_payer" id="payer" value="us">
                            <div class="dlv-muted">Invoice already includes a delivery charge of Rs. {{ number_format($invoiceDelivery, 2) }}.</div>
                        @else
                            <label class="dlv-field">Who pays for delivery?
                                <select name="charge_payer" id="payer">
                                    <option value="customer" {{ $val('charge_payer') !== 'us' ? 'selected' : '' }}>Customer</option>
                                    <option value="us" {{ $val('charge_payer') === 'us' ? 'selected' : '' }}>We pay (free delivery)</option>
                                </select>
                            </label>
                            <label class="dlv-field" id="chargeBox" style="margin-top:12px;">Delivery charge to customer (Rs.)
                                <input type="number" name="customer_charge" id="charge" value="{{ old('customer_charge') }}" min="0" step="0.01">
                                @if($transaction)
                                    <small>Added to invoice {{ $transaction->invoice_no }} when the parcel is sent.</small>
                                @endif
                            </label>
                        @endif
                    </div>

                    <div class="dlv-collect">
                        <label class="dlv-field">Cash Fardar must collect (Rs.)
                            <input type="number" name="amount" id="cod" value="{{ old('amount', number_format($balanceDue, 2, '.', '')) }}" min="0" step="0.01" required>
                            <small id="codHint"></small>
                        </label>
                    </div>

                    <button type="submit" class="dlv-btn main" id="sendBtn" style="width:100%;" {{ $fardarConfigured ? '' : 'disabled' }}>Send to Fardar</button>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection

@section('javascript')
<script>
(function () {
    var $id = function (id) { return document.getElementById(id); };
    var zones = {!! json_encode(array_change_key_case($settings['cities'], CASE_LOWER), $jsonFlags) !!};
    var due = {!! json_encode($transaction ? $balanceDue : null) !!};
    var quoteUrl = {!! json_encode(route('delivery.quote'), $jsonFlags) !!};
    // After an error the amounts staff typed are kept.
    var chargeTyped = {{ $hasOld ? 'true' : 'false' }}, codTyped = {{ $hasOld ? 'true' : 'false' }};
    var request = 0;

    function num(el) { return el && el.value !== '' ? parseFloat(el.value) || 0 : 0; }
    function rs(n) { return 'Rs. ' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function owed() { return due === null ? num($id('goodsDue')) : due; }
    function customerPays() { return $id('payer').value === 'customer'; }

    function showCod() {
        var total = owed() + (customerPays() ? num($id('charge')) : 0);
        if (!codTyped) $id('cod').value = total.toFixed(2);
        var cod = num($id('cod')), hint = 'Balance due' + (customerPays() ? ' + delivery charge' : '');
        if (cod === 0) hint = 'Nothing to collect. The parcel is already paid.';
        else if (Math.abs(cod - total) > 0.01) hint = 'The customer owes ' + rs(total) + '. Check this amount.';
        $id('codHint').textContent = hint;
        if ($id('chargeBox')) $id('chargeBox').style.display = customerPays() ? '' : 'none';
    }

    function quote(again) {
        showCod();
        if (!$id('zone').value || num($id('weight')) <= 0) {
            ['feeFirst', 'feeExtra', 'feeTotal'].forEach(function (k) { $id(k).textContent = '—'; });
            $id('commissionRow').style.display = 'none';
            $id('feeHint').textContent = 'Pick the delivery area to see the cost.';
            return;
        }
        var mine = ++request, sentCod = num($id('cod'));
        $.getJSON(quoteUrl, {
            zone: $id('zone').value, weight: num($id('weight')), length: num($id('length')),
            width: num($id('width')), height: num($id('height')), cod: sentCod
        }).done(function (q) {
            if (mine !== request) return;
            $id('feeFirst').textContent = rs(q.first);
            $id('feeExtraLabel').textContent = 'Extra kg × ' + q.extra_kg;
            $id('feeExtra').textContent = rs(q.extra);
            $id('feeCommission').textContent = rs(q.cod_commission);
            $id('commissionRow').style.display = q.cod_commission > 0 ? '' : 'none';
            $id('feeTotal').textContent = rs(q.total);
            $id('feeHint').textContent = 'Billed as ' + q.billed_weight + ' kg' + (q.by_volume ? ', from the box size (' + q.volume_weight + ' kg).' : '.');
            if ($id('charge') && !chargeTyped) $id('charge').value = q.courier_fee.toFixed(2);
            showCod();
            // The charge can push the COD over the commission limit.
            if (!again && num($id('cod')) !== sentCod) quote(true);
        }).fail(function () {
            if (mine === request) $id('feeHint').textContent = 'The cost could not be calculated. Check the weight and size.';
        });
    }

    var timer;
    function soon() { clearTimeout(timer); timer = setTimeout(quote, 300); }

    function pickZone() {
        var city = $id('city').value.trim().toLowerCase(), zone = zones[city];
        if (zone) $id('zone').value = zone;
        $id('zoneHint').textContent = city && !zone ? 'Pick the area once. It is remembered for this city.' : '';
        quote();
    }

    function waybill() {
        var printed = $id('waybillMode').value === 'existing';
        $id('waybillBox').style.display = printed ? '' : 'none';
        $id('waybillId').required = printed;
    }

    $id('city').addEventListener('change', pickZone);
    $id('zone').addEventListener('change', function () { quote(); });
    ['weight', 'length', 'width', 'height', 'goodsDue'].forEach(function (k) { if ($id(k)) $id(k).addEventListener('input', soon); });
    $id('payer').addEventListener('change', function () { codTyped = false; quote(); });
    if ($id('charge')) $id('charge').addEventListener('input', function () { chargeTyped = this.value !== ''; codTyped = false; soon(); });
    $id('cod').addEventListener('input', function () { codTyped = this.value !== ''; soon(); });
    $id('waybillMode').addEventListener('change', waybill);

    $id('parcelForm').addEventListener('submit', function () {
        $id('sendBtn').disabled = true;
        $id('sendBtn').textContent = 'Sending…';
    });

    var search = $id('saleSearch');
    if (search) {
        var searchTimer, createUrl = {!! json_encode(route('delivery.create'), $jsonFlags) !!};
        search.addEventListener('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () {
                var q = search.value.trim();
                $.getJSON({!! json_encode(route('delivery.sales.search'), $jsonFlags) !!}, { q: q }).done(function (res) {
                    if (q !== search.value.trim()) return;
                    var box = $('#saleResults').empty();
                    if (!res.data.length) box.append($('<div class="dlv-muted">').text('No invoice found.'));
                    res.data.forEach(function (s) {
                        $('<a class="dlv-pick">').attr('href', createUrl + '?transaction_id=' + s.id)
                            .append($('<span>').append($('<strong>').text(s.invoice_no), document.createTextNode(' · ' + (s.customer || 'Walk-in') + ' · ' + s.brand)))
                            .append($('<span>').text(rs(s.total))).appendTo(box);
                    });
                });
            }, 300);
        });
    }

    waybill();
    if ($id('zone').value) quote(); else pickZone();
})();
</script>
@endsection
