{{-- Finished jobs waiting for the final rating. Needs $waitingRatings and the Prod window on the page. --}}
@foreach($waitingRatings as $row)
<div style="display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;padding:10px 0;margin-top:8px;border-top:1px solid #f0f1f3;">
    <span><a href="{{ route('production.show', $row['job']) }}"><b>{{ $row['number'] }}</b></a> {{ $row['title'] }}, {{ $row['customer'] }}<br><small style="color:#4b5563;">Worked on it: {{ implode(', ', array_unique(array_column($row['people'], 'name'))) }}</small></span>
    <button type="button" class="pj-btn pp-btn main" onclick="Prod.rateAll({{ json_encode($row, JSON_UNESCAPED_UNICODE) }})">Rate the people</button>
</div>
@endforeach
