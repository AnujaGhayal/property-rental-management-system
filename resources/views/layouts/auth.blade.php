<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title') · {{ config('app.name') }}</title>
<style>
:root{--p:#0f766e;--p2:#115e59;--bg:#f1f5f4;--t:#0f172a;--m:#64748b;--b:#d7dedd;--err:#b91c1c}
*{box-sizing:border-box}body{margin:0;font-family:Inter,"Segoe UI",system-ui,Arial,sans-serif;background:linear-gradient(135deg,#ecfdf5,#f1f5f9);color:var(--t);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px}
.card{width:100%;max-width:@yield('width','460px');background:#fff;border-radius:16px;box-shadow:0 10px 40px rgba(15,118,110,.12);overflow:hidden}
.head{background:var(--p);color:#fff;padding:22px 28px}.head h1{margin:0;font-size:20px}.head p{margin:4px 0 0;font-size:13px;opacity:.85}
.body{padding:28px}label{display:block;font-size:13px;font-weight:600;margin:16px 0 6px}label small{font-weight:400;color:var(--m)}
input[type=text],input[type=email],input[type=tel],select{width:100%;padding:12px 14px;border:1px solid var(--b);border-radius:10px;font-size:15px;background:#fff}
input:focus,select:focus{outline:2px solid #5eead4;border-color:var(--p)}
.btn{display:block;width:100%;margin-top:22px;padding:13px;background:var(--p);color:#fff;border:0;border-radius:10px;font-size:15px;font-weight:600;cursor:pointer}.btn:hover{background:var(--p2)}
.btn.link{background:none;color:var(--p);margin-top:10px;padding:8px;font-weight:500}
.err{color:var(--err);font-size:13px;margin-top:6px}.ok{background:#ecfdf5;color:#065f46;border-radius:10px;padding:10px 14px;font-size:13px;margin-bottom:6px}
.otp{letter-spacing:14px;text-align:center;font-size:26px!important;font-weight:700}
.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}.seg{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.seg label{margin:0;border:1px solid var(--b);border-radius:10px;padding:12px;text-align:center;cursor:pointer;font-weight:500}
.seg3{grid-template-columns:1fr 1fr 1fr 1fr;gap:8px}.seg3 label{padding:12px 4px;font-size:13px}.seg input{display:none}.seg input:checked+span{color:var(--p);font-weight:700}.seg label:has(input:checked){border-color:var(--p);background:#f0fdfa}
.foot{text-align:center;font-size:13px;color:var(--m);padding:0 28px 24px}.foot a{color:var(--p);font-weight:600;text-decoration:none}
.chk{display:flex;gap:10px;align-items:flex-start;font-weight:400;font-size:13px}
@media(max-width:480px){.row{grid-template-columns:1fr}.body{padding:22px}}
</style>
</head>
<body><main class="card">
<div class="head"><h1>{{ config('app.name') }}</h1><p>@yield('subtitle')</p></div>
<div class="body">
@if(session('status'))<div class="ok" role="status">{{ session('status') }}</div>@endif
@yield('content')
</div>
<div class="foot">@yield('footer')</div>
</main></body></html>
