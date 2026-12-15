{{-- Names to choose from, so the same product is written the same way and its usual time can be found. --}}
@php
    $itemNames = \App\ProductionJobItem::orderByDesc('id')->limit(400)->pluck('name')
        ->concat(\App\Product::where('business_id', session('user.business_id'))->where('is_inactive', 0)->orderBy('name')->limit(1000)->pluck('name'))
        ->unique()->values();
@endphp
<datalist id="itemNames">
    @foreach($itemNames as $itemName)
    <option value="{{ $itemName }}"></option>
    @endforeach
</datalist>
