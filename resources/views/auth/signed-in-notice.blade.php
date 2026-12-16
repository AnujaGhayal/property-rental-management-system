@extends('layouts.auth')
@section('title','You are already signed in')@section('subtitle','Sign out to continue')
@section('content')
<p style="font-size:14px">You are signed in as <strong>{{ auth()->user()->name }}</strong> ({{ auth()->user()->email }}).</p>
<p style="font-size:14px">This link is meant for @if($email)<strong>{{ $email }}</strong>@else another person @endif. Sign out first, then open the link again to create that account. (Tip: use a private/incognito window to keep both signed in.)</p>
<form method="POST" action="{{ route('logout') }}">@csrf<input type="hidden" name="next" value="{{ request()->getRequestUri() }}"><button class="btn" type="submit">Sign out and continue</button></form>
@endsection
@section('footer')<a href="{{ url('/portal') }}">← Back to the portal</a>@endsection
