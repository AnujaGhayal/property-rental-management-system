<?php

namespace Tests\Concerns;

use App\Enums\ApprovalType;
use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Enums\VerificationStatus;
use App\Models\ApprovalRequest;
use App\Models\Building;
use App\Models\OtpCode;
use App\Models\Property;
use App\Models\PropertyOwnership;
use App\Models\Rental;
use App\Models\Unit;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\RentalService;
use Database\Seeders\AgreementTemplateSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Hash;

/** Helpers that build realistic domain data for the feature tests. */
trait BuildsDomain
{
    private int $seq = 0;

    protected function seedBase(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(AgreementTemplateSeeder::class);
    }

    protected function makeUser(Role $role, array $attrs = []): User
    {
        $n = ++$this->seq.random_int(100, 999);
        $u = User::create($attrs + ['name' => ucfirst($role->value).' User '.$n, 'email' => "{$role->value}{$n}@test.local", 'phone' => '+97150'.str_pad((string) random_int(1000000, 9999999), 7, '0'),
            'email_verified_at' => now(), 'phone_verified_at' => now(), 'status' => 'active', 'notification_preference' => 'email']);
        $u->assignRole($role->value);
        $u->profile()->create(['id_number' => '784-'.$n]);
        if ($role === Role::Landlord) $u->landlordDetail()->create(['verification_status' => VerificationStatus::Verified, 'verified_at' => now()]);
        if ($role === Role::Tenant) $u->tenantDetail()->create(['monthly_income' => 30000]);
        return $u->refresh();
    }

    protected function admin(?array $perms = null): User
    {
        $a = $this->makeUser(Role::Admin);
        if ($perms !== null) $a->syncPermissions($perms);
        return $a;
    }

    protected function makeProperty(User $landlord, PropertyStatus $status = PropertyStatus::Verified, array $attrs = []): Property
    {
        $p = Property::create($attrs + ['owner_id' => $landlord->id, 'name' => 'Prop '.++$this->seq, 'type' => 'apartment', 'address_line' => '1 Test St', 'city' => 'Dubai', 'status' => $status]);
        PropertyOwnership::create(['property_id' => $p->id, 'owner_id' => $landlord->id, 'title_deed_number' => 'TD-'.$p->id]);
        return $p;
    }

    protected function makeUnit(Property $p, array $attrs = [], bool $withBuilding = true): Unit
    {
        $b = $withBuilding ? Building::firstOrCreate(['property_id' => $p->id, 'name' => 'Tower A'], ['floors' => 10]) : null;
        return Unit::create($attrs + ['property_id' => $p->id, 'building_id' => $b?->id, 'unit_number' => (string) (100 + ++$this->seq), 'bedrooms' => 2, 'bathrooms' => 2,
            'annual_rent' => '120000.00', 'security_deposit' => '6000.00', 'status' => UnitStatus::Available]);
    }

    /** A verified landlord with a verified property and an available unit. */
    protected function marketplace(): array
    {
        $landlord = $this->makeUser(Role::Landlord);
        $property = $this->makeProperty($landlord);
        $unit = $this->makeUnit($property);
        return [$landlord, $property, $unit];
    }

    protected function midtermData(Unit $unit, User $tenant, array $over = []): array
    {
        $start = today()->subMonths(3);
        return $over + ['unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'original_start_date' => $start->toDateString(), 'end_date' => $start->copy()->addYear()->subDay()->toDateString(),
            'annual_rent' => '120000.00', 'security_deposit' => '6000.00', 'instalment_count' => 4];
    }

    protected function registerMidterm(Unit $unit, User $tenant, ?User $by = null, array $over = []): Rental
    {
        return app(RentalService::class)->registerMidterm($by ?? $this->makeUser(Role::Admin), $this->midtermData($unit, $tenant, $over));
    }

    /** Store a known OTP so tests can pass the step-up check without reading mail. */
    protected function plantOtp(string $identifier, string $purpose, string $code = '123456', ?int $approvalId = null, array $over = []): OtpCode
    {
        return OtpCode::create($over + ['identifier' => $identifier, 'channel' => str_contains($identifier, '@') ? 'email' : 'sms', 'purpose' => $purpose, 'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(10), 'last_sent_at' => now()->subMinutes(5), 'approval_id' => $approvalId, 'max_attempts' => 5]);
    }

    /** Decide an approval as its approver (with a valid OTP). */
    protected function decide(ApprovalRequest $a, string $decision, ?string $comment = 'ok thanks', array $extra = []): ApprovalRequest
    {
        $approver = $a->approver;
        $this->plantOtp($approver->email, 'approval', '123456', $a->id);
        return app(ApprovalService::class)->decide($a, $approver, $decision, $comment, '123456', $extra);
    }

    protected function pendingApproval($subject, ?User $approver = null): ApprovalRequest
    {
        return ApprovalRequest::where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->when($approver, fn ($q) => $q->where('approver_id', $approver->id))->where('status', 'pending')->latest('id')->firstOrFail();
    }

    protected function signAs(\App\Models\Agreement $agreement, User $user): void
    {
        $a = $this->pendingApproval($agreement, $user);
        $this->decide($a, 'approved', null, ['signature_name' => $user->name]);
    }
}
