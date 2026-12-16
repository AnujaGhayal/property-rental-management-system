<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>{{ $agreement->reference }}</title>
<style>body{font-family:Georgia,serif;max-width:820px;margin:30px auto;padding:0 20px;color:#111;line-height:1.55}table{border-collapse:collapse}.sig{display:flex;gap:30px;margin-top:40px}.sig div{flex:1;border-top:1px solid #333;padding-top:6px;font-size:13px}.meta{background:#f3f4f6;padding:10px 14px;font:13px system-ui;border-radius:8px}@media print{.noprint{display:none}}</style></head><body>
<p class="noprint"><a href="javascript:window.print()">Print / save as PDF</a></p>
<div class="meta">Status: <strong>{{ $agreement->status->getLabel() }}</strong> · Version {{ $agreement->version }} · {{ ucfirst($agreement->kind) }}
@if($agreement->content_hash) · SHA-256 {{ substr($agreement->content_hash,0,16) }}…@endif
@if($agreement->parent) · Supersedes/links to <a href="{{ route('agreements.print',$agreement->parent) }}">{{ $agreement->parent->reference }}</a>@endif</div>
{!! $agreement->body !!}
<div class="sig">
<div>Tenant: {{ $agreement->rental->tenant->name }}<br>@if($agreement->tenant_signed_at)Signed “{{ $agreement->tenant_signature_name }}” on {{ $agreement->tenant_signed_at->format('d M Y H:i') }}@elseif(($agreement->terms['signature_source'] ?? null)==='offline_before_system')Signed offline before registration @else Not yet signed @endif</div>
<div>Landlord: {{ $agreement->rental->landlord->name }}<br>@if($agreement->landlord_signed_at)Signed “{{ $agreement->landlord_signature_name }}” on {{ $agreement->landlord_signed_at->format('d M Y H:i') }}@elseif(($agreement->terms['signature_source'] ?? null)==='offline_before_system')Signed offline before registration @else Not yet signed @endif</div>
</div></body></html>
