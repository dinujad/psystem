@extends('layouts.app')
@section('title', 'Deliveries')

@section('css')
@include('delivery._styles')
@endsection

@section('content')
<div class="dlv">
    <div class="dlv-head">
        <div>
            <h1>Deliveries</h1>
            <div class="dlv-muted">
                Fardar Express Domestic. This month: {{ (int) $month->parcels }} parcels,
                estimated Fardar charges <strong>Rs. {{ number_format((float) $month->cost, 2) }}</strong>
            </div>
        </div>
        <div class="dlv-actions">
            @can('business_settings.access')
                <a href="{{ route('delivery.settings') }}" class="dlv-btn">Rates and settings</a>
            @endcan
            <a href="{{ route('delivery.create') }}" class="dlv-btn main">Send a parcel</a>
        </div>
    </div>

    @if(! $fardarConfigured)
        <div class="dlv-note bad">Fardar is not connected. FARDAR_CLIENT_ID and FARDAR_API_KEY must be set on the server before parcels can be sent.</div>
    @endif

    <div class="dlv-tabs">
        @foreach(['all' => 'All', 'pending' => 'Pending', 'transit' => 'On the way', 'delivered' => 'Delivered', 'failed' => 'Not sent / returned'] as $key => $label)
            <a href="{{ route('delivery.index', ['status' => $key, 'q' => $search]) }}" class="{{ $status === $key ? 'on' : '' }}">{{ $label }} {{ (int) ($counts[$key] ?? 0) }}</a>
        @endforeach
    </div>

    <div class="dlv-card">
        <form method="GET" style="display:flex;gap:8px;margin-bottom:14px;">
            <input type="hidden" name="status" value="{{ $status }}">
            <input type="search" name="q" value="{{ $search }}" placeholder="Waybill, invoice, name, phone or city" style="margin-top:0;max-width:380px;">
            <button type="submit" class="dlv-btn">Search</button>
        </form>

        <div class="dlv-scroll">
            <table class="dlv-table">
                <thead>
                    <tr>
                        <th>Waybill</th>
                        <th>Invoice</th>
                        <th>Receiver</th>
                        <th>Status</th>
                        <th class="num">To collect</th>
                        <th class="num">Fardar cost</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                @forelse($parcels as $parcel)
                    <tr>
                        <td>
                            <a href="{{ route('delivery.show', $parcel->id) }}">{{ $parcel->waybill_no ?: 'No waybill' }}</a>
                            <div class="dlv-muted">{{ optional($parcel->created_at)->format('d M Y') }}</div>
                        </td>
                        <td>
                            {{ optional($parcel->transaction)->invoice_no ?: ($parcel->order_id ?: '—') }}
                            <div><span class="dlv-tag {{ $parcel->brandKey() }}">{{ \App\Services\DeliverySettings::BRANDS[$parcel->brandKey()] }}</span></div>
                        </td>
                        <td>
                            {{ $parcel->recipient_name }}
                            <div class="dlv-muted">{{ $parcel->recipient_contact_1 }} · {{ $parcel->recipient_city }}</div>
                        </td>
                        <td>
                            <span class="dlv-tag {{ $parcel->state }}">{{ $parcel->current_status ?: 'Pending' }}</span>
                            <div class="dlv-muted">{{ optional($parcel->last_update_time)->format('d M, H:i') }}</div>
                        </td>
                        <td class="num">Rs. {{ number_format((float) $parcel->amount, 2) }}</td>
                        <td class="num">{{ $parcel->fardarCost() === null ? '—' : 'Rs. '.number_format($parcel->fardarCost(), 2) }}</td>
                        <td>
                            @if($parcel->isSynced())
                                <a href="{{ route('delivery.packing_slip', $parcel->id) }}" target="_blank" class="dlv-btn" style="padding:6px 11px;">Packing slip</a>
                            @else
                                <a href="{{ route('delivery.create', ['retry' => $parcel->id]) }}" class="dlv-btn" style="padding:6px 11px;">Fix and send</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="dlv-muted" style="padding:28px 12px;">{{ $search !== '' || $status !== 'all' ? 'No deliveries match.' : 'No deliveries yet. Press "Send a parcel" to start.' }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div style="margin-top:14px;">{{ $parcels->links() }}</div>
    </div>
</div>
@endsection
