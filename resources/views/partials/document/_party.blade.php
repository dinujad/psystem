{{-- Customer or supplier details. Needs $contact (Contact or null) and $label. --}}
<div>
    <div class="doc-label">{{ $label }}</div>
    @if(!empty($contact))
        @php
            $address = implode(', ', array_filter([
                $contact->address_line_1, $contact->address_line_2, $contact->city, $contact->state, $contact->zip_code, $contact->country,
            ]));
            $phones = implode(' / ', array_filter([$contact->mobile, $contact->alternate_number, $contact->landline]));
        @endphp
        <div class="doc-strong">{{ $contact->supplier_business_name ?: $contact->name }}</div>
        <div class="doc-muted">
            @if($contact->supplier_business_name && $contact->name && $contact->name !== $contact->supplier_business_name)
                <div>{{ $contact->name }}</div>
            @endif
            @if($address)
                <div>{{ $address }}</div>
            @endif
            @if($phones)
                <div>Tel: {{ $phones }}</div>
            @endif
            @if($contact->email)
                <div>{{ $contact->email }}</div>
            @endif
            @if($contact->tax_number)
                <div>Tax no: {{ $contact->tax_number }}</div>
            @endif
            @if($contact->contact_id)
                <div>Contact ID: {{ $contact->contact_id }}</div>
            @endif
        </div>
    @else
        <div class="doc-strong">—</div>
    @endif
</div>
