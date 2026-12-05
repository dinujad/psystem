@php $fmt = function ($v) { return abs($v) < 0.005 ? '' : number_format($v, 2); }; @endphp
<table class="table table-bordered table-condensed">
    <thead>
        <tr>
            <th>Account</th>
            <th>GL code</th>
            <th class="text-right">Opening (Dr − Cr)</th>
            <th class="text-right">Debit</th>
            <th class="text-right">Credit</th>
            <th class="text-right">Closing debit</th>
            <th class="text-right">Closing credit</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($report['groups'] as $type => $rows)
            <tr class="rpt-section" style="background:#f3f4f6;font-weight:700;">
                <td colspan="7">{{ ucfirst($type) }}</td>
            </tr>
            @foreach ($rows as $row)
                <tr>
                    <td style="padding-left:18px;">{{ $row->name }}</td>
                    <td>{{ $row->gl_code }}</td>
                    <td class="text-right">{{ $fmt($row->opening) }}</td>
                    <td class="text-right">{{ $fmt($row->debit) }}</td>
                    <td class="text-right">{{ $fmt($row->credit) }}</td>
                    <td class="text-right">{{ $fmt($row->closing_debit) }}</td>
                    <td class="text-right">{{ $fmt($row->closing_credit) }}</td>
                </tr>
            @endforeach
            <tr class="rpt-subtotal" style="font-weight:600;">
                <td colspan="3">Total {{ $type }}</td>
                <td class="text-right">{{ number_format($rows->sum('debit'), 2) }}</td>
                <td class="text-right">{{ number_format($rows->sum('credit'), 2) }}</td>
                <td class="text-right">{{ number_format($rows->sum('closing_debit'), 2) }}</td>
                <td class="text-right">{{ number_format($rows->sum('closing_credit'), 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="7" class="text-center text-muted">No entries for this period.</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr class="rpt-total" style="font-weight:800;background:#e5e7eb;">
            <td colspan="3">Total</td>
            <td class="text-right">{{ number_format($report['totals']['debit'], 2) }}</td>
            <td class="text-right">{{ number_format($report['totals']['credit'], 2) }}</td>
            <td class="text-right">{{ number_format($report['totals']['closing_debit'], 2) }}</td>
            <td class="text-right">{{ number_format($report['totals']['closing_credit'], 2) }}</td>
        </tr>
    </tfoot>
</table>
@if (abs($report['totals']['difference']) >= 0.01)
    <p class="text-danger"><b>Debits and credits differ by {{ number_format($report['totals']['difference'], 2) }}.</b>
        Run Accounting → Settings → Ledger health → Repair.</p>
@else
    <p class="text-success">Debits equal credits.</p>
@endif
