@extends('public.layout')
@section('content')
<h2>Available units</h2>
<form class="f" method="GET"><input name="city" placeholder="City" value="{{ request('city') }}"><input name="bedrooms" type="number" min="0" max="10" placeholder="Bedrooms" value="{{ request('bedrooms') }}"><input name="max_rent" type="number" min="0" placeholder="Max annual rent" value="{{ request('max_rent') }}"><button>Search</button></form>
@include('public.cards',['units'=>$units])
<div style="margin-top:18px">{{ $units->links() }}</div>
@endsection
