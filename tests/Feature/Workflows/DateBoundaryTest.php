<?php

namespace Tests\Feature\Workflows;

use App\Enums\RentalStatus;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Models\NotificationLog;
use App\Models\Rental;
use App\Models\User;
use App\Services\ExpiryReminderService;
use App\Services\MidTermRequestService;
use App\Services\RenewalService;
use App\Services\RentalLifecycleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

/** Agreement 1 Jan 2026 → 31 Dec 2026 (both days inclusive). */
class DateBoundaryTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private Rental $rental; private User $tenant; private $unit; private User $landlord;

    protected function setUp(): void
    {
        parent::setUp(); $this->seedBase();
        Carbon::setTestNow('2025-11-01 09:00:00');
        [$this->landlord, , $this->unit] = $this->marketplace();
        $this->tenant = $this->makeUser(Role::Tenant);
        // a registered (Midterm) rental that starts in the future → pending_start
        $this->rental = $this->registerMidterm($this->unit, $this->tenant, null, ['original_start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function at(string $date): Rental
    {
        Carbon::setTestNow(Carbon::parse($date)->setTime(9, 0));
        return app(RentalLifecycleService::class)->sync($this->rental);
    }

    public function test_before_start_the_rental_is_not_active(): void
    {
        $this->assertSame(RentalStatus::PendingStart, $this->rental->status);
        $this->assertSame(RentalStatus::PendingStart, $this->at('2025-12-31')->status);
        $this->assertSame(UnitStatus::Available, $this->unit->refresh()->status);
        $this->assertFalse($this->rental->isWithinTerm(Carbon::parse('2025-12-31')));
    }

    public function test_on_the_start_date_it_becomes_active(): void
    {
        $r = $this->at('2026-01-01');
        $this->assertSame(RentalStatus::Active, $r->status);
        $this->assertSame(UnitStatus::Occupied, $this->unit->refresh()->status);
        $this->assertTrue($r->isWithinTerm(Carbon::parse('2026-01-01')));
    }

    public function test_during_the_agreement_it_stays_active(): void
    {
        $this->at('2026-01-01');
        $this->assertSame(RentalStatus::Active, $this->at('2026-07-01')->status);
    }

    public function test_expiry_date_is_still_inside_the_term_and_the_day_after_is_expired(): void
    {
        $this->at('2026-01-01');
        $r = $this->at('2026-12-31');
        $this->assertSame(RentalStatus::Active, $r->status, 'end date is inclusive');
        $this->assertSame(0, $r->daysUntilExpiry());
        $this->assertTrue($r->isWithinTerm());

        $r = $this->at('2027-01-01');
        $this->assertSame(RentalStatus::Expired, $r->status);
        $this->assertSame(-1, $r->daysUntilExpiry());
        $this->assertFalse($r->isWithinTerm());
        $this->assertSame(UnitStatus::Available, $this->unit->refresh()->status);
    }

    public function test_expiry_reminders_fire_exactly_30_15_7_and_1_days_before_expiry(): void
    {
        $this->at('2026-01-01');
        $svc = app(ExpiryReminderService::class);
        $expected = ['2026-12-01' => 30, '2026-12-16' => 15, '2026-12-24' => 7, '2026-12-30' => 1];
        $fired = [];
        foreach (range(0, 40) as $back) {
            $d = Carbon::parse('2026-12-31')->subDays(40 - $back);
            Carbon::setTestNow($d->copy()->setTime(8, 0));
            if ($svc->send() > 0) $fired[$d->toDateString()] = $this->rental->refresh()->daysUntilExpiry();
        }
        $this->assertSame($expected, $fired);
        $this->assertSame(0, $svc->send(), 'idempotent');
        $this->assertSame(4, NotificationLog::where('user_id', $this->tenant->id)->where('type', 'like', 'expiry_%')->where('channel', 'email')->count());
        $this->assertSame(4, NotificationLog::where('user_id', $this->landlord->id)->where('type', 'like', 'expiry_%')->where('channel', 'email')->count());
    }

    public function test_the_command_wrappers_run(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->at('2026-01-01');
        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->artisan('prms:expiry-reminders')->expectsOutputToContain('Sent 1')->assertSuccessful();
        $this->artisan('prms:sync-rentals')->assertSuccessful();
        $this->artisan('prms:payment-reminders')->assertSuccessful();
        $this->artisan('prms:expire-reservations')->expectsOutputToContain('Expired 0')->assertSuccessful();
    }

    public function test_mid_term_requests_are_allowed_up_to_and_including_the_end_date_but_not_after(): void
    {
        $this->at('2026-01-01');
        $svc = app(MidTermRequestService::class);
        $mk = fn (string $eff) => $svc->submit($this->tenant, $this->rental, ['type' => 'other', 'effective_date' => $eff, 'details' => 'A reasonable request here.', 'payload' => ['terms_text' => 'x']]);

        Carbon::setTestNow('2026-12-31 09:00:00');
        $this->assertNotNull($mk('2026-12-31'), 'on the final day a request is still possible');

        Carbon::setTestNow('2027-01-01 09:00:00');
        try { $mk('2027-01-01'); $this->fail(); } catch (ValidationException $e) { $this->assertArrayHasKey('rental', $e->errors()); }
    }

    public function test_requests_before_the_agreement_starts_are_refused(): void
    {
        $svc = app(MidTermRequestService::class);
        $this->expectException(ValidationException::class);
        $svc->submit($this->tenant, $this->rental, ['type' => 'other', 'effective_date' => '2026-02-01', 'details' => 'A reasonable request here.', 'payload' => ['terms_text' => 'x']]);
    }

    public function test_renewal_window_boundaries(): void
    {
        $this->at('2026-01-01');
        $svc = app(RenewalService::class);
        $payload = ['proposed_start_date' => '2027-01-01', 'duration_months' => 12, 'proposed_annual_rent' => '120000', 'proposed_security_deposit' => '6000', 'proposed_instalment_count' => 2];

        Carbon::setTestNow(Carbon::parse('2026-12-31')->subDays(121)->setTime(9, 0));
        try { $svc->submit($this->tenant, $this->rental->refresh(), $payload); $this->fail('121 days before expiry is outside the window'); } catch (ValidationException) { $this->addToAssertionCount(1); }

        Carbon::setTestNow(Carbon::parse('2026-12-31')->subDays(120)->setTime(9, 0));
        $this->assertNotNull($svc->submit($this->tenant, $this->rental->refresh(), $payload), '120 days before expiry is inside the window');
    }

    public function test_renewal_is_refused_after_expiry(): void
    {
        $this->at('2026-01-01');
        $this->at('2027-01-01');
        $this->expectException(ValidationException::class);
        app(RenewalService::class)->submit($this->tenant, $this->rental->refresh(), ['proposed_start_date' => '2027-01-02', 'duration_months' => 12, 'proposed_annual_rent' => '1', 'proposed_security_deposit' => '0', 'proposed_instalment_count' => 1]);
    }
}
