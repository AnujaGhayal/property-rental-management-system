<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Receipt {{ $payment->receipt_number }}</title>
<style>body{font-family:system-ui,Arial;max-width:640px;margin:30px auto;padding:0 20px;color:#111}table{width:100%;border-collapse:collapse}td{padding:8px 0;border-bottom:1px solid #eee}.w{background:#fef3c7;padding:10px 14px;border-radius:8px;font-size:13px}@media print{.noprint{display:none}}</style></head><body>
<p class="noprint"><a href="javascript:window.print()">Print / save as PDF</a></p>
<h2>Payment receipt</h2><p>{{ config('app.name') }}</p>
<div class="w"><strong>DUMMY PAYMENT</strong> — this receipt is for a simulated payment. No real money was moved.</div>
<table>
<tr><td>Receipt no.</td><td><strong>{{ $payment->receipt_number }}</strong></td></tr>
<tr><td>Reference</td><td>{{ $payment->reference }}</td></tr>
<tr><td>Date</td><td>{{ $payment->paid_at?->format('d M Y H:i') }}</td></tr>
<tr><td>Tenant</td><td>{{ $payment->rental->tenant->name }}</td></tr>
<tr><td>Landlord</td><td>{{ $payment->rental->landlord->name }}</td></tr>
<tr><td>Unit</td><td>{{ $payment->rental->unit->full_label }}</td></tr>
<tr><td>For</td><td>{{ $payment->instalment->label }} (due {{ $payment->instalment->due_date->format('d M Y') }})</td></tr>
<tr><td>Method</td><td>{{ str_replace('_',' ',$payment->method) }}@if($payment->recorder) · recorded by {{ $payment->recorder->name }}@endif</td></tr>
<tr><td>Amount</td><td><strong>{{ \App\Support\Money::format($payment->amount, $payment->currency) }}</strong></td></tr>
</table></body></html>
