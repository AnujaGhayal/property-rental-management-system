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
        return view('documents.agreement', ['agreement' => $agreement->load('rental.tenant', 'rental.landlord')]);
    }

    public function receipt(Payment $payment)
    {
        Gate::authorize('view', $payment);
        abort_unless($payment->receipt_number, 404, 'No receipt: this payment did not succeed.');
        return view('documents.receipt', ['payment' => $payment->load('instalment', 'rental.unit', 'rental.tenant', 'rental.landlord', 'recorder')]);
    }
}
