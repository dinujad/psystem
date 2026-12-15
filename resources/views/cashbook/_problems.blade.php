<div class="dlv-card cb-problems">
    <h2>Payments to check: {{ count($problems) }}</h2>
    <p class="dlv-muted">These make the count look wrong until they are in the right account.</p>
    <div class="dlv-scroll">
        <table class="dlv-table">
            <tbody>
            @foreach($problems as $row)
                <tr>
                    <td>
                        <strong>{{ $row->title }}</strong>
                        <div class="cb-sub">{{ $row->party }}{{ $row->party && $row->ref ? ' · ' : '' }}{{ $row->ref }}</div>
                    </td>
                    <td><span class="cb-red">{{ $row->why }}</span></td>
                    <td class="num {{ $row->in > 0 ? 'in' : 'out' }}">{{ $row->in > 0 ? '+' : '−' }} {{ $money($row->in + $row->out) }}</td>
                    @if($status !== 'closed')
                        <td class="no-print">
                            <form method="POST" action="{{ route('cashbook.day.assign', $row->id) }}" class="cb-inline">
                                @csrf
                                <select name="account_id" required aria-label="Right account">
                                    <option value="">Right account</option>
                                    @foreach($accounts as $id => $account)
                                        <option value="{{ $id }}">{{ $account->name }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="dlv-btn">Save</button>
                            </form>
                        </td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
