<?php

namespace App\Services;

use App\Exceptions\OtpException;
use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * OTP lifecycle: hashed storage, expiry, single use, attempt limits, resend cooldown and hourly send limits.
 */
class OtpService
{
    public function __construct(private NotificationService $notifier, private SettingsService $settings) {}

    public static function channelOf(string $identifier): string
    {
        return str_contains($identifier, '@') ? 'email' : 'sms';
    }

    /** Lower-case emails, E.164-style phones (+971501234567). */
    public static function normalise(string $identifier): string
    {
        $identifier = trim($identifier);
        if (str_contains($identifier, '@')) return mb_strtolower($identifier);
        $p = preg_replace('/[^\d+]/', '', $identifier);
        if (str_starts_with($p, '00')) $p = '+'.substr($p, 2);
        return $p;
    }

    public static function isValidPhone(string $p): bool { return (bool) preg_match('/^\+[1-9]\d{7,14}$/', $p); }

    public function issue(string $identifier, string $purpose, ?User $user = null, ?int $approvalId = null): OtpCode
    {
        $identifier = self::normalise($identifier);
        $channel = self::channelOf($identifier);

        $last = OtpCode::where('identifier', $identifier)->where('purpose', $purpose)->latest('id')->first();
        $cooldown = $this->settings->int('otp_resend_cooldown_seconds');
        if ($last?->last_sent_at && $last->last_sent_at->gt(now()->subSeconds($cooldown))) {
            $wait = (int) ceil(now()->diffInSeconds($last->last_sent_at->copy()->addSeconds($cooldown), false));
            throw new OtpException("Please wait {$wait} seconds before requesting another code.", 'cooldown', max(1, $wait));
        }
        $sentLastHour = OtpCode::where('identifier', $identifier)->where('created_at', '>=', now()->subHour())->count();
        if ($sentLastHour >= $this->settings->int('otp_max_sends_per_hour')) {
            throw new OtpException('Too many codes requested. Please try again later.', 'rate_limited', 3600);
        }

        // invalidate any earlier code still alive
        OtpCode::where('identifier', $identifier)->where('purpose', $purpose)->whereNull('consumed_at')->update(['consumed_at' => now()]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otp = OtpCode::create([
            'user_id' => $user?->id, 'identifier' => $identifier, 'channel' => $channel, 'purpose' => $purpose,
            'code_hash' => Hash::make($code), 'max_attempts' => $this->settings->int('otp_max_attempts'),
            'expires_at' => now()->addMinutes($this->settings->int('otp_ttl_minutes')), 'last_sent_at' => now(),
            'send_count' => $sentLastHour + 1, 'approval_id' => $approvalId, 'ip_address' => app()->runningInConsole() ? null : request()->ip(),
        ]);

        $this->notifier->sendOtp($channel, $identifier, $code, $purpose, $user);
        return $otp;
    }

    /** Verify and consume. Throws OtpException with a user-safe message on any failure. */
    public function verify(string $identifier, string $purpose, string $code, ?int $approvalId = null): OtpCode
    {
        $identifier = self::normalise($identifier);
        $code = preg_replace('/\D/', '', $code);

        $otp = OtpCode::where('identifier', $identifier)->where('purpose', $purpose)
            ->when($approvalId, fn ($q) => $q->where('approval_id', $approvalId))
            ->whereNull('consumed_at')->latest('id')->first();

        if (! $otp) throw new OtpException('No active verification code. Please request a new one.', 'missing');
        if ($otp->expires_at->isPast()) throw new OtpException('This code has expired. Please request a new one.', 'expired');
        if ($otp->attempts >= $otp->max_attempts) throw new OtpException('Too many incorrect attempts. Please request a new code.', 'locked');

        $otp->increment('attempts');
        if (strlen($code) !== 6 || ! Hash::check($code, $otp->code_hash)) {
            $left = $otp->max_attempts - $otp->attempts;
            throw new OtpException($left > 0 ? "Incorrect code. {$left} attempt(s) left." : 'Too many incorrect attempts. Please request a new code.', $left > 0 ? 'invalid' : 'locked');
        }

        // single use — atomic consume guards against concurrent replays
        $consumed = OtpCode::whereKey($otp->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
        if (! $consumed) throw new OtpException('This code has already been used.', 'used');
        return $otp->refresh();
    }
}
