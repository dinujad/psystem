@php
    $titles = ['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity'];
@endphp
<table class="table table-bordered table-condensed">
    <thead>
        <tr>
            <th>Account</th>
            <th>GL code</th>
            <th class="text-right">Balance</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($titles as $type => $title)
            @php $section = $report['sections'][$type]; @endphp
            <tr class="rpt-section" style="background:#f3f4f6;font-weight:700;"><td colspan="3">{{ $title }}</td></tr>
            @foreach ($section['groups'] as $subtype => $rows)
                <tr><td colspan="3" style="padding-left:12px;font-weight:600;">{{ $subtype }}</td></tr>
                @foreach ($rows as $row)
                    <tr>
                        <td style="padding-left:24px;">{{ $row->name }}</td>
                        <td>{{ $row->gl_code }}</td>
                        <td class="text-right">{{ number_format($row->balance, 2) }}</td>
                    </tr>
                @endforeach
            @endforeach
            @if ($type === 'equity')
                <tr>
                    <td style="padding-left:24px;">Retained earnings (profit / loss of earlier years)</td>
                    <td></td>
                    <td class="text-right">{{ number_format($report['retained_earnings'], 2) }}</td>
                </tr>
                <tr>
                    <td style="padding-left:24px;">Profit / loss this financial year (from {{ $report['year_start'] }})</td>
                    <td></td>
                    <td class="text-right">{{ number_format($report['current_year_profit'], 2) }}</td>
                </tr>
                <tr class="rpt-subtotal" style="font-weight:700;">
                    <td colspan="2">Total equity</td>
                    <td class="text-right">{{ number_format($report['total_equity'], 2) }}</td>
                </tr>
            @else
                <tr class="rpt-subtotal" style="font-weight:700;">
                    <td colspan="2">Total {{ strtolower($title) }}</td>
                    <td class="text-right">{{ number_format($section['total'], 2) }}</td>
                </tr>
            @endif
        @endforeach
    </tbody>
    <tfoot>
        <tr class="rpt-total" style="font-weight:800;background:#e5e7eb;">
            <td colspan="2">Total assets</td>
            <td class="text-right">{{ number_format($report['total_assets'], 2) }}</td>
        </tr>
        <tr class="rpt-total" style="font-weight:800;background:#e5e7eb;">
            <td colspan="2">Total liabilities + equity</td>
            <td class="text-right">{{ number_format($report['total_liabilities_equity'], 2) }}</td>
        </tr>
    </tfoot>
</table>
@if (abs($report['difference']) >= 0.01)
    <p class="text-danger"><b>Out of balance by {{ number_format($report['difference'], 2) }}.</b>
        Run Accounting → Settings → Ledger health → Repair.</p>
@else
    <p class="text-success">Assets = Liabilities + Equity.</p>
@endif
