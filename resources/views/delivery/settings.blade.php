@extends('layouts.app')
@section('title', 'Delivery settings')

@php
    $zones = \App\Services\DeliverySettings::ZONES;
    $cityRows = old('cities');
    if ($cityRows === null) {
        $cityRows = [];
        foreach ($settings['cities'] as $name => $zone) {
            $cityRows[] = ['name' => $name, 'zone' => $zone];
        }
    }
    $cityRows = array_values($cityRows);
    $unset = count(array_filter($cityRows, function ($row) { return empty($row['zone']); }));
@endphp

@section('css')
@include('delivery._styles')
<style>
.dlv-rates td, .dlv-rates th { padding:7px 12px 7px 0; background:none; border:0; text-align:left; }
.dlv-rates input { max-width:150px; margin-top:0 !important; }
.dlv-cities { display:grid; grid-template-columns:repeat(auto-fill,minmax(310px,1fr)); gap:8px 22px; max-height:440px; overflow:auto; padding-right:8px; }
.dlv-cities > div { display:grid; grid-template-columns:1fr 140px; gap:8px; }
.dlv-cities input, .dlv-cities select { margin-top:0 !important; padding:7px 9px !important; }
</style>
@endsection

@section('content')
<div class="dlv">
    <div class="dlv-head">
        <div>
            <h1>Delivery settings</h1>
            <div class="dlv-muted">Fardar rates, sender details and city areas</div>
        </div>
        <a href="{{ route('delivery.index') }}" class="dlv-btn">All deliveries</a>
    </div>

    @if($errors->any())
        <div class="dlv-note bad">{{ implode(' ', $errors->all()) }}</div>
    @endif

    <form method="POST" action="{{ route('delivery.settings.save') }}">
        @csrf
        <div class="dlv-card">
            <h2>Fardar rates</h2>
            <div class="dlv-muted" style="margin-bottom:10px;">From quotation 260706/22 of 6 July 2026, without tax. Change them here when Fardar sends new rates.</div>
            <table class="dlv-rates" style="font-size:13px">
                <tr><th>Area</th><th>First kg (Rs.)</th><th>Each extra kg (Rs.)</th></tr>
                @foreach($zones as $zone => $label)
                    <tr>
                        <td>{{ $label }}</td>
                        <td><input type="number" name="rates[{{ $zone }}][first]" value="{{ old("rates.$zone.first", $settings['rates'][$zone]['first']) }}" min="0" step="0.01" required aria-label="{{ $label }} first kg"></td>
                        <td><input type="number" name="rates[{{ $zone }}][extra]" value="{{ old("rates.$zone.extra", $settings['rates'][$zone]['extra']) }}" min="0" step="0.01" required aria-label="{{ $label }} extra kg"></td>
                    </tr>
                @endforeach
            </table>
            <div class="dlv-grid" style="margin-top:14px;">
                <label class="dlv-field">COD commission above (Rs.)
                    <input type="number" name="cod_over" value="{{ old('cod_over', $settings['cod_over']) }}" min="0" step="0.01" required>
                </label>
                <label class="dlv-field">COD commission (%)
                    <input type="number" name="cod_percent" value="{{ old('cod_percent', $settings['cod_percent']) }}" min="0" max="100" step="0.01" required>
                </label>
                <label class="dlv-field">Volume weight: L × W × H ÷
                    <input type="number" name="volume_divisor" value="{{ old('volume_divisor', $settings['volume_divisor']) }}" min="1" required>
                </label>
                <label class="dlv-field">Tax on Fardar charges (%)
                    <input type="number" name="tax_percent" value="{{ old('tax_percent', $settings['tax_percent']) }}" min="0" max="100" step="0.01" required>
                </label>
            </div>
        </div>

        <div class="dlv-grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));">
            @foreach(\App\Services\DeliverySettings::BRANDS as $brand => $label)
                <div class="dlv-card">
                    <h2>Sender on {{ $label }} slips</h2>
                    @foreach(['name' => 'Name', 'address' => 'Address', 'phone' => 'Phone', 'email' => 'Email'] as $field => $fieldLabel)
                        <label class="dlv-field" style="margin-bottom:12px;">{{ $fieldLabel }}
                            <input type="text" name="senders[{{ $brand }}][{{ $field }}]" value="{{ old("senders.$brand.$field", $settings['senders'][$brand][$field] ?? '') }}" {{ $field === 'email' ? '' : 'required' }}>
                        </label>
                    @endforeach
                </div>
            @endforeach
        </div>

        <div class="dlv-card">
            <h2>City areas</h2>
            <div class="dlv-muted" style="margin-bottom:12px;">
                {{ $unset }} cities have no area yet. The quotation doesn't say which area each city is in, so ask Fardar.
                You can also leave them: when a parcel is sent, the area picked for that city is remembered. Clear a name to remove the city.
            </div>
            <div class="dlv-cities" id="cities">
                @foreach($cityRows as $i => $row)
                    <div>
                        <input type="text" name="cities[{{ $i }}][name]" value="{{ $row['name'] ?? '' }}" maxlength="100" aria-label="City">
                        <select name="cities[{{ $i }}][zone]" aria-label="Area">
                            <option value="">Not set</option>
                            @foreach($zones as $zone => $label)
                                <option value="{{ $zone }}" {{ ($row['zone'] ?? '') === $zone ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
            </div>
            <button type="button" class="dlv-btn" id="addCity" style="margin-top:12px;">Add a city</button>
        </div>

        <div class="dlv-card">
            <h2>Status updates from Fardar</h2>
            <div class="dlv-muted">{{ $fardarConfigured ? 'Fardar is connected for sending parcels.' : 'Fardar is not connected for sending parcels yet.' }} Give Fardar this link (Reverse API), so parcel status changes here by itself:</div>
            <input type="text" readonly value="{{ $webhookUrl }}" onclick="this.select()">
            @if(! $webhookKeySet)
                <div class="dlv-note" style="margin:12px 0 0;">Anyone who knows this link can change a parcel's status. Set FARDAR_WEBHOOK_KEY on the server, then give Fardar the new link shown here.</div>
            @endif
        </div>

        <button type="submit" class="dlv-btn main">Save settings</button>
    </form>
</div>
@endsection

@section('javascript')
<script>
document.getElementById('addCity').addEventListener('click', function () {
    var list = document.getElementById('cities'), i = list.children.length, row = list.lastElementChild.cloneNode(true);
    row.querySelector('input').name = 'cities[' + i + '][name]';
    row.querySelector('input').value = '';
    row.querySelector('select').name = 'cities[' + i + '][zone]';
    row.querySelector('select').value = '';
    list.appendChild(row);
    row.querySelector('input').focus();
});
</script>
@endsection
