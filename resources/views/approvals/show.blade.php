@extends('layouts.auth')
@section('title','Approval request')@section('subtitle',$approval->type->getLabel().' · request #'.$approval->id)
@section('width','720px')
@section('content')
@php($signing = $approval->type === \App\Enums\ApprovalType::AgreementSigning)
<p style="margin:0 0 14px;font-size:14px">
 Status: <strong>{{ $approval->status->getLabel() }}</strong>
 @if($approval->status === \App\Enums\ApprovalStatus::Pending) · expires {{ $approval->expires_at->format('d M Y H:i') }} @endif
 @if($approval->requester)<br>Requested by {{ $approval->requester->name }}@endif
</p>
@if($approval->request_message)<p style="background:#f8fafc;border-radius:10px;padding:12px;font-size:14px;white-space:pre-line">{{ $approval->request_message }}</p>@endif
<table style="width:100%;font-size:14px;border-collapse:collapse">
@foreach($lines as $k => $v)@if($v !== null)<tr><td style="padding:6px 0;color:var(--m);width:38%;vertical-align:top">{{ $k }}</td><td style="padding:6px 0">{{ $v }}</td></tr>@endif @endforeach
</table>
@if($signing && $approval->subject)
<p style="margin-top:12px"><a href="{{ route('agreements.print', $approval->subject) }}" target="_blank" rel="noopener" style="color:var(--p);font-weight:600">Open the full agreement text ↗</a></p>
@endif

@if($approval->decision)
 <hr style="border:0;border-top:1px solid var(--b);margin:18px 0">
 <p style="font-size:14px"><strong>Decision:</strong> {{ str_replace('_',' ',$approval->decision) }} by {{ $approval->decider?->name }} on {{ $approval->decided_at?->format('d M Y H:i') }}
 @if($approval->comment)<br><em>“{{ $approval->comment }}”</em>@endif
 @if($approval->intervention_reason)<br><strong>Intervention reason:</strong> {{ $approval->intervention_reason }}@endif</p>
@endif

@if($pending && ($isApprover || $canIntervene))
<hr style="border:0;border-top:1px solid var(--b);margin:18px 0">
@if($isApprover && $otpRequired)
 <form method="POST" action="{{ route('approvals.code',$approval) }}">@csrf
  <p style="font-size:14px;margin:0 0 8px">For security, confirm your decision with a one-time code.</p>
  <button class="btn" style="margin-top:6px;background:#334155" type="submit">Send me a code</button>
 </form>
@endif
<form method="POST" action="{{ route('approvals.decide',$approval) }}" id="decide">@csrf
 <h3 style="margin:0 0 4px;font-size:16px">Your decision</h3>@error('decision')<div class="err">{{ $message }}</div>@enderror
 @if(!empty($landlords))
 <label for="ll">Assign the landlord account that owns this property <small>(required to accept)</small></label>
 <select id="ll" name="landlord_id"><option value="">Choose…</option>@foreach($landlords as $id=>$nm)<option value="{{ $id }}" @selected(old('landlord_id')==$id)>{{ $nm }}</option>@endforeach</select>@error('landlord_id')<div class="err">{{ $message }}</div>@enderror
@endif
 <label for="comment">Message <small>(optional when accepting · required when declining or asking for information)</small></label>
 <textarea id="comment" name="comment" rows="3" style="width:100%;padding:12px;border:1px solid var(--b);border-radius:10px;font:inherit">{{ old('comment') }}</textarea>@error('comment')<div class="err">{{ $message }}</div>@enderror
 @if($signing)
  <label for="sn">Type your full name to sign <small>(must match: {{ auth()->user()->name }})</small></label>
  <input id="sn" name="signature_name" type="text" value="{{ old('signature_name') }}" autocomplete="off">@error('signature_name')<div class="err">{{ $message }}</div>@enderror
  <p style="font-size:12px;color:var(--m)">By signing you acknowledge you have read the agreement and agree to it. This is a recorded acknowledgement in this system, not a certified electronic signature.</p>
 @endif
 @if($isApprover && $otpRequired)
  <label for="code">One-time code <small>(required)</small></label>
  <input id="code" class="otp" name="code" type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="••••••">@error('code')<div class="err">{{ $message }}</div>@enderror
  @error('otp')<div class="err">{{ $message }}</div>@enderror
 @elseif(!$isApprover)
  <label for="ir">Reason for intervening <small>(required, audited)</small></label>
  <input id="ir" name="intervention_reason" type="text" value="{{ old('intervention_reason') }}">@error('intervention_reason')<div class="err">{{ $message }}</div>@enderror
  <p style="font-size:12px;color:var(--m)">You are acting on behalf of {{ $approval->approver->name }}. This will be recorded in the audit log.</p>
 @endif
 @error('approval')<div class="err">{{ $message }}</div>@enderror
 <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px">
  <button class="btn" type="submit" name="decision" value="approved" style="background:#16a34a;flex:1" onclick="return confirm('{{ $signing ? 'Sign this agreement' : 'Accept this request' }}? This cannot be undone.')">✓ {{ $signing ? 'Sign the agreement' : 'Accept' }}</button>
  <button class="btn" type="submit" name="decision" value="rejected" style="background:#dc2626;flex:1" onclick="return confirm('{{ $signing ? 'Decline to sign' : 'Decline this request' }}? Your message will be sent to the requester.')">✕ {{ $signing ? 'Decline to sign' : 'Decline' }}</button>
 </div>
 <button class="btn link" type="submit" name="decision" value="info_requested" style="margin-top:8px">Request more information instead</button>
</form>
@elseif($pending)
<p style="font-size:14px;color:var(--m)">Only {{ $approval->approver->name }} can decide this request.</p>
@endif

@if(auth()->user()->isStaff() || auth()->id() === $approval->requested_by)
 @if($approval->status === \App\Enums\ApprovalStatus::Pending && auth()->user()->can('resend', $approval))
 <form method="POST" action="{{ route('approvals.resend',$approval) }}">@csrf<button class="btn link" type="submit">Resend notification to approver</button></form>
 @endif
 <details style="margin-top:12px;font-size:13px"><summary>Notification delivery ({{ $approval->notifications->count() }})</summary>
 @foreach($approval->notifications as $n)<div style="padding:4px 0">{{ $n->created_at->format('d M H:i') }} · {{ $n->channel }} → {{ $n->destination ?? 'in-app' }} · <strong>{{ $n->status }}</strong>@if($n->error) ({{ $n->error }})@endif</div>@endforeach</details>
@endif
@endsection
@section('footer')<a href="{{ url('/portal') }}">← Back to the portal</a>@endsection
