<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

class Audit
{
    /** Record an audit trail entry. $reason is mandatory for admin interventions. */
    public static function log(string $action, ?Model $subject = null, ?array $old = null, ?array $new = null, ?string $reason = null, $user = null): AuditLog
    {
        $req = app()->runningInConsole() ? null : request();

        return AuditLog::create([
            'user_id' => $user?->getKey() ?? auth()->id(),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'old_values' => $old,
            'new_values' => $new,
            'reason' => $reason,
            'ip_address' => $req?->ip(),
            'user_agent' => $req ? substr((string) $req->userAgent(), 0, 255) : null,
        ]);
    }
}
