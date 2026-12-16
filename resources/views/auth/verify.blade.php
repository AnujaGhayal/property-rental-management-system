@extends('layouts.auth')
@section('title','Enter code')@section('subtitle',$mode==='login'?'Confirm it is you':'Verify your contact')
@section('content')
<p style="margin:0 0 6px;font-size:14px;color:var(--m)">Enter the 6-digit code sent to <strong style="color:var(--t)">{{ $identifier }}</strong>. It expires in {{ app(\App\Services\SettingsService::class)->int('otp_ttl_minutes') }} minutes.</p>
<form method="POST" action="{{ $action }}" novalidate>@csrf
<label for="code">Verification code <small>(required)</small></label>
<input id="code" class="otp" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="••••••" required autofocus>
@error('code')<div class="err" role="alert">{{ $message }}</div>@enderror
<button class="btn" type="submit">Verify &amp; continue</button>
</form>
<form method="POST" action="{{ $resend }}">@csrf<button class="btn link" type="submit">Resend code</button></form>
@endsection
@section('footer')<a href="{{ $mode==='login' ? route('login') : route('register') }}">Use a different {{ $mode==='login' ? 'contact' : 'detail' }}</a>@endsection
