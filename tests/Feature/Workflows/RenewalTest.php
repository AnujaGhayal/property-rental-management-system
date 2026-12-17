<?php

namespace Tests\Feature\Workflows;

use App\Enums\RentalStatus;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\Rental;
use App\Models\RenewalRequest;
use App\Models\User;
use App\Services\RentalLifecycleService;
use App\Services\RenewalService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class RenewalTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private User $landlord; private User $tenant; private Rental $rental; private $unit;

    protected function setUp(): void
    {
        parent::setUp(); $this->seedBase(); Carbon::setTestNow('2026-06-15 10:00:00');
        [$this->landlord, , $this->unit] = $this->marketplace();
        $this->tenant = $this->makeUser(Role::Tenant);
        // existing rental that ends in 20 days
        $this->rental = $this->registerMidterm($this->unit, $this->tenant, null, ['original_start_date' => today()->addDays(20)->subYear()->addDay()->toDateString(), 'end_date' => today()->addDays(20)->toDateString(), 'instalment_count' => 2]);
    }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function data(array $o = []): array
    {
        return $o + ['proposed_start_date' => $this->rental->end_date->copy()->addDay()->toDateString(), 'duration_months' => 12, 'proposed_annual_rent' => '126000.00', 'proposed_security_deposit' => '6000.00', 'proposed_instalment_count' => 3, 'message' => 'Renew please'];
    }
    private function submit(array $o = []): RenewalRequest { return app(RenewalService::class)->submit($this->tenant, $this->rental, $this->data($o)); }

    public function test_tenant_submits_a_renewal_and_end_date_is_calculated(): void
    {
        $r = $this->submit();
        $this->assertSame(RequestStatus::Submitted, $r->status);
        $this->assertSame($this->rental->end_date->copy()->addDay()->addYear()->subDay()->toDateString(), $r->proposed_end_date->toDateString());
        $this->assertSame('new_rental' === 'x' ? '' : 'renewal', $this->pendingApproval($r, $this->landlord)->type->value);
    }

    public function test_submission_rules(): void
    {
        $bad = [
            'starts before current term ends' => [['proposed_start_date' => $this->rental->end_date->toDateString()], 'proposed_start_date'],
            'zero rent' => [['proposed_annual_rent' => 0], 'proposed_annual_rent'],
            'negative deposit' => [['proposed_security_deposit' => -1], 'proposed_security_deposit'],
            '13 instalments' => [['proposed_instalment_count' => 13], 'proposed_instalment_count'],
            'instalments beyond months' => [['duration_months' => 2, 'proposed_instalment_count' => 3], 'proposed_instalment_count'],
            'duration 0' => [['duration_months' => 0], 'duration_months'],
        ];
        foreach ($bad as $n => [$o, $f]) {
            try { $this->submit($o); $this->fail($n); } catch (ValidationException $e) { $this->assertArrayHasKey($f, $e->errors(), $n); }
        }
    }

    public function test_only_the_tenant_of_an_active_unexpired_rental_within_the_window(): void
    {
        $other = $this->makeUser(Role::Tenant);
        $this->expectException(AuthorizationException::class);
        app(RenewalService::class)->submit($other, $this->rental, $this->data());
    }

    public function test_expired_or_far_off_rentals_cannot_be_renewed_and_duplicates_are_blocked(): void
    {
        $this->submit();
        try { $this->submit(); $this->fail('duplicate'); } catch (ValidationException $e) { $this->assertArrayHasKey('rental', $e->errors()); }

        Carbon::setTestNow($this->rental->end_date->copy()->addDay());
        $this->rental->update(['status' => RentalStatus::Expired]);
        $this->expectException(ValidationException::class);
        app(RenewalService::class)->submit($this->tenant, $this->rental->refresh(), $this->data());
    }

    public function test_window_is_enforced(): void
    {
        $this->rental->update(['end_date' => today()->addDays(200), 'start_date' => today()->subMonths(5)]);
        $this->expectException(ValidationException::class);
        $this->submit(['proposed_start_date' => today()->addDays(201)->toDateString()]);
    }

    public function test_approval_creates_a_new_linked_rental_and_agreement_and_preserves_history(): void
    {
        $oldAgreement = $this->rental->agreements()->first();
        $oldHash = $oldAgreement->content_hash;
        $req = $this->submit();
        $this->decide($this->pendingApproval($req, $this->landlord), 'approved');

        $req->refresh();
        $this->assertSame(RequestStatus::Accepted, $req->status);
        $new = $req->newRental;
        $this->assertSame('Renewal', $new->type->value);
        $this->assertSame($this->rental->id, $new->previous_rental_id);
        $this->assertSame(RentalStatus::PendingAgreement, $new->status);
        $this->assertSame('126000.00', (string) $new->annual_rent);
        $this->assertSame(3, $new->instalments()->count());
        $this->assertSame(1, $new->nextRental()->count() + 1);

        $ag = $new->agreements()->first();
        $this->assertSame('renewal', $ag->kind);
        $this->assertSame($oldAgreement->id, $ag->parent_agreement_id, 'new agreement links to the previous one');
        // previous rental & agreement untouched
        $this->assertSame(RentalStatus::Active, $this->rental->refresh()->status);
        $this->assertSame('signed', $oldAgreement->refresh()->status->value);
        $this->assertSame($oldHash, $oldAgreement->content_hash);
        $this->assertSame('120000.00', (string) $this->rental->annual_rent);

        $this->signAs($ag, $this->tenant); $this->signAs($ag, $this->landlord);
        $this->assertSame(RentalStatus::PendingStart, $new->refresh()->status);
    }

    public function test_renewal_goes_live_on_its_start_date_and_the_old_rental_becomes_renewed(): void
    {
        $req = $this->submit();
        $this->decide($this->pendingApproval($req, $this->landlord), 'approved');
        $new = $req->refresh()->newRental; $ag = $new->agreements()->first();
        $this->signAs($ag, $this->tenant); $this->signAs($ag, $this->landlord);
        $this->assertNotNull($new->deposit_received_at, 'unchanged deposit is carried over');

        $svc = app(RentalLifecycleService::class);
        Carbon::setTestNow($this->rental->end_date->copy()->addDay());
        $svc->syncAll();
        $this->assertSame(RentalStatus::Active, $new->refresh()->status);
        $this->assertSame(RentalStatus::Renewed, $this->rental->refresh()->status);
    }

    public function test_increased_deposit_must_be_topped_up_before_activation(): void
    {
        $req = $this->submit(['proposed_security_deposit' => '9000.00']);
        $this->decide($this->pendingApproval($req, $this->landlord), 'approved');
        $this->assertNull($req->refresh()->newRental->deposit_received_at);
    }

    public function test_rejection_and_info_request(): void
    {
        $req = $this->submit();
        $this->decide($this->pendingApproval($req, $this->landlord), 'info_requested', 'Is the rent negotiable?');
        $this->assertSame(RequestStatus::InfoRequested, $req->refresh()->status);
        app(RenewalService::class)->respond($req, $this->tenant, 'Yes, up to 124,000 is fine');
        $this->assertSame(RequestStatus::Submitted, $req->refresh()->status);
        $this->decide($this->pendingApproval($req, $this->landlord), 'rejected', 'We are selling the unit');
        $this->assertSame(RequestStatus::Rejected, $req->refresh()->status);
        $this->assertNull($req->new_rental_id);
        $this->assertSame(1, Rental::count());
    }

    public function test_counter_offer_accepted_by_the_tenant_creates_the_renewal_with_countered_terms(): void
    {
        $req = $this->submit();
        $svc = app(RenewalService::class);
        try { $svc->counterOffer($req, $this->makeUser(Role::Landlord), ['duration_months' => 12, 'annual_rent' => 130000]); $this->fail(); } catch (AuthorizationException) { $this->addToAssertionCount(1); }
        try { $svc->counterOffer($req, $this->landlord, ['duration_months' => 12, 'annual_rent' => 0]); $this->fail(); } catch (ValidationException) { $this->addToAssertionCount(1); }

        $svc->counterOffer($req, $this->landlord, ['duration_months' => 12, 'annual_rent' => '130000.00', 'security_deposit' => '6500.00', 'instalment_count' => 2], 'Market rent went up');
        $req->refresh();
        $this->assertSame(RequestStatus::Counteroffered, $req->status);
        $this->assertSame(0, \App\Models\ApprovalRequest::where('status', 'pending')->where('type', 'renewal')->count());

        try { $svc->respondToCounter($req, $this->makeUser(Role::Tenant), true); $this->fail(); } catch (AuthorizationException) { $this->addToAssertionCount(1); }
        $svc->respondToCounter($req, $this->tenant, true);
        $new = $req->refresh()->newRental;
        $this->assertSame('130000.00', (string) $new->annual_rent);
        $this->assertSame(2, $new->instalments()->count());
        $this->assertSame('65000.00', (string) $new->instalments->first()->amount);
        $this->assertSame(RequestStatus::Accepted, $req->status);
    }

    public function test_counter_offer_declined(): void
    {
        $req = $this->submit();
        app(RenewalService::class)->counterOffer($req, $this->landlord, ['duration_months' => 12, 'annual_rent' => '135000', 'instalment_count' => 1]);
        app(RenewalService::class)->respondToCounter($req->refresh(), $this->tenant, false);
        $this->assertSame(RequestStatus::Rejected, $req->refresh()->status);
        $this->assertSame(1, Rental::count());
    }

    public function test_renewal_can_be_monthly(): void
    {
        $r = $this->submit(['duration_months' => 24, 'payment_plan' => 'monthly', 'proposed_instalment_count' => 1]);
        $this->assertSame(24, $r->proposed_instalment_count);
    }
}
