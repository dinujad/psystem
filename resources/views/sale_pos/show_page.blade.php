{{-- Full page for a sale opened by its link (dashboard, payment lists). Popups still use sale_pos.show. --}}
@extends('layouts.app')
@php
    $isInvoice = $sell->type === 'sell' && $sell->status === 'final';
    if ($sell->type === 'sales_order') {
        $docName = 'Sales order';
    } elseif ($isInvoice) {
        $docName = 'Invoice';
    } else {
        $docName = $sell->is_quotation ? 'Quotation' : 'Draft';
    }

    $paid = 0;
    foreach ($sell->payment_lines as $paymentLine) {
        $paid += $paymentLine->is_return ? -$paymentLine->amount : $paymentLine->amount;
    }
    $due = round((float) $sell->final_total - $paid, 2);
    $isOpen = $isInvoice && $due > 0.009;

    $hasTerm = ! empty($sell->pay_term_number) && ! empty($sell->pay_term_type);
    $saleDay = \Carbon\Carbon::parse($sell->transaction_date)->startOfDay();
    $dueDay = $hasTerm ? $sell->due_date->copy()->startOfDay() : null;
    $lateDays = $isOpen && $dueDay && $dueDay->lt(today()) ? $dueDay->diffInDays(today()) : 0;
    $payStatus = $lateDays ? 'overdue' : $sell->payment_status;

    $discount = $sell->discount_type === 'percentage'
        ? (float) $sell->total_before_tax * (float) $sell->discount_amount / 100
        : (float) $sell->discount_amount;
    $packing = $sell->packing_charge_type === 'percent'
        ? ((float) $sell->total_before_tax - $discount) * (float) $sell->packing_charge / 100
        : (float) $sell->packing_charge;

    $customLabels = json_decode(session('business.custom_labels') ?: '[]', true);
    $customFields = [];
    $extraCharges = [];
    foreach ([1, 2, 3, 4] as $n) {
        $fieldLabel = $customLabels['sell']['custom_field_'.$n] ?? null;
        $fieldValue = $sell->getAttribute('custom_field_'.$n);
        if ($fieldLabel && $fieldValue) {
            $customFields[$fieldLabel] = $fieldValue;
        }
        $chargeName = $sell->getAttribute('additional_expense_key_'.$n);
        $chargeValue = (float) $sell->getAttribute('additional_expense_value_'.$n);
        if ($chargeName && $chargeValue) {
            $extraCharges[] = [$chargeName, $chargeValue];
        }
    }
    $shipTo = $sell->shipping_address() ?: $sell->shipping_address;
@endphp
@section('title', $docName.' '.$sell->invoice_no)

@section('css')
@include('partials.document._styles')
@endsection

