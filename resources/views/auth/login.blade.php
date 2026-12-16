@extends('layouts.auth')
@section('title','Sign in')@section('subtitle','Sign in with a one-time code')
@section('content')
<form method="POST" action="{{ route('login.send') }}" novalidate>@csrf
<label for="identifier">Email or mobile number <small>(required)</small></label>
<input id="identifier" name="identifier" type="text" inputmode="email" autocomplete="username" value="{{ old('identifier') }}" placeholder="you@example.com or +971501234567" required autofocus>
@error('identifier')<div class="err">{{ $message }}</div>@enderror
<button class="btn" type="submit">Send verification code</button>
</form>
@endsection
@section('footer')New here? <a href="{{ route('register') }}">Create an account</a>@endsection
