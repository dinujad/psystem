@extends('layouts.app')
@section('title', 'Purchase cheques')

@section('css')
<style>
.rmp-page { padding: 0 20px 60px; max-width: 1240px; margin: 0 auto; }
.rmp-card { background:#fff; border:1px solid #e5e7eb; border-radius:14px; padding:18px 20px; margin:18px 0; }
.rmp-btn { border:none; border-radius:9px; padding:9px 16px; font-size:13px; font-weight:700; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; background:#0ea5e9; color:#fff; }
.rmp-btn-secondary { background:#f3f4f6; color:#374151; }
.rmp-btn-active { background:#b45309; color:#fff; }
.rmp-btn-success { background:#059669; color:#fff; }
.rmp-table { width:100%; border-collapse:collapse; font-size:13px; margin-top:12px; }
.rmp-table th, .rmp-table td { padding:10px 8px; border-bottom:1px solid #f3f4f6; text-align:left; }
.rmp-table th { font-size:11px; text-transform:uppercase; letter-spacing:.04em; color:#6b7280; }
.rmp-badge { font-size:11px; font-weight:800; padding:3px 10px; border-radius:20px; text-transform:uppercase; display:inline-block; }
.rmp-badge.overdue { background:#fee2e2; color:#b91c1c; }
.rmp-badge.due_soon { background:#fef3c7; color:#b45309; }
.rmp-badge.upcoming { background:#dbeafe; color:#1d4ed8; }
.rmp-badge.paid { background:#d1fae5; color:#047857; }
.rmp-filters { display:flex; gap:8px; flex-wrap:wrap; margin-top:12px; }
</style>
@endsection

@section('content')
<div class="rmp-page">
    @include('inventory.purchases._swal_flash')
    <div class="rmp-card">
        <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start;">
            <div>
                <h1 style="margin:0 0 6px;font-size:22px;font-weight:800;">{{ ['cleared' => 'Paid cheques', 'returned' => 'Returned and cancelled cheques'][$filter] ?? 'Pending cheques' }}</h1>
                <p style="margin:0;font-size:13px;color:#6b7280;">
                    Mark a cheque as paid only when the bank has actually paid it.
                    <strong style="color:#b91c1c;">{{ (int) $overdueCount }} overdue</strong>
                    ·
                    <strong style="color:#b45309;">{{ (int) $dueSoonCount }} due soon</strong>
                </p>
            </div>
            <a href="{{ route('inventory.purchases.index') }}" class="rmp-btn rmp-btn-secondary">All purchases</a>
        </div>

        <div class="rmp-filters">
            <a href="{{ route('inventory.purchases.due_cheques', ['filter' => 'overdue']) }}"
               class="rmp-btn {{ $filter === 'overdue' ? 'rmp-btn-active' : 'rmp-btn-secondary' }}">Overdue</a>
            <a href="{{ route('inventory.purchases.due_cheques', ['filter' => 'due_soon']) }}"
               class="rmp-btn {{ $filter === 'due_soon' ? 'rmp-btn-active' : 'rmp-btn-secondary' }}">Due soon (7 days)</a>
            <a href="{{ route('inventory.purchases.due_cheques', ['filter' => 'upcoming']) }}"
               class="rmp-btn {{ $filter === 'upcoming' ? 'rmp-btn-active' : 'rmp-btn-secondary' }}">Later</a>
            <a href="{{ route('inventory.purchases.due_cheques', ['filter' => 'all']) }}"
               class="rmp-btn {{ $filter === 'all' ? 'rmp-btn-active' : 'rmp-btn-secondary' }}">All pending</a>
            <a href="{{ route('inventory.purchases.due_cheques', ['filter' => 'cleared']) }}"
               class="rmp-btn {{ $filter === 'cleared' ? 'rmp-btn-active' : 'rmp-btn-secondary' }}">Paid / old cheques</a>
            <a href="{{ route('inventory.purchases.due_cheques', ['filter' => 'returned']) }}"
               class="rmp-btn {{ $filter === 'returned' ? 'rmp-btn-active' : 'rmp-btn-secondary' }}">Returned</a>
        </div>
        @if($filter === 'cleared')
        <p style="margin:10px 0 0;font-size:12px;color:#6b7280;">
            These cheques are marked as paid, so they don't show as due. Cheques saved before cheque tracking was added were <strong>closed by the system</strong>.
            If one is not paid yet, press "Reopen" and check its number and date. If the bank returned it, press "Returned by bank".
        </p>
        @endif

        @if(!empty($canAdd))
            @include('inventory.purchases._cheque_add')
        @endif

        <form method="GET" action="{{ route('inventory.purchases.due_cheques') }}" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;">
            <input type="hidden" name="filter" value="{{ $filter }}">
            <input type="text" name="q" value="{{ $search }}" placeholder="Cheque no., purchase or supplier" style="border:1px solid #d1d5db;border-radius:8px;padding:8px 10px;font-size:13px;min-width:240px;">
            <button type="submit" class="rmp-btn rmp-btn-secondary">Search</button>
        </form>

        <table class="rmp-table">
            <thead>
                <tr>
                    <th>Cheque date</th>
                    <th>Status</th>
                    <th>Cheque no.</th>
                    <th>Purchase</th>
                    <th>Supplier</th>
                    <th>Given on</th>
                    <th>Amount</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($cheques as $row)
                    <tr>
                        <td style="font-weight:700;">{{ $row->cheque_date ? $row->cheque_date->format('d M Y') : '—' }}</td>
                        <td>
                            <span class="rmp-badge {{ $row->badge }}">{{ $row->label }}</span>
                            @if($row->detail)
                                <div style="font-size:11px;color:#6b7280;margin-top:3px;">{{ $row->detail }}</div>
                            @endif
                        </td>
                        <td>{{ $row->cheque_number ?: '—' }}</td>
                        <td>{{ $row->ref_no }}</td>
                        <td>{{ $row->supplier_name }}</td>
                        <td>{{ $row->issued_on ? $row->issued_on->format('d M Y') : '—' }}</td>
                        <td>Rs. {{ number_format($row->amount, 2) }}</td>
                        <td>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:flex-start;">
                                @if($row->purchase_id)
                                    <a href="{{ $row->url }}" class="rmp-btn rmp-btn-secondary" style="padding:6px 10px;">Open</a>
                                @endif
                                @if(!empty($canClear))
                                    @include('inventory.purchases._cheque_actions', [
                                        'purchaseId' => $row->purchase_id,
                                        'chequeId' => $row->id,
                                        'state' => $row->state,
                                        'number' => $row->cheque_number,
                                        'date' => $row->cheque_date ? $row->cheque_date->format('Y-m-d') : '',
                                    ])
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" style="padding:24px;color:#6b7280;">
                            @if($filter === 'overdue')
                                No overdue cheques.
                            @elseif($filter === 'due_soon')
                                No cheques due in the next 7 days.
                            @elseif($filter === 'upcoming')
                                No later pending cheques.
                            @elseif($filter === 'cleared')
                                No paid cheques.
                            @elseif($filter === 'returned')
                                No returned cheques.
                            @else
                                No pending cheques.
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
