@extends('layouts.app')
@section('title', 'Delivery '.$parcel->waybill_no)

@php
    $brand = $parcel->brandKey();
    $sent = $parcel->isSynced();
    $history = array_reverse(is_array($parcel->status_history) ? $parcel->status_history : []);
    $payers = ['customer' => 'Customer', 'us' => 'We pay', 'included' => 'Customer, already in the invoice'];
@endphp

@section('css')
@include('delivery._styles')
@endsection

@section('content')
<div class="dlv">
    <div class="dlv-head">
        <div>
            <h1>{{ $parcel->waybill_no ? 'Waybill '.$parcel->waybill_no : 'Parcel without a waybill' }}</h1>
            <div style="display:flex;gap:6px;margin-top:8px;">
                <span class="dlv-tag {{ $parcel->state }}">{{ $parcel->current_status ?: 'Pending' }}</span>
                <span class="dlv-tag {{ $brand }}">{{ \App\Services\DeliverySettings::BRANDS[$brand] }}</span>
            </div>
        </div>
        <div class="dlv-actions">
            <a href="{{ route('delivery.index') }}" class="dlv-btn">All deliveries</a>
            @if($sent)
                <a href="{{ route('delivery.packing_slip', $parcel->id) }}" class="dlv-btn main" target="_blank"><i class="fa fa-print"></i> Packing slip</a>
            @else
                <a href="{{ route('delivery.create', ['retry' => $parcel->id]) }}" class="dlv-btn main">Fix and send again</a>
            @endif
        </div>
    </div>

    @if(! $sent)
        <div class="dlv-note bad">
            Fardar did not accept this parcel.
            @if($parcel->api_status_code)
                Reason: <strong>{{ $fardar->statusMessage((int) $parcel->api_status_code, $parcel->waybill_mode === 'existing') }}</strong>.
            @else
                There was no reply. Check the Fardar website first, in case the parcel was created there.
            @endif
        </div>
    @endif

    <div class="dlv-grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));align-items:start;">
        <div class="dlv-card">
            <h2>Receiver</h2>
            <table class="dlv-facts">
                <tr><td>Name</td><td>{{ $parcel->recipient_name }}</td></tr>
                <tr><td>Phone</td><td>{{ implode(' / ', array_filter([$parcel->recipient_contact_1, $parcel->recipient_contact_2])) }}</td></tr>
                <tr><td>Address</td><td>{{ $parcel->recipient_address }}</td></tr>
                <tr><td>City</td><td>{{ $parcel->recipient_city }}</td></tr>
                <tr><td>Area</td><td>{{ \App\Services\DeliverySettings::ZONES[$parcel->zone] ?? '—' }}</td></tr>
            </table>
        </div>

        <div class="dlv-card">
            <h2>Cost and collection</h2>
            <table class="dlv-facts">
                <tr><td>Cash to collect</td><td>Rs. {{ number_format((float) $parcel->amount, 2) }}</td></tr>
                @if($parcel->fardarCost() !== null)
                    <tr><td>Who pays delivery</td><td>{{ $payers[$parcel->charge_payer] ?? '—' }}</td></tr>
                    <tr><td>Delivery charge to customer</td><td>Rs. {{ number_format((float) $parcel->customer_charge, 2) }}</td></tr>
                    <tr><td>Courier fee ({{ $parcel->billed_weight }} kg)</td><td>Rs. {{ number_format((float) $parcel->courier_fee, 2) }}</td></tr>
                    <tr><td>COD commission</td><td>Rs. {{ number_format((float) $parcel->cod_commission, 2) }}</td></tr>
                    <tr class="sum"><td>Fardar charges us</td><td>Rs. {{ number_format($parcel->fardarCost(), 2) }}</td></tr>
                @endif
            </table>
        </div>

        <div class="dlv-card">
            <h2>Parcel</h2>
            <table class="dlv-facts">
                <tr>
                    <td>Invoice</td>
                    <td>
                        @if($parcel->transaction)
                            <a href="{{ action([\App\Http\Controllers\SellController::class, 'show'], [$parcel->transaction_id]) }}">{{ $parcel->transaction->invoice_no }}</a>
                        @else
                            —
                        @endif
                    </td>
                </tr>
                @if($parcel->productionJob)
                    <tr><td>Production job</td><td><a href="{{ route('production.show', $parcel->productionJob) }}">{{ $parcel->productionJob->job_number }}</a></td></tr>
                @endif
                <tr><td>Order number at Fardar</td><td>{{ $parcel->order_id ?: '—' }}</td></tr>
                <tr><td>What is inside</td><td>{{ $parcel->parcel_description }}</td></tr>
                <tr><td>Weight</td><td>{{ $parcel->parcel_weight }} kg</td></tr>
                @if((float) $parcel->length_cm > 0)
                    <tr><td>Box size</td><td>{{ (float) $parcel->length_cm }} × {{ (float) $parcel->width_cm }} × {{ (float) $parcel->height_cm }} cm</td></tr>
                @endif
                <tr><td>Type</td><td>{{ $parcel->exchange ? 'Exchange' : 'Normal' }}</td></tr>
                <tr><td>Sent by</td><td>{{ optional($parcel->creator)->user_full_name ?: '—' }}, {{ optional($parcel->created_at)->format('d M Y H:i') }}</td></tr>
            </table>
        </div>

        <div class="dlv-card">
            <h2>Tracking</h2>
            <table class="dlv-facts">
                @forelse($history as $row)
                    <tr><td>{{ date('d M Y H:i', strtotime($row['at'] ?? 'now')) }}</td><td>{{ $row['status'] ?? '' }}</td></tr>
                @empty
                    <tr><td>No updates yet</td><td></td></tr>
                @endforelse
            </table>
            @if($sent)
                <div class="dlv-actions" style="margin-top:14px;">
                    <a class="dlv-btn" href="{{ $parcel->trackingUrl() }}" target="_blank" rel="noopener">Open tracking page</a>
                    <button type="button" class="dlv-btn" data-url="{{ $parcel->trackingUrl() }}" onclick="var b=this;navigator.clipboard.writeText(b.dataset.url).then(function(){b.textContent='Link copied';});">Copy link for customer</button>
                </div>
            @endif
        </div>
    </div>

    @if(! empty($parcel->api_response))
        <details>
            <summary class="dlv-muted" style="cursor:pointer;">Fardar reply (for support)</summary>
            <pre style="margin-top:8px;font-size:12px;white-space:pre-wrap;">{{ json_encode($parcel->api_response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
        </details>
    @endif
</div>
@endsection
