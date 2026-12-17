@if(Module::has('Essentials'))
  @include('essentials::attendance.clock_in_clock_out_modal')
@endif
<script type="text/javascript">
	$(document).ready( function(){
        $('#essentials_dob').datepicker();

        // Own attendance button in the header: the place is read first, the server checks it.
        $('#my_attendance_btn').on('click', function () {
            var btn = $(this);
            // Before Out: say what happens to the work that is not finished.
            if (String(btn.data('url')).indexOf('today-out') !== -1 && window.WorkLeaving && !btn.data('asked')) {
                WorkLeaving.ask(function () { btn.data('asked', 1); btn.trigger('click'); });
                return;
            }
            btn.data('asked', 0);
            function stop(msg) {
                toastr.error(msg);
                btn.prop('disabled', false);
            }
            if (!navigator.geolocation) {
                stop('This browser cannot read your location.');
                return;
            }
            btn.prop('disabled', true);
            navigator.geolocation.getCurrentPosition(function (position) {
                $.post(btn.data('url'), {
                    user_id: btn.data('user'),
                    latitude: position.coords.latitude,
                    longitude: position.coords.longitude,
                    _token: '{{ csrf_token() }}'
                }, function (result) {
                    if (!result.success) {
                        stop(result.msg);
                        return;
                    }
                    toastr.success(result.msg);
                    // Reloading would lose an unfinished sale or form, so only the button changes.
                    if (String(btn.data('url')).indexOf('today-arrive') !== -1) {
                        btn.data('url', "{{ url('hrm/attendance/today-out') }}").prop('disabled', false)
                            .removeClass('btn-success').addClass('btn-warning').html('<i class="fas fa-map-marker-alt"></i> Out');
                    } else {
                        btn.remove();
                    }
                    if (document.getElementById('home_my_work')) { window.location.reload(); }
                }).fail(function () { stop('Could not mark attendance.'); });
            }, function (error) {
                stop(error.code === 1
                    ? 'Allow location for this site. You can mark attendance only within 100m of the office.'
                    : 'Could not find your location. Turn on GPS and try again.');
            }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 });
        });

		$('.clock_in_btn, .clock_out_btn').click( function() {
            var type = $(this).data('type'), self = $(this);
            if (type == 'clock_out' && window.WorkLeaving && !self.data('asked')) {
                WorkLeaving.ask(function () { self.data('asked', 1); self.trigger('click'); });
                return;
            }
            self.data('asked', 0);
            if (type == 'clock_in') {
                $('#clock_in_clock_out_modal').find('#clock_in_text').removeClass('hide');
                $('#clock_in_clock_out_modal').find('#clock_out_text').addClass('hide');
                $('#clock_in_clock_out_modal').find('.clock_in_note').removeClass('hide');
                $('#clock_in_clock_out_modal').find('.clock_out_note').addClass('hide');
            } else if (type == 'clock_out') {
                $('#clock_in_clock_out_modal').find('#clock_in_text').addClass('hide');
                $('#clock_in_clock_out_modal').find('#clock_out_text').removeClass('hide');
                $('#clock_in_clock_out_modal').find('.clock_in_note').addClass('hide');
                $('#clock_in_clock_out_modal').find('.clock_out_note').removeClass('hide');
            }
            $('#clock_in_clock_out_modal').find('input#type').val(type);

            $('#clock_in_clock_out_modal').modal('show');
        });
	});

	$(document).on('submit', 'form#clock_in_clock_out_form', function(e) {
        e.preventDefault();
        var form = $(this);
        form.find('button[type="submit"]').attr('disabled', true);

        function sendClockForm() {
            $.ajax({
                method: form.attr('method'),
                url: form.attr('action'),
                dataType: 'json',
                data: form.serialize(),
                success: function(result) {
                if (result.success == true) {
                    $('div#clock_in_clock_out_modal').modal('hide');

                    var shift_details = document.createElement("div");
                    if (result.current_shift) {
                        shift_details.innerHTML = result.current_shift;
                    }

                    swal({
                        title: result.msg,
                        content: shift_details,
                        icon: 'success'
                    });

                    if (typeof attendance_table !== 'undefined') {
                        attendance_table.ajax.reload();
                    }
                    if (result.type == 'clock_in') {
                        $('.clock_in_btn').addClass('hide');
                        $('.clock_out_btn').removeClass('hide');
                    } else if(result.type == 'clock_out') {
                        $('.clock_out_btn').addClass('hide');
                        $('.clock_in_btn').removeClass('hide');
                    }
                } else {
                    var shift_details = document.createElement("p");
                    if (result.shift_details) {
                        shift_details.innerHTML = result.shift_details;
                    }

                    swal({
                        title: result.msg,
                        content: shift_details,
                        icon: 'error'
                    })
                }
                $('#clock_in_clock_out_form')[0].reset();
                $('#clock_in_clock_out_form').find('button[type="submit"]').removeAttr('disabled');
            },
        });
        }

        if ($('#office_fence_required').val() == '1' && navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(function (position) {
                $('#office_latitude').val(position.coords.latitude);
                $('#office_longitude').val(position.coords.longitude);
                sendClockForm();
            }, function () {
                form.find('button[type="submit"]').removeAttr('disabled');
                swal({
                    title: 'Allow location. You can mark attendance only within 100m of the office.',
                    icon: 'error'
                });
            }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 });
        } else if ($('#office_fence_required').val() == '1') {
            form.find('button[type="submit"]').removeAttr('disabled');
            swal({
                title: 'This browser cannot read your location.',
                icon: 'error'
            });
        } else {
            sendClockForm();
        }
    });
    
    $(document).on('click', '#get_current_location', function(){
        getFullAddress();
    });

    function getFullAddress() {
        if (navigator.geolocation) {
          navigator.geolocation.getCurrentPosition(
            (position) => {
                var latitude = position.coords.latitude;
                var longitude = position.coords.longitude;

                $.ajax({
                    url: '/user-location/' + latitude + ',' + longitude,
                    dataType: 'json',
                    success: function(result) {
                        if (typeof result.address !== 'undefined') {

                            $("input#clock_in_out_location").val(result.address);
                            $("span.clock_in_out_location").text(result.address);
                            $("div.ask_location").hide();
                        } else if (typeof result.error_message !== 'undefined') {
                            console.log(result.error_message);
                        }
                    }
                });

            },
            () => {
                $("div.ask_location").show();
                $("span.location_required").text("{{__('essentials::lang.you_must_enable_location')}}")
              console.log( "Error: The Geolocation service failed.");
            }
          );
        } else {
            $("div.ask_location").show();
            $("span.location_required").text("{{__('essentials::lang.you_must_enable_location')}}")
          // Browser doesn't support Geolocation
          console.log("Browser doesn't support Geolocation");
        }
    }
</script>