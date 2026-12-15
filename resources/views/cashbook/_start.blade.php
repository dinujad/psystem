<form method="POST" action="{{ route('cashbook.day.start') }}" class="no-print">
    @csrf
    <input type="hidden" name="date" value="{{ $date }}">
    <div class="cb-two">
        <div class="dlv-card">
            <h2>Cash in hand: count it and type the amount</h2>
            @foreach($cash as $id => $line)
                <div class="cb-count" data-count="{{ $line->opening_expected }}">
                    <div class="cb-count-head">
                        <strong>{{ $line->name }}</strong>
                        <span class="dlv-tag" data-result></span>
                    </div>
                    <div class="cb-sub">{{ $isFirst ? 'The system says' : 'Should be, from the last close' }} {{ $money($line->opening_expected) }}</div>
                    @if($line->in > 0 || $line->out > 0)
                        <div class="cb-red" style="font-size:12px;">
                            Already recorded for this day: in {{ $money($line->in) }}, out {{ $money($line->out) }}.
                            Type the cash there was before these. If you count now and they are already in the drawer, take off {{ $money($line->in) }} and add {{ $money($line->out) }}.
                        </div>
                    @endif
                    <label class="dlv-field">Counted (Rs.)
                        <input type="number" name="counted[{{ $id }}]" value="{{ old("counted.$id") }}" min="0" step="0.01" required data-counted class="cb-big">
                    </label>
                    @include('cashbook._note_counter')
                    @if(abs($line->system - $line->opening_expected) > 0.005 || $isFirst)
                        <div class="cb-sub">Account balance in the system: {{ $money($line->system) }}</div>
                    @endif
                    <label class="cb-check">
                        <input type="checkbox" name="match[{{ $id }}]" value="1" {{ old("match.$id") ? 'checked' : '' }}>
                        Correct the account balance to the counted amount
                    </label>
                </div>
            @endforeach
        </div>
        <div>
            <div class="dlv-card">
                <h2>Bank accounts (from the system)</h2>
                @if($banks)
                    <table class="dlv-facts">
                        @foreach($banks as $line)
                            <tr>
                                <td>{{ $line->name }}</td>
                                <td class="{{ $line->opening < 0 ? 'cb-red' : '' }}">{{ $money($line->opening) }}</td>
                            </tr>
                        @endforeach
                        <tr class="sum"><td>Total</td><td>{{ $money(array_sum(array_column($banks, 'opening'))) }}</td></tr>
                    </table>
                @else
                    <p class="dlv-muted">No bank accounts.</p>
                @endif
            </div>
            <div class="dlv-card">
                <label class="dlv-field">Note{{ $isFirst ? ' (optional)' : ' (needed when the cash is different)' }}
                    <input type="text" name="note" maxlength="190" value="{{ old('note') }}">
                </label>
                <button type="submit" class="dlv-btn main" style="width:100%;">Start the day</button>
            </div>
        </div>
    </div>
</form>
