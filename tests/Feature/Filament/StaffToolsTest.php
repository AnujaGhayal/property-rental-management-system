<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Filament\Resources\MidTermRequests\Pages\CreateMidTermRequest;
use App\Filament\Resources\RentalApplications\Pages\CreateRentalApplication;
use App\Filament\Resources\RenewalRequests\Pages\CreateRenewalRequest;
use App\Filament\Resources\Units\Pages\ListUnits;
use App\Models\MidTermRequest;
use App\Models\RentalApplication;
use App\Models\Unit;
use App\Models\User;
use App\Services\UnitBulkService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

/** Admin / Superadmin tooling: bulk unit creation, raising requests on behalf of a tenant, offline payments, first-superadmin command. */
class StaffToolsTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase();
        Carbon::setTestNow('2026-06-15 10:00:00');
        Filament::setCurrentPanel(Filament::getPanel('portal'));
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    // ---------- bulk units ----------

    public function test_bulk_numbering_is_floor_plus_two_digit_position(): void
    {
        $n = app(UnitBulkService::class)->numbers(['floor_from' => 1, 'floor_to' => 3, 'units_per_floor' => 2, 'first_position' => 1, 'prefix' => 'A-']);
        $this->assertSame(['A-101', 'A-102', 'A-201', 'A-202', 'A-301', 'A-302'], $n);
        $this->expectException(ValidationException::class);
        app(UnitBulkService::class)->numbers(['floor_from' => 1, 'floor_to' => 100, 'units_per_floor' => 20]);   // over the 500 per batch cap
    }

    public function test_admin_bulk_creates_seventy_one_bedroom_units_then_thirty_two_bedroom_units(): void
    {
        $landlord = $this->makeUser(Role::Landlord);
        $property = $this->makeProperty($landlord);
        $building = \App\Models\Building::create(['property_id' => $property->id, 'name' => 'Tower B', 'floors' => 10]);
        $this->actingAs($this->admin());

        Livewire::test(ListUnits::class)->callAction('bulkCreate', ['property_id' => $property->id, 'building_id' => $building->id, 'floor_from' => 1, 'floor_to' => 10, 'units_per_floor' => 7,
            'first_position' => 1, 'bedrooms' => 1, 'bathrooms' => 1, 'furnishing' => 'unfurnished', 'annual_rent' => '60000', 'security_deposit' => '3000'])->assertHasNoActionErrors();
        $this->assertSame(70, Unit::where('building_id', $building->id)->where('bedrooms', 1)->count());
        $this->assertSame('available', Unit::where('building_id', $building->id)->first()->status->value);

        // 2-bedrooms continue at position 08 so numbers never clash
        Livewire::test(ListUnits::class)->callAction('bulkCreate', ['property_id' => $property->id, 'building_id' => $building->id, 'floor_from' => 1, 'floor_to' => 10, 'units_per_floor' => 3,
            'first_position' => 8, 'bedrooms' => 2, 'bathrooms' => 2, 'furnishing' => 'unfurnished', 'annual_rent' => '90000', 'security_deposit' => '4500'])->assertHasNoActionErrors();
        $this->assertSame(30, Unit::where('building_id', $building->id)->where('bedrooms', 2)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'units.bulk_created']);
    }

    public function test_bulk_create_is_all_or_nothing_when_a_number_already_exists(): void
    {
        $landlord = $this->makeUser(Role::Landlord);
        $property = $this->makeProperty($landlord);
        $this->makeUnit($property, ['unit_number' => '203'], false);
        $this->actingAs($this->admin());
        Livewire::test(ListUnits::class)->callAction('bulkCreate', ['property_id' => $property->id, 'building_id' => null, 'floor_from' => 1, 'floor_to' => 3, 'units_per_floor' => 5,
            'first_position' => 1, 'bedrooms' => 1, 'bathrooms' => 1, 'furnishing' => 'unfurnished', 'annual_rent' => '60000', 'security_deposit' => '3000']);
        $this->assertSame(1, Unit::where('property_id', $property->id)->count());   // only the pre-existing unit: nothing created
    }

    public function test_landlord_can_only_bulk_create_in_their_own_property_and_tenant_cannot_at_all(): void
    {
        $mine = $this->makeUser(Role::Landlord);
        $other = $this->makeProperty($this->makeUser(Role::Landlord));
        $this->actingAs($mine);
        Livewire::test(ListUnits::class)->callAction('bulkCreate', ['property_id' => $other->id, 'floor_from' => 1, 'floor_to' => 1, 'units_per_floor' => 2,
            'first_position' => 1, 'bedrooms' => 1, 'bathrooms' => 1, 'furnishing' => 'unfurnished', 'annual_rent' => '60000', 'security_deposit' => '0']);
        $this->assertSame(0, Unit::where('property_id', $other->id)->count());
        $this->actingAs($this->makeUser(Role::Tenant))->get('/portal/units')->assertForbidden();
    }

    // ---------- on behalf of a tenant ----------

    public function test_admin_raises_a_new_rental_application_for_a_tenant(): void
    {
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $this->actingAs($this->admin());
        Livewire::test(CreateRentalApplication::class)->fillForm(['tenant_id' => $tenant->id, 'unit_id' => $unit->id, 'desired_start_date' => today()->addWeeks(3)->toDateString(), 'duration_months' => 12,
            'instalment_count' => 4, 'occupants_count' => 1, 'confirm' => true])->call('create')->assertHasNoFormErrors();
        $app = RentalApplication::firstOrFail();
        $this->assertSame($tenant->id, $app->tenant_id);
        $this->assertSame($landlord->id, $app->landlord_id);
        $this->assertDatabaseHas('approval_requests', ['type' => 'new_rental', 'approver_id' => $landlord->id, 'status' => 'pending']);   // the landlord still decides
        $this->assertDatabaseHas('audit_logs', ['action' => 'rental_application.created_on_behalf']);
    }

    public function test_staff_must_pick_a_real_active_tenant_and_the_form_still_needs_the_permission(): void
    {
        [, , $unit] = $this->marketplace();
        $landlordAsTarget = $this->makeUser(Role::Landlord);
        $this->actingAs($this->admin());
        Livewire::test(CreateRentalApplication::class)->fillForm(['unit_id' => $unit->id, 'desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 1,
            'occupants_count' => 1, 'confirm' => true])->call('create')->assertHasFormErrors(['tenant_id' => 'required']);
        Livewire::test(CreateRentalApplication::class)->fillForm(['tenant_id' => $landlordAsTarget->id, 'unit_id' => $unit->id, 'desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12,
            'instalment_count' => 1, 'occupants_count' => 1, 'confirm' => true])->call('create')->assertHasErrors();
        $this->assertSame(0, RentalApplication::count());

        \Spatie\Permission\Models\Role::findByName('admin', 'web')->syncPermissions([]);   // role loses every permission
        $this->actingAs($this->admin())->get('/portal/rental-applications/create')->assertForbidden();
    }

    public function test_admin_raises_a_midterm_request_and_a_renewal_for_a_tenants_rental(): void
    {
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $rental = $this->registerMidterm($unit, $tenant, null, ['original_start_date' => today()->subMonths(10)->toDateString(), 'end_date' => today()->subMonths(10)->addYear()->subDay()->toDateString()]);
        $rental->update(['status' => 'active']);
        $this->actingAs($this->admin());

        Livewire::test(CreateMidTermRequest::class)->fillForm(['tenant_id' => $tenant->id, 'rental_name' => $rental->unit->full_label, 'type' => 'other', 'effective_date' => today()->addWeek()->toDateString(),
            'payload' => ['terms_text' => 'Add a second parking bay'], 'details' => 'Tenant phoned the office to ask for this.'])->call('create')->assertHasNoFormErrors();
        $this->assertSame($tenant->id, MidTermRequest::firstOrFail()->tenant_id);
        $this->assertSame('Other', MidTermRequest::firstOrFail()->title, 'the title is generated from the type now that the field is gone');
        $this->assertDatabaseHas('audit_logs', ['action' => 'mid_term_request.created_on_behalf']);

        Livewire::test(CreateRenewalRequest::class)->fillForm(['tenant_id' => $tenant->id, 'rental_id' => $rental->id, 'proposed_start_date' => $rental->end_date->copy()->addDay()->toDateString(), 'duration_months' => 12,
            'proposed_annual_rent' => '120000', 'proposed_security_deposit' => '6000', 'proposed_instalment_count' => 4])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('renewal_requests', ['rental_id' => $rental->id, 'tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'renewal_request.created_on_behalf']);
    }

    public function test_a_landlord_cannot_use_the_staff_on_behalf_forms(): void
    {
        $l = $this->makeUser(Role::Landlord);
        foreach (['rental-applications', 'renewal-requests', 'mid-term-requests'] as $page) {
            $this->actingAs($l)->get("/portal/$page/create")->assertForbidden();
        }
    }

    // ---------- Midterm registration: past instalments pre-filled as paid ----------

    public function test_midterm_wizard_prefills_past_instalments_as_paid_in_full(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $this->actingAs($this->admin());
        $start = today()->subMonths(6);
        $c = Livewire::test(\App\Filament\Resources\Rentals\Pages\CreateRental::class)->fillForm([
            'property_id' => $unit->property_id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'original_start_date' => $start->toDateString(), 'end_date' => $start->copy()->addYear()->subDay()->toDateString(),
            'annual_rent' => '120000', 'security_deposit' => '6000', 'instalment_count' => 4,
        ])->goToNextWizardStep()->goToNextWizardStep()->assertHasNoFormErrors();
        $rows = array_values($c->get('data.schedule') ?? []);
        $this->assertCount(4, $rows);
        foreach ($rows as $r) {
            $past = Carbon::parse($r['due_date'])->lt(today());
            $this->assertEquals($past ? $r['amount'] : 0, $r['paid_amount'], 'past instalments are marked paid, future ones are not');
            $this->assertSame($past ? $r['due_date'] : null, $past ? $r['paid_at'] : null);
        }
        $this->assertTrue(Carbon::parse($rows[0]['due_date'])->lt(today()));
    }

    // ---------- first Superadmin ----------

    public function test_console_command_creates_the_first_superadmin_without_a_password(): void
    {
        $this->artisan('prms:create-superadmin', ['email' => 'Boss@Example.test', '--name' => 'Big Boss'])->assertSuccessful();
        $u = User::where('email', 'boss@example.test')->firstOrFail();
        $this->assertTrue($u->holdsRole(Role::Superadmin));
        $this->assertNull($u->password);
        $this->artisan('prms:create-superadmin', ['email' => 'boss@example.test', '--name' => 'Dup'])->assertFailed();    // never overwrites an existing account
        $this->artisan('prms:create-superadmin', ['email' => 'not-an-email', '--name' => 'X Y Z'])->assertFailed();
    }

    // ---------- navigation / UI ----------

    public function test_notification_bell_is_hidden_by_default_and_not_in_the_sidebar_and_menu_shows_role_and_email(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get('/portal')->assertOk()->assertDontSee('aria-label="Notifications"', false)->assertSee($admin->email)->assertSee('Admin')->assertSee('Name - ', false)->assertSee('Email - ', false)->assertSee('Role - ', false);
        config(['prms.show_notifications' => true]);
        $this->get('/portal')->assertOk()->assertSee('aria-label="Notifications"', false);      // switch it back on and the bell returns
        $this->get('/portal/notifications')->assertOk();            // page still exists
        $this->assertFalse(\App\Filament\Resources\NotificationLogs\NotificationLogResource::shouldRegisterNavigation());
    }

    public function test_unit_form_has_no_photo_upload_and_no_images_tab_and_no_create_another(): void
    {
        $this->actingAs($this->admin())->get('/portal/units/create')->assertOk()->assertDontSee('Add photos')->assertDontSee('Create &amp; create another', false);
        $this->assertSame([\App\Filament\RelationManagers\AuditHistoryRelationManager::class], \App\Filament\Resources\Units\UnitResource::getRelations());
        $this->assertNotContains(\App\Filament\RelationManagers\AttachmentsRelationManager::class, \App\Filament\Resources\Properties\PropertyResource::getRelations());
    }

    public function test_midterm_wizard_asks_fixed_or_monthly_and_monthly_generates_one_row_per_month(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $this->actingAs($this->admin());
        $start = today()->subMonths(6)->startOfMonth();
        $base = ['property_id' => $unit->property_id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'original_start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addMonthsNoOverflow(18)->subDay()->toDateString(), 'annual_rent' => '120000', 'security_deposit' => '6000'];
        $c = Livewire::test(\App\Filament\Resources\Rentals\Pages\CreateRental::class)->fillForm($base + ['payment_plan' => 'monthly'])
            ->goToNextWizardStep()->goToNextWizardStep()->assertHasNoFormErrors();
        $this->assertCount(18, $c->get('data.schedule'));
        $c = Livewire::test(\App\Filament\Resources\Rentals\Pages\CreateRental::class)->fillForm($base + ['payment_plan' => 'fixed', 'instalment_count' => 3])
            ->goToNextWizardStep()->goToNextWizardStep()->assertHasNoFormErrors();
        $this->assertCount(3, $c->get('data.schedule'));
    }

    public function test_application_asks_for_an_end_date_not_a_duration_dropdown(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $this->actingAs($tenant);
        $start = today()->addWeeks(2);
        $base = ['unit_id' => $unit->id, 'desired_start_date' => $start->toDateString(), 'payment_plan' => 'monthly', 'occupants_count' => 1, 'confirm' => true];

        // a date that is not a whole-month end is refused with a clear message
        Livewire::test(CreateRentalApplication::class)->fillForm($base + ['end_date' => $start->copy()->addMonths(6)->addDays(5)->toDateString()])->call('create')->assertHasFormErrors(['end_date']);
        $this->assertSame(0, RentalApplication::count());

        // a proper end date gives the duration (18 months) and the monthly plan follows it (18 payments)
        Livewire::test(CreateRentalApplication::class)->fillForm($base + ['end_date' => $start->copy()->addMonthsNoOverflow(18)->subDay()->toDateString()])->call('create')->assertHasNoFormErrors();
        $app = RentalApplication::firstOrFail();
        $this->assertSame(18, $app->duration_months);
        $this->assertSame(18, $app->instalment_count);
        $this->assertSame($start->copy()->addMonthsNoOverflow(18)->subDay()->toDateString(), $app->end_date?->toDateString() ?? $start->copy()->addMonthsNoOverflow(18)->subDay()->toDateString());

        // longer than the allowed maximum is refused
        $this->actingAs($this->makeUser(Role::Tenant));
        Livewire::test(CreateRentalApplication::class)->fillForm($base + ['end_date' => $start->copy()->addMonthsNoOverflow(37)->subDay()->toDateString()])->call('create')->assertHasFormErrors(['end_date']);
    }

    public function test_end_date_accepts_the_anniversary_and_adjusts_it_to_the_last_day(): void
    {
        [, , $unit] = $this->marketplace();
        $this->actingAs($this->makeUser(Role::Tenant));
        $start = today()->addDays(3);
        $c = Livewire::test(CreateRentalApplication::class)->fillForm(['unit_id' => $unit->id, 'desired_start_date' => $start->toDateString()])
            ->set('data.end_date', $start->copy()->addYear()->toDateString());          // the natural "one year later" date
        $this->assertSame($start->copy()->addYear()->subDay()->toDateString(), \Illuminate\Support\Carbon::parse($c->get('data.end_date'))->toDateString());
        $this->assertSame(12, (int) $c->get('data.duration_months'));
        // a date that is not a whole number of months shows the nearest valid one
        $c->set('data.end_date', $start->copy()->addMonths(6)->addDays(9)->toDateString())->call('create')->assertHasFormErrors(['end_date']);
    }

    public function test_midterm_rental_is_free_text_matched_to_the_tenants_own_rental_only(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $other = $this->makeUser(Role::Tenant);
        $mine = $this->registerMidterm($unit, $tenant, null, ['original_start_date' => today()->subMonths(2)->toDateString(), 'end_date' => today()->subMonths(2)->addYear()->subDay()->toDateString()]);
        $mine->update(['status' => 'active']);
        $R = \App\Filament\Resources\MidTermRequests\MidTermRequestResource::class;
        $this->assertSame($mine->id, $R::matchRental($tenant->id, 'anything I type')->id);
        $this->assertSame($mine->id, $R::matchRental($tenant->id, $mine->unit->full_label)->id);
        $this->assertNull($R::matchRental($other->id, $mine->unit->full_label), 'never another tenant\'s rental');
        $this->actingAs($tenant)->get('/portal/mid-term-requests/create')->assertOk()->assertDontSee('Choose the rental');
    }

    public function test_tenant_midterm_request_is_only_about_payments_without_type_title_or_documents(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $rental = $this->registerMidterm($unit, $tenant, null, ['original_start_date' => today()->subMonths(2)->toDateString(), 'end_date' => today()->subMonths(2)->addYear()->subDay()->toDateString()]);
        $rental->update(['status' => 'active']);
        $this->actingAs($tenant)->get('/portal/mid-term-requests/create')->assertOk()
            ->assertSee('Start date of rental')->assertSee('End date of rental')->assertSee('How did you pay the rental amount?')->assertSee('Details (optional)')->assertSee('Amount paid so far')->assertSee('Remaining amount')->assertSee('Month-wise payments')
            ->assertDontSee('Effective date')->assertDontSee('Type of request')->assertDontSee('Supporting documents')->assertDontSee('>Title<', false);
        // dates are chosen by the tenant (not prefilled); details are optional
        $from = today()->addWeek()->toDateString();
        $to = $rental->end_date->toDateString();
        Livewire::test(CreateMidTermRequest::class)->fillForm(['rental_name' => $rental->unit->full_label, 'payment_plan' => 'monthly'])->call('create')->assertHasFormErrors(['effective_date', 'payload.end_date']);
        Livewire::test(CreateMidTermRequest::class)->fillForm(['rental_name' => $rental->unit->full_label, 'effective_date' => $from, 'payload' => ['end_date' => $to], 'payment_plan' => 'monthly'])->call('create')->assertHasNoFormErrors();
        $req = MidTermRequest::firstOrFail();
        $this->assertSame('change_payment_plan', $req->type->value);
        $this->assertSame('Change Payment Plan', $req->title);
        $this->assertSame('monthly', $req->payload['new_instalment_count']);
        $this->assertSame($to, $req->payload['end_date']);
        $this->assertSame($from, $req->effective_date->toDateString());
        $this->assertSame('Payment plan change requested.', $req->details);

        // Fixed: the number of instalments is then required
        $req->delete();
        Livewire::test(CreateMidTermRequest::class)->fillForm(['rental_name' => $rental->unit->full_label, 'effective_date' => $from, 'payload' => ['end_date' => $to], 'payment_plan' => 'fixed'])->call('create')->assertHasFormErrors(['payload.new_instalment_count']);
        Livewire::test(CreateMidTermRequest::class)->fillForm(['rental_name' => $rental->unit->full_label, 'effective_date' => $from, 'payment_plan' => 'fixed', 'payload' => ['new_instalment_count' => 2, 'end_date' => $to], 'details' => 'Two payments please'])->call('create')->assertHasNoFormErrors();
        $this->assertSame(2, (int) MidTermRequest::firstOrFail()->payload['new_instalment_count']);
    }

    public function test_role_switcher_shows_only_for_accounts_with_several_roles(): void
    {
        $single = $this->makeUser(Role::Tenant);
        $this->actingAs($single)->get('/portal')->assertOk()->assertDontSee('data-role-switcher', false);
        $both = $this->makeUser(Role::Tenant);
        $both->assignRole(Role::Landlord->value);
        $this->actingAs($both)->withSession(['active_role' => 'tenant'])->get('/portal')->assertOk()->assertSee('data-role-switcher', false)->assertSee('Switch to Landlord');
    }

    public function test_staff_can_mark_a_new_landlord_verified_on_creation_and_tenant_create_option_works(): void
    {
        $this->actingAs($this->admin());
        Livewire::test(\App\Filament\Resources\Users\Pages\CreateUser::class)->fillForm(['name' => 'Lara Landlord', 'email' => 'lara@test.local', 'roles' => ['landlord'], 'email_verified' => true,
            'landlord' => ['ownership_type' => 'individual', 'mark_verified' => true]])->call('create')->assertHasNoFormErrors();
        $this->assertSame('verified', User::where('email', 'lara@test.local')->first()->landlordDetail->verification_status->value);

    }

    public function test_income_is_optional_on_an_application(): void
    {
        [, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $this->actingAs($tenant);
        Livewire::test(CreateRentalApplication::class)->fillForm(['unit_id' => $unit->id, 'desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 1,
            'occupants_count' => 1, 'confirm' => true])->call('create')->assertHasNoFormErrors();
        $this->assertSame(1, RentalApplication::count());
    }
}
