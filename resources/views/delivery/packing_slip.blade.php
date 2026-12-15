@php
    // Everything on the slip is sized from its paper, so it fits a label as well as A4.
    $short = $landscape || $width > $height * 0.9;
    $base = $short ? min($width / 1.5, $height) : min($width, $height / 1.5);
    $cod = (float) $parcel->amount;
    $maxItems = $short ? 4 : 6;
    $qty = function ($n) {
        return rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    };
    $accent = $brand === 'safetysign' ? '#f9a810' : '#e31e24';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Packing slip {{ $code }}</title>
    <style>
        * { box-sizing:border-box; margin:0; }
        body { background:#e5e7eb; color:#000; font-family:Arial, Helvetica, sans-serif; }
        .bar { background:#fff; border-bottom:1px solid #d1d5db; padding:12px 18px; display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end; font-size:13px; }
        .bar label { font-size:12px; font-weight:700; color:#4b5563; }
        .bar select, .bar input { display:block; margin-top:4px; height:36px; border:1px solid #d1d5db; border-radius:8px; padding:0 10px; font-size:14px; background:#fff; color:#111827; }
        .bar input { width:80px; }
        .bar button, .bar a { height:36px; border-radius:8px; padding:0 16px; font-size:13px; font-weight:700; border:1px solid #d1d5db; background:#fff; color:#374151; text-decoration:none; display:inline-flex; align-items:center; cursor:pointer; }
        .bar .print { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
        .stage { padding:24px; display:flex; justify-content:center; }

        .slip { --u:calc({{ round($base, 4) }}{{ $unit }} / 100); width:{{ $width }}{{ $unit }}; height:{{ $height }}{{ $unit }}; background:#fff; overflow:hidden; display:flex; flex-direction:column; padding:calc(var(--u) * 3.5); font-size:calc(var(--u) * 3.3); line-height:1.3; }
        .top { display:flex; justify-content:space-between; align-items:center; gap:calc(var(--u) * 3); padding-bottom:calc(var(--u) * 2); border-bottom:calc(var(--u) * 1) solid {{ $accent }}; }
        .top .logo { height:calc(var(--u) * 14); width:calc(var(--u) * 42); object-fit:contain; object-position:left center; }
        .top .logo.printworks { object-fit:cover; object-position:left 62%; width:calc(var(--u) * 36); }
        .top .ref { text-align:right; }
        .top .ref b { display:block; font-size:calc(var(--u) * 5); }
        .main { flex:1; min-height:0; display:flex; flex-direction:column; }
        .side .main { flex-direction:row; gap:calc(var(--u) * 4); }
        .side .main > div { flex:1; min-width:0; display:flex; flex-direction:column; }
        h2 { font-size:calc(var(--u) * 3.1); font-weight:700; color:#333; margin-bottom:calc(var(--u) * .6); }
        .to { padding:calc(var(--u) * 2.4) 0; border-bottom:1px solid #000; }
        .to .name { font-size:calc(var(--u) * 5.4); font-weight:700; line-height:1.15; }
        .to .addr { font-size:calc(var(--u) * 4.1); margin:calc(var(--u) * .8) 0; overflow-wrap:anywhere; }
        .to .city, .to .tel { font-size:calc(var(--u) * 5); font-weight:700; }
        .from { padding:calc(var(--u) * 2) 0; border-bottom:1px solid #000; }
        .items { padding:calc(var(--u) * 2) 0; flex:1; min-height:0; overflow:hidden; }
        .items div { display:flex; justify-content:space-between; gap:calc(var(--u) * 3); }
        .items div span:first-child { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .items div span:last-child { white-space:nowrap; font-weight:700; }
        .cod { border:calc(var(--u) * .6) solid #000; padding:calc(var(--u) * 1.6) calc(var(--u) * 2.5); display:flex; justify-content:space-between; align-items:center; margin-bottom:calc(var(--u) * 2); }
        .cod b { font-size:calc(var(--u) * 6.4); white-space:nowrap; }
        .codes { display:flex; align-items:center; justify-content:space-between; gap:calc(var(--u) * 4); }
        .codes .bc { flex:1; text-align:center; min-width:0; }
        .codes .bc img { width:100%; height:calc(var(--u) * 12); }
        .codes .bc b { font-size:calc(var(--u) * 4.4); letter-spacing:.04em; }
        .codes .qr { text-align:center; font-size:calc(var(--u) * 2.6); }
        .codes .qr img { width:calc(var(--u) * 18); height:calc(var(--u) * 18); display:block; }

        @media print {
            @page { size:{{ $width }}{{ $unit }} {{ $height }}{{ $unit }}; margin:0; }
            body { background:#fff; }
            .bar { display:none; }
            .stage { padding:0; display:block; }
            .slip { -webkit-print-color-adjust:exact; print-color-adjust:exact; break-inside:avoid; }
        }
    </style>
</head>
<body>
<form class="bar" method="get" action="{{ $formAction }}">
    <label>Brand
        <select name="brand" onchange="this.form.submit()">
            @foreach(\App\Services\DeliverySettings::BRANDS as $key => $label)
                <option value="{{ $key }}" {{ $brand === $key ? 'selected' : '' }}>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label>Paper
        <select name="size" onchange="this.form.submit()">
            @foreach($sizes as $key => $size)
                <option value="{{ $key }}" {{ $sizeKey === $key ? 'selected' : '' }}>{{ $size[0] }}</option>
            @endforeach
            <option value="custom" {{ $sizeKey === 'custom' ? 'selected' : '' }}>Other size</option>
        </select>
    </label>
    @if($sizeKey === 'custom')
        <label>Width
            <input type="number" name="width" value="{{ $width }}" min="1" step="0.01">
        </label>
        <label>Height
            <input type="number" name="height" value="{{ $height }}" min="1" step="0.01">
        </label>
        <label>Unit
            <select name="unit">
                @foreach(['in', 'mm', 'cm'] as $u)
                    <option value="{{ $u }}" {{ $unit === $u ? 'selected' : '' }}>{{ $u }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit">Apply</button>
    @else
        <label>Direction
            <select name="orientation" onchange="this.form.submit()">
                <option value="portrait" {{ $landscape ? '' : 'selected' }}>Upright</option>
                <option value="landscape" {{ $landscape ? 'selected' : '' }}>Sideways</option>
            </select>
        </label>
    @endif
    <span style="flex:1;"></span>
    <a href="{{ $backUrl }}">Back</a>
    <button type="button" class="print" onclick="window.print()">Print</button>
</form>

<div class="stage">
    <div class="slip {{ $short ? 'side' : '' }}">
        <div class="top">
            @if($logo)
                <img src="{{ $logo }}" alt="{{ $sender['name'] }}" class="logo {{ $brand }}">
            @else
                <strong>{{ $sender['name'] }}</strong>
            @endif
            <div class="ref">
                Invoice<b>{{ $orderNo ?: '—' }}</b>
                {{ optional($parcel->created_at)->format('d M Y') ?: date('d M Y') }}
            </div>
        </div>

        <div class="main">
            <div>
                <div class="to">
                    <h2>Deliver to</h2>
                    <div class="name">{{ $parcel->recipient_name }}</div>
                    <div class="addr">{!! nl2br(e($parcel->recipient_address ?: 'No address')) !!}</div>
                    @if($parcel->recipient_city)
                        <div class="city">{{ $parcel->recipient_city }}</div>
                    @endif
                    <div class="tel">{{ implode(' / ', array_filter([$parcel->recipient_contact_1, $parcel->recipient_contact_2])) ?: 'No phone' }}</div>
                </div>
                <div class="from">
                    <h2>From</h2>
                    <strong>{{ $sender['name'] }}</strong>, {{ $sender['address'] }}<br>
                    {{ implode(' · ', array_filter([$sender['phone'], $sender['email'] ?? ''])) }}
                </div>
            </div>

            <div style="display:flex;flex-direction:column;flex:1;min-height:0;">
                <div class="items">
                    <h2>Items{{ $parcel->parcel_weight ? ' · '.$parcel->parcel_weight.' kg' : '' }}</h2>
                    @forelse($items->take($maxItems) as $line)
                        <div>
                            <span>{{ optional($line->product)->name ?: 'Item' }}</span>
                            <span>{{ $qty($line->quantity) }} {{ optional($line->sub_unit)->short_name ?: optional(optional($line->product)->unit)->short_name }}</span>
                        </div>
                    @empty
                        <div><span>{{ $parcel->parcel_description }}</span><span></span></div>
                    @endforelse
                    @if($items->count() > $maxItems)
                        <div><span>and {{ $items->count() - $maxItems }} more on the invoice</span><span></span></div>
                    @endif
                </div>

                <div class="cod">
                    @if($cod > 0)
                        <span>Collect cash (COD)</span><b>Rs. {{ number_format($cod, 2) }}</b>
                    @else
                        <span>Nothing to collect</span><b>PAID</b>
                    @endif
                </div>

                <div class="codes">
                    <div class="bc">
                        @if($code !== '')
                            <img src="data:image/png;base64,{{ DNS1D::getBarcodePNG($code, 'C128', 2, 60) }}" alt="Barcode">
                        @endif
                        <b>{{ $sent ? $code : 'No Fardar waybill yet' }}</b>
                        @if($sent)
                            <div>{{ \App\DeliveryParcel::COURIER_NAME }}</div>
                        @endif
                    </div>
                    @if($trackUrl)
                        <div class="qr">
                            <img src="data:image/png;base64,{{ DNS2D::getBarcodePNG($trackUrl, 'QRCODE', 6, 6) }}" alt="QR code">
                            {{ $sent ? 'Track parcel' : 'View invoice' }}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
