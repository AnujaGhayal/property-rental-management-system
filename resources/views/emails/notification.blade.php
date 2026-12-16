@extends('emails.layout')
@section('content')
<h2 style="margin:0 0 12px;font-size:18px">{{ $mailSubject }}</h2>
<p style="white-space:pre-line">{{ $bodyText }}</p>
@if($actionUrl)
<p style="margin:24px 0"><a href="{{ $actionUrl }}" style="background:#0f766e;color:#fff;text-decoration:none;padding:12px 22px;border-radius:8px;display:inline-block">{{ $actionLabel ?? 'Open' }}</a></p>
<p style="font-size:12px;color:#6b7280">Or paste this link in your browser:<br>{{ $actionUrl }}</p>
@endif
@endsection
