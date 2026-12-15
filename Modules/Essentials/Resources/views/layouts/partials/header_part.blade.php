{{-- Own attendance: every staff login, on every page except POS. Works only within 100m of the office. --}}
@if($__is_essentials_enabled && in_array($my_attendance ?? null, ['absent', 'in'], true))
	<button type="button" id="my_attendance_btn"
		class="btn btn-sm m-8 mt-10 {{ $my_attendance === 'in' ? 'btn-warning' : 'btn-success' }}"
		data-url="{{ url($my_attendance === 'in' ? 'hrm/attendance/today-out' : 'hrm/attendance/today-arrive') }}"
		data-user="{{ auth()->user()->id }}">
		<i class="fas fa-map-marker-alt"></i> {{ $my_attendance === 'in' ? 'Out' : 'Attend mark' }}
	</button>
@endif
