@extends('layouts.app')
@section('title', 'Quotation Conversion Report')
@section('content')

<!-- Content Header (Page header) -->
<section class="content-header no-print">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">Quotation Conversion Report
        <small></small>
    </h1>
</section>

<!-- Main content -->
<section class="content no-print">
    @component('components.filters', ['title' => __('report.filters')])
    <div class="col-md-3">
        <div class="form-group">
            {!! Form::label('qcr_filter_location_id',  __('purchase.business_location') . ':') !!}
            {!! Form::select('qcr_filter_location_id', $business_locations, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.all') ]); !!}
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            {!! Form::label('qcr_filter_customer_id',  __('contact.customer') . ':') !!}
            {!! Form::select('qcr_filter_customer_id', $customers, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.all')]); !!}
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            {!! Form::label('qcr_filter_date_range', __('report.date_range') . ':') !!}
            {!! Form::text('qcr_filter_date_range', null, ['placeholder' => __('lang_v1.select_a_date_range'), 'class' => 'form-control', 'readonly']); !!}
        </div>
    </div>
    <div class="col-md-3">
        <div class="form-group">
            {!! Form::label('qcr_created_by',  __('report.user') . ':') !!}
            {!! Form::select('qcr_created_by', $sales_representative, null, ['class' => 'form-control select2', 'style' => 'width:100%']); !!}
        </div>
    </div>
    @endcomponent

    <div class="row" style="margin-bottom:15px;">
        <div class="col-md-3 col-xs-6">
            <div style="background:#fff;border:1px solid #e5e7eb;border-left:4px solid #3c8dbc;border-radius:10px;padding:14px 16px;">
                <div style="font-size:12px;color:#6b7280;font-weight:700;">Quotations issued</div>
                <div id="qcr_total" style="font-size:26px;font-weight:800;color:#1e1b4b;">0</div>
            </div>
        </div>
        <div class="col-md-3 col-xs-6">
            <div style="background:#fff;border:1px solid #e5e7eb;border-left:4px solid #059669;border-radius:10px;padding:14px 16px;">
                <div style="font-size:12px;color:#6b7280;font-weight:700;">Converted to sale</div>
                <div id="qcr_converted" style="font-size:26px;font-weight:800;color:#059669;">0</div>
            </div>
        </div>
        <div class="col-md-2 col-xs-6">
            <div style="background:#fff;border:1px solid #e5e7eb;border-left:4px solid #b45309;border-radius:10px;padding:14px 16px;">
                <div style="font-size:12px;color:#6b7280;font-weight:700;">Still pending</div>
                <div id="qcr_pending" style="font-size:26px;font-weight:800;color:#b45309;">0</div>
            </div>
        </div>
        <div class="col-md-2 col-xs-6">
            <div style="background:#fff;border:1px solid #e5e7eb;border-left:4px solid #991b1b;border-radius:10px;padding:14px 16px;">
                <div style="font-size:12px;color:#6b7280;font-weight:700;">Expired / closed</div>
                <div id="qcr_expired" style="font-size:26px;font-weight:800;color:#991b1b;">0</div>
            </div>
        </div>
        <div class="col-md-2 col-xs-6">
            <div style="background:#fff;border:1px solid #e5e7eb;border-left:4px solid #1d4ed8;border-radius:10px;padding:14px 16px;">
                <div style="font-size:12px;color:#6b7280;font-weight:700;">Conversion rate</div>
                <div id="qcr_rate" style="font-size:26px;font-weight:800;color:#1d4ed8;">0%</div>
            </div>
        </div>
    </div>

    <p style="color:#6b7280;font-size:13px;margin:-8px 0 15px;">
        Old quotations your team invoiced outside this tracking, or that never went anywhere, show as "Pending" below.
        Use <b>Link to invoice</b> to tie one to the invoice it actually became, or <b>Mark expired</b> to close it out with no sale.
    </p>

    @component('components.widget', ['class' => 'box-primary'])
        <div class="table-responsive">
            <table class="table table-bordered table-striped ajax_view" id="qcr_table">
                <thead>
                    <tr>
                        <th>Issue date</th>
                        <th>Quotation No</th>
                        <th>Customer</th>
                        <th>{{ __('sale.location') }}</th>
                        <th>{{ __('sale.total_amount') }}</th>
                        <th>Status</th>
                        <th>Invoice No</th>
                        <th>{{ __('messages.action') }}</th>
                    </tr>
                </thead>
            </table>
        </div>
    @endcomponent
</section>

<div class="modal fade" id="qcrLinkModal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title">Link quotation <span id="qcr_link_quote_no"></span> to an invoice</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label>Find the invoice this quotation actually became</label>
                    <select id="qcr_link_invoice_select" class="form-control" style="width:100%;" data-placeholder="Search by invoice no. or customer name"></select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="qcr_link_confirm_btn">Link</button>
            </div>
        </div>
    </div>
</div>
<!-- /.content -->
@stop
@section('javascript')
<script type="text/javascript">
$(document).ready( function(){
    $('#qcr_filter_date_range').daterangepicker(
        dateRangeSettings,
        function (start, end) {
            $('#qcr_filter_date_range').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
            reloadQcr();
        }
    );
    $('#qcr_filter_date_range').on('cancel.daterangepicker', function(ev, picker) {
        $('#qcr_filter_date_range').val('');
        reloadQcr();
    });

    function qcrFilters(d) {
        if($('#qcr_filter_date_range').val()) {
            var start = $('#qcr_filter_date_range').data('daterangepicker').startDate.format('YYYY-MM-DD');
            var end = $('#qcr_filter_date_range').data('daterangepicker').endDate.format('YYYY-MM-DD');
            d.start_date = start;
            d.end_date = end;
        }
        d.location_id = $('#qcr_filter_location_id').val();
        d.customer_id = $('#qcr_filter_customer_id').val();
        d.created_by = $('#qcr_created_by').val();
    }

    function loadStats() {
        var d = {};
        qcrFilters(d);
        $.get('{{ url("sells/quotation-conversion-report/stats") }}', d, function (result) {
            $('#qcr_total').text(result.total);
            $('#qcr_converted').text(result.converted);
            $('#qcr_pending').text(result.pending);
            $('#qcr_expired').text(result.expired);
            $('#qcr_rate').text(result.rate + '%');
        });
    }

    var qcr_table = $('#qcr_table').DataTable({
        processing: true,
        serverSide: true,
        aaSorting: [[0, 'desc']],
        "ajax": {
            "url": '{{ url("sells/quotation-conversion-report/dt") }}',
            "data": qcrFilters
        },
        columnDefs: [ {
            "targets": 7,
            "orderable": false,
            "searchable": false
        } ],
        columns: [
            { data: 'created_at', name: 'transactions.created_at'  },
            { data: 'quotation_no', name: 'quotation_no', "orderable": false },
            { data: 'customer_name', name: 'customer_name', "searchable": false },
            { data: 'business_location', name: 'bl.name'},
            { data: 'final_total', name: 'transactions.final_total'},
            { data: 'status_label', name: 'status_label', "orderable": false, "searchable": false},
            { data: 'invoice_link', name: 'invoice_link', "orderable": false },
            { data: 'action', name: 'action'}
        ],
        "fnDrawCallback": function (oSettings) {
            __currency_convert_recursively($('#qcr_table'));
        }
    });

    function reloadQcr() {
        qcr_table.ajax.reload();
        loadStats();
    }

    loadStats();

    $(document).on('change', '#qcr_filter_location_id, #qcr_filter_customer_id, #qcr_created_by',  function() {
        reloadQcr();
    });

    var qcrLinkQuotationId = null;

    $(document).on('click', '.qcr-link-btn', function () {
        qcrLinkQuotationId = $(this).data('id');
        $('#qcr_link_quote_no').text($(this).data('no'));
        $('#qcr_link_invoice_select').val(null).trigger('change');
        $('#qcrLinkModal').modal('show');
    });

    $('#qcr_link_invoice_select').select2({
        dropdownParent: $('#qcrLinkModal'),
        ajax: {
            url: '{{ url("sells/quotation-conversion-report/search-invoices") }}',
            dataType: 'json',
            delay: 300,
            data: function (params) {
                return { term: params.term };
            },
            processResults: function (data) {
                return data;
            }
        },
        minimumInputLength: 1
    });

    $('#qcr_link_confirm_btn').on('click', function () {
        var invoiceId = $('#qcr_link_invoice_select').val();
        if (!invoiceId || !qcrLinkQuotationId) {
            return;
        }
        $.post('{{ url("sells/quotation-conversion-report") }}/' + qcrLinkQuotationId + '/link-invoice', {
            _token: '{{ csrf_token() }}',
            invoice_id: invoiceId
        }, function (result) {
            if (result.success) {
                if (typeof toastr !== 'undefined') { toastr.success(result.msg); }
                $('#qcrLinkModal').modal('hide');
                reloadQcr();
            } else {
                if (typeof toastr !== 'undefined') { toastr.error(result.msg); } else { alert(result.msg); }
            }
        });
    });

    $(document).on('click', '.qcr-expire-btn', function () {
        if (!confirm('Mark this quotation as expired / closed? It will stop counting as pending.')) {
            return;
        }
        var id = $(this).data('id');
        $.post('{{ url("sells/quotation-conversion-report") }}/' + id + '/mark-expired', {
            _token: '{{ csrf_token() }}'
        }, function (result) {
            if (result.success) {
                if (typeof toastr !== 'undefined') { toastr.success(result.msg); }
                reloadQcr();
            } else {
                if (typeof toastr !== 'undefined') { toastr.error(result.msg); } else { alert(result.msg); }
            }
        });
    });
});
</script>
@endsection
