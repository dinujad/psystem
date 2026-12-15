@extends('layouts.app')
@section('title', 'Raw Material Purchase '.$purchase->ref_no)

@section('css')
@include('partials.document._styles')
<style>
.rmp-btn { border:none; border-radius:9px; padding:9px 16px; font-size:13px; font-weight:700; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; background:#0ea5e9; color:#fff; }
.rmp-btn-secondary { background:#f3f4f6; color:#374151; }
.rmp-badge { font-size:11px; font-weight:800; padding:3px 10px; border-radius:20px; text-transform:uppercase; }
.rmp-badge.received, .rmp-badge.pay-paid { background:#dcfce7; color:#15803d; }
.rmp-badge.ordered, .rmp-badge.pay-partial { background:#fef3c7; color:#b45309; }
.rmp-badge.pay-due, .rmp-badge.overdue { background:#fee2e2; color:#b91c1c; }
.rmp-pay-box { margin-top:16px; padding:16px; border:1px dashed #93c5fd; border-radius:12px; background:#f8fbff; }
.rmp-pay-box h3 { margin:0 0 12px; font-size:15px; font-weight:800; color:#1e3a8a; }
.rmp-grid { display:grid; grid-template-columns:repeat(4,1fr); gap:10px; align-items:end; }
@media (max-width:800px){ .rmp-grid{ grid-template-columns:1fr 1fr; } }
body #scrollable-container .rmp-page input,
body #scrollable-container .rmp-page select {
    color-scheme: light !important;
    background: #fff !important;
    color: #111827 !important;
    -webkit-text-fill-color: #111827 !important;
}
</style>
@endsection

@section('content')
@php
    $paid = $purchase->amountPaid();
    $due = $purchase->amountDue();
    $pendingCheques = $purchase->amountPendingCheques();
    $availablePay = $purchase->amountAvailableToAllocate();
    $isOpen = $due > 0.009;
    $dueDate = $purchase->dueDate();
    $lateDays = $isOpen && $dueDate && $dueDate->lt(today()) ? $dueDate->diffInDays(today()) : 0;
    $payStatus = $lateDays ? 'overdue' : ($purchase->payment_status ?: 'due');
    $itemsTotal = (float) $purchase->lines->sum('line_total');
    $discount = (float) $purchase->discount_amount > 0 && $purchase->total_before_tax !== null
        ? max(0, $itemsTotal - (float) $purchase->total_before_tax) : 0;
@endphp
<div class="doc-page rmp-page">
    @include('inventory.purchases._swal_flash')

    <div class="doc-bar no-print">
        <div>
            <a href="{{ route('inventory.purchases.index') }}" class="doc-btn">All purchases</a>
            @if($purchase->contact_id)
                <a href="{{ route('inventory.purchases.supplier_statement', ['supplier_id' => $purchase->contact_id]) }}" class="doc-btn">Supplier statement</a>
            @endif
        </div>
        <div>
            <button type="button" class="doc-btn" onclick="window.print()"><i class="fa fa-print"></i> Print</button>
            @if(!empty($canEdit))
                <a href="{{ route('inventory.purchases.edit', $purchase) }}" class="doc-btn">Edit</a>
            @endif
            @if($purchase->status === 'ordered')
                <form method="POST" action="{{ route('inventory.purchases.receive', $purchase) }}" style="margin:0;">
                    @csrf
                    <button type="submit" class="doc-btn" onclick="return confirm('Mark received and add stock to Raw Materials?')">Mark received</button>
                </form>
            @endif
            @if($availablePay > 0.009)
                <a href="#rmpAddPayment" class="doc-btn doc-btn-main">Add payment</a>
            @endif
        </div>
    </div>

    <div class="doc-paper">
        <div class="doc-head">
            @include('partials.document._business')
            <div class="doc-right">
                <h1 class="doc-title">Raw material purchase</h1>
                <div class="doc-number">{{ $purchase->ref_no }}</div>
                <span class="doc-tag {{ $payStatus }}">{{ ucfirst($payStatus) }}</span>
                <span class="doc-tag {{ $purchase->status === 'ordered' ? 'pending' : '' }}">{{ ucfirst($purchase->status) }}</span>
            </div>
        </div>

        <div class="doc-parties">
            @include('partials.document._party', ['contact' => $purchase->supplier, 'label' => 'Supplier'])
            <table class="doc-facts">
                <tr><td>Purchase date</td><td>{{ $purchase->purchase_date?->format('d M Y') }}</td></tr>
                <tr><td>Pay term</td><td>{{ $dueDate ? $purchase->pay_term_number.' '.$purchase->pay_term_type : 'Not set' }}</td></tr>
                @if($dueDate)
                    <tr><td>Due date</td><td>{{ $dueDate->format('d M Y') }}</td></tr>
                @endif
                @if($purchase->creator)
                    <tr><td>Added by</td><td>{{ $purchase->creator->user_full_name }}</td></tr>
                @endif
                @if($advanceBalance > 0.009)
                    <tr><td>Supplier advance balance</td><td>Rs. {{ number_format($advanceBalance, 2) }}</td></tr>
                @endif
            </table>
        </div>

        <div class="doc-sum">
            <div><span class="doc-label">Purchase total</span><b>Rs. {{ number_format((float) $purchase->total_amount, 2) }}</b></div>
            <div><span class="doc-label">Paid</span><b>Rs. {{ number_format($paid, 2) }}</b></div>
            <div class="{{ $isOpen ? 'is-due' : 'is-clear' }}">
                <span class="doc-label">Balance due</span><b>Rs. {{ number_format($due, 2) }}</b>
                @if($isOpen)
                    <small>
                        @if($lateDays)
                            {{ $lateDays }} day(s) overdue
                        @elseif($dueDate)
                            Due {{ $dueDate->format('d M Y') }}
                        @elseif($purchase->purchase_date)
                            Open for {{ $purchase->purchase_date->diffInDays(today()) }} day(s)
                        @endif
                    </small>
                @endif
            </div>
            @if($pendingCheques > 0.009)
                <div>
                    <span class="doc-label">Pending cheques</span><b>Rs. {{ number_format($pendingCheques, 2) }}</b>
                    <small>Part of the balance due</small>
                </div>
            @endif
        </div>

        <h2 class="doc-h" style="margin-top:0;">Items</h2>
        <div class="doc-scroll">
        <table>
            <thead>
                <tr><th>#</th><th>Material</th><th class="num">Qty</th><th class="num">Cost / unit</th><th class="num">Line total</th></tr>
            </thead>
            <tbody>
                @foreach($purchase->lines as $line)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>
                        <strong>{{ $line->material->name ?? '—' }}</strong>
                        @if(!empty($line->material->sku))
                            <div class="doc-muted">{{ $line->material->sku }}</div>
                        @endif
                    </td>
                    <td class="num">{{ rtrim(rtrim(number_format((float) $line->quantity, 4), '0'), '.') }} {{ $line->material->unit->abbreviation ?? $line->material->unit->name ?? '' }}</td>
                    <td class="num">Rs. {{ number_format((float) $line->unit_cost, 2) }}</td>
                    <td class="num">Rs. {{ number_format((float) $line->line_total, 2) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        </div>

        <div class="doc-foot">
            <div>
                @if($purchase->notes)
                    <div class="doc-label">Note</div>
                    <div class="doc-note">{!! nl2br(e($purchase->notes)) !!}</div>
                @endif
            </div>
            <table class="doc-totals">
                <tr><td>Items total</td><td>Rs. {{ number_format($itemsTotal, 2) }}</td></tr>
                @if($discount > 0.004)
                    <tr>
                        <td>Discount {{ $purchase->discount_type === 'percentage' ? '('.(float) $purchase->discount_amount.'%)' : '' }}</td>
                        <td>− Rs. {{ number_format($discount, 2) }}</td>
                    </tr>
                @endif
                @if((float) $purchase->tax_amount > 0)
                    <tr><td>{{ $purchase->tax->name ?? 'Tax' }}</td><td>Rs. {{ number_format((float) $purchase->tax_amount, 2) }}</td></tr>
                @endif
                <tr class="line"><td>Total</td><td>Rs. {{ number_format((float) $purchase->total_amount, 2) }}</td></tr>
                <tr><td>Paid</td><td>Rs. {{ number_format($paid, 2) }}</td></tr>
                <tr class="due {{ $isOpen ? 'open' : '' }}"><td>Balance due</td><td>Rs. {{ number_format($due, 2) }}</td></tr>
            </table>
        </div>

        <h2 class="doc-h">Payments</h2>
        <div class="doc-scroll">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Method</th>
                    <th>Paid from</th>
                    <th>Details</th>
                    <th class="num">Amount</th>
                    <th>Note</th>
                    <th class="no-print"></th>
                </tr>
            </thead>
            <tbody>
                @forelse($purchase->payments as $payment)
                <tr>
                    <td>{{ $payment->paid_on?->format('d M Y') }}</td>
                    <td>
                        {{ ['bank' => 'Bank transfer', 'advance' => 'Supplier advance'][$payment->method] ?? ucfirst($payment->method) }}
                        @if($payment->method === 'cheque')
                            @if($payment->isChequePending())
                                <span class="rmp-badge" style="background:#fef3c7;color:#b45309;margin-left:4px;">Pending</span>
                            @elseif($payment->isChequeCancelled())
                                <span class="rmp-badge overdue" style="margin-left:4px;">Returned</span>
                                <div style="font-size:11px;color:#6b7280;margin-top:3px;">
                                    {{ $payment->cheque_cancelled_at->format('d M Y') }} {{ $payment->cheque_return_reason }}
                                </div>
                            @else
                                <span class="rmp-badge" style="background:#d1fae5;color:#047857;margin-left:4px;">Paid</span>
                                <div style="font-size:11px;color:#6b7280;margin-top:3px;">
                                    {{ $payment->cheque_cleared_at->format('d M Y') }}@if($payment->wasAutoCleared()) · closed by system @endif
                                </div>
                            @endif
                        @endif
                    </td>
                    <td>
                        {{ ($paidFromNames[$payment->id] ?? '') ?: '—' }}
                    </td>
                    <td>
                        @if($payment->cheque_number) Cheque {{ $payment->cheque_number }}@if($payment->cheque_date) · {{ $payment->cheque_date->format('d M Y') }}@endif<br>@endif
                        @if($payment->reference_no) Ref {{ $payment->reference_no }}<br>@endif
                        @if($payment->attachment)
                            <a href="{{ asset('uploads/raw-material-payments/'.$payment->attachment) }}" target="_blank">Open slip</a>
                        @endif
                        @if(!$payment->cheque_number && !$payment->reference_no && !$payment->attachment) — @endif
                    </td>
                    <td class="num" style="{{ $payment->isChequeCancelled() ? 'text-decoration:line-through;color:#9ca3af;' : '' }}">Rs. {{ number_format((float) $payment->amount, 2) }}</td>
                    <td>{{ $payment->note ?: '—' }}</td>
                    <td class="no-print">
                        @if(!empty($canEdit) && $payment->method === 'cheque')
                            @include('inventory.purchases._cheque_actions', [
                                'purchaseId' => $purchase->id,
                                'chequeId' => $payment->id,
                                'state' => $payment->isChequePending() ? 'pending' : ($payment->isChequeCancelled() ? 'returned' : 'cleared'),
                                'number' => $payment->cheque_number,
                                'needsAccount' => empty($payment->account_id),
                                'date' => $payment->cheque_date ? $payment->cheque_date->format('Y-m-d') : '',
                            ])
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="7">No payment recorded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>

        @if($otherDue->count())
        <div class="no-print">
            <h2 class="doc-h">Other unpaid purchases from this supplier</h2>
            <div class="doc-scroll">
                <table>
                    <thead>
                        <tr><th>Date</th><th>Purchase</th><th>Due date</th><th class="num">Total</th><th class="num">Balance due</th></tr>
                    </thead>
                    <tbody>
                    @foreach($otherDue as $other)
                        <tr>
                            <td>{{ $other->purchase_date?->format('d M Y') }}</td>
                            <td><a href="{{ route('inventory.purchases.show', $other) }}">{{ $other->ref_no }}</a></td>
                            <td>
                                {{ $other->dueDate()?->format('d M Y') ?: '—' }}
                                @if($other->isOverdue())
                                    <span class="doc-tag overdue">Overdue</span>
                                @endif
                            </td>
                            <td class="num">Rs. {{ number_format((float) $other->total_amount, 2) }}</td>
                            <td class="num"><strong>Rs. {{ number_format($other->amountDue(), 2) }}</strong></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endif

        @if($availablePay > 0.009)
        <div class="rmp-pay-box no-print" id="rmpAddPayment">
            <h3>Add payment · Open amount Rs. {{ number_format($availablePay, 2) }}@if($due > $availablePay + 0.009) <small style="font-weight:500;color:#6b7280;">(due Rs. {{ number_format($due, 2) }} incl. pending cheques)</small>@endif</h3>
            <form method="POST" action="{{ route('inventory.purchases.payments.store', $purchase) }}" enctype="multipart/form-data">
                @csrf
                <div class="rmp-grid">
                    <div>
                        <label style="font-size:11px;font-weight:700;color:#6b7280;">Amount</label>
                        <input type="number" name="amount" min="0.01" max="{{ number_format($availablePay, 2, '.', '') }}" step="0.01" value="{{ number_format($availablePay, 2, '.', '') }}" required style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;">
                    </div>
                    <div>
                        <label style="font-size:11px;font-weight:700;color:#6b7280;">Paid on</label>
                        <input type="date" name="paid_on" value="{{ date('Y-m-d') }}" required style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;">
                    </div>
                    <div>
                        <label style="font-size:11px;font-weight:700;color:#6b7280;">Method</label>
                        <select name="method" id="rmpShowMethod" style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;">
                            <option value="cash">Cash</option>
                            <option value="cheque">Cheque</option>
                            <option value="bank">Bank transfer</option>
                            <option value="card">Card</option>
                            @if($advanceBalance > 0.009)
                                <option value="advance">Advance balance (Rs. {{ number_format($advanceBalance, 2) }})</option>
                            @endif
                        </select>
                    </div>
                    <div id="rmpShowAccount">
                        <label style="font-size:11px;font-weight:700;color:#6b7280;">Paid from (bank / cash account)</label>
                        <select name="account_id" style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;">
                            @foreach($accounts ?? [] as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div style="margin-top:10px;">
                    @include('expense._paid_from', ['method_field' => '#rmpShowMethod', 'amount_field' => 'input[name=amount]', 'defaults' => $payDefaults, 'cheque_later' => true, 'set_default' => true])
                </div>
                <div id="rmpShowCheque" style="display:none;margin-top:10px;">
                    <label style="font-size:11px;font-weight:700;color:#6b7280;">Cheque number</label>
                    <input type="text" name="cheque_number" placeholder="Cheque number" style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;margin-bottom:8px;">
                    <label style="font-size:11px;font-weight:700;color:#6b7280;">Cheque date</label>
                    <input type="date" name="cheque_date" style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;">
                </div>
                <div id="rmpShowBank" style="display:none;margin-top:10px;">
                    <label style="font-size:11px;font-weight:700;color:#6b7280;">Transfer id / reference</label>
                    <input type="text" name="reference_no" placeholder="Bank reference or transfer id" style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;margin-bottom:8px;">
                    <label style="font-size:11px;font-weight:700;color:#6b7280;">Transfer slip (PDF, JPG, or PNG)</label>
                    <input type="file" name="payment_attachment" accept=".pdf,.jpg,.jpeg,.png" style="width:100%;">
                </div>
                <div style="margin-top:10px;">
                    <label style="font-size:11px;font-weight:700;color:#6b7280;">Note</label>
                    <input type="text" name="note" placeholder="Optional" style="width:100%;border:1px solid #d1d5db;border-radius:8px;padding:8px;">
                </div>
                <button type="submit" class="rmp-btn" style="margin-top:12px;">Save payment</button>
            </form>
            @error('amount')
                <p style="color:#b91c1c;font-weight:700;margin-top:8px;">{{ $message }}</p>
            @enderror
            @error('account_id')
                <p style="color:#b91c1c;font-weight:700;margin-top:8px;">{{ $message }}</p>
            @enderror
            @error('cheque_number')
                <p style="color:#b91c1c;font-weight:700;margin-top:8px;">{{ $message }}</p>
            @enderror
            @error('cheque_date')
                <p style="color:#b91c1c;font-weight:700;margin-top:8px;">{{ $message }}</p>
            @enderror
            @error('reference_no')
                <p style="color:#b91c1c;font-weight:700;margin-top:8px;">{{ $message }}</p>
            @enderror
        </div>
        @endif
    </div>
</div>
@endsection

@section('javascript')
<script>
document.getElementById('rmpShowMethod')?.addEventListener('change', function () {
    var cheque = document.getElementById('rmpShowCheque');
    var bank = document.getElementById('rmpShowBank');
    var acc = document.getElementById('rmpShowAccount');
    if (cheque) cheque.style.display = this.value === 'cheque' ? 'block' : 'none';
    if (bank) bank.style.display = this.value === 'bank' ? 'block' : 'none';
    if (acc) acc.style.display = this.value === 'advance' ? 'none' : 'block';
});
</script>
@endsection
