@if (!empty($detail))
    @php $acc = $detail['account']; @endphp
    <h4 style="margin-top:0;">{{ $acc->name }} @if ($acc->gl_code)<small>({{ $acc->gl_code }})</small>@endif
        <small>{{ ucfirst($acc->account_type) }} · balance shown as {{ in_array($acc->account_type, ['asset', 'expense']) ? 'debit − credit' : 'credit − debit' }}</small></h4>
    <table class="table table-bordered table-condensed">
        <thead>
            <tr>
                <th>Date</th>
                <th>Journal</th>
                <th>Reference</th>
                <th>Description</th>
                <th>Location</th>
                <th class="text-right">Debit</th>
                <th class="text-right">Credit</th>
                <th class="text-right">Balance</th>
            </tr>
        </thead>
        <tbody>
            <tr class="rpt-subtotal" style="font-weight:600;">
                <td colspan="7">Opening balance</td>
                <td class="text-right">{{ number_format($detail['opening'], 2) }}</td>
            </tr>
            @foreach ($detail['lines'] as $line)
                <tr>
                    <td>{{ $line->date }}</td>
                    <td><a href="{{ url('accounting/journal_entry/' . $line->transaction_number . '/show') }}">{{ $line->transaction_number }}</a></td>
                    <td>{{ $line->reference }}</td>
                    <td>{{ $line->notes }}</td>
                    <td>{{ $line->location }}</td>
                    <td class="text-right">{{ $line->debit ? number_format($line->debit, 2) : '' }}</td>
                    <td class="text-right">{{ $line->credit ? number_format($line->credit, 2) : '' }}</td>
                    <td class="text-right">{{ number_format($line->balance, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="rpt-total" style="font-weight:800;background:#e5e7eb;">
                <td colspan="5">Totals / closing balance</td>
                <td class="text-right">{{ number_format($detail['debit'], 2) }}</td>
                <td class="text-right">{{ number_format($detail['credit'], 2) }}</td>
                <td class="text-right">{{ number_format($detail['closing'], 2) }}</td>
            </tr>
        </tfoot>
    </table>
@else
    <table class="table table-bordered table-condensed">
        <thead>
            <tr>
                <th>Account</th>
                <th>GL code</th>
                <th class="text-right">Opening balance</th>
                <th class="text-right">Debit</th>
                <th class="text-right">Credit</th>
                <th class="text-right">Closing balance</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($summary as $type => $rows)
                <tr class="rpt-section" style="background:#f3f4f6;font-weight:700;"><td colspan="6">{{ ucfirst($type) }}</td></tr>
                @foreach ($rows as $row)
                    <tr>
                        <td style="padding-left:18px;">
                            <a href="{{ url('report/accounting/ledger?' . http_build_query(['account_id' => $row->id, 'start_date' => $start_date, 'end_date' => $end_date, 'location_id' => $location_id])) }}">{{ $row->name }}</a>
                        </td>
                        <td>{{ $row->gl_code }}</td>
                        <td class="text-right">{{ number_format($row->opening_balance, 2) }}</td>
                        <td class="text-right">{{ number_format($row->debit, 2) }}</td>
                        <td class="text-right">{{ number_format($row->credit, 2) }}</td>
                        <td class="text-right">{{ number_format($row->closing_balance, 2) }}</td>
                    </tr>
                @endforeach
            @empty
                <tr><td colspan="6" class="text-center text-muted">No entries for this period.</td></tr>
            @endforelse
        </tbody>
    </table>
    <p class="text-muted small">Click an account to see every entry with a running balance.</p>
@endif
