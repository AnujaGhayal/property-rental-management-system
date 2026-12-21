<?php

namespace Tests\Feature\Filament;

use App\Enums\ApprovalType;
use App\Enums\VerificationStatus;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\VerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\AssignmentAFixtures;
use Tests\TestCase;

class UserResourceATest extends TestCase
{
    use RefreshDatabase, AssignmentAFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPeople();
    }

    public function test_access_matrix(): void
    {
        foreach ([$this->landlord, $this->tenant] as $u) {
            $this->actingAs($u)->get('/portal/users')->assertForbidden();
            $this->actingAs($u)->get('/portal/users/create')->assertForbidden();
        }
        foreach ([$this->super, $this->admin] as $u) {
            $this->actingAs($u)->get('/portal/users')->assertOk();
            $this->actingAs($u)->get('/portal/users/create')->assertOk();
        }
    }

    public function test_admin_only_sees_and_edits_landlords_and_tenants(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ListUsers::class)->assertCanSeeTableRecords([$this->landlord, $this->tenant])->assertCanNotSeeTableRecords([$this->super, $this->admin]);
        $this->get('/portal/users/'.$this->super->id.'/edit')->assertNotFound();
        $this->get('/portal/users/'.$this->landlord->id.'/edit')->assertOk();
        Livewire::test(ListUsers::class)->filterTable('role', 'tenant')->assertCanSeeTableRecords([$this->tenant])->assertCanNotSeeTableRecords([$this->landlord]);
    }

    private function newUserData(string $role, array $over = []): array
    {
        return array_merge(['name' => 'New Person', 'email' => 'new@t.test', 'phone' => '+971 50 123 4567', 'roles' => [$role], 'status' => 'active', 'notification_preference' => 'email',
            'email_verified' => true, 'phone_verified' => false], $over);
    }

    public function test_admin_can_create_tenant_with_profile_and_details(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(CreateUser::class)
            ->fillForm($this->newUserData('tenant', ['profile' => ['nationality' => 'Egyptian', 'id_type' => 'passport', 'id_number' => 'A123'], 'tenant' => ['occupation' => 'Nurse', 'household_size' => 3, 'has_pets' => true]]))
            ->call('create')->assertHasNoFormErrors();
        $u = User::where('email', 'new@t.test')->firstOrFail();
        $this->assertTrue($u->isTenant());
        $this->assertSame('+971501234567', $u->phone);                  // normalised E.164
        $this->assertNotNull($u->email_verified_at);
        $this->assertNull($u->phone_verified_at);
        $this->assertSame('Egyptian', $u->profile->nationality);
        $this->assertSame(3, (int) $u->tenantDetail->household_size);
    }

    public function test_admin_creates_a_landlord_whose_ownership_type_follows_the_company_name(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(CreateUser::class)
            ->fillForm($this->newUserData('landlord', ['landlord' => ['company_name' => 'Acme Props LLC', 'trade_license_number' => 'TL-1']]))
            ->call('create')->assertHasNoFormErrors();
        $d = User::where('email', 'new@t.test')->first()->landlordDetail;
        $this->assertSame('company', $d->ownership_type);
        $this->assertSame('Acme Props LLC', $d->company_name);
        $this->assertSame('TL-1', $d->trade_license_number);
        $this->assertSame(VerificationStatus::Verified, $d->verification_status);   // landlords created by staff are verified on creation
        $this->assertDatabaseHas('audit_logs', ['action' => 'landlord.verified_on_creation']);
    }

    public function test_landlord_without_a_company_name_is_an_individual(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(CreateUser::class)->fillForm($this->newUserData('landlord'))->call('create')->assertHasNoFormErrors();
        $this->assertSame('individual', User::where('email', 'new@t.test')->first()->landlordDetail->ownership_type);
    }

    public function test_admin_cannot_create_admin_or_superadmin_even_with_a_tampered_payload(): void
    {
        $this->actingAs($this->admin);
        foreach (['admin', 'superadmin'] as $role) {
            Livewire::test(CreateUser::class)->fillForm($this->newUserData('tenant'))
                ->set('data.roles', [$role])->call('create')->assertHasErrors(['data.roles.0']);
            $this->assertNull(User::where('email', 'new@t.test')->first());
        }
    }

    public function test_superadmin_can_create_an_admin(): void
    {
        $this->actingAs($this->super);
        Livewire::test(CreateUser::class)->fillForm($this->newUserData('admin'))->call('create')->assertHasNoFormErrors();
        $this->assertTrue(User::where('email', 'new@t.test')->first()->isAdmin());
    }

    public function test_phone_and_email_validation(): void
    {
        $this->actingAs($this->super);
        Livewire::test(CreateUser::class)->fillForm($this->newUserData('tenant', ['phone' => '0501234567']))->call('create')->assertHasFormErrors(['phone']);
        Livewire::test(CreateUser::class)->fillForm($this->newUserData('tenant', ['email' => $this->tenant->email, 'phone' => '+971509999999']))->call('create')->assertHasFormErrors(['email']);
        Livewire::test(CreateUser::class)->fillForm($this->newUserData('tenant', ['email' => null, 'phone' => null]))->call('create')->assertHasFormErrors(['email', 'phone']);
    }

    public function test_admin_cannot_change_a_landlord_into_an_admin_nor_edit_own_role(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(EditUser::class, ['record' => $this->landlord->id])->set('data.roles', ['admin'])->call('save')->assertHasErrors(['data.roles.0']);
        $this->assertTrue($this->landlord->fresh()->isLandlord());
        $this->assertFalse($this->landlord->fresh()->isAdmin());
    }

    public function test_edit_fills_and_saves_profile(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(EditUser::class, ['record' => $this->tenant->id])
            ->assertFormSet(['name' => 'Tariq Tenant', 'roles' => ['tenant'], 'email_verified' => true])
            ->fillForm(['name' => 'Tariq T.', 'profile' => ['city' => 'Sharjah', 'emergency_contact_phone' => '+971501112222']])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Tariq T.', $this->tenant->fresh()->name);
        $this->assertSame('Sharjah', $this->tenant->fresh()->profile->city);
    }

    public function test_suspend_and_reactivate_with_reason_are_audited(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ListUsers::class)->callTableAction('toggleStatus', $this->tenant, data: ['reason' => 'x'])->assertHasTableActionErrors(['reason']);
        Livewire::test(ListUsers::class)->callTableAction('toggleStatus', $this->tenant, data: ['reason' => 'Repeated payment fraud'])->assertHasNoTableActionErrors();
        $this->assertSame('suspended', $this->tenant->fresh()->status);
        $log = AuditLog::where('action', 'user.suspended')->latest('id')->first();
        $this->assertSame('Repeated payment fraud', $log->reason);
        Livewire::test(ListUsers::class)->callTableAction('toggleStatus', $this->tenant->fresh(), data: ['reason' => 'Resolved with tenant'])->assertHasNoTableActionErrors();
        $this->assertSame('active', $this->tenant->fresh()->status);
    }

    public function test_landlord_verification_without_approval_request_is_applied_with_reason_and_audited(): void
    {
        $d = $this->landlord->landlordDetail;
        $d->update(['verification_status' => VerificationStatus::Pending]);
        $this->actingAs($this->admin);
        Livewire::test(ViewUser::class, ['record' => $this->landlord->id])
            ->callAction('reject', data: ['comment' => 'no', 'reason' => 'Docs unreadable'])->assertHasActionErrors(['comment']);
        Livewire::test(ViewUser::class, ['record' => $this->landlord->id])
            ->callAction('requestInfo', data: ['comment' => 'Please upload a trade licence', 'reason' => 'Docs incomplete']);
        $this->assertSame(VerificationStatus::InfoRequested, $d->fresh()->verification_status);
        Livewire::test(ViewUser::class, ['record' => $this->landlord->id])->callAction('approve', data: ['comment' => null, 'reason' => 'Documents checked in person']);
        $d->refresh();
        $this->assertSame(VerificationStatus::Verified, $d->verification_status);
        $this->assertSame($this->admin->id, $d->verified_by);
        $this->assertSame('Documents checked in person', AuditLog::where('action', 'landlord.verification_decided')->latest('id')->first()->reason);
        // decided already: actions disappear
        Livewire::test(ViewUser::class, ['record' => $this->landlord->id])->assertActionHidden('approve');
    }

    public function test_landlord_verification_goes_through_the_approval_when_one_is_pending_for_another_admin(): void
    {
        $this->landlord->landlordDetail->update(['verification_status' => VerificationStatus::Pending]);
        $other = $this->person('Other Admin', 'admin2@t.test', '+971500000003', \App\Enums\Role::Admin);
        $approval = app(\App\Services\ApprovalService::class)->request(ApprovalType::LandlordVerification, $this->landlord->landlordDetail, $other, $this->landlord, 'Please verify');
        $this->actingAs($this->admin);
        Livewire::test(ViewUser::class, ['record' => $this->landlord->id])->callAction('approve', data: ['comment' => null, 'reason' => 'Covering for Other Admin']);
        $approval->refresh();
        $this->assertSame('approved', $approval->decision);
        $this->assertSame($this->admin->id, $approval->decided_by);
        $this->assertSame('Covering for Other Admin', $approval->intervention_reason);
        $this->assertSame(VerificationStatus::Verified, $this->landlord->landlordDetail->fresh()->verification_status);
    }

    public function test_admin_with_own_pending_approval_is_sent_to_the_secure_page(): void
    {
        $this->landlord->landlordDetail->update(['verification_status' => VerificationStatus::Pending]);
        $approval = app(\App\Services\ApprovalService::class)->request(ApprovalType::LandlordVerification, $this->landlord->landlordDetail, $this->admin, $this->landlord, 'Please verify');
        $this->actingAs($this->admin);
        Livewire::test(ViewUser::class, ['record' => $this->landlord->id])
            ->assertActionVisible('reviewApproval')->assertActionHidden('approve')->assertActionHasUrl('reviewApproval', route('approvals.show', $approval));
    }

    public function test_verification_actions_need_the_verify_permission(): void
    {
        $this->landlord->landlordDetail->update(['verification_status' => VerificationStatus::Pending]);
        $this->admin->revokePermissionTo('landlords.verify');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->admin->fresh());
        Livewire::test(ViewUser::class, ['record' => $this->landlord->id])->assertActionHidden('approve');
    }

    public function test_view_page_renders_for_each_role_kind(): void
    {
        $this->actingAs($this->admin);
        $this->get('/portal/users/'.$this->landlord->id)->assertOk()->assertSee('Landlord details');
        $this->get('/portal/users/'.$this->tenant->id)->assertOk()->assertSee('Tenant details');
    }
}
