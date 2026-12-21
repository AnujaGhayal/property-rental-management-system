<?php

namespace App\Services;

use App\Enums\InstalmentStatus;
use App\Enums\PaymentStatus;
use App\Models\Instalment;
use App\Models\Payment;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * DUMMY payments only: no gateway, no card or bank data, no real money. Keep this class as the seam where a real
 * provider adapter could later be plugged in (see PROJECT_ARCHITECTURE.md).
 */
class PaymentService
{
    public const FAILURES = ['card_declined' => 'Simulated: card declined', 'insufficient_funds' => 'Simulated: insufficient funds', 'network_error' => 'Simulated: network error'];

    public function __construct(private NotificationService $notifier, private SettingsService $settings) {}

    /** Tenant-initiated simulated payment of the full outstanding amount. $outcome: 'success' or a key of FAILURES. */
    public function payNow(Instalment $instalment, User $payer, string $outcome = 'success', string $method = 'dummy_card', ?string $idempotencyKey = null): Payment
    {
        $rental = $instalment->rental;
        if ($payer->id !== $rental->tenant_id && ! ($payer->isStaff() && ($payer->isSuperadmin() || $payer->can('payments.manage')))) throw new AuthorizationException('You can only pay your own instalments.');
        if (! in_array($method, ['dummy_card', 'dummy_bank'], true)) throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
        if ($outcome !== 'success' && ! isset(self::FAILURES[$outcome])) throw ValidationException::withMessages(['outcome' => 'Unknown simulation outcome.']);

        return DB::transaction(function () use ($instalment, $payer, $outcome, $method, $idempotencyKey) {
            if ($idempotencyKey && ($existing = Payment::where('idempotency_key', $idempotencyKey)->first())) return $existing; // double-click / retry safe
            $inst = Instalment::whereKey($instalment->id)->lockForUpdate()->firstOrFail();

            if (! $inst->isPayable()) throw ValidationException::withMessages(['instalment' => 'This instalment is already settled.']);
            if ($inst->payments()->where('status', PaymentStatus::Pending->value)->exists()) throw ValidationException::withMessages(['instalment' => 'A payment for this instalment is already being processed.']);
            $amount = $inst->outstanding;

            $payment = Payment::create([
                'instalment_id' => $inst->id, 'rental_id' => $inst->rental_id, 'payer_id' => $payer->id, 'reference' => 'PAY-'.strtoupper(Str::random(12)),
                'idempotency_key' => $idempotencyKey, 'amount' => $amount, 'currency' => $this->settings->currency(), 'method' => $method, 'status' => PaymentStatus::Pending,
            ]);

            if ($outcome === 'success') {
                $this->settle($inst, $payment, $amount, now());
                $this->notifier->notify($inst->rental->tenant, 'payment_confirmed', 'Payment confirmed', 'Your simulated payment of '.Money::format($amount)." ({$payment->receipt_number}) was recorded. No real money was charged.");
                $this->notifier->notify($inst->rental->landlord, 'payment_received', 'Payment received', "{$inst->rental->tenant->name} paid ".Money::format($amount)." for {$inst->rental->unit->full_label} (simulated).");
            } else {
                $payment->update(['status' => PaymentStatus::Failed, 'failure_reason' => self::FAILURES[$outcome]]);
                $this->notifier->notify($inst->rental->tenant, 'payment_failed', 'Payment failed', self::FAILURES[$outcome].'. The instalment is still due; you can try again.');
            }
            Audit::log('payment.'.($outcome === 'success' ? 'succeeded' : 'failed'), $payment, null, ['amount' => $amount, 'outcome' => $outcome], null, $payer);
            return $payment->refresh();
        });
    }

