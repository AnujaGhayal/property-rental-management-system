@extends('emails.layout')
@section('content')
<p>Use this code to complete your <strong>{{ $purpose }}</strong>:</p>
<p style="font-size:32px;letter-spacing:8px;font-weight:700;margin:20px 0;color:#0f766e">{{ $code }}</p>
<p>It expires in {{ $ttlMinutes }} minutes and can be used only once. If you did not request it, ignore this email.</p>
@endsection
