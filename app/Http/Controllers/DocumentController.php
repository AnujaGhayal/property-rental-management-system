<?php

namespace App\Http\Controllers;

use App\Models\Agreement;
use App\Models\Attachment;
use App\Models\Payment;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** All document access is authorised per record; files live on a private disk and are never publicly linked. */
class DocumentController extends Controller
{
    public function attachment(Attachment $attachment)
    {
        Gate::authorize('view', $attachment);
        abort_unless($attachment->exists(), 404);
        $inline = $attachment->isImage() || $attachment->mime === 'application/pdf';
        return Storage::disk(Attachment::DISK)->response($attachment->path, $attachment->original_name, [
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'",
        ], $inline ? 'inline' : 'attachment');
    }

    public function agreement(Agreement $agreement)
    {
        Gate::authorize('view', $agreement);
        $agreement->load('rental.tenant', 'rental.landlord');
        $version = preg_quote((string) $agreement->version, '/');
        $displayBody = preg_replace('/\s*·\s*Version\s+'.$version.'\s*·\s*/u', ' · ', $agreement->body, 1) ?? $agreement->body;

        return view('documents.agreement', compact('agreement', 'displayBody'));
    }

    public function receipt(Payment $payment)
    {
        Gate::authorize('view', $payment);
        abort_unless($payment->status === \App\Enums\PaymentStatus::Succeeded, 404, 'No receipt: this payment did not succeed.');
        // Payments registered with a pre-existing rental have no number yet: issue it the first time the receipt is opened.
        if (! $payment->receipt_number) $payment->update(['receipt_number' => sprintf('RCPT-%s-%06d', now()->format('Y'), $payment->id)]);
        return view('documents.receipt', ['payment' => $payment->load('instalment', 'rental.unit', 'rental.tenant', 'rental.landlord', 'recorder')]);
    }
}
