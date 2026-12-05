<table class="table table-bordered table-condensed">
    <thead>
        <tr>
            <th>Account</th>
            <th>GL code</th>
            <th class="text-right">Amount</th>
        </tr>
    </thead>
    <tbody>
        <tr class="rpt-section" style="background:#ecfdf5;font-weight:700;"><td colspan="3">Income</td></tr>
        @forelse ($report['income'] as $subtype => $rows)
            <tr><td colspan="3" style="padding-left:12px;font-weight:600;">{{ $subtype }}</td></tr>
            @foreach ($rows as $row)
                <tr>
                    <td style="padding-left:24px;">{{ $row->name }}</td>
                    <td>{{ $row->gl_code }}</td>
                    <td class="text-right">{{ number_format($row->balance, 2) }}</td>
                </tr>
            @endforeach
        @empty
            <tr><td colspan="3" class="text-muted" style="padding-left:24px;">No income in this period.</td></tr>
        @endforelse
        <tr class="rpt-subtotal" style="font-weight:700;">
            <td colspan="2">Total income</td>
            <td class="text-right">{{ number_format($report['total_income'], 2) }}</td>
        </tr>

        @if (abs($report['cost_of_sales']) > 0.005)
            <tr class="rpt-subtotal" style="font-weight:700;">
                <td colspan="2">Less cost of sales</td>
                <td class="text-right">{{ number_format($report['cost_of_sales'], 2) }}</td>
            </tr>
            <tr class="rpt-subtotal" style="font-weight:700;">
                <td colspan="2">Gross profit</td>
                <td class="text-right">{{ number_format($report['gross_profit'], 2) }}</td>
            </tr>
        @endif

        <tr class="rpt-section" style="background:#fef2f2;font-weight:700;"><td colspan="3">Expenses</td></tr>
        @forelse ($report['expense'] as $subtype => $rows)
            <tr><td colspan="3" style="padding-left:12px;font-weight:600;">{{ $subtype }}</td></tr>
            @foreach ($rows as $row)
                <tr>
                    <td style="padding-left:24px;">{{ $row->name }}</td>
                    <td>{{ $row->gl_code }}</td>
                    <td class="text-right">{{ number_format($row->balance, 2) }}</td>
                </tr>
            @endforeach
        @empty
            <tr><td colspan="3" class="text-muted" style="padding-left:24px;">No expenses in this period.</td></tr>
        @endforelse
        <tr class="rpt-subtotal" style="font-weight:700;">
            <td colspan="2">Total expenses</td>
            <td class="text-right">{{ number_format($report['total_expense'], 2) }}</td>
        </tr>
    </tbody>
    <tfoot>
        <tr class="rpt-total" style="font-weight:800;background:#e5e7eb;">
            <td colspan="2">{{ $report['net_profit'] >= 0 ? 'Net profit' : 'Net loss' }}</td>
            <td class="text-right {{ $report['net_profit'] >= 0 ? 'text-success' : 'text-danger' }}">{{ number_format($report['net_profit'], 2) }}</td>
        </tr>
    </tfoot>
</table>