@section('content')
<div class="doc-page">
    <div class="doc-bar no-print">
        <div>
            <a href="{{ action([\App\Http\Controllers\SellController::class, 'index']) }}" class="doc-btn">All sales</a>
            @if($sell->contact && (auth()->user()->can('customer.view') || auth()->user()->can('customer.view_own')))
                <a href="{{ action([\App\Http\Controllers\ContactController::class, 'show'], [$sell->contact_id]) }}" class="doc-btn">Customer account</a>
            @endif
        </div>
        <div>
            @if($isInvoice)
                <a href="{{ route('delivery.sale_packing_slip', [$sell->id]) }}" target="_blank" class="doc-btn">Packing slip</a>
                @if(auth()->user()->can('send_notifications') || auth()->user()->can('production.access') || auth()->user()->can('production.manager'))
                    @forelse($sell->productionJobs as $productionJob)
                        <a href="{{ route('production.show', $productionJob) }}" class="doc-btn">{{ $productionJob->job_number }}</a>
                    @empty
                        <a href="{{ route('production.start-job', ['sale_id' => $sell->id]) }}" class="doc-btn">Start production job</a>
                    @endforelse
                @endif
            @endif
            @can('print_invoice')
                <a href="{{ app(\App\Utils\TransactionUtil::class)->getInvoiceUrl($sell->id, $sell->business_id) }}" target="_blank" class="doc-btn"><i class="fa fa-print"></i> Print / PDF</a>
            @endcan
            @if($isOpen && auth()->user()->can('sell.payments'))
                <a href="{{ action([\App\Http\Controllers\TransactionPaymentController::class, 'addPayment'], [$sell->id]) }}" class="doc-btn doc-btn-main add_payment_modal">Add payment</a>
            @endif
        </div>
    </div>

    <div class="doc-paper">
        <div class="doc-head">
            @include('partials.document._business', ['location' => $sell->location])
            <div class="doc-right">
                <h1 class="doc-title">{{ $docName }}</h1>
                <div class="doc-number">{{ $sell->invoice_no }}</div>
                @if($isInvoice && $payStatus)
                    <span class="doc-tag {{ $payStatus }}">{{ ucfirst($payStatus) }}</span>
                @endif
            </div>
        </div>

        <div class="doc-parties">
            @include('partials.document._party', ['contact' => $sell->contact, 'label' => 'Customer'])
            <table class="doc-facts">
                <tr><td>Date</td><td>{{ @format_datetime($sell->transaction_date) }}</td></tr>
                @if($hasTerm)
                    <tr><td>Pay term</td><td>{{ $sell->pay_term_number }} {{ $sell->pay_term_type }}</td></tr>
                    <tr><td>Due date</td><td>{{ @format_date($dueDay) }}</td></tr>
                @endif
                @if(!empty($sell->quotation_ref_no))
                    <tr><td>Quotation no.</td><td>{{ $sell->quotation_ref_no }}</td></tr>
                @endif
                @if($sell->location)
                    <tr><td>Location</td><td>{{ $sell->location->name }}</td></tr>
                @endif
                @if($sell->sales_person)
                    <tr><td>Added by</td><td>{{ $sell->sales_person->user_full_name }}</td></tr>
                @endif
                @if($sell->shipping_status)
                    <tr><td>Delivery</td><td>{{ $shipping_statuses[$sell->shipping_status] ?? $sell->shipping_status }}</td></tr>
                @endif
                @foreach($customFields as $fieldLabel => $fieldValue)
                    <tr><td>{{ $fieldLabel }}</td><td>{{ $fieldValue }}</td></tr>
                @endforeach
            </table>
        </div>

        @if($isInvoice)
        <div class="doc-sum">
            <div><span class="doc-label">Invoice total</span><b>@format_currency($sell->final_total)</b></div>
            <div><span class="doc-label">Paid</span><b>@format_currency($paid)</b></div>
            <div class="{{ $isOpen ? 'is-due' : 'is-clear' }}">
                <span class="doc-label">Balance due</span><b>@format_currency(max(0, $due))</b>
                @if($isOpen)
                    <small>
                        @if($lateDays)
                            {{ $lateDays }} day(s) overdue
                        @elseif($dueDay)
                            Due {{ @format_date($dueDay) }}
                        @else
                            Open for {{ $saleDay->diffInDays(today()) }} day(s)
                        @endif
                    </small>
                @endif
            </div>
        </div>
        @endif

        <h2 class="doc-h" style="margin-top:0;">Items</h2>
        <div class="doc-scroll">
            @include('sale_pos.partials.sale_line_details')
        </div>

        <div class="doc-foot">
            <div>
                @if($sell->additional_notes)
                    <div class="doc-label">Note</div>
                    <div class="doc-note">{!! nl2br(e(strip_tags($sell->additional_notes))) !!}</div>
                @endif
                @if($sell->staff_note)
                    <div class="doc-label no-print">Staff note</div>
                    <div class="doc-note no-print">{!! nl2br(e(strip_tags($sell->staff_note))) !!}</div>
                @endif
                @if($shipTo || $sell->shipping_details || $sell->delivered_to)
                    <div class="doc-label">Delivery details</div>
                    <div class="doc-note">
                        @if($shipTo)
                            <div>{{ $shipTo }}</div>
                        @endif
                        @if($sell->shipping_details)
                            <div>{{ $sell->shipping_details }}</div>
                        @endif
                        @if($sell->delivered_to)
                            <div>Delivered to: {{ $sell->delivered_to }}</div>
                        @endif
                    </div>
                @endif
                @if($sell->document_path)
                    <a href="{{ $sell->document_path }}" download="{{ $sell->document_name }}" class="doc-btn no-print">Download attached file</a>
                @endif
            </div>
            <table class="doc-totals">
                <tr><td>Items total</td><td>@format_currency($sell->total_before_tax)</td></tr>
                @if($discount > 0)
                    <tr>
                        <td>Discount {{ $sell->discount_type === 'percentage' ? '('.(float) $sell->discount_amount.'%)' : '' }}</td>
                        <td>− @format_currency($discount)</td>
                    </tr>
                @endif
                @if((float) $sell->rp_redeemed_amount > 0)
                    <tr><td>{{ session('business.rp_name') ?: 'Reward points' }}</td><td>− @format_currency($sell->rp_redeemed_amount)</td></tr>
                @endif
                @foreach($order_taxes as $taxName => $taxValue)
                    <tr><td>{{ $taxName }}</td><td>@format_currency($taxValue)</td></tr>
                @endforeach
                @foreach($line_taxes as $taxName => $taxValue)
                    <tr><td>{{ $taxName }} (included in items)</td><td>@format_currency($taxValue)</td></tr>
                @endforeach
                @if($packing > 0)
                    <tr><td>Packing</td><td>@format_currency($packing)</td></tr>
                @endif
                @if((float) $sell->shipping_charges > 0)
                    <tr><td>Delivery charge</td><td>@format_currency($sell->shipping_charges)</td></tr>
                @endif
                @foreach($extraCharges as $charge)
                    <tr><td>{{ $charge[0] }}</td><td>@format_currency($charge[1])</td></tr>
                @endforeach
                @if((float) $sell->round_off_amount)
                    <tr><td>Round off</td><td>@format_currency($sell->round_off_amount)</td></tr>
                @endif
                <tr class="line"><td>Total</td><td>@format_currency($sell->final_total)</td></tr>
                @if($isInvoice)
                    <tr><td>Paid</td><td>@format_currency($paid)</td></tr>
                    <tr class="due {{ $isOpen ? 'open' : '' }}"><td>Balance due</td><td>@format_currency(max(0, $due))</td></tr>
                @endif
            </table>
        </div>

        @if($isInvoice || $sell->payment_lines->count())
        <h2 class="doc-h">Payments</h2>
        <div class="doc-scroll">
            <table>
                <thead>
                    <tr><th>Date</th><th>Receipt no.</th><th>Method</th><th>Account</th><th>Details</th><th>Received by</th><th class="num">Amount</th></tr>
                </thead>
                <tbody>
                @forelse($sell->payment_lines as $payment)
                    <tr>
                        <td>{{ @format_date($payment->paid_on) }}</td>
                        <td>{{ $payment->payment_ref_no ?: '—' }}</td>
                        <td>{{ $payment_types[$payment->method] ?? $payment->method }} {{ $payment->is_return ? '(change returned)' : '' }}</td>
                        <td>{{ $payment->payment_account->name ?? '—' }}</td>
                        <td>
                            @if($payment->cheque_number)
                                <div>Cheque {{ $payment->cheque_number }}</div>
                            @endif
                            @if($payment->bank_account_number)
                                <div>Bank a/c {{ $payment->bank_account_number }}</div>
                            @endif
                            @if($payment->transaction_no)
                                <div>Ref {{ $payment->transaction_no }}</div>
                            @endif
                            @if($payment->note)
                                <div>{{ $payment->note }}</div>
                            @endif
                            @if($payment->document_path)
                                <a href="{{ $payment->document_path }}" target="_blank" class="no-print">Open slip</a>
                            @endif
                        </td>
                        <td>{{ $payment->created_user->user_full_name ?? '—' }}</td>
                        <td class="num">{{ $payment->is_return ? '−' : '' }} @format_currency($payment->amount)</td>
                    </tr>
                @empty
                    <tr><td colspan="7">No payment received yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @endif

        @if($otherDue->count())
        <div class="no-print">
            <h2 class="doc-h">Other unpaid invoices of this customer</h2>
            <div class="doc-scroll">
                <table>
                    <thead>
                        <tr><th>Date</th><th>Invoice</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Balance due</th></tr>
                    </thead>
                    <tbody>
                    @foreach($otherDue as $other)
                        <tr>
                            <td>{{ @format_date($other->transaction_date) }}</td>
                            <td><a href="{{ action([\App\Http\Controllers\SellController::class, 'show'], [$other->id]) }}">{{ $other->invoice_no }}</a></td>
                            <td class="num">@format_currency($other->final_total)</td>
                            <td class="num">@format_currency($other->paid_total)</td>
                            <td class="num"><strong>@format_currency($other->final_total - $other->paid_total)</strong></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endif

        <details class="no-print" style="margin-top:26px;">
            <summary style="cursor:pointer;font-weight:700;font-size:13px;">History</summary>
            <div class="doc-scroll" style="margin-top:8px;">
                @includeIf('activity_log.activities', ['activity_type' => 'sell'])
            </div>
        </details>
    </div>
</div>
<div class="modal fade payment_modal" tabindex="-1" role="dialog"></div>
<div class="modal fade edit_payment_modal" tabindex="-1" role="dialog"></div>
@endsection

@section('javascript')
<script src="{{ asset('js/payment.js?v=' . $asset_v) }}"></script>
<script>
$(document).ready(function () {
    __currency_convert_recursively($('.doc-page'));
});
</script>
@endsection
