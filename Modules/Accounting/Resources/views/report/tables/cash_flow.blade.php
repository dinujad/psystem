@php
    $titles = ['operating' => 'Operating activities', 'investing' => 'Investing activities', 'financing' => 'Financing activities'];
@endphp
<table class="table table-bordered table-condensed">
    <thead>
        <tr>
            <th>Cash moved because of</th>
            <th class="text-right">Cash in (+) / out (−)</th>
        </tr>
    </thead>
    <tbody>
        <tr class="rpt-subtotal" style="font-weight:700;">
            <td>Cash and bank at start</td>
            <td class="text-right">{{ number_format($report['opening'], 2) }}</td>
        </tr>
        @foreach ($titles as $key => $title)
            <tr class="rpt-section" style="background:#f3f4f6;font-weight:700;"><td colspan="2">{{ $title }}</td></tr>
            @forelse ($report['sections'][$key] as $name => $amount)
                <tr>
                    <td style="padding-left:18px;">{{ $name }}</td>
                    <td class="text-right {{ $amount < 0 ? 'text-danger' : '' }}">{{ number_format($amount, 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="2" class="text-muted" style="padding-left:18px;">None</td></tr>
            @endforelse
            <tr class="rpt-subtotal" style="font-weight:600;">
                <td>Net cash from {{ strtolower($title) }}</td>
                <td class="text-right">{{ number_format($report['section_totals'][$key], 2) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr class="rpt-total" style="font-weight:800;background:#e5e7eb;">
            <td>Net change in cash</td>
            <td class="text-right">{{ number_format($report['net_change'], 2) }}</td>
        </tr>
        <tr class="rpt-total" style="font-weight:800;background:#e5e7eb;">
            <td>Cash and bank at end</td>
            <td class="text-right">{{ number_format($report['closing'], 2) }}</td>
        </tr>
    </tfoot>
</table>
<p class="text-muted small">
    Cash accounts: {{ $report['cash_accounts']->implode(', ') ?: 'none found — link your bank/cash chart accounts to Payment Accounts' }}.
    @if (abs($report['difference']) >= 0.01)
        <span class="text-danger">Unexplained difference {{ number_format($report['difference'], 2) }} (one-sided journals — run Ledger health → Repair).</span>
    @endif
</p>
