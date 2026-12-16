<?php

namespace App\Models\Concerns;

use App\Support\Audit;

/** Writes created / updated / deleted entries to the audit log (this also provides property & record history). */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn ($m) => Audit::log(static::auditName().'.created', $m, null, $m->auditable($m->getAttributes())));
        static::updated(function ($m) {
            $changes = $m->getChanges();
            unset($changes['updated_at']);
            if (! $changes) return;
            $old = array_intersect_key($m->getOriginal(), $changes);
            Audit::log(static::auditName().'.updated', $m, $m->auditable($old), $m->auditable($changes));
        });
        static::deleted(fn ($m) => Audit::log(static::auditName().'.deleted', $m, $m->auditable($m->getAttributes())));
    }

    protected static function auditName(): string
    {
        return \Illuminate\Support\Str::snake(class_basename(static::class));
    }

    protected function auditable(array $values): array
    {
        return array_diff_key($values, array_flip(array_merge(['password', 'remember_token', 'body'], $this->getHidden())));
    }

    public function auditLogs()
    {
        return $this->morphMany(\App\Models\AuditLog::class, 'subject')->latest('id');
    }
}
