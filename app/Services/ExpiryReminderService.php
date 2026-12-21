<?php

namespace App\Services;

use App\Enums\RentalStatus;
use App\Models\NotificationLog;
use App\Models\Rental;
use Carbon\Carbon;

/** Tells tenants and landlords 30 / 15 / 7 / 1 days before an agreement expires (days configurable). Idempotent. */
class ExpiryReminderService
{
    public function __construct(private NotificationService $notifier, private SettingsService $settings) {}

    public function send($today = null): int
    {
        $today = Carbon::parse($today ?? today())->startOfDay();
        $days = $this->settings->intList('expiry_reminder_days');
        $sent = 0;
        Rental::with('tenant', 'landlord', 'unit')->where('status', RentalStatus::Active->value)->lazyById(500)->each(function (Rental $r) use ($today, $days, &$sent) {
            $left = $r->daysUntilExpiry($today);
            if (! in_array($left, $days, true)) return;
            $type = "expiry_{$left}d_r{$r->id}";
            if (NotificationLog::where('type', $type)->exists()) return;
            $msg = "Your tenancy of {$r->unit->full_label} ends on {$r->end_date->format('d M Y')} ({$left} day(s) left).";
            $this->notifier->notify($r->tenant, $type, 'Agreement expiring soon', $msg.' You can request a renewal from your portal.', url('/portal'));
            $this->notifier->notify($r->landlord, $type, 'Tenancy expiring soon', "{$r->tenant->name}'s tenancy of {$r->unit->full_label} ends on {$r->end_date->format('d M Y')} ({$left} day(s) left).", url('/portal'));
            $sent++;
        });
        return $sent;
    }
}
