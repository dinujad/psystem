<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $t['number'] }} · {{ $businessName }}</title>
<style>
body { margin:0; background:#f3f4f6; font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; color:#1f2937; font-size:15px; }
.box { max-width:520px; margin:24px auto; padding:0 14px; }
.card { background:#fff; border:1px solid #e5e7eb; border-radius:14px; padding:20px; margin-bottom:14px; }
h1 { font-size:20px; margin:0 0 4px; color:#111827; }
.dim { color:#4b5563; font-size:13px; }
.status { display:inline-block; border-radius:999px; padding:4px 12px; font-weight:700; font-size:13px; background:#e8f1fc; color:#174a87; margin-top:10px; }
.status.Ready, .status.Handed { background:#dcfce7; color:#14532d; } .status.Waiting { background:#fef3c7; color:#78350f; } .status.Cancelled { background:#fee2e2; color:#991b1b; }
ol { list-style:none; margin:0; padding:0; }
li { display:flex; gap:12px; align-items:center; padding:10px 0; position:relative; }
li i { width:26px; height:26px; border-radius:50%; flex-shrink:0; display:flex; align-items:center; justify-content:center; font-style:normal; font-weight:800; font-size:13px; background:#e5e7eb; color:#4b5563; z-index:1; }
li.done i { background:#16a34a; color:#fff; } li.now i { background:#1d4ed8; color:#fff; box-shadow:0 0 0 4px #dbeafe; }
li.now span { font-weight:800; color:#111827; } li.next span { color:#6b7280; }
li:not(:last-child)::after { content:''; position:absolute; left:12px; top:36px; bottom:-10px; width:2px; background:#e5e7eb; }
li.done:not(:last-child)::after { background:#16a34a; }
.late { color:#b91c1c; font-weight:700; }
</style>
</head>
<body>
<div class="box">
    <div class="card">
        <div class="dim">{{ $businessName }}</div>
        <h1>{{ $t['title'] }}</h1>
        <div class="dim">Job {{ $t['number'] }}{{ $t['customer'] ? ' · '.$t['customer'] : '' }}</div>
        @if($t['items'])<div style="margin-top:8px;">{{ implode(', ', $t['items']) }}</div>@endif
        <span class="status {{ strtok($t['status'], ' ') }}">{{ $t['status'] }}</span>
        @if($t['waiting'])<p style="margin:10px 0 0;">{{ $t['waiting'] }}</p>@endif
        @if($t['due'])<p style="margin:10px 0 0;">Expected by <b>{{ $t['due'] }}</b>@if($t['late'])<br><span class="late">It is taking longer than planned. We are working on it.</span>@endif</p>@endif
    </div>
    <div class="card">
        <ol>
            @foreach($t['steps'] as $i => $s)
            <li class="{{ $s['state'] }}"><i>{{ $s['state'] === 'done' ? '✓' : $i + 1 }}</i><span>{{ $s['label'] }}{{ $s['state'] === 'now' ? ' (now)' : '' }}</span></li>
            @endforeach
        </ol>
    </div>
    <p class="dim" style="text-align:center;">Updated {{ $t['updated'] }}. Refresh the page to see the latest.</p>
</div>
</body>
</html>
