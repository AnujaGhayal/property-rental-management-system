<?php

namespace Tests\Feature\Workflows;

use App\Enums\PropertyStatus;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Enums\VerificationStatus;
use App\Filament\Resources\PropertySubmissions\Pages\CreatePropertySubmission;
use App\Models\ApprovalRequest;
use App\Models\NotificationLog;
use App\Models\Property;
use App\Models\PropertySubmission;
use App\Models\Unit;
use App\Models\User;
use App\Services\PropertySubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class PropertySubmissionTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private User $tenant; private User $landlord;

    protected function setUp(): void
    {
        parent::setUp(); $this->seedBase();
        $this->tenant = $this->makeUser(Role::Tenant); $this->landlord = $this->makeUser(Role::Landlord);
        $this->makeUser(Role::Admin);
    }

    private function data(array $o = []): array
    {
        return $o + ['landlord_id' => $this->landlord->id, 'relationship' => 'agent', 'name' => 'Sunset Court', 'type' => 'apartment', 'address_line' => '5 Sunset St', 'city' => 'Dubai',
            'unit_number' => '12A', 'bedrooms' => 2, 'bathrooms' => 2, 'furnishing' => 'furnished', 'annual_rent' => '95000', 'security_deposit' => '4750'];
    }

    public function test_submission_emails_the_landlord_and_creates_no_property_yet(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $this->assertSame(RequestStatus::Submitted, $s->status);
        $a = $this->pendingApproval($s, $this->landlord);
        $this->assertSame('property_submission', $a->type->value);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->landlord->id, 'approval_id' => $a->id, 'channel' => 'email', 'status' => 'sent']);
        $this->assertSame(0, Property::count());
    }

    public function test_approval_adds_the_property_under_the_landlord_and_notifies_the_tenant_with_an_optional_message(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $this->decide($this->pendingApproval($s, $this->landlord), 'approved', null); // no message needed on accept
        $s->refresh();
        $this->assertSame(RequestStatus::Accepted, $s->status);
        $p = $s->property;
        $this->assertSame($this->landlord->id, $p->owner_id);
        $this->assertSame(PropertyStatus::Verified, $p->status, 'owner approval is enough, no admin step');
        $this->assertSame(1, $p->ownerships()->count());   // ownership record exists; the deed number is no longer collected
        $this->assertSame('12A', Unit::first()->unit_number);
        $this->assertSame(1, Unit::searchable()->count(), 'live in listings straight away');
        $this->assertSame(0, ApprovalRequest::where('type', 'property_verification')->count(), 'no admin approval needed');
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->tenant->id, 'type' => 'property_submission_approved', 'channel' => 'email']);
    }

    public function test_approval_message_is_passed_to_the_tenant_when_given(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $this->decide($this->pendingApproval($s, $this->landlord), 'approved', 'Thanks for adding it');
        $this->assertStringContainsString('Thanks for adding it', NotificationLog::where('type', 'property_submission_approved')->where('channel', 'email')->value('body'));
    }

    public function test_decline_requires_a_message_adds_nothing_and_notifies_the_tenant(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $a = $this->pendingApproval($s, $this->landlord);
        $this->plantOtp($this->landlord->email, 'approval', '123456', $a->id);
        try { app(\App\Services\ApprovalService::class)->decide($a, $this->landlord, 'rejected', '', '123456'); $this->fail('message required'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('comment', $e->errors()); }

        $this->decide($a->refresh(), 'rejected', 'This is not my property');
        $this->assertSame(RequestStatus::Rejected, $s->refresh()->status);
        $this->assertSame(0, Property::count());
        $this->assertStringContainsString('This is not my property', NotificationLog::where('type', 'property_submission_rejected')->where('channel', 'email')->value('body'));
    }

    public function test_validation_rules(): void
    {
        $svc = app(PropertySubmissionService::class);
        $unverified = $this->makeUser(Role::Landlord); $unverified->landlordDetail->update(['verification_status' => VerificationStatus::Pending]);
        foreach ([['landlord_id' => $unverified->id], ['landlord_id' => $this->tenant->id], ['landlord_id' => 99999], ['annual_rent' => 0], ['security_deposit' => -1]] as $o) {
            try { $svc->submit($this->tenant, $this->data($o)); $this->fail(json_encode($o)); } catch (ValidationException) { $this->addToAssertionCount(1); }
        }
        $svc->submit($this->tenant, $this->data());
        $this->expectException(ValidationException::class);
        $svc->submit($this->tenant, $this->data()); // duplicate while pending
    }

    public function test_only_tenants_can_submit(): void
    {
        $this->expectException(ValidationException::class);
        app(PropertySubmissionService::class)->submit($this->landlord, $this->data());
    }

    public function test_tenant_form_works_and_other_roles_cannot_use_it(): void
    {
        $this->actingAs($this->tenant)->get('/portal/property-submissions/create')->assertOk();
        Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)
            ->fillForm($this->data())->call('create')->assertHasNoFormErrors();
        $this->assertSame(1, PropertySubmission::count());
        Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)->fillForm([])->call('create')->assertHasFormErrors(['landlord_name', 'name', 'annual_rent']);

        $this->actingAs($this->landlord)->get('/portal/property-submissions/create')->assertForbidden();
        $this->actingAs($this->landlord)->get('/portal/property-submissions')->assertOk()->assertSee('Sunset Court');
    }

    public function test_visibility_is_limited_to_the_two_parties_and_staff(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $this->actingAs($this->makeUser(Role::Tenant))->get("/portal/property-submissions/{$s->id}")->assertNotFound();
        $this->actingAs($this->makeUser(Role::Landlord))->get("/portal/property-submissions/{$s->id}")->assertNotFound();
        $this->actingAs($this->tenant)->get("/portal/property-submissions/{$s->id}")->assertOk();
        $this->actingAs($this->landlord)->get("/portal/property-submissions/{$s->id}")->assertOk();
        // the approval page renders the details for the landlord
        $a = $this->pendingApproval($s, $this->landlord);
        $this->actingAs($this->landlord)->get(route('approvals.show', $a))->assertOk()->assertSee('Sunset Court')->assertDontSee('Title deed no.');
    }

    public function test_unregistered_owner_is_emailed_an_invitation_and_gets_the_request_after_registering(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'New Owner', 'landlord_contact' => 'new.owner@example.test']));
        $this->assertNull($s->landlord_id);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\NotificationMail::class, fn ($m) => $m->hasTo('new.owner@example.test') && str_contains($m->actionUrl, 'type=landlord'));
        $this->assertSame(0, ApprovalRequest::where('type', 'property_submission')->count());

        $owner = $this->makeUser(Role::Landlord, ['email' => 'new.owner@example.test']);
        $this->assertSame(1, app(PropertySubmissionService::class)->linkInvitations($owner));
        $this->assertSame($owner->id, $this->pendingApproval($s->fresh(), $owner)->approver_id);
        $this->decide($this->pendingApproval($s, $owner), 'approved', null);
        $this->assertSame($owner->id, $s->fresh()->property->owner_id);
    }

    public function test_owner_name_is_required_when_no_landlord_selected(): void
    {
        $this->expectException(ValidationException::class);
        app(PropertySubmissionService::class)->submit($this->tenant, $this->data(['landlord_id' => null]));
    }

    public function test_dashboard_cards_visible_only_to_tenants_and_approval_page_has_accept_and_decline_buttons(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $a = $this->pendingApproval($s, $this->landlord);
        $this->actingAs($this->tenant)->get('/portal')->assertOk()->assertSee('Search for a property')->assertSee('Add a property');
        $this->actingAs($this->landlord)->get('/portal')->assertOk()->assertDontSee('Search for a property');
        $this->actingAs($this->landlord)->get(route('approvals.show', $a))->assertOk()->assertSee('✓ Accept', false)->assertSee('✕ Decline', false);
    }

    public function test_typed_owner_name_matching_a_registered_landlord_routes_to_that_landlord(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => strtoupper($this->landlord->name)]));
        $this->assertSame($this->landlord->id, $s->landlord_id);
        $this->assertSame($this->landlord->id, $this->pendingApproval($s)->approver_id);
    }

    public function test_two_different_unregistered_owners_are_not_treated_as_duplicates(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $svc = app(PropertySubmissionService::class);
        $svc->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'Owner One', 'landlord_contact' => 'one@example.test']));
        $svc->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'Owner Two', 'landlord_contact' => 'two@example.test']));
        $this->assertSame(2, PropertySubmission::count());
        $this->expectException(ValidationException::class);
        $svc->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'Owner One', 'landlord_contact' => 'ONE@example.test']));
    }

    public function test_mail_outage_does_not_lose_the_submission_and_invitation_can_be_resent(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]); // nothing listens: connection refused
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'Owner X', 'landlord_contact' => 'x@example.test']));
        $this->assertDatabaseHas('property_submissions', ['id' => $s->id]);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->tenant->id, 'type' => 'property_submission_invite_failed']);
        config(['mail.default' => 'array']); \Illuminate\Support\Facades\Mail::purge();
        \Illuminate\Support\Facades\Mail::fake();
        $this->assertTrue(app(PropertySubmissionService::class)->resendInvite($s, $this->tenant));
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\NotificationMail::class);
    }

    public function test_typed_email_of_an_existing_but_not_yet_verified_landlord_routes_to_that_landlord(): void
    {
        $pending = $this->makeUser(Role::Landlord, ['email' => 'pending.owner@example.test']);
        $pending->landlordDetail->update(['verification_status' => VerificationStatus::Pending]);
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'Anyone', 'landlord_contact' => 'pending.owner@example.test']));
        $this->assertSame($pending->id, $s->landlord_id);
        $this->assertSame($pending->id, $this->pendingApproval($s)->approver_id);
    }

    public function test_tenant_property_type_dropdown_offers_only_apartment_villa_townhouse(): void
    {
        $this->assertSame(['apartment', 'villa', 'townhouse'], array_keys(\App\Enums\PropertyType::residentialOptions()));
        $this->actingAs($this->tenant)->get('/portal/property-submissions/create')->assertOk()->assertDontSee('Warehouse')->assertDontSee('>Shop<', false)->assertDontSee('Penthouse')->assertDontSee('Studio');
        // a tampered value is refused by the form
        Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)->fillForm($this->data(['type' => 'warehouse']))->call('create')->assertHasFormErrors(['type']);
        $this->assertSame(0, PropertySubmission::count());
    }
}
