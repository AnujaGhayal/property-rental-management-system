<?php

namespace Tests\Feature\Workflows;

use App\Enums\InstalmentStatus;
use App\Enums\RentalStatus;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Models\AgreementAmendment;
use App\Models\AuditLog;
use App\Models\MidTermRequest;
use App\Models\Occupant;
use App\Models\Rental;
use App\Models\User;
use App\Services\MidTermRequestService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class MidTermRequestTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private User $landlord; private User $tenant; private Rental $rental; private $unit;

    protected function setUp(): void
    {
        parent::setUp(); $this->seedBase(); Carbon::setTestNow('2026-06-15 10:00:00');
        [$this->landlord, , $this->unit] = $this->marketplace();
        $this->tenant = $this->makeUser(Role::Tenant);
        $this->rental = $this->registerMidterm($this->unit, $this->tenant);
    }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function req(string $type, array $payload, array $o = []): MidTermRequest
    {
        return app(MidTermRequestService::class)->submit($this->tenant, $this->rental, $o + ['type' => $type, 'effective_date' => today()->addWeeks(2)->toDateString(),
            'details' => 'Please process this change for me.', 'payload' => $payload]);
    }

    private function approveAndSign(MidTermRequest $r): \App\Models\Agreement
    {
        $this->decide($this->pendingApproval($r, $this->landlord), 'approved');
        $am = $r->refresh()->amendmentAgreement;
        $this->signAs($am, $this->tenant); $this->signAs($am, $this->landlord);
        return $am->refresh();
    }

    public function test_submission_notifies_the_landlord_and_validates_by_type(): void
    {
        $r = $this->req('add_occupant', ['full_name' => 'Nora', 'relationship' => 'Spouse']);
        $this->assertSame(RequestStatus::Submitted, $r->status);
        $this->assertSame('mid_term_request', $this->pendingApproval($r, $this->landlord)->type->value);

        $bad = [
            ['add_occupant', []], ['remove_occupant', ['occupant_id' => 999]], ['change_rent', ['new_annual_rent' => 0]], ['change_rent', ['new_annual_rent' => '120000.00']],
            ['change_payment_plan', ['new_instalment_count' => 13]], ['early_termination', []], ['other', []], ['change_terms', []],
        ];
        foreach ($bad as [$type, $payload]) {
            try { $this->req($type, $payload); $this->fail("$type accepted bad payload"); } catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
        $this->assertSame(1, MidTermRequest::count());
    }

    public function test_common_field_validation(): void
    {
        foreach ([['effective_date' => today()->subDay()->toDateString()], ['effective_date' => $this->rental->end_date->copy()->addDay()->toDateString()], ['details' => 'short']] as $o) {
            try { $this->req('other', ['terms_text' => 'x'], $o); $this->fail(); } catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
    }

    public function test_only_the_tenant_of_the_rental_can_submit(): void
    {
        $this->expectException(AuthorizationException::class);
        app(MidTermRequestService::class)->submit($this->makeUser(Role::Tenant), $this->rental, ['type' => 'other', 'effective_date' => today()->addDay()->toDateString(), 'details' => 'Please process this.', 'payload' => ['terms_text' => 'x']]);
    }

    public function test_requests_are_refused_on_non_active_or_expired_rentals(): void
    {
        $this->rental->update(['status' => RentalStatus::Expired]);
        try { $this->req('other', ['terms_text' => 'x']); $this->fail('expired status'); } catch (ValidationException $e) { $this->assertArrayHasKey('rental', $e->errors()); }

        $this->rental->update(['status' => RentalStatus::Active]);
        Carbon::setTestNow($this->rental->end_date->copy()->addDay());
        try { $this->req('other', ['terms_text' => 'x'], ['effective_date' => today()->toDateString()]); $this->fail('after end date'); } catch (ValidationException $e) { $this->assertStringContainsString('expired', $e->errors()['rental'][0]); }
    }

    public function test_request_is_revalidated_at_approval_time(): void
    {
        $r = $this->req('other', ['terms_text' => 'Allow a pet cat'], ['effective_date' => today()->addDays(3)->toDateString()]);
        Carbon::setTestNow(today()->addDays(5)); // effective date has passed by the time the landlord looks
        $approval = $this->pendingApproval($r, $this->landlord);
        try { $this->decide($approval, 'approved'); $this->fail(); } catch (ValidationException $e) { $this->assertStringContainsString('Cannot approve', collect($e->errors())->flatten()->first()); }
        $this->assertSame(RequestStatus::Submitted, $r->refresh()->status, 'transaction rolled back');
        $this->assertSame('pending', $approval->refresh()->status->value);
    }

    public function test_approval_generates_an_amendment_without_touching_the_signed_original(): void
    {
        $orig = $this->rental->agreements()->first();
        $hash = $orig->content_hash;
        $r = $this->req('add_occupant', ['full_name' => 'Nora Test', 'relationship' => 'Spouse']);
        $this->decide($this->pendingApproval($r, $this->landlord), 'approved', 'fine');
        $r->refresh();
        $this->assertSame(RequestStatus::Accepted, $r->status);
        $am = $r->amendmentAgreement;
        $this->assertSame('amendment', $am->kind);
        $this->assertSame($orig->id, $am->parent_agreement_id);
        $this->assertSame(2, $am->version);
        $this->assertSame('pending_signatures', $am->status->value);
        $this->assertDatabaseHas('agreement_amendments', ['mid_term_request_id' => $r->id, 'amended_agreement_id' => $am->id, 'type' => 'add_occupant']);
        $this->assertSame('signed', $orig->refresh()->status->value, 'original stays signed until the amendment is signed');
        $this->assertSame($hash, $orig->content_hash);
        $this->assertSame(0, Occupant::count(), 'nothing applied before signatures');
    }

    public function test_add_and_remove_occupant_apply_after_signing_and_the_original_is_superseded(): void
    {
        $orig = $this->rental->agreements()->first();
        $r = $this->req('add_occupant', ['full_name' => 'Nora Test', 'relationship' => 'Spouse']);
        $this->approveAndSign($r);
        $this->assertSame(RequestStatus::Completed, $r->refresh()->status);
        $o = Occupant::firstOrFail();
        $this->assertSame('Nora Test', $o->full_name);
        $this->assertSame('superseded', $orig->refresh()->status->value);
        $this->assertNotNull($orig->locked_at, 'superseded version is retained, not deleted');

        $r2 = app(MidTermRequestService::class)->submit($this->tenant, $this->rental->refresh(), ['type' => 'remove_occupant', 'effective_date' => today()->addWeeks(3)->toDateString(), 'details' => 'Occupant is moving out.', 'payload' => ['occupant_id' => $o->id]]);
        $this->approveAndSign($r2);
        $this->assertNotNull($o->refresh()->moved_out_on);
        $this->assertSame(3, $this->rental->agreements()->count());
    }

    public function test_change_rent_rescales_only_unpaid_instalments(): void
    {
        $first = $this->rental->instalments()->first();
        $first->update(['status' => InstalmentStatus::Paid, 'paid_amount' => $first->amount]);
        $r = $this->req('change_rent', ['new_annual_rent' => '132000.00']);
        $this->approveAndSign($r);
        $this->assertSame('132000.00', (string) $this->rental->refresh()->annual_rent);
        $this->assertSame('30000.00', (string) $first->refresh()->amount, 'paid instalments are never rewritten');
        $eff = today()->addWeeks(2);
        $this->assertSame(['30000.00', '33000.00', '33000.00'], $this->rental->instalments()->where('id', '!=', $first->id)->orderBy('due_date')->get()->map(fn ($i) => (string) $i->amount)->all(),
            'only instalments due on/after the effective date are rescaled');
    }

    public function test_change_payment_plan_replans_the_remaining_balance(): void
    {
        $this->rental->instalments()->first()->update(['status' => InstalmentStatus::Paid, 'paid_amount' => '30000']);
        $eff = today()->addDay();
        $before = $this->rental->instalments()->where('status', 'scheduled')->whereDate('due_date', '>=', $eff)->sum('amount');
        $r = $this->req('change_payment_plan', ['new_instalment_count' => 3, 'end_date' => $this->rental->end_date->toDateString()], ['effective_date' => $eff->toDateString()]);
        $this->approveAndSign($r);
        $revised = $this->rental->refresh()->instalments()->where('label', 'like', 'Revised%')->get();
        $this->assertCount(3, $revised);
        $this->assertEquals((float) $before, round($revised->sum('amount'), 2), 'the balance is preserved exactly');
        $this->assertSame(2, $this->rental->instalments()->where('status', 'cancelled')->count(), 'only the re-planned instalments are cancelled');
        $this->assertSame(1, $this->rental->instalments()->where('status', 'scheduled')->where('label', 'not like', 'Revised%')->count(), 'the instalment due before the effective date is untouched');
    }

    public function test_early_termination_is_separate_from_expiry(): void
    {
        $eff = today()->addMonth();
        $r = $this->req('early_termination', ['reason' => 'Relocating abroad'], ['effective_date' => $eff->toDateString()]);
        $this->approveAndSign($r);
        $this->rental->refresh();
        $this->assertSame(RentalStatus::Terminated, $this->rental->status);
        $this->assertSame($eff->toDateString(), $this->rental->termination_effective_date->toDateString());
        $this->assertSame(UnitStatus::Occupied, $this->unit->refresh()->status, 'unit is held until the effective date');
        $this->assertSame(0, $this->rental->instalments()->where('status', 'scheduled')->whereDate('due_date', '>', $eff)->count());
        Carbon::setTestNow($eff->copy()->addDay());
        app(\App\Services\RentalLifecycleService::class)->syncAll();
        $this->assertSame(UnitStatus::Available, $this->unit->refresh()->status);
        $this->assertSame(RentalStatus::Terminated, $this->rental->refresh()->status, 'stays terminated, never "expired"');
    }

    public function test_rejection_and_info_request_do_not_create_amendments(): void
    {
        $r = $this->req('other', ['terms_text' => 'Install a satellite dish']);
        $this->decide($this->pendingApproval($r, $this->landlord), 'info_requested', 'Where would it be installed?');
        $this->assertSame(RequestStatus::InfoRequested, $r->refresh()->status);
        app(MidTermRequestService::class)->respond($r, $this->tenant, 'On the balcony railing');
        $this->decide($this->pendingApproval($r, $this->landlord), 'rejected', 'Not permitted by the building');
        $this->assertSame(RequestStatus::Rejected, $r->refresh()->status);
        $this->assertSame(0, AgreementAmendment::count());
        $this->assertSame(1, $this->rental->agreements()->count());
    }

    public function test_every_step_is_audited(): void
    {
        $r = $this->req('add_occupant', ['full_name' => 'Nora Test', 'relationship' => 'Spouse']);
        $this->decide($this->pendingApproval($r, $this->landlord), 'approved');
        foreach (['mid_term_request.created', 'approval.requested', 'approval.approved', 'agreement.created'] as $action) {
            $this->assertTrue(AuditLog::where('action', $action)->exists(), "missing audit: $action");
        }
    }

    public function test_change_payment_plan_to_monthly_makes_one_payment_per_remaining_month(): void
    {
        $eff = today()->addDay();
        $before = $this->rental->instalments()->where('status', 'scheduled')->whereDate('due_date', '>=', $eff)->sum('amount');
        $r = $this->req('change_payment_plan', ['new_instalment_count' => 'monthly', 'end_date' => $this->rental->end_date->toDateString()], ['effective_date' => $eff->toDateString()]);
        $this->approveAndSign($r);
        $revised = $this->rental->refresh()->instalments()->where('label', 'like', 'Revised%')->get();
        $months = max(1, (int) ceil($eff->copy()->startOfDay()->floatDiffInMonths($this->rental->end_date->copy()->addDay())));
        $this->assertGreaterThan(1, $revised->count());
        $this->assertCount($months, $revised);
        $this->assertEquals((float) $before, round($revised->sum('amount'), 2));
    }

    public function test_payment_plan_request_uses_the_tenants_end_date_to_finish_paying(): void
    {
        $eff = today()->addDay();
        $end = $eff->copy()->addMonthsNoOverflow(3)->subDay();                     // pay everything within 3 months, well before the agreement ends
        $before = $this->rental->instalments()->where('status', 'scheduled')->whereDate('due_date', '>=', $eff)->sum('amount');
        $r = $this->req('change_payment_plan', ['new_instalment_count' => 'monthly', 'end_date' => $end->toDateString()], ['effective_date' => $eff->toDateString()]);
        $this->approveAndSign($r);
        $revised = $this->rental->refresh()->instalments()->where('label', 'like', 'Revised%')->orderBy('due_date')->get();
        $this->assertCount(3, $revised, 'monthly over a 3-month window');
        $this->assertTrue($revised->last()->due_date->lte($end));
        $this->assertSame($end->toDateString(), $revised->last()->period_end->toDateString());
        $this->assertEquals((float) $before, round($revised->sum('amount'), 2));
    }

    public function test_payment_plan_request_needs_an_end_date_inside_the_agreement(): void
    {
        $eff = today()->addDay();
        foreach ([[], ['end_date' => $this->rental->end_date->copy()->addDay()->toDateString()]] as $extra) {
            try { $this->req('change_payment_plan', ['new_instalment_count' => 2] + $extra, ['effective_date' => $eff->toDateString()]); $this->fail('accepted'); }
            catch (ValidationException $e) { $this->assertArrayHasKey('payload.end_date', $e->errors()); }
        }
    }
}
