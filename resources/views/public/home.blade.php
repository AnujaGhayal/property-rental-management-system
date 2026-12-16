@extends('public.layout')
@section('content')
<section style="text-align:center;padding:40px 0 10px"><h1 style="font-size:34px;margin:0 0 8px">Find, rent and manage property with confidence</h1>
<p style="color:#64748b;max-width:620px;margin:0 auto 22px">Verified listings, transparent instalments and a secure OTP sign-in for landlords and tenants.</p>
<a class="b" href="{{ route('listings') }}">Browse available units</a> <a class="b o" href="{{ route('register') }}">Create an account</a></section>
@include('public.cards',['units'=>$units])
@endsection
