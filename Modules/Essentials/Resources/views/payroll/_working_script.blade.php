{{-- "Why?" links and the day filters of payroll/_working. Safe to load more than once (payslip modal). --}}
<script type="text/javascript">
    (function () {
        function showDays(box, show) {
            if (!box.find('.pay-work-filter[data-show="' + show + '"]').length) {
                show = 'all';
            }
            box.find('.pay-work-filter').each(function () {
                var on = String($(this).data('show')) === show;
                $(this).toggleClass('btn-primary', on).toggleClass('btn-default', !on);
            });
            box.find('.pay-work-day').each(function () {
                var tags = String($(this).attr('data-tags') || '').split(' ');
                $(this).toggle(show === 'all' || tags.indexOf(show) !== -1);
            });
        }

        $(document).off('.paywork')
            .on('click.paywork', '.pay-work-filter', function () {
                showDays($(this).closest('.pay-work'), String($(this).data('show')));
            })
            // A second click on the same link hides the days again.
            .on('click.paywork', '.pay-why', function (e) {
                e.preventDefault();
                var row = $('#pay_work_' + $(this).data('uid'));
                var show = String($(this).data('show'));
                if (row.is(':visible') && row.data('showing') === show) {
                    row.hide();
                    return;
                }
                row.data('showing', show).show();
                showDays(row.find('.pay-work'), show);
            });
    })();
</script>
