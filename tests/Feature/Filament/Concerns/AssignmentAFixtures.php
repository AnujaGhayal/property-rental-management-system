<?php

namespace Tests\Feature\Filament\Concerns;

use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Enums\VerificationStatus;
use App\Models\Building;
use App\Models\Property;
use App\Models\PropertyOwnership;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;

trait AssignmentAFixtures
{
    protected User $super;
    protected User $admin;
    protected User $landlord;
    protected User $landlord2;
    protected User $tenant;

    protected function setUpPeople(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel('portal');
        $this->super = $this->person('Sam Super', 'super@t.test', '+971500000001', Role::Superadmin);
        $this->admin = $this->person('Alex Admin', 'admin@t.test', '+971500000002', Role::Admin);
        $this->landlord = $this->person('Layla Landlord', 'l1@t.test', '+971500000011', Role::Landlord);
        $this->landlord2 = $this->person('Omar Landlord', 'l2@t.test', '+971500000012', Role::Landlord);
        $this->tenant = $this->person('Tariq Tenant', 't1@t.test', '+971500000021', Role::Tenant);
    }

    protected function person(string $name, string $email, string $phone, Role $role, array $detail = []): User
    {
        $u = User::create(['name' => $name, 'email' => $email, 'phone' => $phone, 'email_verified_at' => now(), 'phone_verified_at' => now(), 'status' => 'active', 'notification_preference' => 'email']);
        $u->assignRole($role->value);
        if ($role === Role::Landlord) $u->landlordDetail()->create($detail + ['ownership_type' => 'individual', 'verification_status' => VerificationStatus::Verified]);
        if ($role === Role::Tenant) $u->tenantDetail()->create(['household_size' => 1]);

        return $u;
    }

    protected function property(User $owner, string $name = 'Marina Heights', PropertyStatus $status = PropertyStatus::Verified): Property
    {
        $p = Property::create(['owner_id' => $owner->id, 'name' => $name, 'type' => 'apartment', 'address_line' => '1 Marina St', 'city' => 'Dubai', 'country' => 'United Arab Emirates', 'status' => $status]);
        PropertyOwnership::create(['property_id' => $p->id, 'owner_id' => $owner->id, 'title_deed_number' => 'TD-'.$p->id, 'ownership_type' => 'freehold', 'ownership_share' => 100]);

        return $p;
    }

    protected function building(Property $p, string $name = 'Tower A'): Building
    {
        return Building::create(['property_id' => $p->id, 'name' => $name, 'floors' => 10]);
    }

    protected function unit(Property $p, ?Building $b = null, string $no = '101', string $rent = '120000.00'): Unit
    {
        return Unit::create(['property_id' => $p->id, 'building_id' => $b?->id, 'unit_number' => $no, 'bedrooms' => 2, 'bathrooms' => 2, 'furnishing' => 'unfurnished',
            'annual_rent' => $rent, 'security_deposit' => '6000.00', 'status' => UnitStatus::Available]);
    }
}
