@if($chequesDue > 0)
    <div class="dlv-note no-print">
        Cheques we gave that are past their date and not marked paid: {{ $chequesDue }}.
        <a href="{{ route('inventory.purchases.due_cheques', ['filter' => 'overdue']) }}">See them</a>
    </div>
@endif

<details class="dlv-card no-print">
    <summary style="cursor:pointer;font-weight:800;">Take cash to the bank, or move money between accounts</summary>
    <form method="POST" action="{{ route('cashbook.day.transfer') }}" style="margin-top:14px;">
        @csrf
        <input type="hidden" name="date" value="{{ $date }}">
        <div class="dlv-grid">
            @foreach(['from_account' => 'From', 'to_account' => 'To'] as $field => $label)
                <label class="dlv-field">{{ $label }}
                    <select name="{{ $field }}" required>
                        <option value="">Choose an account</option>
                        @foreach($accounts as $id => $account)
                            <option value="{{ $id }}" {{ (string) old($field) === (string) $id ? 'selected' : '' }}>{{ $account->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endforeach
            <label class="dlv-field">Amount (Rs.)
                <input type="number" name="amount" min="0.01" step="0.01" required>
            </label>
            <label class="dlv-field">Slip number or note (optional)
                <input type="text" name="note" maxlength="150">
            </label>
        </div>
        <button type="submit" class="dlv-btn" style="margin-top:14px;">Move money</button>
    </form>
</details>

<form method="POST" action="{{ route('cashbook.day.end', $day->id) }}" class="no-print" data-ask="End this day? Entries for it can then only be changed after it is reopened.">
    @csrf
    <div class="dlv-card">
        <h2>End the day</h2>
        <div class="cb-two">
            <div>
                @foreach($cash as $id => $line)
                    <div class="cb-count" data-count="{{ $line->expected }}">
                        <div class="cb-count-head">
                            <strong>{{ $line->name }}</strong>
                            <span class="dlv-tag" data-result></span>
                        </div>
                        <div class="cb-sub">Should be {{ $money($line->expected) }}</div>
                        <label class="dlv-field">Counted (Rs.)
                            <input type="number" name="counted[{{ $id }}]" value="{{ old("counted.$id") }}" min="0" step="0.01" required data-counted class="cb-big">
                        </label>
                        @include('cashbook._note_counter')
                        <div data-reason>
                            <label class="dlv-field">Why is it different?
                                <input type="text" name="reason[{{ $id }}]" value="{{ old("reason.$id") }}" maxlength="190" data-why>
                            </label>
                            <label class="cb-check">
                                <input type="checkbox" name="match[{{ $id }}]" value="1" {{ old("match.$id") ? 'checked' : '' }}>
                                Correct the account balance to the counted amount
                            </label>
                        </div>
                    </div>
                @endforeach
            </div>
            <div>
                @foreach($banks as $id => $line)
                    <div class="cb-count" data-count="{{ $line->expected }}">
                        <div class="cb-count-head">
                            <strong>{{ $line->name }}</strong>
                            <span>{{ $money($line->expected) }}</span>
                        </div>
                        <details {{ old("counted.$id") !== null ? 'open' : '' }}>
                            <summary class="cb-link">Check with the bank</summary>
                            <label class="dlv-field">Balance the bank shows (Rs.)
                                <input type="number" name="counted[{{ $id }}]" value="{{ old("counted.$id") }}" step="0.01" data-counted>
                            </label>
                            <span class="dlv-tag" data-result></span>
                            <div data-reason>
                                <label class="dlv-field">Why is it different?
                                    <input type="text" name="reason[{{ $id }}]" value="{{ old("reason.$id") }}" maxlength="190" data-why>
                                </label>
                            </div>
                        </details>
                    </div>
                @endforeach
                <label class="dlv-field">Note for the day (optional)
                    <input type="text" name="note" maxlength="190" value="{{ old('note') }}">
                </label>
                <button type="submit" class="dlv-btn main" style="width:100%;">End the day</button>
            </div>
        </div>
    </div>
</form>

<p class="cb-sub">
    Started by {{ $people[$day->opened_by] ?? 'unknown' }}, {{ $time($day->opened_at) }}{{ $day->opening_note ? '. '.$day->opening_note : '' }}
</p>
@if($canReopen && ! $history)
    <form method="POST" action="{{ route('cashbook.day.cancel_start', $day->id) }}" class="no-print" data-ask="Take back the start of this day? You will count the cash again.">
        @csrf
        <button type="submit" class="cb-link red">Started with a wrong count? Take the start back</button>
    </form>
@endif
