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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Mail;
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
        return $o + ['landlord_id' => $this->landlord->id, 'landlord_contact' => $this->landlord->email, 'name' => 'Sunset Court', 'type' => 'apartment', 'address_line' => '5 Sunset St', 'city' => 'Dubai', 'emirate' => 'Dubai',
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

    public function test_landlord_submits_title_deed_and_admin_finally_approves_the_property(): void
    {
        Storage::fake('private');
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $landlordApproval = $this->pendingApproval($s, $this->landlord);
        $payload = ['decision' => 'approved', 'title_deed_document' => UploadedFile::fake()->create('owner-deed.pdf', 100, 'application/pdf')];
        if (app(\App\Services\ApprovalService::class)->otpRequired()) {
            $this->plantOtp($this->landlord->email, 'approval', '123456', $landlordApproval->id);
            $payload['code'] = '123456';
        }
        $this->actingAs($this->landlord)->post(route('approvals.decide', $landlordApproval), $payload)->assertRedirect(route('approvals.show', $landlordApproval));
        $s->refresh();
        $this->assertSame(RequestStatus::Submitted, $s->status, 'landlord acceptance is pending final administrator review');
        $this->assertNull($s->property_id);
        $this->assertSame(0, Property::count());
        $this->assertDatabaseHas('attachments', ['attachable_type' => $s->getMorphClass(), 'attachable_id' => $s->id, 'collection' => 'title_deed']);
        $adminApproval = $this->pendingApproval($s);
        $this->assertTrue($adminApproval->approver->isStaff());
        $deed = $s->attachments()->where('collection', 'title_deed')->firstOrFail();
        $this->actingAs($this->tenant)->get(route('attachments.show', $deed))->assertForbidden();
        $this->actingAs($adminApproval->approver)->get(route('attachments.show', $deed))->assertOk();
        $this->followingRedirects()->actingAs($adminApproval->approver)->get(route('approvals.show', $adminApproval))
            ->assertOk()->assertSee('Ownership document')->assertSee('owner-deed.pdf');

        $this->decide($adminApproval, 'approved');
        $s->refresh();
        $this->assertSame(RequestStatus::Accepted, $s->status);
        $p = $s->property;
        $this->assertSame($this->landlord->id, $p->owner_id);
        $this->assertSame(PropertyStatus::Verified, $p->status, 'property becomes final only after administrator deed review');
        $this->assertSame(1, $p->ownerships()->count());
        $this->assertSame(1, $p->ownerships()->first()->attachments()->where('collection', 'deed')->count());
        $this->assertSame('12A', Unit::first()->unit_number);
        $this->assertSame(1, Unit::searchable()->count(), 'live in listings straight away');
        $this->assertSame(0, ApprovalRequest::where('type', 'property_verification')->count(), 'the deed review is a property submission approval');
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->tenant->id, 'type' => 'property_submission_approved', 'channel' => 'email']);
    }

    public function test_landlord_cannot_accept_property_without_a_title_deed_upload(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $approval = $this->pendingApproval($s, $this->landlord);

        $this->actingAs($this->landlord)->post(route('approvals.decide', $approval), ['decision' => 'approved'])
            ->assertSessionHasErrors('title_deed_document');
        $this->assertSame(ApprovalRequest::find($approval->id)->status, \App\Enums\ApprovalStatus::Pending);
        $this->assertSame(0, Property::count());
        $this->assertSame(0, $s->attachments()->count());
    }

    public function test_approval_message_is_passed_to_the_tenant_when_given(): void
    {
        Storage::fake('private');
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data());
        $this->decide($this->pendingApproval($s, $this->landlord), 'approved', 'Thanks for adding it', ['title_deed_document' => UploadedFile::fake()->create('owner-deed.pdf', 100, 'application/pdf')]);
        $this->assertStringContainsString('Thanks for adding it', NotificationLog::where('type', 'property_submission_deed_submitted')->where('channel', 'email')->value('body'));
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
        foreach ([['landlord_id' => $this->tenant->id], ['landlord_id' => 99999], ['annual_rent' => 0], ['security_deposit' => -1]] as $o) {
            try { $svc->submit($this->tenant, $this->data($o)); $this->fail(json_encode($o)); } catch (ValidationException) { $this->addToAssertionCount(1); }
        }
        $submission = $svc->submit($this->tenant, $this->data(['landlord_id' => $unverified->id, 'landlord_contact' => $unverified->email]));
        $this->assertSame($unverified->id, $submission->landlord_id);
        $svc->submit($this->tenant, $this->data());
        $this->expectException(ValidationException::class);
        $svc->submit($this->tenant, $this->data()); // duplicate while pending
    }

    public function test_landlord_selection_is_exclusive_and_manual_email_is_required_and_validated(): void
    {
        $svc = app(PropertySubmissionService::class);

        foreach ([
            $this->data(['landlord_id' => null]),                                                       // neither a landlord nor owner details
            $this->data(['landlord_name' => 'Manual Owner']),                                         // both a registered landlord and owner details
            $this->data(['landlord_id' => null, 'landlord_name' => 'Manual Owner', 'landlord_contact' => '']),
            $this->data(['landlord_id' => null, 'landlord_name' => 'Manual Owner', 'landlord_contact' => 'anujaghayal1@g']),
        ] as $invalid) {
            try {
                $svc->submit($this->tenant, $invalid);
                $this->fail('Expected landlord validation to reject the submission.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        \Illuminate\Support\Facades\Mail::fake();
        $submission = $svc->submit($this->tenant, $this->data([
            'landlord_id' => null,
            'landlord_name' => '  '.$this->landlord->name.'  ',
            'landlord_contact' => '  '.strtoupper($this->landlord->email).'  ',
        ]));
        $this->assertSame($this->landlord->name, $submission->landlord_name);
        $this->assertSame($this->landlord->email, $submission->landlord_contact);
        $this->assertSame($this->landlord->id, $submission->landlord_id);
        $this->assertSame('not_provided', $submission->relationship);
    }

    public function test_manual_landlord_email_is_validated_by_the_form_and_accepts_complete_addresses(): void
    {
        Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)
            ->fillForm($this->data(['landlord_id' => null, 'landlord_name' => 'Manual Owner', 'landlord_contact' => 'anujaghayal1@g']))
            ->call('create')
            ->assertHasFormErrors(['landlord_contact']);
        $this->assertSame(0, PropertySubmission::count());

        Mail::fake();
        Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)
            ->fillForm($this->data(['landlord_id' => null, 'landlord_name' => 'Manual Owner', 'landlord_contact' => 'not.registered@example.test']))
            ->call('create')
            ->assertHasNoFormErrors();
        $unregisteredSubmission = PropertySubmission::where('landlord_contact', 'not.registered@example.test')->firstOrFail();
        $this->assertNull($unregisteredSubmission->landlord_id);
        Mail::assertSent(\App\Mail\NotificationMail::class, fn ($mail) => $mail->hasTo('not.registered@example.test') && $mail->mailSubject === 'Please approve a property listing');

        Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)
            ->fillForm($this->data(['landlord_id' => null, 'landlord_name' => 'Manual Owner', 'landlord_contact' => ' '.$this->landlord->email.' ']))
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('property_submissions', ['landlord_contact' => $this->landlord->email, 'landlord_id' => $this->landlord->id]);
    }

    public function test_property_details_validate_city_emirate_and_all_required_fields(): void
    {
        $svc = app(PropertySubmissionService::class);
        foreach (['Dubai', 'Abu Dhabi', 'Ras Al Khaimah', 'São Paulo', 'دبي', ' Dubai '] as $index => $city) {
            $submission = $svc->submit($this->tenant, $this->data([
                'name' => 'City Test Property '.$index,
                'unit_number' => 'CT'.$index,
                'city' => $city,
            ]));
            $this->assertSame(trim($city), $submission->city);
        }

        foreach ([
            ['emirate' => null],
            ['emirate' => 'Khor Fakkan'],
            ['city' => ''],
            ['city' => 'D'],
            ['city' => 'Dubai<>'],
            ['city' => 'Dubai123'],
            ['city' => 'Dubai 2'],
            ['city' => '12345'],
            ['name' => 'x'],
            ['type' => 'warehouse'],
            ['address_line' => 'Home'],
            ['unit_number' => ''],
            ['unit_number' => '0'],
            ['unit_number' => '-1'],
            ['unit_number' => '0.0'],
            ['bedrooms' => '1.5'],
            ['bathrooms' => 0],
            ['furnishing' => 'unknown'],
            ['annual_rent' => 0],
            ['security_deposit' => -1],
        ] as $invalid) {
            try {
                $svc->submit($this->tenant, $this->data($invalid));
                $this->fail('Expected property detail validation to reject the submission.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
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
        Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)->fillForm([])->call('create')->assertHasFormErrors(['landlord_name', 'landlord_contact', 'name', 'annual_rent']);

        $registered = Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)
            ->fillForm(['landlord_id' => $this->landlord->id])
            ->assertFormFieldDisabled('landlord_name')
            ->assertFormFieldDisabled('landlord_contact')
            ->assertSet('data.landlord_name', null)
            ->assertSet('data.landlord_contact', $this->landlord->email);
        $registered->fillForm(['landlord_id' => null, 'landlord_name' => 'Manual Owner'])
            ->assertFormFieldDisabled('landlord_id')
            ->assertSet('data.landlord_id', null);

        Livewire::actingAs($this->tenant)->test(CreatePropertySubmission::class)
            ->fillForm($this->data(['emirate' => null]))
            ->call('create')
            ->assertHasFormErrors(['emirate']);

        $this->actingAs($this->tenant)->get('/portal/property-submissions/create')->assertDontSee('Your relationship to the property');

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
        $this->followingRedirects()->actingAs($this->landlord)->get(route('approvals.show', $a))->assertOk()->assertSee('Sunset Court')->assertDontSee('Title deed no.');
    }

    public function test_unregistered_owner_is_invited_and_submission_waits_for_registration_then_approval(): void
    {
        Mail::fake();
        $submission = app(PropertySubmissionService::class)->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'New Owner', 'landlord_contact' => 'new.owner@example.test']));

        $this->assertNull($submission->landlord_id);
        $this->assertSame(0, ApprovalRequest::where('subject_type', $submission->getMorphClass())->where('subject_id', $submission->id)->count());
        Mail::assertSent(\App\Mail\NotificationMail::class, fn ($mail) => $mail->hasTo('new.owner@example.test') && str_contains((string) $mail->actionUrl, '/register?type=landlord'));

        $registeredLandlord = $this->makeUser(Role::Landlord, ['email' => 'new.owner@example.test']);
        $this->assertSame(1, app(PropertySubmissionService::class)->linkInvitations($registeredLandlord));
        $this->assertSame($registeredLandlord->id, $submission->refresh()->landlord_id);
        $this->assertSame($registeredLandlord->id, $this->pendingApproval($submission->refresh())->approver_id);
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
        $this->followingRedirects()->actingAs($this->landlord)->get(route('approvals.show', $a))->assertOk()->assertSee('Accept')->assertSee('Decline');
    }

    public function test_typed_owner_name_matching_a_registered_landlord_routes_to_that_landlord(): void
    {
        $s = app(PropertySubmissionService::class)->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => strtoupper($this->landlord->name), 'landlord_contact' => $this->landlord->email]));
        $this->assertSame($this->landlord->id, $s->landlord_id);
        $this->assertSame($this->landlord->id, $this->pendingApproval($s)->approver_id);
    }

    public function test_unregistered_owner_emails_create_separate_invited_submissions(): void
    {
        Mail::fake();
        $svc = app(PropertySubmissionService::class);
        foreach (['one@example.test', 'two@example.test'] as $email) {
            $submission = $svc->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'Owner One', 'landlord_contact' => $email]));
            $this->assertNull($submission->landlord_id);
            Mail::assertSent(\App\Mail\NotificationMail::class, fn ($mail) => $mail->hasTo($email));
        }
        $this->assertSame(2, PropertySubmission::count());
    }

    public function test_unregistered_landlord_invitation_contains_registration_link(): void
    {
        Mail::fake();
        app(PropertySubmissionService::class)->submit($this->tenant, $this->data(['landlord_id' => null, 'landlord_name' => 'Owner X', 'landlord_contact' => 'x@example.test']));

        Mail::assertSent(\App\Mail\NotificationMail::class, fn ($mail) => $mail->hasTo('x@example.test') && str_contains((string) $mail->actionUrl, 'email=x%40example.test'));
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
