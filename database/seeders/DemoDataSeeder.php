<?php

namespace Database\Seeders;

use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Enums\VerificationStatus;
use App\Models\Property;
use App\Models\PropertyOwnership;
use App\Models\Rental;
use App\Models\Unit;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\PaymentService;
use App\Services\RentalApplicationService;
use App\Services\RentalService;
use App\Services\RenewalService;
use App\Services\MidTermRequestService;
use App\Services\VerificationService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Config;

/**
 * Development-only demo data (fake people, fake numbers). Never run against production.
 * Everything is created through the real services so the demo shows real workflow states.
 * Login is OTP-only: sign in with any e-mail below and read the code in MailHog (http://localhost:8025).
 */
class DemoDataSeeder extends Seeder
{
    /**
     * Permissions the demo Admin account starts with. Admin permissions are assigned per account;
     * settings, permissions, admin management and the audit log stay Superadmin-only unless granted.
     *
     * @var list<string>
     */
    private const DEMO_ADMIN_PERMISSIONS = [
        'landlords.manage', 'tenants.manage', 'landlords.verify', 'properties.manage', 'properties.verify', 'units.manage',
        'rentals.view', 'rentals.midterm', 'rentals.manage', 'applications.manage', 'renewals.manage', 'midterm-requests.manage',
        'agreements.manage', 'payments.manage', 'reports.view', 'approvals.intervene',
    ];

    private function user(string $name, string $email, string $phone, Role $role, array $extra = []): User
    {
        $u = User::updateOrCreate(['email' => $email], ['name' => $name, 'phone' => $phone, 'email_verified_at' => now(), 'phone_verified_at' => now(), 'status' => 'active', 'notification_preference' => 'both']);
        $u->syncRoles([$role->value]);
        if ($role === Role::Admin) {
            $u->givePermissionTo(array_values(array_intersect(self::DEMO_ADMIN_PERMISSIONS, config('prms.permissions'))));
        }
        $u->profile()->firstOrCreate([], ['nationality' => 'Demo', 'id_type' => 'emirates_id', 'id_number' => '784-0000-'.random_int(1000000, 9999999).'-0', 'city' => 'Dubai', 'country' => 'United Arab Emirates', 'address_line' => 'Demo address, Dubai']);
        if ($role === Role::Landlord) $u->landlordDetail()->firstOrCreate([], $extra + ['ownership_type' => 'individual', 'verification_status' => VerificationStatus::Verified, 'verified_at' => now()]);
        if ($role === Role::Tenant) $u->tenantDetail()->firstOrCreate([], ['occupation' => 'Engineer', 'employer' => 'Demo LLC', 'monthly_income' => 25000, 'household_size' => 2]);
        return $u;
    }

    private function property(User $owner, string $name, string $type, string $area, PropertyStatus $status, string $deed): Property
    {
        $p = Property::create(['owner_id' => $owner->id, 'name' => $name, 'type' => $type, 'description' => "$name — a demo property.", 'address_line' => "$name, $area Street", 'area' => $area, 'city' => 'Dubai', 'emirate' => 'Dubai',
            'status' => $status, 'amenities' => ['Parking', 'Gym', 'Pool'], 'year_built' => 2018, 'verified_at' => $status === PropertyStatus::Verified ? now() : null]);
        PropertyOwnership::create(['property_id' => $p->id, 'owner_id' => $owner->id, 'title_deed_number' => $deed, 'ownership_type' => 'freehold', 'ownership_share' => 100]);
        return $p;
    }

    private function unit(Property $p, string $no, int $beds, string $rent, string $deposit): Unit
    {
        return Unit::create(['property_id' => $p->id, 'unit_number' => $no, 'floor' => (int) substr($no, 0, 1), 'bedrooms' => $beds, 'bathrooms' => max(1, $beds), 'area_sqm' => 45 + $beds * 30,
            'furnishing' => $beds > 1 ? 'semi_furnished' : 'unfurnished', 'annual_rent' => $rent, 'security_deposit' => $deposit, 'status' => UnitStatus::Available, 'available_from' => today()->subYear()]);
    }

