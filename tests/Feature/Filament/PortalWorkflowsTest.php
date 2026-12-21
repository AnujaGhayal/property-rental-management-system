<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Filament\Resources\ApprovalRequests\Pages\ListApprovalRequests;
use App\Filament\Resources\MidTermRequests\Pages\CreateMidTermRequest;
use App\Filament\Resources\MidTermRequests\Pages\ListMidTermRequests;
use App\Filament\Resources\RentalApplications\Pages\CreateRentalApplication;
use App\Filament\Resources\RentalApplications\Pages\ListRentalApplications;
use App\Filament\Resources\RentalApplications\Pages\ViewRentalApplication;
use App\Filament\Resources\RenewalRequests\Pages\CreateRenewalRequest;
use App\Filament\Resources\RenewalRequests\Pages\ListRenewalRequests;
use App\Filament\Resources\Agreements\Pages\ListAgreements;
use App\Filament\Resources\Agreements\Pages\ViewAgreement;
use App\Models\ApprovalRequest;
use App\Models\MidTermRequest;
use App\Models\RentalApplication;
use App\Models\RenewalRequest;
use App\Models\Unit;
use App\Models\User;
use App\Services\RentalApplicationService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class PortalWorkflowsTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private User $landlord; private User $other; private User $tenant; private User $tenant2; private User $admin; private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase();
        Carbon::setTestNow('2026-06-15 10:00:00');
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        [$this->landlord, , $this->unit] = $this->marketplace();
        [$this->other] = $this->marketplace();
        $this->tenant = $this->makeUser(Role::Tenant);
        $this->tenant2 = $this->makeUser(Role::Tenant);
        $this->admin = $this->admin();
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function applicationForm(Unit $unit, array $over = []): array
    {
        return $over + ['unit_id' => $unit->id, 'desired_start_date' => today()->addWeeks(3)->toDateString(), 'duration_months' => 12, 'instalment_count' => 4, 'occupants_count' => 2,
            'has_pets' => false, 'employer' => 'Acme LLC', 'monthly_income' => 25000, 'message' => 'Looking forward.', 'confirm' => true];
    }

    // ---------- New Rental applications ----------

    public function test_tenant_submits_an_application_through_the_form(): void
    {
        $this->actingAs($this->tenant);
        Livewire::test(CreateRentalApplication::class)->fillForm($this->applicationForm($this->unit))->call('create')->assertHasNoFormErrors();
        $app = RentalApplication::firstOrFail();
        $this->assertSame($this->tenant->id, $app->tenant_id);
        $this->assertSame($this->landlord->id, $app->landlord_id);
        $this->assertSame(4, $app->instalment_count);
        $this->assertSame('reserved', $this->unit->refresh()->status->value);
        $this->assertDatabaseHas('approval_requests', ['type' => 'new_rental', 'approver_id' => $this->landlord->id, 'status' => 'pending']);
    }

    public function test_application_form_validates_and_blocks_unavailable_units_and_bad_terms(): void
    {
        $this->actingAs($this->tenant);
        Livewire::test(CreateRentalApplication::class)->fillForm(['unit_id' => null, 'confirm' => false])->call('create')
            ->assertHasFormErrors(['unit_id' => 'required', 'confirm']);
        // employer and income are optional for everyone
        Livewire::test(CreateRentalApplication::class)->fillForm(['employer' => null, 'monthly_income' => null])->call('create')->assertHasNoFormErrors(['monthly_income', 'employer']);
        Livewire::test(CreateRentalApplication::class)->fillForm(['monthly_income' => null])->call('create')->assertHasNoFormErrors(['monthly_income']);
        Livewire::test(CreateRentalApplication::class)->fillForm($this->applicationForm($this->unit, ['desired_start_date' => today()->subDay()->toDateString()]))->call('create')->assertHasFormErrors(['desired_start_date']);
        $this->assertSame(0, RentalApplication::count());

        // another tenant grabs the unit between page load and submit -> inline "no longer available" error
        $component = Livewire::test(CreateRentalApplication::class)->fillForm($this->applicationForm($this->unit));
        app(RentalApplicationService::class)->submit($this->tenant2, $this->unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 1]);
        $component->call('create')->assertHasFormErrors(['unit_id']);
        $this->assertSame(1, RentalApplication::count());
    }

    public function test_application_visibility_is_scoped_to_the_parties(): void
    {
        $mine = app(RentalApplicationService::class)->submit($this->tenant, $this->unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 2]);
        $unit2 = $this->makeUnit($this->other->properties()->first());
        $theirs = app(RentalApplicationService::class)->submit($this->tenant2, $unit2, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 2]);

        $this->actingAs($this->tenant);
        Livewire::test(ListRentalApplications::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);
        $this->get('/portal/rental-applications/'.$theirs->id)->assertNotFound();
        $this->actingAs($this->landlord);
        Livewire::test(ListRentalApplications::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);
        $this->get('/portal/rental-applications/'.$mine->id)->assertOk()->assertSee($this->tenant->name)->assertDontSee('Occupants');
        $this->get('/portal/rental-applications/'.$theirs->id)->assertNotFound();
        $this->actingAs($this->admin);
        Livewire::test(ListRentalApplications::class)->assertCanSeeTableRecords([$mine, $theirs]);
        $this->get('/portal/rental-applications/'.$mine->id)->assertOk();
    }

    public function test_tenant_withdraws_and_responds_to_information_requests(): void
    {
        $app = app(RentalApplicationService::class)->submit($this->tenant, $this->unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 2]);
        $this->decide($this->pendingApproval($app, $this->landlord), 'info_requested', 'Please send your salary certificate.');
        $this->actingAs($this->tenant);
        Livewire::test(ViewRentalApplication::class, ['record' => $app->id])->assertActionVisible('respond')->callAction('respond', ['response' => 'Attached in the portal.'])->assertHasNoActionErrors();
        $this->assertSame('submitted', $app->refresh()->status->value);
        Livewire::test(ListRentalApplications::class)->callTableAction('withdraw', $app);
        $this->assertSame('withdrawn', $app->refresh()->status->value);
        $this->assertSame('available', $this->unit->refresh()->status->value);
        // landlord has no withdraw / respond
        $this->actingAs($this->landlord);
        Livewire::test(ViewRentalApplication::class, ['record' => $app->id])->assertActionHidden('withdraw')->assertActionHidden('respond');
    }

    // ---------- Approvals ----------

    public function test_approvals_are_scoped_and_staff_can_intervene_with_a_reason(): void
    {
        $app = app(RentalApplicationService::class)->submit($this->tenant, $this->unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 2]);
        $approval = $this->pendingApproval($app, $this->landlord);
        $this->actingAs($this->other);
        Livewire::test(ListApprovalRequests::class)->assertCanNotSeeTableRecords([$approval]);
        $this->actingAs($this->tenant2);
        Livewire::test(ListApprovalRequests::class)->assertCanNotSeeTableRecords([$approval]);
        $this->actingAs($this->tenant);   // requester
        Livewire::test(ListApprovalRequests::class)->assertCanSeeTableRecords([$approval])->assertTableActionHidden('review', $approval)->assertTableActionHidden('intervene', $approval)
            ->assertTableActionHidden('resend', $approval);   // tenants no longer resend notifications
        $this->post(route('approvals.resend', $approval))->assertForbidden();
        $this->actingAs($this->landlord);
        Livewire::test(ListApprovalRequests::class)->assertTableActionVisible('review', $approval)->assertTableActionHidden('intervene', $approval);
        $this->assertSame(1, \App\Filament\Resources\ApprovalRequests\ApprovalRequestResource::myPendingQuery()->count());

        $this->actingAs($this->admin);
        Livewire::test(ListApprovalRequests::class)->assertCanSeeTableRecords([$approval])->assertTableActionVisible('intervene', $approval)
            ->callTableAction('intervene', $approval, ['decision' => 'approved', 'comment' => null, 'reason' => 'x'])->assertHasTableActionErrors(['reason']);
        $this->assertSame('pending', $approval->refresh()->status->value);
        Livewire::test(ListApprovalRequests::class)->callTableAction('intervene', $approval, ['decision' => 'approved', 'comment' => 'Approved on behalf.', 'reason' => 'Landlord is travelling and asked us to proceed.']);
        if ($approval->refresh()->status->value !== 'approved') $this->fail(json_encode(session('filament.notifications')));
        $this->assertSame('approved', $approval->refresh()->status->value);
        $this->assertSame($this->admin->id, $approval->decided_by);
        $this->assertSame('accepted', $app->refresh()->status->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'approval.approved', 'reason' => 'Landlord is travelling and asked us to proceed.']);

        // signing approvals can never be intervened upon
        $signing = ApprovalRequest::where('type', 'agreement_signing')->firstOrFail();
        Livewire::test(ListApprovalRequests::class)->assertTableActionHidden('intervene', $signing);
        $this->actingAs($this->admin([]));
    }

    // ---------- Agreements ----------

    public function test_agreement_sign_link_and_party_scoping(): void
    {
        $app = app(RentalApplicationService::class)->submit($this->tenant, $this->unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 2]);
        $this->decide($this->pendingApproval($app, $this->landlord), 'approved');
        $agreement = $app->refresh()->rental->agreements()->firstOrFail();
        $signing = $this->pendingApproval($agreement, $this->tenant);
        $this->actingAs($this->tenant);
        Livewire::test(ViewAgreement::class, ['record' => $agreement->id])->assertActionVisible('sign')->assertActionHidden('request_signatures')->assertActionDoesNotExist('upload')->assertSee($agreement->reference);
        // the Document, Attachments and Amendments sections are hidden for every role
        $this->get('/portal/agreements/'.$agreement->id)->assertOk()->assertDontSee('Open printable version')->assertDontSee('No amendments.')->assertDontSee('No documents attached.')->assertSee('Signatures');
        $this->actingAs($this->landlord)->get('/portal/agreements/'.$agreement->id)->assertOk()->assertDontSee('Open printable version')->assertDontSee('No amendments.')->assertDontSee('No documents attached.');
        $this->actingAs($this->admin)->get('/portal/agreements/'.$agreement->id)->assertOk()->assertDontSee('Open printable version')->assertDontSee('No amendments.');
        $this->actingAs($this->tenant);
        Livewire::test(ListAgreements::class)->assertCanSeeTableRecords([$agreement]);
        $this->assertSame(route('approvals.show', $signing), \App\Filament\Resources\Agreements\AgreementResource::signAction()->record($agreement)->getUrl());
        $this->actingAs($this->other);
        $this->get('/portal/agreements/'.$agreement->id)->assertNotFound();
        $this->actingAs($this->admin);
        Livewire::test(ViewAgreement::class, ['record' => $agreement->id])->assertActionHidden('sign')->assertActionDoesNotExist('upload')->assertActionHidden('request_signatures');   // the upload button was removed for everyone
        // read-only: no edit/delete routes
        $this->assertFalse(\App\Filament\Resources\Agreements\AgreementResource::canEdit($agreement));
        $this->assertFalse(\App\Filament\Resources\Agreements\AgreementResource::canDelete($agreement));
    }

    // ---------- Renewals ----------

    private function expiringRental()
    {
        $start = today()->addDays(25)->subYear()->addDay();
        return $this->registerMidterm($this->unit, $this->tenant, null, ['original_start_date' => $start->toDateString(), 'end_date' => today()->addDays(25)->toDateString(), 'instalment_count' => 2]);
    }

    public function test_renewal_counter_offer_round_trip(): void
    {
        $rental = $this->expiringRental();
        $this->actingAs($this->tenant);
        Livewire::test(CreateRenewalRequest::class)->fillForm(['rental_id' => $rental->id, 'proposed_start_date' => $rental->end_date->copy()->addDay()->toDateString(), 'duration_months' => 12,
            'proposed_annual_rent' => '126000.00', 'proposed_security_deposit' => '6000.00', 'proposed_instalment_count' => 4, 'message' => 'Happy to stay.'])
            ->call('create')->assertHasNoFormErrors();
        $req = RenewalRequest::firstOrFail();
        $this->assertSame('submitted', $req->status->value);
        $this->assertSame($rental->end_date->copy()->addYear()->toDateString(), $req->proposed_end_date->toDateString());

        // a start date inside the current term is rejected inline
        Livewire::test(CreateRenewalRequest::class)->fillForm(['rental_id' => $rental->id, 'proposed_start_date' => $rental->end_date->toDateString(), 'duration_months' => 12,
            'proposed_annual_rent' => '126000.00', 'proposed_security_deposit' => '6000.00', 'proposed_instalment_count' => 4])->call('create')->assertHasFormErrors(['proposed_start_date']);

        $this->actingAs($this->other);
        Livewire::test(ListRenewalRequests::class)->assertCanNotSeeTableRecords([$req]);
        $this->actingAs($this->landlord);
        Livewire::test(ListRenewalRequests::class)->assertCanSeeTableRecords([$req])->assertTableActionVisible('review', $req)->assertTableActionVisible('counter', $req)
            ->callTableAction('counter', $req, ['start_date' => $req->proposed_start_date->toDateString(), 'duration_months' => 12, 'annual_rent' => '122000.00', 'security_deposit' => '6000.00', 'instalment_count' => 2, 'note' => 'A bit lower.']);
        $req->refresh();
        $this->assertSame('counteroffered', $req->status->value);
        $this->assertSame('122000.00', (string) $req->counter_annual_rent);

        $this->actingAs($this->tenant);
        Livewire::test(ListRenewalRequests::class)->assertTableActionVisible('accept_counter', $req)->assertTableActionVisible('decline_counter', $req)->assertTableActionHidden('counter', $req)
            ->callTableAction('accept_counter', $req);
        $req->refresh();
        $this->assertSame('accepted', $req->status->value);
        $this->assertNotNull($req->new_rental_id);
        $this->assertSame('122000.00', (string) $req->newRental->annual_rent);
        $this->get('/portal/renewal-requests/'.$req->id)->assertOk()->assertSee($req->newRental->currentAgreement()->reference);
    }

    public function test_tenant_can_decline_a_counter_offer_and_inactive_rentals_are_not_offered(): void
    {
        $rental = $this->expiringRental();
        $req = app(\App\Services\RenewalService::class)->submit($this->tenant, $rental, ['proposed_start_date' => $rental->end_date->copy()->addDay()->toDateString(), 'duration_months' => 12,
            'proposed_annual_rent' => '126000', 'proposed_security_deposit' => '6000', 'proposed_instalment_count' => 4]);
        app(\App\Services\RenewalService::class)->counterOffer($req, $this->landlord, ['start_date' => $req->proposed_start_date->toDateString(), 'duration_months' => 12, 'annual_rent' => '130000', 'instalment_count' => 4]);
        $this->actingAs($this->tenant);
        Livewire::test(ListRenewalRequests::class)->callTableAction('decline_counter', $req);
        $this->assertSame('rejected', $req->refresh()->status->value);
        // the rental now has no renewal in flight but the form must not list non-eligible rentals (e.g. one that is far from expiry)
        $this->assertCount(1, \App\Filament\Resources\RenewalRequests\RenewalRequestResource::eligibleRentals($this->tenant));
        $rental->update(['status' => 'expired']);
        $this->assertCount(0, \App\Filament\Resources\RenewalRequests\RenewalRequestResource::eligibleRentals($this->tenant));
    }

    // ---------- Mid-term Requests ----------

    public function test_midterm_request_form_is_type_conditional_and_validated(): void
    {
        $rental = $this->registerMidterm($this->unit, $this->tenant);
        $this->actingAs($this->tenant);
        $base = ['rental_name' => $rental->unit->full_label, 'effective_date' => today()->addWeeks(2)->toDateString(), 'details' => 'Please process this change for me.'];

        Livewire::test(CreateMidTermRequest::class)->fillForm($base + ['type' => 'add_occupant', 'title' => 'Add spouse', 'payload' => ['relationship' => 'spouse']])->call('create')->assertHasFormErrors(['payload.full_name']);
        Livewire::test(CreateMidTermRequest::class)->fillForm($base + ['type' => 'change_rent', 'title' => 'Rent', 'payload' => ['new_annual_rent' => 0]])->call('create')->assertHasFormErrors();
        Livewire::test(CreateMidTermRequest::class)->fillForm($base + ['type' => 'early_termination', 'title' => 'Leave', 'payload' => []])->call('create')->assertHasFormErrors(['payload.reason']);
        Livewire::test(CreateMidTermRequest::class)->fillForm($base + ['type' => 'other', 'title' => 'Other', 'payload' => []])->call('create')->assertHasFormErrors(['payload.terms_text']);
        Livewire::test(CreateMidTermRequest::class)->fillForm($base + ['type' => 'change_payment_plan', 'payment_plan' => 'fixed', 'payload' => []])->call('create')->assertHasFormErrors(['payload.new_instalment_count']);   // Fixed needs a number of instalments
        $this->assertSame(0, MidTermRequest::count());

        Livewire::test(CreateMidTermRequest::class)->fillForm($base + ['type' => 'add_occupant', 'title' => 'Add spouse', 'payload' => ['full_name' => 'Nora Test', 'relationship' => 'spouse', 'nationality' => 'UAE', 'junk' => 'x']])
            ->call('create')->assertHasNoFormErrors();
        $req = MidTermRequest::firstOrFail();
        $this->assertEqualsCanonicalizing(['full_name' => 'Nora Test', 'relationship' => 'spouse', 'nationality' => 'UAE'], $req->payload);

        // landlord scoping + review action; other landlord sees nothing
        $this->actingAs($this->landlord);
        Livewire::test(ListMidTermRequests::class)->assertCanSeeTableRecords([$req])->assertTableActionVisible('review', $req);
        $this->actingAs($this->other);
        Livewire::test(ListMidTermRequests::class)->assertCanNotSeeTableRecords([$req]);
        $this->actingAs($this->tenant2);
        Livewire::test(ListMidTermRequests::class)->assertCanNotSeeTableRecords([$req]);
    }

    public function test_midterm_requests_cannot_target_expired_or_foreign_rentals(): void
    {
        $rental = $this->registerMidterm($this->unit, $this->tenant);
        $rental->update(['status' => 'expired']);
        $this->actingAs($this->tenant);
        Livewire::test(CreateMidTermRequest::class)->fillForm(['rental_name' => $rental->unit->full_label, 'type' => 'other', 'title' => 'x', 'effective_date' => today()->addWeek()->toDateString(),
            'details' => 'Please process this change for me.', 'payload' => ['terms_text' => 'x']])->call('create')->assertHasFormErrors(['rental_name']);
        $this->assertSame(0, MidTermRequest::count());
        $this->assertCount(0, \App\Filament\Resources\MidTermRequests\MidTermRequestResource::eligibleRentals());
        $this->actingAs($this->tenant2);
        $this->assertCount(0, \App\Filament\Resources\MidTermRequests\MidTermRequestResource::eligibleRentals());
        $rental->update(['status' => 'active']);
        $this->assertCount(0, \App\Filament\Resources\MidTermRequests\MidTermRequestResource::eligibleRentals());
    }

    public function test_every_view_page_and_dashboard_table_renders_for_each_party(): void
    {
        $rental = $this->expiringRental();
        $unit2 = $this->makeUnit($this->other->properties()->first());
        $app = app(RentalApplicationService::class)->submit($this->tenant2, $unit2, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 2]);
        $renewal = app(\App\Services\RenewalService::class)->submit($this->tenant, $rental, ['proposed_start_date' => $rental->end_date->copy()->addDay()->toDateString(), 'duration_months' => 12,
            'proposed_annual_rent' => '126000', 'proposed_security_deposit' => '6000', 'proposed_instalment_count' => 4]);
        $mid = app(\App\Services\MidTermRequestService::class)->submit($this->tenant, $rental, ['type' => 'other', 'effective_date' => today()->addWeek()->toDateString(),
            'details' => 'Please process this change.', 'payload' => ['terms_text' => 'Another change']]);
        $agreement = $rental->agreements()->firstOrFail();
        $super = $this->makeUser(Role::Superadmin);

        $pages = [
            [$renewal, '/portal/renewal-requests/', [$this->tenant, $this->landlord, $this->admin, $super]],
            [$mid, '/portal/mid-term-requests/', [$this->tenant, $this->landlord, $this->admin, $super]],
            [$app, '/portal/rental-applications/', [$this->tenant2, $this->other, $this->admin, $super]],
            [$agreement, '/portal/agreements/', [$this->tenant, $this->landlord, $this->admin, $super]],
        ];
        foreach ($pages as [$record, $base, $users]) {
            foreach ($users as $u) $this->actingAs($u)->get($base.$record->id)->assertOk();
        }
        foreach ([$this->tenant, $this->landlord, $this->admin, $super] as $u) {
            $this->actingAs($u)->get('/portal')->assertOk();
            $this->actingAs($u)->get('/portal/approvals')->assertOk();
            $this->actingAs($u)->get('/portal/notifications')->assertOk();
        }
        $this->actingAs($this->tenant);
        Livewire::test(\App\Filament\Widgets\UpcomingExpirationsTable::class)->assertCanSeeTableRecords([$rental]);
        Livewire::test(\App\Filament\Widgets\TenantRecentPaymentsTable::class)->assertOk();
        $this->actingAs($this->landlord);
        Livewire::test(\App\Filament\Widgets\UpcomingExpirationsTable::class)->assertCanSeeTableRecords([$rental]);
        $this->actingAs($this->other);
        Livewire::test(\App\Filament\Widgets\UpcomingExpirationsTable::class)->assertCanNotSeeTableRecords([$rental]);
        $this->actingAs($this->admin);
        Livewire::test(\App\Filament\Widgets\AdminPendingVerificationsTable::class)->assertOk();
        $this->actingAs($super);
        Livewire::test(\App\Filament\Widgets\SuperadminAuditTable::class)->assertOk();
    }
}
