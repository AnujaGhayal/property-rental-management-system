<?php

namespace Tests\Feature\Filament;

use App\Enums\RentalStatus;
use App\Filament\Resources\Rentals\Pages\CreateRental;
use App\Filament\Resources\Rentals\Pages\ListRentals;
use App\Filament\Resources\Rentals\Pages\ViewRental;
use App\Models\Rental;
use App\Models\Unit;
use App\Services\RentalService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\AssignmentAFixtures;
use Tests\TestCase;

class RentalResourceATest extends TestCase
{
    use RefreshDatabase, AssignmentAFixtures;

    protected Unit $unit;
    protected Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPeople();
        $this->unit = $this->unit($this->property($this->landlord), $this->building($this->property($this->landlord, 'Second')) , '101');
        $this->start = today()->subMonths(4)->startOfDay();
    }

    private function register(?Unit $unit = null, $tenant = null, bool $doc = false): Rental
    {
        $unit ??= $this->unit;
        $end = $this->start->copy()->addMonthsNoOverflow(12)->subDay();

        return app(RentalService::class)->registerMidterm($this->admin, [
            'unit_id' => $unit->id, 'tenant_id' => ($tenant ?? $this->tenant)->id, 'original_start_date' => $this->start->toDateString(), 'end_date' => $end->toDateString(),
            'annual_rent' => '120000.00', 'security_deposit' => '6000.00', 'instalment_count' => 4,
            'schedule' => [
                ['due_date' => $this->start->toDateString(), 'amount' => '30000.00', 'paid_amount' => '30000.00', 'paid_at' => $this->start->toDateString()],
                ['due_date' => $this->start->copy()->addMonths(3)->toDateString(), 'amount' => '30000.00', 'paid_amount' => '10000.00', 'paid_at' => $this->start->copy()->addMonths(3)->toDateString()],
                ['due_date' => $this->start->copy()->addMonths(6)->toDateString(), 'amount' => '30000.00'],
                ['due_date' => $this->start->copy()->addMonths(9)->toDateString(), 'amount' => '30000.00'],
            ],
        ]);
    }

    public function test_access_matrix_and_scoping(): void
    {
        $r = $this->register();
        $other = $this->person('Other Tenant', 't2@t.test', '+971500000022', \App\Enums\Role::Tenant);
        $unit2 = $this->unit($this->property($this->landlord2, 'Theirs'), null, '5');
        $r2 = $this->register($unit2, $other);

        foreach ([$this->super, $this->admin] as $u) {
            $this->actingAs($u);
            Livewire::test(ListRentals::class)->assertCanSeeTableRecords([$r, $r2]);
        }
        $this->actingAs($this->landlord);
        Livewire::test(ListRentals::class)->assertCanSeeTableRecords([$r])->assertCanNotSeeTableRecords([$r2]);
        $this->get("/portal/rentals/{$r->id}")->assertOk();
        $this->get("/portal/rentals/{$r2->id}")->assertNotFound();
        $this->actingAs($this->tenant);
        Livewire::test(ListRentals::class)->assertCanSeeTableRecords([$r])->assertCanNotSeeTableRecords([$r2]);
        $this->get("/portal/rentals/{$r2->id}")->assertNotFound();
        // create is Admin / Superadmin only
        $this->get('/portal/rentals/create')->assertForbidden();
        $this->actingAs($this->landlord)->get('/portal/rentals/create')->assertForbidden();
        $this->actingAs($this->admin)->get('/portal/rentals/create')->assertOk();
        // no staff actions for owners
        $this->actingAs($this->landlord);
        Livewire::test(ViewRental::class, ['record' => $r->id])->assertActionHidden('terminate')->assertActionHidden('uploadAgreement');
    }

    public function test_view_page_shows_midterm_summary_schedule_and_missing_document_warning(): void
    {
        $r = $this->register();
        $this->assertTrue($r->agreement_document_missing);
        $this->actingAs($this->tenant)->get("/portal/rentals/{$r->id}")->assertOk()
            ->assertSee('Midterm summary')->assertSee('Rent paid through')->assertSee('Outstanding')->assertSee('AED 80,000.00')
            ->assertSee('The signed agreement document is missing')->assertSee('Instalment schedule')->assertSee('Agreements')
            ->assertSee(route('agreements.print', $r->agreements()->first()), false);
    }

    public function test_filters(): void
    {
        $r = $this->register();
        $this->actingAs($this->admin);
        Livewire::test(ListRentals::class)->filterTable('type', 'Midterm')->assertCanSeeTableRecords([$r])
            ->filterTable('type', 'Renewal')->assertCanNotSeeTableRecords([$r])
            ->assertTableFilterExists('status');
        $t = Livewire::test(ListRentals::class)->instance()->getTable();
        foreach (['expiring', 'property_id'] as $gone) $this->assertNull($t->getFilter($gone), "$gone filter should be removed");
    }

    public function test_staff_actions_upload_agreement_and_terminate(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        $r = $this->register();
        $this->actingAs($this->admin);
        $file = \Illuminate\Http\UploadedFile::fake()->create('agreement.pdf', 100, 'application/pdf');
        Livewire::test(ViewRental::class, ['record' => $r->id])->callAction('uploadAgreement', data: ['files' => [$file]])->assertHasNoActionErrors();
        $r->refresh();
        $this->assertFalse($r->agreement_document_missing);
        $this->assertSame(1, $r->currentAgreement()->attachments()->count());

        Livewire::test(ViewRental::class, ['record' => $r->id])->callAction('terminate', data: ['effective_date' => today()->toDateString(), 'reason' => 'no'])->assertHasActionErrors(['reason']);
        Livewire::test(ViewRental::class, ['record' => $r->id])->callAction('terminate', data: ['effective_date' => today()->toDateString(), 'reason' => 'Mutual agreement to end early'])->assertHasNoActionErrors();
        $this->assertSame(RentalStatus::Terminated, $r->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'rental.terminated', 'reason' => 'Mutual agreement to end early']);
    }

    private function wizardData(array $o = []): array
    {
        $end = $this->start->copy()->addMonthsNoOverflow(12)->subDay();

        return array_merge([
            'property_id' => $this->unit->property_id, 'unit_id' => $this->unit->id, 'tenant_id' => $this->tenant->id,
            'original_start_date' => $this->start->toDateString(), 'end_date' => $end->toDateString(),
            'annual_rent' => 120000, 'security_deposit' => 6000, 'instalment_count' => 4,
        ], $o);
    }

    private function generate($t)
    {
        return $t->callAction(TestAction::make('generateSchedule')->schemaComponent('scheduleActions'));
    }

    public function test_midterm_wizard_happy_path_with_generated_schedule(): void
    {
        $this->actingAs($this->admin);
        $t = Livewire::test(CreateRental::class)->fillForm($this->wizardData());
        $this->generate($t);
        $rows = array_values($t->get('data.schedule'));
        $this->assertCount(4, $rows);
        $this->assertSame('30000.00', $rows[0]['amount']);
        // record what has been paid so far (unequal amounts are allowed)
        $keys = array_keys($t->get('data.schedule'));
        $t->set("data.schedule.{$keys[0]}.paid_amount", 30000)->set("data.schedule.{$keys[0]}.paid_at", $this->start->toDateString())
            ->fillForm(['notes' => 'Imported from paper contract'])
            ->call('create')->assertHasNoFormErrors();
        $r = Rental::firstOrFail();
        $this->assertSame('Midterm', $r->type->value);
        $this->assertSame($this->landlord->id, $r->landlord_id);
        $this->assertTrue($r->agreement_document_missing);
        $this->assertSame(4, $r->instalments()->count());
        $this->assertSame('30000.00', (string) $r->instalments()->first()->paid_amount);
        $t->assertRedirect(\App\Filament\Resources\Rentals\RentalResource::getUrl('view', ['record' => $r]));
    }

    public function test_wizard_rejects_overlap_and_shows_the_message(): void
    {
        $this->register();
        $other = $this->person('Other Tenant', 't2@t.test', '+971500000022', \App\Enums\Role::Tenant);
        $this->actingAs($this->admin);
        $t = Livewire::test(CreateRental::class)->fillForm($this->wizardData(['tenant_id' => $other->id]));
        $this->generate($t);
        $t->call('create')->assertHasErrors(['data.unit_id'])->assertNotified();
        $this->assertSame(1, Rental::count());
    }

    public function test_wizard_validation_end_date_whole_months_and_unit_property_match(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(CreateRental::class)->fillForm($this->wizardData(['end_date' => $this->start->copy()->addMonths(12)->toDateString()]))
            ->call('create')->assertHasFormErrors(['end_date']);
        $other = $this->property($this->landlord2, 'Other');
        $t = Livewire::test(CreateRental::class)->fillForm($this->wizardData(['property_id' => $other->id]));
        $this->generate($t);
        $t->call('create')->assertHasErrors(['data.unit_id']);
        $this->assertSame(0, Rental::count());
    }

    public function test_wizard_forbidden_for_non_midterm_staff_and_other_roles(): void
    {
        \Spatie\Permission\Models\Role::findByName('admin')->revokePermissionTo('rentals.midterm');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->admin->fresh())->get('/portal/rentals/create')->assertForbidden();
        $this->actingAs($this->tenant)->get('/portal/rentals/create')->assertForbidden();
    }
}