    public function run(): void
    {
        if (User::where('email', 'superadmin@prms.test')->exists()) { $this->command?->warn('Demo data already present — skipping.'); return; }
        Config::set('mail.default', 'array'); // seeding must not flood MailHog

        $super = $this->user('Sam Superadmin', 'superadmin@prms.test', '+971500000001', Role::Superadmin);
        $admin = $this->user('Alex Admin', 'admin@prms.test', '+971500000002', Role::Admin);
        $l1 = $this->user('Layla Landlord', 'landlord1@prms.test', '+971500000011', Role::Landlord);
        $l2 = $this->user('Omar Landlord', 'landlord2@prms.test', '+971500000012', Role::Landlord);
        $l3 = $this->user('Nadia Newlandlord', 'landlord3@prms.test', '+971500000013', Role::Landlord, ['verification_status' => VerificationStatus::Pending, 'verified_at' => null]);
        $t = collect(range(1, 4))->map(fn ($i) => $this->user(['', 'Tariq Tenant', 'Tina Tenant', 'Tom Tenant', 'Tala Tenant'][$i], "tenant$i@prms.test", '+9715000001'.$i.'0', Role::Tenant));

        // properties and their units
        $marina = $this->property($l1, 'Marina Heights', 'apartment', 'Dubai Marina', PropertyStatus::Verified, 'TD-1001');
        $u101 = $this->unit($marina, '101', 1, '90000.00', '4500.00');
        $u102 = $this->unit($marina, '102', 2, '120000.00', '6000.00');
        $u201 = $this->unit($marina, '201', 2, '125000.00', '6250.00');
        $u202 = $this->unit($marina, '202', 3, '160000.00', '8000.00');
        $villas = $this->property($l1, 'Palm Villas', 'villa', 'Palm Jumeirah', PropertyStatus::Verified, 'TD-1002');
        $this->unit($villas, 'V1', 4, '420000.00', '21000.00');
        $down = $this->property($l2, 'Downtown Residence', 'apartment', 'Downtown', PropertyStatus::Verified, 'TD-2001');
        $d301 = $this->unit($down, '301', 1, '98000.00', '4900.00');
        $this->unit($down, '302', 2, '132000.00', '6600.00');
        $pending = $this->property($l2, 'Creek Lofts (pending)', 'apartment', 'Dubai Creek', PropertyStatus::PendingVerification, 'TD-2002');
        app(ApprovalService::class)->requestFromAdmins(\App\Enums\ApprovalType::PropertyVerification, $pending, $l2, 'Property “Creek Lofts” submitted for verification.');
        app(ApprovalService::class)->requestFromAdmins(\App\Enums\ApprovalType::LandlordVerification, $l3->landlordDetail, $l3, 'Landlord Nadia Newlandlord submitted her profile for verification.');

        // MIDTERM: existing rental started 5 months ago, 4 instalments, first two paid (actual dates + amounts)
        $start = today()->subMonths(5)->startOfDay();
        $rs = app(RentalService::class);
        $midterm = $rs->registerMidterm($admin, ['unit_id' => $u101->id, 'tenant_id' => $t[0]->id, 'original_start_date' => $start->toDateString(), 'end_date' => $start->copy()->addYear()->subDay()->toDateString(),
            'annual_rent' => '90000.00', 'security_deposit' => '4500.00', 'notes' => 'Demo: existing contract registered by admin.',
            'schedule' => [
                ['due_date' => $start->toDateString(), 'amount' => '22500.00', 'paid_amount' => '22500.00', 'paid_at' => $start->toDateString()],
                ['due_date' => $start->copy()->addMonths(3)->toDateString(), 'amount' => '22500.00', 'paid_amount' => '22500.00', 'paid_at' => $start->copy()->addMonths(3)->subDays(2)->toDateString()],
                ['due_date' => $start->copy()->addMonths(6)->toDateString(), 'amount' => '22500.00'],
                ['due_date' => $start->copy()->addMonths(9)->toDateString(), 'amount' => '22500.00'],
            ]]);

        // second Midterm that expires in 25 days (renewal candidate)
        $start2 = today()->addDays(25)->subYear()->addDay();
        $expiring = $rs->registerMidterm($admin, ['unit_id' => $u102->id, 'tenant_id' => $t[2]->id, 'original_start_date' => $start2->toDateString(), 'end_date' => today()->addDays(25)->toDateString(),
            'annual_rent' => '120000.00', 'security_deposit' => '6000.00', 'instalment_count' => 2,
            'schedule' => [['due_date' => $start2->toDateString(), 'amount' => '60000.00', 'paid_amount' => '60000.00', 'paid_at' => $start2->toDateString()],
                ['due_date' => $start2->copy()->addMonths(6)->toDateString(), 'amount' => '60000.00', 'paid_amount' => '60000.00', 'paid_at' => $start2->copy()->addMonths(6)->toDateString()]]]);

        // dummy payments made through the payment service (one success, one simulated failure)
        $pay = app(PaymentService::class);
        $next = $midterm->instalments()->where('status', 'scheduled')->orderBy('due_date')->first();
        $pay->payNow($next, $t[0], 'insufficient_funds', 'dummy_card');
        $pay->payNow($next, $t[0], 'success', 'dummy_card');

        // NEW RENTAL: tenant2 applies for 201 (waiting for landlord); tenant4 applies for 301 and gets accepted → agreement awaiting signatures
        $apps = app(RentalApplicationService::class);
        $apps->submit($t[1], $u201, ['desired_start_date' => today()->addWeeks(3)->toDateString(), 'duration_months' => 12, 'instalment_count' => 4, 'occupants_count' => 2, 'employment_status' => 'employed', 'employer' => 'Demo LLC', 'monthly_income' => 30000, 'message' => 'Looking forward to moving in.']);
        $app4 = $apps->submit($t[3], $d301, ['desired_start_date' => today()->addWeeks(2)->toDateString(), 'duration_months' => 12, 'instalment_count' => 2, 'occupants_count' => 1, 'employer' => 'Demo LLC', 'monthly_income' => 22000]);
        $ap = $app4->approvals()->first();
        $apps->applyDecision($app4->refresh(), 'approved', 'Welcome!', $l2);
        $ap->update(['status' => 'approved', 'decision' => 'approved', 'decided_by' => $l2->id, 'decided_at' => now()]);

        // RENEWAL: tenant3 requests renewal of the expiring rental
        app(RenewalService::class)->submit($t[2], $expiring, ['proposed_start_date' => $expiring->end_date->copy()->addDay()->toDateString(), 'duration_months' => 12, 'proposed_annual_rent' => '126000.00',
            'proposed_security_deposit' => '6000.00', 'proposed_instalment_count' => 4, 'message' => 'Happy to renew for another year.']);

        // MID-TERM REQUEST: tenant1 asks to add an occupant
        app(MidTermRequestService::class)->submit($t[0], $midterm->refresh(), ['type' => 'add_occupant', 'effective_date' => today()->addWeeks(2)->toDateString(), 'title' => 'Add my spouse as occupant',
            'details' => 'My spouse will be moving in with me and I would like to register them as an occupant.', 'payload' => ['full_name' => 'Demo Spouse', 'relationship' => 'Spouse']]);
    }
}
