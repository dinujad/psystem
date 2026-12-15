@php $datesHidden = $period === 'custom' ? '' : 'display:none'; @endphp
<form class="pp-filter" method="get">
    @foreach($keep ?? [] as $k => $v)
    <input type="hidden" name="{{ $k }}" value="{{ $v }}">
    @endforeach
    @if(isset($people))
    <label>Employee<select name="user" onchange="this.form.submit()">
        <option value="">Choose</option>
        @foreach($people as $p)
        <option value="{{ $p['id'] }}" @selected($person && $person['id'] === $p['id'])>{{ $p['name'] }}</option>
        @endforeach
    </select></label>
    @endif
    @if(isset($sections))
    <label>Section<select name="section" onchange="this.form.submit()">
        <option value="">All staff</option>
        @foreach($sections as $k => $l)
        <option value="{{ $k }}" @selected($section === $k)>{{ $l }}</option>
        @endforeach
    </select></label>
    @endif
    <label>Period<select name="period" onchange="if (this.value !== 'custom') { this.form.submit(); } else { this.form.querySelectorAll('.pp-dates').forEach(function (d) { d.style.display = ''; }); }">
        @foreach($periods as $k => $l)
        <option value="{{ $k }}" @selected($period === $k)>{{ $l }}</option>
        @endforeach
    </select></label>
    <label class="pp-dates" style="{{ $datesHidden }}">From<input type="date" name="from" value="{{ $from->toDateString() }}"></label>
    <label class="pp-dates" style="{{ $datesHidden }}">To<input type="date" name="to" value="{{ $to->toDateString() }}"></label>
    <button class="pp-btn main pp-dates" style="{{ $datesHidden }}">Show</button>
    <button type="button" class="pp-btn" onclick="window.print()">Print</button>
</form>
<p class="pp-sub">{{ $from->format('d M Y') }}{{ $from->toDateString() === $to->toDateString() ? '' : ' to '.$to->format('d M Y') }}</p>
