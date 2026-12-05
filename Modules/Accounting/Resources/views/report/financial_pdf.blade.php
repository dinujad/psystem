{{-- PDF / Excel / CSV export wrapper for the financial statements. --}}
<style>
    table { width: 100%; border-collapse: collapse; font-size: 11px; }
    th, td { padding: 4px 6px; border: 1px solid #ccc; }
    .text-right { text-align: right; }
    .text-center { text-align: center; }
    .text-muted { color: #6b7280; }
    .text-danger { color: #a94442; }
    .text-success { color: #3c763d; }
    .rpt-section th, .rpt-section td { background: #e5e7eb; font-weight: bold; }
    .rpt-subtotal td { font-weight: bold; background: #f3f4f6; }
    .rpt-total td { font-weight: bold; background: #d1d5db; }
</style>
<h3 class="text-center">{{ get_business_name() }}</h3>
<h3 class="text-center">{{ $report_title }}</h3>
<p class="text-center">
    @if (isset($start_date))
        {{ readable_date($start_date) }} — {{ readable_date($end_date) }}
    @else
        As at {{ readable_date($end_date) }}
    @endif
    · {{ $location_name ?? 'All locations' }}
</p>
@include($table_view)
