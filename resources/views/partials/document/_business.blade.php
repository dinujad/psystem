{{-- Our own name, logo and address. Needs $location (BusinessLocation or null). --}}
<div>
    @if(session('business.logo'))
        <img src="{{ asset('uploads/business_logos/'.session('business.logo')) }}" alt="" onerror="this.style.display='none'">
    @endif
    <div class="doc-business">{{ session('business.name') }}</div>
    @if(!empty($location))
        <div class="doc-muted">
            {{ implode(', ', array_filter([$location->landmark, $location->city, $location->state, $location->zip_code])) }}
            @if($location->mobile || $location->email)
                <br>{{ implode(' · ', array_filter([$location->mobile, $location->email])) }}
            @endif
        </div>
    @endif
</div>
