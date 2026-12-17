<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Mail\OtpMail;
use App\Models\Unit;
use App\Models\User;
use App\Services\PropertySubmissionService;
use App\Services\RentalApplicationService;
use App\Services\Sms\ArraySmsDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

/** One account, several roles: the person chooses which one to act as; every check follows the acting role. */
class MultiRoleTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase();
        ArraySmsDriver::reset();
    }

    private function both(): User
    {
        $u = $this->makeUser(Role::Landlord, ['email' => 'both@test.local']);
        $u->assignRole('tenant');
        $u->tenantDetail()->create(['household_size' => 1]);

        return $u->refresh();
    }

    private function login(string $as): void
    {
        Mail::fake();
        $this->post('/login/send', ['identifier' => 'both@test.local', 'login_as' => $as])->assertRedirect(route('login.verify'));
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) { $code = $m->code; return true; });
        $this->post('/login/verify', ['code' => $code])->assertRedirect('/portal');
    }

    public function test_person_with_two_roles_signs_in_as_the_chosen_one(): void
    {
        $u = $this->both();
        $this->login('tenant');
        $this->assertAuthenticatedAs($u);
        $this->assertSame('tenant', session('active_role'));
        $this->assertSame(Role::Tenant, $u->primaryRole());
        $this->assertTrue($u->isTenant());
        $this->assertFalse($u->isLandlord());                       // acting as tenant: landlord powers are off
        $this->get('/portal/rental-applications/create')->assertOk();
        $this->get('/portal/properties/create')->assertForbidden();
    }

    public function test_switching_role_changes_what_the_person_can_do_and_is_audited(): void
    {
        $u = $this->both();
        $this->login('tenant');
        $this->post('/switch-role/landlord')->assertRedirect('/portal');
        $this->assertTrue($u->fresh()->isLandlord());
        $this->get('/portal/properties/create')->assertOk();
        $this->get('/portal/rental-applications/create')->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.role_switched', 'user_id' => $u->id]);
    }

    public function test_cannot_switch_to_a_role_the_account_does_not_hold(): void
    {
        $this->both();
        $this->login('tenant');
        $this->post('/switch-role/admin')->assertForbidden();
        $this->post('/switch-role/superadmin')->assertForbidden();
        $this->post('/switch-role/nonsense')->assertForbidden();
        $this->assertSame('tenant', session('active_role'));
    }

    public function test_choosing_a_role_the_account_lacks_is_refused_at_sign_in(): void
    {
        Mail::fake();
        $this->both();
        $this->post('/login/send', ['identifier' => 'both@test.local', 'login_as' => 'admin'])->assertRedirect(route('login.verify'));
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) { $code = $m->code; return true; });
        $this->post('/login/verify', ['code' => $code])->assertRedirect(route('login'))->assertSessionHasErrors('identifier');
        $this->assertGuest();
    }

    public function test_staff_who_also_rents_has_no_staff_powers_while_acting_as_tenant(): void
    {
        $admin = $this->admin();
        $admin->update(['email' => 'both@test.local']);
        $admin->assignRole('tenant');
        $admin->tenantDetail()->create(['household_size' => 1]);

        $this->login('tenant');
        $this->get('/portal/users')->assertForbidden();
        $this->get('/portal/rental-applications/create')->assertOk();
        $this->post('/switch-role/admin')->assertRedirect('/portal');
        $this->get('/portal/users')->assertOk();
    }

    public function test_nobody_can_apply_to_rent_their_own_property_or_name_themselves_as_owner(): void
    {
        $u = $this->both();
        $property = $this->makeProperty($u);
        $unit = $this->makeUnit($property);
        try {
            app(RentalApplicationService::class)->submit($u, $unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 1]);
            $this->fail('should not be allowed');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('unit', $e->errors());
        }
        try {
            app(PropertySubmissionService::class)->submit($u, ['landlord_id' => $u->id, 'name' => 'My own', 'type' => 'apartment', 'address_line' => '1 St', 'city' => 'Dubai', 'country' => 'UAE']);
            $this->fail('should not be allowed');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        $this->assertSame(0, Unit::where('status', 'reserved')->count());
    }

    public function test_tenant_can_add_the_landlord_role_to_their_own_account_but_never_a_staff_role(): void
    {
        $t = $this->makeUser(Role::Tenant);
        $this->actingAs($t);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('portal'));
        \Livewire\Livewire::test(\App\Filament\Pages\MyProfile::class)->callAction('add_role_landlord')->assertHasNoActionErrors();
        $t->refresh();
        $this->assertTrue($t->holdsRole(Role::Landlord));
        $this->assertSame(\App\Enums\VerificationStatus::Pending, $t->landlordDetail->verification_status);   // not verified just because they asked
        $this->assertFalse($t->holdsRole(Role::Admin));
        \Livewire\Livewire::test(\App\Filament\Pages\MyProfile::class)->assertActionHidden('add_role_landlord');
    }

    public function test_a_request_raised_by_the_same_person_cannot_be_decided_by_them(): void
    {
        $u = $this->both();
        $approval = \App\Models\ApprovalRequest::create(['type' => 'landlord_verification', 'subject_type' => $u->landlordDetail->getMorphClass(), 'subject_id' => $u->landlordDetail->id,
            'requested_by' => $u->id, 'approver_id' => $u->id, 'status' => 'pending', 'expires_at' => now()->addDay(), 'token_hash' => hash('sha256', 'x')]);
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(\App\Services\ApprovalService::class)->decide($approval, $u, 'approved', 'self');
    }
}