    /** Admin/Superadmin records a payment received outside the system (or updates status). A reason is mandatory and audited. */
    public function recordManual(Instalment $instalment, User $admin, string $amount, string $reason, ?\Carbon\CarbonInterface $paidAt = null): Payment
    {
        if (! $admin->isStaff() || ! ($admin->isSuperadmin() || $admin->can('payments.manage'))) throw new AuthorizationException;
        if (mb_strlen(trim($reason)) < 5) throw ValidationException::withMessages(['reason' => 'A reason is required.']);

        return DB::transaction(function () use ($instalment, $admin, $amount, $reason, $paidAt) {
            $inst = Instalment::whereKey($instalment->id)->lockForUpdate()->firstOrFail();
            if (! $inst->isPayable()) throw ValidationException::withMessages(['instalment' => 'This instalment is already settled.']);
            if (Money::toCents($amount) <= 0 || Money::toCents($amount) > Money::toCents($inst->outstanding)) {
                throw ValidationException::withMessages(['amount' => 'Amount must be between 0.01 and the outstanding '.Money::format($inst->outstanding).'.']);
            }
            $payment = Payment::create(['instalment_id' => $inst->id, 'rental_id' => $inst->rental_id, 'payer_id' => $inst->rental->tenant_id, 'recorded_by' => $admin->id,
                'reference' => 'MAN-'.strtoupper(Str::random(12)), 'amount' => $amount, 'currency' => $this->settings->currency(), 'method' => 'manual',
                'status' => PaymentStatus::Pending, 'notes' => $reason]);
            $this->settle($inst, $payment, $amount, $paidAt ?? now());
            Audit::log('payment.recorded_manually', $payment, null, ['amount' => $amount], $reason, $admin);
            $this->notifier->notify($inst->rental->tenant, 'payment_confirmed', 'Payment recorded', 'A payment of '.Money::format($amount)." was recorded for {$inst->label}. Receipt {$payment->receipt_number}.");
            return $payment->refresh();
        });
    }

    /** Waive / cancel / reopen an instalment (staff only, reason + audit). */
    public function setInstalmentStatus(Instalment $instalment, User $admin, InstalmentStatus $status, string $reason): Instalment
    {
        if (! ($admin->isSuperadmin() || ($admin->isAdmin() && $admin->can('payments.manage')))) throw new AuthorizationException;
        if (mb_strlen(trim($reason)) < 5) throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        if (! in_array($status, [InstalmentStatus::Waived, InstalmentStatus::Cancelled, InstalmentStatus::Scheduled], true)) throw ValidationException::withMessages(['status' => 'Unsupported status.']);

        return DB::transaction(function () use ($instalment, $admin, $status, $reason) {
            // Re-read under a row lock so a concurrent payment cannot slip in between the check and the update.
            $inst = Instalment::whereKey($instalment->id)->lockForUpdate()->firstOrFail();
            if ($inst->status === InstalmentStatus::Paid) throw ValidationException::withMessages(['status' => 'A paid instalment cannot be changed.']);
            $old = $inst->status->value;
            $inst->update(['status' => $status]);
            Audit::log('instalment.status_changed', $inst, ['status' => $old], ['status' => $status->value], $reason, $admin);
            return $inst;
        });
    }

    private function settle(Instalment $inst, Payment $payment, string $amount, $at): void
    {
        $paid = Money::toCents($inst->paid_amount) + Money::toCents($amount);
        $full = $paid >= Money::toCents($inst->amount);
        $inst->update(['paid_amount' => Money::fromCents($paid), 'status' => $full ? InstalmentStatus::Paid : InstalmentStatus::PartiallyPaid, 'paid_at' => $at]);
        $payment->update(['status' => PaymentStatus::Succeeded, 'paid_at' => $at, 'receipt_number' => sprintf('RCPT-%s-%06d', now()->format('Y'), $payment->id)]);
    }

    /** Reminders N days before the due date (default 7, 3, 1) plus a weekly overdue notice. Idempotent per day offset. */
    public function sendReminders($today = null): int
    {
        $today = \Carbon\Carbon::parse($today ?? today())->startOfDay();
        $days = $this->settings->intList('payment_reminder_days');
        $sent = 0;
        Instalment::with('rental.tenant', 'rental.unit')->whereIn('status', [InstalmentStatus::Scheduled->value, InstalmentStatus::PartiallyPaid->value])->lazyById(500)->each(function ($i) use ($today, $days, &$sent) {
            $delta = (int) $today->diffInDays($i->due_date, false);
            $key = null; $subject = null;
            if (in_array($delta, $days, true)) { $key = $delta; $subject = "Payment due in {$delta} day(s)"; }
            elseif ($delta < 0 && abs($delta) % 7 === 0) { $key = 200 + min(50, intdiv(abs($delta), 7)); $subject = 'Payment overdue'; }
            if ($key === null || $i->last_reminder_days === $key) return;
            $this->notifier->notify($i->rental->tenant, 'payment_reminder', $subject, "{$i->label} of ".Money::format($i->outstanding)." for {$i->rental->unit->full_label} is due on {$i->due_date->format('d M Y')}.", url('/portal'));
            $i->update(['last_reminder_days' => $key, 'reminder_sent_at' => now()]);
            $sent++;
        });
        return $sent;
    }
}
