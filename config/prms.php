<?php

return [
    // Notification bell in the top bar. Hidden for now; set PRMS_SHOW_NOTIFICATIONS=true to show it again.
    // (E-mails/SMS and the in-app inbox records are still created; the inbox page still opens at /portal/notifications.)
    'show_notifications' => (bool) env('PRMS_SHOW_NOTIFICATIONS', false),

    // SMS (mobile codes + SMS notifications). Switched OFF for now: e-mail only. The SMS code is kept; set PRMS_SMS_ENABLED=true to turn it on again.
    // A phone number can still be stored on a profile as an optional contact detail.
    'sms_enabled' => (bool) env('PRMS_SMS_ENABLED', false),

    'currency' => env('DEFAULT_CURRENCY', 'AED'),
    'company_name' => env('APP_NAME', 'Property Rental Management System'),

    // Defaults for values that can be overridden at runtime from the Settings page (Superadmin).
    'defaults' => [
        'currency' => env('DEFAULT_CURRENCY', 'AED'),
        'approval_otp_required' => (bool) env('PRMS_APPROVAL_OTP', false), // approvers are already signed in with a one-time code
        'otp_ttl_minutes' => 10,
        'otp_max_attempts' => 5,
        'otp_resend_cooldown_seconds' => 0,   // 0 = no wait between codes (the hourly cap still applies)
        'otp_max_sends_per_hour' => 5,
        'approval_expiry_days' => 7,
        'reservation_hours' => 48,
        'payment_reminder_days' => '7,3,1',
        'expiry_reminder_days' => '30,15,7,1',
        'max_instalments' => 12,
        'renewal_window_days' => 120,
        'max_duration_months' => 36,
        'default_notification_channel' => 'email',
        'dummy_payment_failure_rate_note' => 'Dummy payments never move real money.',
    ],

    'permissions' => [
        'users.manage', 'admins.manage', 'landlords.manage', 'tenants.manage', 'landlords.verify',
        'properties.manage', 'properties.verify', 'buildings.manage', 'units.manage',
        'rentals.view', 'rentals.midterm', 'rentals.manage', 'applications.manage', 'renewals.manage', 'midterm-requests.manage',
        'agreements.manage', 'payments.manage', 'reports.view', 'audit.view', 'settings.manage', 'permissions.manage', 'approvals.intervene',
    ],

    // Permissions granted to the Admin role by default (Superadmin can change these).
    'admin_permissions' => [
        'landlords.manage', 'tenants.manage', 'landlords.verify', 'properties.manage', 'properties.verify', 'buildings.manage', 'units.manage',
        'rentals.view', 'rentals.midterm', 'rentals.manage', 'applications.manage', 'renewals.manage', 'midterm-requests.manage',
        'agreements.manage', 'payments.manage', 'reports.view', 'approvals.intervene',
    ],
];
