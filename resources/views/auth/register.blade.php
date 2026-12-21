@extends('layouts.auth')
@section('title','Create account')@section('subtitle','Register as a landlord or tenant')
@section('content')
<form method="POST" action="{{ route('register.submit') }}" novalidate>@csrf
<label>I am a <small>(required)</small></label>
<div class="seg">
 <label><input type="radio" name="account_type" value="tenant" required @checked(old('account_type',$type)==='tenant')><span>Tenant</span></label>
 <label><input type="radio" name="account_type" value="landlord" @checked(old('account_type',$type)==='landlord')><span>Landlord</span></label>
</div>@error('account_type')<div class="err">{{ $message }}</div>@enderror
<label for="name">Full name <small>(required, as on your ID)</small></label>
<input id="name" name="name" type="text" autocomplete="name" minlength="3" maxlength="120" value="{{ old('name') }}" required>@error('name')<div class="err">{{ $message }}</div>@enderror
<div class="row"><div>
<label for="email">Email <small>{{ config('prms.sms_enabled') ? '(optional if mobile given)' : '(required â€” your code is sent here)' }}</small></label>
<input id="email" name="email" type="email" autocomplete="email" maxlength="255" value="{{ old('email', request('email')) }}" @required(!config('prms.sms_enabled'))>@error('email')<div class="err">{{ $message }}</div>@enderror</div><div>
<label for="phone">Mobile <small>{{ config('prms.sms_enabled') ? '(+country code)' : '(optional contact number, +country code)' }}</small></label>
<input id="phone" name="phone" type="tel" autocomplete="tel" maxlength="32" placeholder="+971501234567" value="{{ old('phone') }}" @required(config('prms.sms_enabled'))>@error('phone')<div class="err">{{ $message }}</div>@enderror</div></div>
@if(config('prms.sms_enabled'))
<label>Verify my account by <small>(required)</small></label>
<div class="seg">
 <label><input type="radio" name="verify_via" value="email" @checked(old('verify_via','email')==='email')><span>Email code</span></label>
 <label><input type="radio" name="verify_via" value="sms" @checked(old('verify_via')==='sms')><span>SMS code</span></label>
</div>@error('verify_via')<div class="err">{{ $message }}</div>@enderror
@else
<input type="hidden" name="verify_via" value="email">@error('verify_via')<div class="err">{{ $message }}</div>@enderror
@endif
<label class="chk"><input type="checkbox" name="terms" value="1" @checked(old('terms')) style="margin-top:3px"> I agree to the terms of use and privacy policy.</label>
@error('terms')<div class="err">{{ $message }}</div>@enderror
<button class="btn" type="submit">Send verification code</button>
</form>
@endsection
@section('footer')Already registered? <a href="{{ route('login') }}">Sign in</a>@endsection
