{{-- Purchases and expenses made in the period, paid or not. Needs: $bills, $money --}}
@php
    $billTotals = ['total' => array_sum(array_column($bills, 'total')), 'paid' => array_sum(array_column($bills, 'paid')), 'due' => array_sum(array_column($bills, 'due'))];
@endphp
<div class="dlv-card cb-book">
    <div style="padding:14px 16px 10px;">
        <h2 style="margin:0;">Purchases and expenses made: {{ count($bills) }}</h2>
        <div class="dlv-muted">By purchase or expense date, including the ones not paid yet. Money paid is counted above on the day it was paid.</div>
    </div>
    <div class="dlv-scroll">
        <table class="dlv-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Details</th>
                    <th>Paid from</th>
                    <th class="num">Total</th>
                    <th class="num">Paid</th>
                    <th class="num">Still to pay</th>
                </tr>
            </thead>
            <tbody>
            @foreach($bills as $bill)
                <tr>
                    <td class="cb-sub">{{ date('d M Y', strtotime($bill->at)) }}</td>
                    <td>
                        <strong>{{ $bill->title }}</strong>
                        @if($bill->status === 'ordered')
                            <span class="dlv-tag pending">On order</span>
                        @endif
                        <div class="cb-sub">
                            @if($bill->raw_id)
                                <a href="{{ route('inventory.purchases.show', $bill->raw_id) }}">{{ $bill->ref_no }}</a>
                            @elseif($bill->type === 'purchase')
                                <a href="#" class="btn-modal" data-href="{{ url('/purchases/'.$bill->id) }}" data-container=".view_modal">{{ $bill->ref_no }}</a>
                            @else
                                <a href="{{ url('/expenses/'.$bill->id.'/edit') }}">{{ $bill->ref_no }}</a>
                            @endif
                            {{ $bill->party ? ' · '.$bill->party : '' }}
                        </div>
                        @if($bill->type === 'expense' && $bill->note)
                            <div class="cb-sub">{{ $bill->note }}</div>
                        @endif
                    </td>
                    <td class="{{ strpos($bill->from, 'No account') !== false ? 'cb-red' : '' }}">{{ $bill->from ?: 'Not paid yet' }}</td>
                    <td class="num">{{ $money($bill->total) }}</td>
                    <td class="num">{{ $bill->paid > 0 ? $money($bill->paid) : '' }}</td>
                    <td class="num {{ $bill->due > 0 ? 'out' : '' }}">{{ $bill->due > 0 ? $money($bill->due) : '' }}</td>
                </tr>
            @endforeach
                <tr class="cb-total">
                    <td colspan="3">Total</td>
                    <td class="num">{{ $money($billTotals['total']) }}</td>
                    <td class="num">{{ $money($billTotals['paid']) }}</td>
                    <td class="num">{{ $money($billTotals['due']) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>
