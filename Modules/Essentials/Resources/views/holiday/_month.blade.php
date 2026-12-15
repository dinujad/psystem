{{-- Month calendar: Sundays are always holidays; an admin clicks a day to add or remove a holiday. --}}
<style>
    .hm-card { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:16px 18px; margin-bottom:16px; }
    .hm-head { display:flex; flex-wrap:wrap; align-items:center; gap:8px 12px; margin-bottom:12px; }
    .hm-head h3 { margin:0; font-size:20px; font-weight:700; min-width:170px; }
    .hm-grid { display:grid; grid-template-columns:repeat(7, minmax(0, 1fr)); gap:6px; }
    .hm-dow { font-weight:700; color:#6b7280; font-size:12px; text-align:center; }
    .hm-day { min-height:64px; border:1px solid #e5e7eb; border-radius:8px; background:#fff; padding:6px 8px; text-align:left; width:100%; overflow:hidden; line-height:1.25; }
    .hm-day b { display:block; font-size:15px; }
    .hm-day small { display:block; overflow-wrap:anywhere; }
    button.hm-day:hover, button.hm-day:focus { border-color:#2563eb; outline:none; }
    .hm-day.hm-sunday { background:#fff7ed; border-color:#fdba74; color:#9a3412; }
    .hm-day.hm-holiday { background:#fef2f2; border-color:#f87171; color:#991b1b; }
    .hm-names { margin-top:14px; max-width:620px; }
    .hm-row { display:flex; gap:10px; align-items:center; margin-bottom:8px; }
    .hm-row span { min-width:110px; font-weight:700; }
    @media (max-width: 600px) { .hm-day { min-height:48px; padding:4px; } .hm-day small { font-size:10px; } .hm-row span { min-width:84px; } }
</style>
<div class="hm-card">
    <form method="post" action="{{ action([\Modules\Essentials\Http\Controllers\EssentialsHolidayController::class, 'saveMonth']) }}" id="hm_form">
        @csrf
        <input type="hidden" name="month" value="{{ $calendar['month'] }}">
        <div class="hm-head">
            <a class="btn btn-default btn-sm" href="?month={{ $calendar['previous'] }}" aria-label="Previous month"><i class="fa fa-chevron-left"></i></a>
            <h3>{{ $calendar['label'] }}</h3>
            <a class="btn btn-default btn-sm" href="?month={{ $calendar['next'] }}" aria-label="Next month"><i class="fa fa-chevron-right"></i></a>
            @if($calendar['confirmed'])
                <span class="label label-success">Holidays set{{ trim($calendar['confirmed']->first_name.' '.$calendar['confirmed']->last_name) !== '' ? ' by '.trim($calendar['confirmed']->first_name.' '.$calendar['confirmed']->last_name) : '' }}</span>
            @else
                <span class="label label-warning">Holidays not set yet</span>
            @endif
        </div>
        <p class="text-muted">Every Sunday is a holiday for all employees. @if($can_set) Click a day to add a holiday; click it again to remove it. @endif</p>

        <div class="hm-grid">
            @foreach(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $dow)
                <div class="hm-dow">{{ $dow }}</div>
            @endforeach
            @for($i = 0; $i < $calendar['blanks']; $i++)
                <div></div>
            @endfor
            @foreach($calendar['days'] as $day)
                @php $class = ($day['name'] || $day['fixed']) ? 'hm-holiday' : ($day['sunday'] ? 'hm-sunday' : ''); @endphp
                @if($can_set && !$day['fixed'])
                    <button type="button" class="hm-day {{ $class }}" data-date="{{ $day['date'] }}" data-label="{{ date('D, d M', strtotime($day['date'])) }}" data-sunday="{{ $day['sunday'] ? 1 : 0 }}" data-name="{{ $day['name'] }}">
                        <b>{{ (int) substr($day['date'], 8) }}</b><small class="hm-text">{{ $day['name'] ?: ($day['sunday'] ? 'Holiday' : '') }}</small>
                    </button>
                @else
                    <div class="hm-day {{ $class }}">
                        <b>{{ (int) substr($day['date'], 8) }}</b><small>{{ $day['fixed'] ?: ($day['name'] ?: ($day['sunday'] ? 'Holiday' : '')) }}</small>
                    </div>
                @endif
            @endforeach
        </div>

        @if($can_set)
            <div class="hm-names" id="hm_names"></div>
            <button type="submit" class="btn btn-primary" id="hm_save">Save {{ $calendar['label'] }} holidays</button>
            <span class="text-muted" style="margin-left:8px;">If there are no other holidays, just save.</span>
        @endif
    </form>
</div>
