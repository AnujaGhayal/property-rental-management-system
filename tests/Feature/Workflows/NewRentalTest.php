<?php

namespace Tests\Feature\Workflows;

use App\Enums\ApplicationStatus;
use App\Enums\ApprovalStatus;
use App\Enums\PropertyStatus;
use App\Enums\RentalStatus;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Models\Agreement;
use App\Models\ApprovalRequest;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\RentalApplicationService;
use App\Services\RentalLifecycleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class NewRentalTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private User $landlord; private $unit; private User $tenant;

    protected function setUp(): void
    {
        parent::setUp(); $this->seedBase(); Carbon::setTestNow('2026-06-15 10:00:00');
        [$this->landlord, , $this->unit] = $this->marketplace();
        $this->tenant = $this->makeUser(Role::Tenant);
    }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function data(array $o = []): array
    {
        return $o + ['desired_start_date' => today()->addWeeks(2)->toDateString(), 'duration_months' => 12, 'instalment_count' => 4, 'occupants_count' => 2, 'monthly_income' => 30000, 'message' => 'Hello'];
    }
    private function apply(?User $t = null, array $o = []): RentalApplication { return app(RentalApplicationService::class)->submit($t ?? $this->tenant, $this->unit, $this->data($o)); }

    public function test_tenant_submits_an_application_and_the_landlord_is_asked(): void
    {
        $app = $this->apply();
        $this->assertSame(ApplicationStatus::Submitted, $app->status);
        $this->assertSame($this->landlord->id, $app->landlord_id);
        $this->assertSame(UnitStatus::Reserved, $this->unit->refresh()->status);
        $this->assertNotNull($app->reservation_expires_at);
        $a = $this->pendingApproval($app, $this->landlord);
        $this->assertSame('new_rental', $a->type->value);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->landlord->id, 'type' => 'approval_request', 'channel' => 'email', 'status' => 'sent']);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->tenant->id, 'type' => 'application_submitted']);
    }

    public function test_application_validation(): void
    {
        $bad = [
            'start in the past' => [['desired_start_date' => today()->subDay()->toDateString()], 'desired_start_date'],
            'duration 0' => [['duration_months' => 0], 'duration_months'],
            'duration 99' => [['duration_months' => 99], 'duration_months'],
            '0 instalments' => [['instalment_count' => 0], 'instalment_count'],
            '13 instalments' => [['instalment_count' => 13], 'instalment_count'],
            'more instalments than months' => [['duration_months' => 3, 'instalment_count' => 4], 'instalment_count'],
            'zero occupants' => [['occupants_count' => 0], 'occupants_count'],
        ];
        foreach ($bad as $n => [$o, $f]) {
            try { $this->apply(null, $o); $this->fail($n); } catch (ValidationException $e) { $this->assertArrayHasKey($f, $e->errors(), $n); }
        }
        $this->assertSame(0, RentalApplication::count());
        $this->assertSame(UnitStatus::Available, $this->unit->refresh()->status);
    }

    public function test_only_tenants_may_apply_and_only_for_verified_available_units(): void
    {
        foreach ([$this->landlord, $this->makeUser(Role::Admin)] as $u) {
            try { $this->apply($u); $this->fail('non-tenant applied'); } catch (ValidationException $e) { $this->assertArrayHasKey('tenant', $e->errors()); }
        }
        $this->unit->property->update(['status' => PropertyStatus::PendingVerification]);
        try { $this->apply(); $this->fail('unverified property'); } catch (ValidationException $e) { $this->assertArrayHasKey('unit', $e->errors()); }
        $this->unit->property->update(['status' => PropertyStatus::Verified]);
        $this->unit->update(['status' => UnitStatus::Unavailable]);
        try { $this->apply(); $this->fail('unavailable unit'); } catch (ValidationException $e) { $this->assertArrayHasKey('unit', $e->errors()); }
    }

    public function test_competing_application_for_a_reserved_unit_is_refused(): void
    {
        $this->apply();
        $other = $this->makeUser(Role::Tenant);
        try { $this->apply($other); $this->fail('double reservation'); }
        catch (ValidationException $e) { $this->assertStringContainsString('no longer available', $e->errors()['unit'][0]); }
        $this->assertSame(1, RentalApplication::count());
    }

    public function test_stale_unit_instance_cannot_bypass_the_reservation(): void
    {
        $stale = $this->unit->fresh(); // still says "available"
        $this->apply();
        $other = $this->makeUser(Role::Tenant);
        $this->expectException(ValidationException::class);
        app(RentalApplicationService::class)->submit($other, $stale, $this->data()); // service re-reads under lock
    }

    public function test_same_tenant_cannot_apply_twice(): void
    {
        $app = $this->apply();
        \App\Models\Unit::whereKey($this->unit->id)->update(['status' => 'available']); // even if the status flag were reset
        try { $this->apply(); $this->fail(); } catch (ValidationException $e) { $this->assertStringContainsString('already have an open application', $e->errors()['unit'][0]); }
    }

    public function test_acceptance_creates_rental_schedule_and_agreement_awaiting_both_signatures(): void
    {
        $app = $this->apply();
        $this->decide($this->pendingApproval($app, $this->landlord), 'approved', 'Welcome');
        $app->refresh();
        $this->assertSame(ApplicationStatus::Accepted, $app->status);
        $rental = $app->rental;
        $this->assertSame('New Rental', $rental->type->value);
        $this->assertSame(RentalStatus::PendingAgreement, $rental->status);
        $this->assertSame(4, $rental->instalments()->count());
        $this->assertSame('30000.00', $rental->instalments->first()->amount);
        $agreement = $rental->agreements()->first();
        $this->assertSame('pending_signatures', $agreement->status->value);
        $this->assertSame(2, ApprovalRequest::where('type', 'agreement_signing')->where('status', 'pending')->count());
        $this->assertSame(UnitStatus::Reserved, $this->unit->refresh()->status);
    }

    public function test_acceptance_is_refused_when_the_unit_was_rented_for_that_period_meanwhile(): void
    {
        $app = $this->apply();
        $start = $app->desired_start_date->copy();
        \App\Models\Rental::create(['type' => \App\Enums\RentalType::NewRental, 'unit_id' => $this->unit->id, 'property_id' => $this->unit->property_id,
            'landlord_id' => $this->landlord->id, 'tenant_id' => $this->makeUser(Role::Tenant)->id, 'status' => \App\Enums\RentalStatus::Active,
            'original_start_date' => $start, 'start_date' => $start, 'end_date' => $start->copy()->addYear()->subDay(), 'duration_months' => 12,
            'annual_rent' => $this->unit->annual_rent, 'security_deposit' => 0, 'instalment_count' => 1]);   // e.g. registered concurrently by staff

        try { $this->decide($this->pendingApproval($app, $this->landlord), 'approved'); $this->fail('overlapping rental accepted'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('decision', $e->errors()); }
        $this->assertSame(1, \App\Models\Rental::where('unit_id', $this->unit->id)->count());
        $this->assertNull($app->refresh()->rental_id);
    }

    public function test_signatures_then_start_date_and_deposit_activate_the_rental(): void
    {
        $app = $this->apply();
        $this->decide($this->pendingApproval($app, $this->landlord), 'approved');
        $rental = $app->refresh()->rental;
        $agreement = $rental->agreements()->first();

        $this->signAs($agreement, $this->tenant);
        $this->assertSame('pending_signatures', $agreement->refresh()->status->value);
        $this->assertTrue($agreement->isLocked(), 'first signature locks the document');
        $this->signAs($agreement, $this->landlord);
        $this->assertSame('signed', $agreement->refresh()->status->value);
        $this->assertSame(RentalStatus::PendingStart, $rental->refresh()->status);

        $svc = app(RentalLifecycleService::class);
        Carbon::setTestNow($rental->start_date->copy()->addDay());
        $svc->sync($rental);
        $this->assertSame(RentalStatus::PendingStart, $rental->refresh()->status, 'deposit is a required condition');
        $svc->markDepositReceived($rental, $this->makeUser(Role::Admin));
        $this->assertSame(RentalStatus::Active, $rental->refresh()->status);
        $this->assertSame(UnitStatus::Occupied, $this->unit->refresh()->status);
    }

    public function test_deposit_alone_does_not_activate_before_the_start_date(): void
    {
        $app = $this->apply();
        $this->decide($this->pendingApproval($app, $this->landlord), 'approved');
        $rental = $app->refresh()->rental;
        $ag = $rental->agreements()->first();
        $this->signAs($ag, $this->tenant); $this->signAs($ag, $this->landlord);
        app(RentalLifecycleService::class)->markDepositReceived($rental, $this->makeUser(Role::Admin));
        $this->assertSame(RentalStatus::PendingStart, $rental->refresh()->status);
    }

    public function test_rejection_releases_the_unit_and_notifies_the_tenant(): void
    {
        $app = $this->apply();
        $this->decide($this->pendingApproval($app, $this->landlord), 'rejected', 'Not a fit for this unit');
        $this->assertSame(ApplicationStatus::Rejected, $app->refresh()->status);
        $this->assertSame(UnitStatus::Available, $this->unit->refresh()->status);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->tenant->id, 'type' => 'application_rejected']);
        $this->apply($this->makeUser(Role::Tenant)); // someone else can now apply
        $this->assertSame(UnitStatus::Reserved, $this->unit->refresh()->status);
    }

    public function test_request_for_information_round_trip(): void
    {
        $app = $this->apply();
        $this->decide($this->pendingApproval($app, $this->landlord), 'info_requested', 'Please share your salary certificate');
        $app->refresh();
        $this->assertSame(ApplicationStatus::InfoRequested, $app->status);
        $this->assertSame('Please share your salary certificate', $app->info_request);
        $this->assertSame(UnitStatus::Reserved, $this->unit->refresh()->status, 'unit stays held while information is pending');

        $other = $this->makeUser(Role::Tenant);
        try { app(RentalApplicationService::class)->respond($app, $other, 'I am not the applicant'); $this->fail(); } catch (\Illuminate\Auth\Access\AuthorizationException) { $this->addToAssertionCount(1); }
        try { app(RentalApplicationService::class)->respond($app, $this->tenant, 'x'); $this->fail(); } catch (ValidationException) { $this->addToAssertionCount(1); }
        app(RentalApplicationService::class)->respond($app, $this->tenant, 'Salary certificate attached, thanks');
        $this->assertSame(ApplicationStatus::Submitted, $app->refresh()->status);
        $this->decide($this->pendingApproval($app, $this->landlord), 'approved');
        $this->assertSame(ApplicationStatus::Accepted, $app->refresh()->status);
    }

    public function test_reservation_expires_and_releases_the_unit(): void
    {
        $app = $this->apply();
        Carbon::setTestNow(now()->addHours(47));
        $this->assertSame(0, app(RentalApplicationService::class)->expireReservations());
        Carbon::setTestNow(now()->addHours(2));
        $this->assertSame(1, app(RentalApplicationService::class)->expireReservations());
        $this->assertSame(ApplicationStatus::Expired, $app->refresh()->status);
        $this->assertSame(UnitStatus::Available, $this->unit->refresh()->status);
        $this->assertSame(0, ApprovalRequest::where('status', 'pending')->count(), 'pending approvals are cancelled');
    }

    public function test_accepted_but_unsigned_application_eventually_expires_and_cancels_the_draft_rental(): void
    {
        $app = $this->apply();
        $this->decide($this->pendingApproval($app, $this->landlord), 'approved');
        Carbon::setTestNow(now()->addDays(8));
        app(RentalApplicationService::class)->expireReservations();
        $this->assertSame(RentalStatus::Cancelled, $app->refresh()->rental->status);
        $this->assertSame(UnitStatus::Available, $this->unit->refresh()->status);
        $this->assertSame('void', Agreement::first()->status->value);
    }

    public function test_tenant_can_withdraw_only_their_own_application(): void
    {
        $app = $this->apply();
        try { app(RentalApplicationService::class)->withdraw($app, $this->makeUser(Role::Tenant)); $this->fail(); } catch (\Illuminate\Auth\Access\AuthorizationException) { $this->addToAssertionCount(1); }
        app(RentalApplicationService::class)->withdraw($app, $this->tenant);
        $this->assertSame(ApplicationStatus::Withdrawn, $app->refresh()->status);
        $this->assertSame(UnitStatus::Available, $this->unit->refresh()->status);
    }

    public function test_overlap_with_an_existing_rental_blocks_the_application(): void
    {
        $this->registerMidterm($this->unit, $this->makeUser(Role::Tenant), null, ['original_start_date' => today()->subMonth()->toDateString(), 'end_date' => today()->addMonths(11)->subDay()->toDateString()]);
        \App\Models\Unit::whereKey($this->unit->id)->update(['status' => 'available']); // even if the flag were wrong, dates still protect
        $this->expectException(ValidationException::class);
        $this->apply();
    }

    public function test_application_can_choose_monthly_payments_for_any_duration(): void
    {
        $a = $this->apply(null, ['duration_months' => 18, 'payment_plan' => 'monthly', 'instalment_count' => 1]);
        $this->assertSame(18, $a->instalment_count);
        $this->assertSame('Monthly (18 payments)', \App\Services\InstalmentCalculator::planLabel($a->instalment_count, $a->duration_months));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->apply($this->makeUser(Role::Tenant), ['duration_months' => 18, 'instalment_count' => 13]);   // a fixed plan stays 1–12
    }
}
