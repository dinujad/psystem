@php
    $showBalance = $opening !== null;
    $showJobs = in_array($book, ['sales', 'advances'], true);
    $span = 3 + ($showJobs ? 1 : 0);
    $stageLabels = ['advance' => 'Advance', 'part' => 'Part payment', 'balance' => 'Balance paid', 'full' => 'Paid in full'];
    $phoneKey = function ($phone) { return substr(preg_replace('/\D+/', '', (string) $phone), -9); };
@endphp
@if(! $days)
    <div class="cb-empty">
        @if($book === 'petty' && ! $petty)
            Choose the petty cash account above to start this cashbook.
        @else
            Nothing recorded for this period.
        @endif
    </div>
@else
<div class="dlv-scroll">
    <table class="dlv-table">
        <thead>
            <tr>
                <th>Time</th>
                <th>Details</th>
                @if($showJobs)
                    <th>Production</th>
                @endif
                <th>Account</th>
                <th class="num">{{ $book === 'advances' ? 'Received' : 'Cash in' }}</th>
                <th class="num">{{ $book === 'advances' ? 'Given' : 'Cash out' }}</th>
                @if($showBalance)
                    <th class="num">Balance</th>
                @endif
            </tr>
        </thead>
        <tbody>
        @if($showBalance)
            <tr>
                <td></td>
                <td colspan="{{ $span + 1 }}"><strong>Opening balance</strong></td>
                <td class="num"><strong>{{ $money($opening) }}</strong></td>
            </tr>
        @endif
        @foreach($days as $day)
            <tr class="cb-day">
                <td colspan="{{ $span }}">{{ date('D, d M Y', strtotime($day->date)) }}</td>
                <td class="num">{{ $money($day->in) }}</td>
                <td class="num">{{ $money($day->out) }}</td>
                @if($showBalance)
                    <td class="num">{{ $money($day->balance) }}</td>
                @endif
            </tr>
            @foreach($day->rows as $row)
                @php $time = substr((string) $row->at, 11, 5); @endphp
                <tr>
                    <td class="cb-sub">{{ $time && $time !== '00:00' ? date('g:i A', strtotime($time)) : '' }}</td>
                    <td>
                        <strong>{{ $row->title }}</strong>
                        @if($row->stage)
                            <span class="dlv-tag {{ ['advance' => 'pending', 'part' => 'transit'][$row->stage] ?? 'delivered' }}">{{ $stageLabels[$row->stage] }}</span>
                        @endif
                        <div class="cb-sub">
                            {{ $row->party }}{{ $row->party && $row->ref ? ' · ' : '' }}
                            @if($row->sale_id)
                                <a href="{{ url('/sells/'.$row->sale_id) }}">{{ $row->ref }}</a>
                            @else
                                {{ $row->ref }}
                            @endif
                        </div>
                        @if($row->note)
                            <div class="cb-sub">{{ $row->note }}</div>
                        @endif
                        @if($row->due !== null)
                            <div class="cb-sub">Invoice {{ $money($row->total) }}, {{ $row->due > 0 ? 'still to pay '.$money($row->due) : 'now fully paid' }}</div>
                        @endif
                        @if($row->source === 'staff')
                            <form method="POST" action="{{ route('cashbook.staff.delete', $row->id) }}" class="no-print" data-ask="Delete this staff advance entry? The account balance is corrected too.">
                                @csrf
                                <button type="submit" class="cb-link red">Delete</button>
                            </form>
                        @endif
                    </td>
                    @if($showJobs)
                        <td>
                            @foreach($jobs[$row->sale_id] ?? [] as $job)
                                <div>
                                    <a href="{{ route('production.show', $job->id) }}">{{ $job->number }}</a>
                                    <span class="dlv-tag {{ $job->done ? 'delivered' : 'transit' }}">{{ $job->stage }}</span>
                                </div>
                                <div class="cb-sub">Job cost so far {{ $money($job->cost) }}</div>
                                @if($book === 'advances')
                                    <form method="POST" action="{{ route('cashbook.jobs.unlink', $job->id) }}" class="no-print">
                                        @csrf
                                        <button type="submit" class="cb-link red">Unlink</button>
                                    </form>
                                @endif
                            @endforeach
                            @if($book === 'advances' && $row->sale_id && empty($jobs[$row->sale_id]))
                                <button type="button" class="cb-link no-print" data-link-sale="{{ $row->sale_id }}" data-invoice="{{ $row->ref }}" data-phone="{{ $phoneKey($row->phone) }}">Link a job</button>
                            @endif
                        </td>
                    @endif
                    <td>
                        @if($canAssign && ! $row->account && $row->source === 'payment' && $row->in + $row->out > 0)
                            <label class="cb-check cb-red" style="margin:0;"><input type="checkbox" form="cb-assign" name="payments[]" value="{{ $row->id }}" class="no-print"> No account</label>
                        @else
                            {{ $row->account ?: ($row->in + $row->out > 0 ? 'No account' : '') }}
                        @endif
                        <div class="cb-sub">{{ $methods[$row->method] ?? $row->method }}{{ $row->cheque ? ' '.$row->cheque : '' }}</div>
                    </td>
                    <td class="num in">{{ $row->in > 0 ? $money($row->in) : '' }}</td>
                    <td class="num out">{{ $row->out > 0 ? $money($row->out) : '' }}</td>
                    @if($showBalance)
                        <td class="num">{{ $money($row->balance) }}</td>
                    @endif
                </tr>
            @endforeach
        @endforeach
            <tr class="cb-total">
                <td colspan="{{ $span }}">Total</td>
                <td class="num">{{ $money($totals['in']) }}</td>
                <td class="num">{{ $money($totals['out']) }}</td>
                @if($showBalance)
                    <td class="num">{{ $money($opening + $totals['in'] - $totals['out']) }}</td>
                @endif
            </tr>
        </tbody>
    </table>
</div>
@endif
