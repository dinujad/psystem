<div class="dlv-tabs no-print">
    @if(auth()->user()->permitted_locations() === 'all')
        <a href="{{ route('cashbook.day') }}" class="{{ $book === 'day' ? 'on' : '' }}">Start / End Day</a>
        <a href="{{ route('cashbook.report') }}" class="{{ $book === 'report' ? 'on' : '' }}">Day Report</a>
    @endif
    @foreach(\App\Services\CashBook::BOOKS as $key => $label)
        <a href="{{ route('cashbook.index', ['book' => $key] + ($keep ?? [])) }}" class="{{ $book === $key ? 'on' : '' }}">{{ $key === 'daily' ? 'All money' : str_replace(' Cashbook', '', $label) }}</a>
    @endforeach
</div>
