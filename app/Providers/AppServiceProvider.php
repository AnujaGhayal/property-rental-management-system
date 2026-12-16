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
        Gate::before(fn ($user, $ability) => $user->isSuperadmin() && $ability !== 'decide' ? true : null);

        RateLimiter::for('otp-send', fn (Request $r) => [
            Limit::perMinute(10)->by($r->ip()),
            Limit::perHour(30)->by($r->ip().'|'.mb_strtolower((string) ($r->input('identifier') ?? $r->input('email') ?? $r->input('phone')))),
        ]);
        RateLimiter::for('otp-verify', fn (Request $r) => Limit::perMinute(10)->by($r->ip().'|'.($r->user()?->id ?? $r->session()->getId())));
    }
}
