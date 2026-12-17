<?php

namespace Tests\Feature\Workflows;

use App\Enums\InstalmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\RentalStatus;
use App\Enums\RentalType;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Models\Agreement;
use App\Models\Rental;
use App\Services\RentalService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class MidtermRegistrationTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    protected function setUp(): void { parent::setUp(); $this->seedBase(); Carbon::setTestNow('2026-06-15 10:00:00'); }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    public function test_registers_an_existing_rental_with_the_exact_name_Midterm(): void
    {
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $r = $this->registerMidterm($unit, $tenant);

        $this->assertSame('Midterm', $r->type->value);
        $this->assertDatabaseHas('rentals', ['id' => $r->id, 'type' => 'Midterm']);
        $this->assertSame($landlord->id, $r->landlord_id, 'landlord is derived from the unit owner');
        $this->assertSame($unit->property_id, $r->property_id);
        $this->assertSame(RentalStatus::Active, $r->status);
        $this->assertSame(UnitStatus::Occupied, $unit->refresh()->status);
        $this->assertSame(12, $r->duration_months);
        $this->assertSame(4, $r->instalments()->count());
        $this->assertSame($r->start_date->toDateString(), $r->original_start_date->toDateString());
    }

    public function test_uses_the_actual_schedule_and_imports_payment_history(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $start = today()->subMonths(3);
        $r = $this->registerMidterm($unit, $tenant, null, ['instalment_count' => null, 'schedule' => [
            ['due_date' => $start->toDateString(), 'amount' => '70000.00', 'paid_amount' => '70000.00', 'paid_at' => $start->toDateString()],
            ['due_date' => $start->copy()->addMonths(6)->toDateString(), 'amount' => '30000.00', 'paid_amount' => '10000.00', 'paid_at' => today()->subDay()->toDateString()],
            ['due_date' => $start->copy()->addMonths(9)->toDateString(), 'amount' => '20000.00'],
        ]]);

        $this->assertSame(3, $r->instalments()->count());
        $this->assertEquals([70000, 30000, 20000], $r->instalments->map(fn ($i) => (float) $i->amount)->all(), 'unequal amounts are kept — no blind division');
        $this->assertSame([InstalmentStatus::Paid, InstalmentStatus::PartiallyPaid, InstalmentStatus::Scheduled], $r->instalments->map->status->all());
        $this->assertSame(2, $r->payments()->count());
        $this->assertSame([PaymentStatus::Succeeded], $r->payments->pluck('status')->unique()->all());

        $s = app(RentalService::class)->summary($r);
        $this->assertSame('80000.00', $s['amount_paid']);
        $this->assertSame('40000.00', $s['outstanding_balance']);
        $this->assertSame(today()->subDay()->toDateString(), $s['last_payment_date']);
        $this->assertSame('20000.00', $s['next_instalment_amount'], 'the part-paid instalment still owes 20,000');
        $this->assertSame(1, $s['instalments_paid']);
    }

    public function test_summary_derives_elapsed_remaining_and_upcoming_from_dates(): void
    {
        [, , $unit] = $this->marketplace();
        $r = $this->registerMidterm($unit, $this->makeUser(Role::Tenant));
        $s = app(RentalService::class)->summary($r);
        $this->assertSame(365, $s['total_days']);
        $this->assertSame($s['total_days'], $s['elapsed_days'] + $s['remaining_days']);
        $this->assertGreaterThan(0, $s['elapsed_days']);
        $this->assertSame('120000.00', $s['contract_total']);
        $this->assertSame('120000.00', $s['outstanding_balance']);
        $this->assertSame(4, $s['instalments_total']);
    }

    public function test_agreement_record_is_created_locked_and_flagged_when_the_document_is_missing(): void
    {
        [, , $unit] = $this->marketplace();
        $r = $this->registerMidterm($unit, $this->makeUser(Role::Tenant));
        $this->assertTrue($r->agreement_document_missing);
        $a = $r->agreements()->first();
        $this->assertTrue($a->isLocked());
        $this->assertSame('offline_before_system', $a->terms['signature_source']);
        $this->expectException(\DomainException::class);
        $a->update(['title' => 'tampered']);
    }

    public function test_uploaded_agreement_document_clears_the_missing_flag(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('agreement/old.pdf', '%PDF-1.4 test');
        [, , $unit] = $this->marketplace();
        $r = $this->registerMidterm($unit, $this->makeUser(Role::Tenant), null, ['agreement_documents' => ['agreement/old.pdf']]);
        $this->assertFalse($r->agreement_document_missing);
        $this->assertSame(1, $r->agreements()->first()->attachments()->count());
    }

    public function test_future_start_becomes_pending_start_and_expired_history_does_not_occupy_the_unit(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $past = $this->registerMidterm($unit, $tenant, null, ['original_start_date' => '2024-01-01', 'end_date' => '2024-12-31']);
        $this->assertSame(RentalStatus::Expired, $past->status);
        $this->assertSame(UnitStatus::Available, $unit->refresh()->status);

        [, , $unit2] = $this->marketplace();
        $future = $this->registerMidterm($unit2, $tenant, null, ['original_start_date' => '2026-09-01', 'end_date' => '2027-08-31']);
        $this->assertSame(RentalStatus::PendingStart, $future->status);
    }

    public function test_validates_dates_amounts_schedule_and_parties(): void
    {
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $svc = app(RentalService::class);
        $admin = $this->makeUser(Role::Admin);
        $cases = [
            'end before start' => [['original_start_date' => '2026-05-01', 'end_date' => '2026-04-30'], 'end_date'],
            'not whole months' => [['original_start_date' => '2026-01-01', 'end_date' => '2026-12-15'], 'end_date'],
            'over 36 months' => [['original_start_date' => '2020-01-01', 'end_date' => '2024-12-31'], 'end_date'],
            'zero rent' => [['annual_rent' => '0'], 'annual_rent'],
            'negative deposit' => [['security_deposit' => '-5'], 'security_deposit'],
            'tenant is a landlord' => [['tenant_id' => $landlord->id], 'tenant_id'],
            'unknown unit' => [['unit_id' => 999999], 'unit_id'],
            '13 instalments' => [['instalment_count' => 13], 'instalment_count'],
            'schedule total mismatch' => [['instalment_count' => null, 'schedule' => [['due_date' => today()->subMonth()->toDateString(), 'amount' => '1000']]], 'schedule'],
            'paid more than due' => [['instalment_count' => null, 'schedule' => [['due_date' => today()->subMonth()->toDateString(), 'amount' => '120000', 'paid_amount' => '130000', 'paid_at' => today()->toDateString()]]], 'schedule'],
        ];
        foreach ($cases as $name => [$over, $field]) {
            try {
                $svc->registerMidterm($admin, $this->midtermData($unit, $tenant, $over));
                $this->fail("expected validation failure: $name");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors(), $name);
            }
        }
        $this->assertSame(0, Rental::count(), 'nothing is persisted when validation fails');
    }

    public function test_overlapping_rentals_are_prevented(): void
    {
        [, , $unit] = $this->marketplace();
        $t1 = $this->makeUser(Role::Tenant); $t2 = $this->makeUser(Role::Tenant);
        $this->registerMidterm($unit, $t1);
        foreach ([$t1, $t2] as $t) {
            try { $this->registerMidterm($unit, $t, null, ['original_start_date' => today()->subMonth()->toDateString(), 'end_date' => today()->addMonths(11)->subDay()->toDateString()]); $this->fail('overlap not detected'); }
            catch (ValidationException $e) { $this->assertArrayHasKey('unit_id', $e->errors()); }
        }
        $this->assertSame(1, Rental::count());
    }

    public function test_exact_duplicate_is_reported_as_a_duplicate(): void
    {
        [, , $unit] = $this->marketplace();
        $t = $this->makeUser(Role::Tenant);
        $this->registerMidterm($unit, $t);
        try { $this->registerMidterm($unit, $t); $this->fail(); }
        catch (ValidationException $e) { $this->assertStringContainsString('already registered', $e->errors()['unit_id'][0]); }
    }

    public function test_back_to_back_periods_are_allowed_and_history_is_preserved(): void
    {
        [, , $unit] = $this->marketplace();
        $t = $this->makeUser(Role::Tenant);
        $first = $this->registerMidterm($unit, $t, null, ['original_start_date' => '2025-01-01', 'end_date' => '2025-12-31']);
        $second = $this->registerMidterm($unit, $t, null, ['original_start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $this->assertSame(2, Rental::count());
        $this->assertSame('2025-12-31', $first->refresh()->end_date->toDateString(), 'earlier record untouched');
        $this->assertSame(RentalStatus::Active, $second->status);
    }

    public function test_terminated_rental_frees_the_dates_after_the_termination_date(): void
    {
        [, , $unit] = $this->marketplace();
        $t = $this->makeUser(Role::Tenant);
        $r = $this->registerMidterm($unit, $t);
        app(\App\Services\RentalLifecycleService::class)->terminate($r, today()->addMonth(), $this->makeUser(Role::Admin), 'test');
        $this->assertSame(0, Rental::overlapping($unit->id, today()->addMonths(2), today()->addMonths(8))->count());
        $this->assertSame(1, Rental::overlapping($unit->id, today()->addDays(10), today()->addMonths(8))->count());
    }

    public function test_only_staff_with_permission_may_register(): void
    {
        $this->assertTrue(Gate::forUser($this->makeUser(Role::Superadmin))->allows('create', Rental::class));
        $this->assertTrue(Gate::forUser($this->makeUser(Role::Admin))->allows('create', Rental::class));
        $admin = $this->makeUser(Role::Admin);
        \Spatie\Permission\Models\Role::findByName('admin')->revokePermissionTo('rentals.midterm');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse(Gate::forUser($admin->refresh())->allows('create', Rental::class), 'Admin without the permission is denied');
        $this->assertFalse(Gate::forUser($this->makeUser(Role::Landlord))->allows('create', Rental::class));
        $this->assertFalse(Gate::forUser($this->makeUser(Role::Tenant))->allows('create', Rental::class));
    }

    public function test_monthly_plan_creates_one_instalment_per_month_even_beyond_twelve(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(\App\Enums\Role::Tenant);
        $start = today()->subMonths(2);
        $rental = $this->registerMidterm($unit, $tenant, null, ['original_start_date' => $start->toDateString(), 'end_date' => $start->copy()->addMonthsNoOverflow(24)->subDay()->toDateString(),
            'payment_plan' => 'monthly', 'instalment_count' => 1]);
        $this->assertSame(24, $rental->instalments()->count());
        $this->assertSame(24, $rental->instalment_count);
        $this->assertSame(240000.0, round($rental->instalments()->sum('amount'), 2));
    }

    public function test_fixed_plan_over_twelve_instalments_is_still_refused(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(\App\Enums\Role::Tenant);
        $start = today()->subMonths(2);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->registerMidterm($unit, $tenant, null, ['original_start_date' => $start->toDateString(), 'end_date' => $start->copy()->addMonthsNoOverflow(24)->subDay()->toDateString(), 'instalment_count' => 13]);
    }
}
