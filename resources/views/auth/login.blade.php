@extends('layouts.auth')
@section('title','Sign in')@section('subtitle','Sign in with a one-time code')
@section('content')
<form method="POST" action="{{ route('login.send') }}" novalidate>@csrf
@if($errors->has('identifier'))<div class="err" role="alert" aria-live="assertive" style="border:1px solid #fecaca;background:#fef2f2;border-radius:10px;padding:12px 14px;margin-bottom:14px">{{ $errors->first('identifier') }}</div>@endif
<label>Sign in as <small>(required)</small></label>
<div class="seg seg3">
 <label><input type="radio" name="login_as" value="tenant" @checked(old('login_as','tenant')==='tenant')><span>Tenant</span></label>
 <label><input type="radio" name="login_as" value="landlord" @checked(old('login_as')==='landlord')><span>Landlord</span></label>
 <label><input type="radio" name="login_as" value="admin" @checked(old('login_as')==='admin')><span>Admin</span></label>
 <label><input type="radio" name="login_as" value="superadmin" @checked(old('login_as')==='superadmin')><span>Superadmin</span></label>
</div>@error('login_as')<div class="err">{{ $message }}</div>@enderror
<label for="identifier">{{ config('prms.sms_enabled') ? 'Email or mobile number' : 'Email address' }} <small>(required)</small></label>
<input id="identifier" name="identifier" type="text" inputmode="email" autocomplete="username" value="{{ old('identifier') }}" placeholder="{{ config('prms.sms_enabled') ? 'you@example.com or +971501234567' : 'you@example.com' }}" required autofocus>
<button class="btn" type="submit">Send verification code</button>
</form>
@endsection
@section('footer')New here? <a href="{{ route('register') }}">Create an account</a> (tenants and landlords only). Admin and Superadmin accounts are created by a Superadmin.@endsection
