<?php

namespace App\Providers;

use App\Services\ApprovalService;
use App\Services\InstalmentCalculator;
use App\Services\SettingsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SettingsService::class);
    }

    public function boot(): void
    {
        // Superadmin has full access — except "decide": nobody may decide an approval on behalf of the approver without a reason (service-enforced).
        \Filament\Resources\Pages\CreateRecord::disableCreateAnother(); // one "Create" button only

        Gate::before(function ($user, $ability, $args = []) {
            if (! $user->isSuperadmin() || $ability === 'decide') return null;
            // even the Superadmin cannot delete their own account
            if (in_array($ability, ['delete', 'forceDelete'], true) && ($args[0] ?? null) instanceof \App\Models\User && $args[0]->is($user)) return false;
            return true;
        });

        RateLimiter::for('otp-send', fn (Request $r) => [
            Limit::perMinute(10)->by($r->ip()),
            Limit::perHour(30)->by($r->ip().'|'.mb_strtolower((string) ($r->input('identifier') ?? $r->input('email') ?? $r->input('phone')))),
        ]);
        RateLimiter::for('otp-verify', fn (Request $r) => Limit::perMinute(10)->by($r->ip().'|'.($r->user()?->id ?? 'guest')));
    }
}
