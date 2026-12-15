{{-- Shown to admins until the holidays of this month (or, in its last days, of next month) are set. --}}
@php
    $hm_business = session('user.business_id');
    $hm_month = $hm_business && auth()->check()
        && (auth()->user()->can('superadmin') || (new \App\Utils\ModuleUtil())->is_admin(auth()->user(), $hm_business))
        ? \Modules\Essentials\Utils\HolidayMonths::pending($hm_business) : null;
@endphp
@if($hm_month && request('month') !== $hm_month)
    <div class="alert alert-warning no-print" style="margin:8px 15px;">
        <i class="fa fa-calendar"></i>
        <b>{{ date('F Y', strtotime($hm_month.'-01')) }} holidays are not set yet.</b>
        Sundays are already holidays. Add the other holidays, or confirm that there are none, so salaries come out right.
        <a href="{{ action([\Modules\Essentials\Http\Controllers\EssentialsHolidayController::class, 'index'], ['month' => $hm_month]) }}" style="font-weight:700;">Set holidays</a>
    </div>
@endif
