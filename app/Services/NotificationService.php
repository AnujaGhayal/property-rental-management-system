<?php

namespace App\Services;

use App\Mail\NotificationMail;
use App\Mail\OtpMail;
use App\Models\ApprovalRequest;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\Sms\SmsManager;
use Illuminate\Support\Facades\Mail;

class NotificationService
{
    public function __construct(private SmsManager $sms, private SettingsService $settings) {}

    /**
     * Notify a user over their preferred channel(s) plus the in-app inbox. Every delivery is logged with its status.
     * @return NotificationLog[]
     */
    public function notify(User $user, string $type, string $subject, string $body, ?string $url = null, ?ApprovalRequest $approval = null, ?string $actionLabel = null): array
    {
        $logs = [];
        $logs[] = NotificationLog::create([
            'user_id' => $user->id, 'approval_id' => $approval?->id, 'type' => $type, 'channel' => 'in_app',
            'subject' => $subject, 'body' => $body, 'url' => $url, 'status' => 'sent', 'sent_at' => now(),
        ]);

        foreach ($this->channelsFor($user) as $channel) {
            $logs[] = $this->deliver($user, $channel, $type, $subject, $body, $url, $approval, $actionLabel);
        }
        return $logs;
    }

    /** Resolve channels from the preference, falling back to whatever verified contact exists. */
    public function channelsFor(User $user): array
    {
        $pref = $user->notification_preference ?: $this->settings->get('default_notification_channel', 'email');
        $wanted = match ($pref) { 'sms' => ['sms'], 'both' => ['email', 'sms'], default => ['email'] };
        $channels = array_values(array_filter($wanted, fn ($c) => $user->routeFor($c)));
        if (! $channels) {
            foreach (['email', 'sms'] as $c) if ($user->routeFor($c)) { $channels = [$c]; break; }
        }
        return $channels;
    }

    public function deliver(User $user, string $channel, string $type, string $subject, string $body, ?string $url, ?ApprovalRequest $approval = null, ?string $actionLabel = null): NotificationLog
    {
        $dest = $user->routeFor($channel);
        $log = NotificationLog::create([
            'user_id' => $user->id, 'approval_id' => $approval?->id, 'type' => $type, 'channel' => $channel, 'destination' => $dest,
            'subject' => $subject, 'body' => $body, 'url' => $url, 'status' => 'queued',
        ]);
        return $this->send($log, $actionLabel);
    }

    /** Send (or re-send) a queued/failed log entry. */
    public function send(NotificationLog $log, ?string $actionLabel = null): NotificationLog
    {
        try {
            if ($log->channel === 'email') {
                Mail::to($log->destination)->send(new NotificationMail($log->subject, $log->body, $log->url, $actionLabel ?? 'Review & respond'));
                $result = ['ok' => true];
            } else {
                $text = $log->subject.': '.$log->body.($log->url ? ' '.$log->url : '');
                $result = $this->sms->send($log->destination, mb_substr($text, 0, 480));
            }
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }
        $log->update($result['ok']
            ? ['status' => 'sent', 'sent_at' => now(), 'error' => null]
            : ['status' => 'failed', 'error' => substr($result['error'] ?? 'unknown', 0, 500)]);
        return $log;
    }

    /** Deliver an OTP. The code itself is never stored in notification logs. */
    public function sendOtp(string $channel, string $destination, string $code, string $purpose, ?User $user = null): NotificationLog
    {
        $ttl = $this->settings->int('otp_ttl_minutes');
        $log = NotificationLog::create([
            'user_id' => $user?->id, 'type' => 'otp', 'channel' => $channel, 'destination' => $destination,
            'subject' => 'Verification code', 'body' => "[redacted] {$purpose} code sent", 'status' => 'queued',
        ]);
        try {
            if ($channel === 'email') {
                Mail::to($destination)->send(new OtpMail($code, $purpose, $ttl));
                $result = ['ok' => true];
            } else {
                $result = $this->sms->send($destination, config('app.name')." verification code: {$code}. Valid for {$ttl} min. Do not share it.");
            }
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }
        $log->update($result['ok'] ? ['status' => 'sent', 'sent_at' => now()] : ['status' => 'failed', 'error' => substr($result['error'] ?? 'unknown', 0, 500)]);
        return $log;
    }
}
