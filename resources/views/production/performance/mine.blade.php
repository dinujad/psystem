@extends('layouts.app')
@section('title', 'My performance')

@section('css')
@include('production.performance._style')
@endsection

@section('content')
<div class="pp">
    <h1>My performance</h1>
    @include('production.performance._period')
    @if($person)
    @include('production.performance._person', ['own' => true])
    @else
    <div class="pp-card pp-empty">No work recorded for you yet.</div>
    @endif
</div>
@endsection
