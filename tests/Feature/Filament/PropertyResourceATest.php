<?php

namespace Tests\Feature\Filament;

use App\Enums\ApprovalType;
use App\Enums\PropertyStatus;
use App\Filament\Resources\Buildings\Pages\CreateBuilding;
use App\Filament\Resources\Buildings\Pages\ListBuildings;
use App\Filament\Resources\Properties\Pages\CreateProperty;
use App\Filament\Resources\Properties\Pages\EditProperty;
use App\Filament\Resources\Properties\Pages\ListProperties;
use App\Filament\Resources\Properties\Pages\ViewProperty;
use App\Filament\Resources\Properties\RelationManagers\BuildingsRelationManager;
use App\Filament\Resources\Properties\RelationManagers\OwnershipsRelationManager;
use App\Filament\Resources\Units\Pages\CreateUnit;
use App\Filament\Resources\Units\Pages\EditUnit;
use App\Filament\Resources\Units\Pages\ListUnits;
use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\AssignmentAFixtures;
use Tests\TestCase;

class PropertyResourceATest extends TestCase
{
    use RefreshDatabase, AssignmentAFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPeople();
    }

    private function propData(array $o = []): array
    {
        return $o + ['name' => 'Palm Villas', 'type' => 'villa', 'address_line' => '5 Palm St', 'city' => 'Dubai', 'country' => 'United Arab Emirates', 'amenities' => ['Pool']];
    }

    public function test_landlord_sees_and_opens_only_own_properties(): void
    {
        $mine = $this->property($this->landlord, 'Mine');
        $theirs = $this->property($this->landlord2, 'Theirs');
        $this->actingAs($this->landlord);
        Livewire::test(ListProperties::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);
        $this->get("/portal/properties/{$mine->id}/edit")->assertOk();
        $this->get("/portal/properties/{$theirs->id}/edit")->assertNotFound();
        $this->get("/portal/properties/{$theirs->id}")->assertNotFound();
        $this->actingAs($this->tenant)->get('/portal/properties')->assertForbidden();
        $this->actingAs($this->admin);
        Livewire::test(ListProperties::class)->assertCanSeeTableRecords([$mine, $theirs])->assertTableFilterExists('status');
        $t = Livewire::test(ListProperties::class)->instance()->getTable();
        foreach (['owner_id', 'type', 'city'] as $gone) $this->assertNull($t->getFilter($gone), "$gone filter should be removed");
    }

    public function test_landlord_owner_is_forced_server_side(): void
    {
        $this->actingAs($this->landlord);
        Livewire::test(CreateProperty::class)->fillForm($this->propData())->set('data.owner_id', $this->landlord2->id)->call('create')->assertHasNoFormErrors();
        $p = Property::where('name', 'Palm Villas')->firstOrFail();
        $this->assertSame($this->landlord->id, $p->owner_id);
        $this->assertSame(PropertyStatus::Draft, $p->status);
    }

    public function test_staff_must_pick_a_landlord_owner(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(CreateProperty::class)->fillForm($this->propData())->call('create')->assertHasFormErrors(['owner_id' => 'required']);
        Livewire::test(CreateProperty::class)->fillForm($this->propData(['owner_id' => $this->landlord2->id]))->call('create')->assertHasNoFormErrors();
        $this->assertSame($this->landlord2->id, Property::where('name', 'Palm Villas')->first()->owner_id);
    }

    public function test_edit_cannot_change_owner_or_status(): void
    {
        $p = $this->property($this->landlord, 'Mine');
        $this->actingAs($this->landlord);
        Livewire::test(EditProperty::class, ['record' => $p->id])->fillForm(['name' => 'Renamed'])->set('data.owner_id', $this->landlord2->id)->set('data.status', 'verified')->call('save');
        $p->refresh();
        $this->assertSame('Renamed', $p->name);
        $this->assertSame($this->landlord->id, $p->owner_id);
        $this->assertSame(PropertyStatus::Verified, $p->status);   // unchanged from fixture
    }

    public function test_submit_for_verification_and_staff_decision(): void
    {
        $p = $this->property($this->landlord, 'Mine', PropertyStatus::Draft);
        $this->actingAs($this->landlord);
        Livewire::test(ViewProperty::class, ['record' => $p->id])->assertActionVisible('submitForVerification')
            ->assertActionHidden('approve')->assertActionHidden('reject')->assertActionHidden('requestInfo')->callAction('submitForVerification');
        $this->assertSame(PropertyStatus::PendingVerification, $p->fresh()->status);
        $this->assertDatabaseHas('approval_requests', ['subject_id' => $p->id, 'type' => ApprovalType::PropertyVerification->value]);
        // landlord never sees decisions, even on the edit page
        Livewire::test(EditProperty::class, ['record' => $p->id])->assertActionHidden('approve')->assertActionHidden('submitForVerification');

        // admin holds their own pending approval -> secure page only
        $this->actingAs($this->admin);
        Livewire::test(ViewProperty::class, ['record' => $p->id])->assertActionVisible('reviewApproval')->assertActionHidden('approve');

        // superadmin has none -> intervenes through the pending approval with a reason
        $this->actingAs($this->super);
        Livewire::test(ViewProperty::class, ['record' => $p->id])
            ->callAction('reject', data: ['comment' => 'Deed is unreadable', 'reason' => 'x'])->assertHasActionErrors(['reason']);
        Livewire::test(ViewProperty::class, ['record' => $p->id])->callAction('reject', data: ['comment' => 'Deed is unreadable', 'reason' => 'Deed scan unreadable']);
        $this->assertSame(PropertyStatus::Rejected, $p->fresh()->status);
        $this->assertSame('Deed is unreadable', $p->fresh()->verification_notes);
        $this->assertDatabaseHas('approval_requests', ['subject_id' => $p->id, 'intervention_reason' => 'Deed scan unreadable', 'status' => 'rejected']);
    }

    public function test_submit_without_ownership_is_reported_not_crashed(): void
    {
        $p = $this->property($this->landlord, 'Mine', PropertyStatus::Draft);
        $p->ownerships()->delete();
        $this->actingAs($this->landlord);
        Livewire::test(ViewProperty::class, ['record' => $p->id])->callAction('submitForVerification')->assertNotified();
        $this->assertSame(PropertyStatus::Draft, $p->fresh()->status);
    }

    public function test_staff_decision_without_any_approval_request_is_audited(): void
    {
        $p = $this->property($this->landlord, 'Mine', PropertyStatus::PendingVerification);
        $this->actingAs($this->super);
        Livewire::test(ViewProperty::class, ['record' => $p->id])->callAction('approve', data: ['comment' => null, 'reason' => 'Verified on site visit']);
        $this->assertSame(PropertyStatus::Verified, $p->fresh()->status);
        $this->assertSame('Verified on site visit', AuditLog::where('action', 'property.verification_decided')->latest('id')->first()->reason);
    }

    public function test_relation_managers_buildings_and_ownerships(): void
    {
        $p = $this->property($this->landlord, 'Mine');
        $this->actingAs($this->landlord);
        $rm = ['ownerRecord' => $p, 'pageClass' => EditProperty::class];
        Livewire::test(BuildingsRelationManager::class, $rm)
            ->callTableAction('create', data: ['name' => 'Tower B', 'floors' => 12, 'has_elevator' => true])->assertHasNoTableActionErrors();
        $this->assertDatabaseHas('buildings', ['property_id' => $p->id, 'name' => 'Tower B']);
        Livewire::test(BuildingsRelationManager::class, $rm)->callTableAction('create', data: ['name' => 'Tower B', 'floors' => 3])->assertHasTableActionErrors(['name']);
        $p2 = $this->property($this->landlord, 'Second');
        Livewire::test(OwnershipsRelationManager::class, ['ownerRecord' => $p2, 'pageClass' => EditProperty::class])
            ->callTableAction('create', data: ['owner_id' => $this->landlord->id, 'ownership_type' => 'freehold', 'ownership_share' => 100])
            ->assertHasTableActionErrors(['owner_id']);                // the fixture already holds this owner's record
        $this->assertSame(1, $p2->ownerships()->count());
        // another landlord's property cannot be opened as owner record through the UI route
        $this->get('/portal/properties/'.$this->property($this->landlord2, 'X')->id.'/edit')->assertNotFound();
    }

    public function test_history_relation_is_visible_to_staff(): void
    {
        $p = $this->property($this->landlord, 'Mine');
        $p->update(['name' => 'Mine 2']);
        $this->actingAs($this->admin);
        Livewire::test(\App\Filament\RelationManagers\AuditHistoryRelationManager::class, ['ownerRecord' => $p, 'pageClass' => ViewProperty::class])
            ->assertSuccessful()->assertCountTableRecords(AuditLog::where('subject_type', $p->getMorphClass())->where('subject_id', $p->id)->count());
    }

    // ---- buildings & units -------------------------------------------------------------------------------------

    public function test_buildings_are_scoped_to_landlord(): void
    {
        $b1 = $this->building($this->property($this->landlord, 'Mine'));
        $b2 = $this->building($this->property($this->landlord2, 'Theirs'), 'Tower Z');
        $this->actingAs($this->landlord);
        Livewire::test(ListBuildings::class)->assertCanSeeTableRecords([$b1])->assertCanNotSeeTableRecords([$b2]);
        $this->get("/portal/buildings/{$b2->id}/edit")->assertNotFound();
        Livewire::test(CreateBuilding::class)->fillForm(['property_id' => $b2->property_id, 'name' => 'Sneaky', 'floors' => 2])->call('create')->assertHasErrors(['data.property_id']);
        $this->assertDatabaseMissing('buildings', ['name' => 'Sneaky']);
    }

    public function test_landlord_cannot_attach_unit_to_foreign_property_or_building(): void
    {
        $mine = $this->property($this->landlord, 'Mine');
        $theirs = $this->property($this->landlord2, 'Theirs');
        $theirB = $this->building($theirs, 'Tower Z');
        $myB = $this->building($mine, 'Tower M');
        $this->actingAs($this->landlord);
        $base = ['unit_number' => '7', 'bedrooms' => 1, 'bathrooms' => 1, 'furnishing' => 'furnished', 'annual_rent' => 50000, 'security_deposit' => 2500, 'status' => 'available'];

        Livewire::test(CreateUnit::class)->fillForm($base + ['property_id' => $theirs->id])->call('create')->assertHasErrors(['data.property_id']);
        Livewire::test(CreateUnit::class)->fillForm($base + ['property_id' => $mine->id])->set('data.building_id', $theirB->id)->call('create')->assertHasErrors(['data.building_id']);
        $this->assertSame(0, Unit::count());

        Livewire::test(CreateUnit::class)->fillForm($base + ['property_id' => $mine->id, 'building_id' => $myB->id])->call('create')->assertHasNoFormErrors();
        $u = Unit::firstOrFail();
        $this->assertSame($mine->id, $u->property_id);

        // moving an existing unit to a foreign property is refused too
        Livewire::test(EditUnit::class, ['record' => $u->id])->set('data.property_id', $theirs->id)->call('save')->assertHasErrors(['data.property_id']);
        $this->assertSame($mine->id, $u->fresh()->property_id);
    }

    public function test_unit_number_must_be_unique_per_property_and_building_with_a_nice_message(): void
    {
        $p = $this->property($this->landlord, 'Mine');
        $b = $this->building($p);
        $this->unit($p, $b, '101');
        $this->unit($p, null, '101');                                  // same number, no building: allowed
        $this->actingAs($this->landlord);
        $base = ['property_id' => $p->id, 'unit_number' => '101', 'bedrooms' => 1, 'bathrooms' => 1, 'furnishing' => 'furnished', 'annual_rent' => 50000, 'security_deposit' => 2500, 'status' => 'available'];
        Livewire::test(CreateUnit::class)->fillForm($base + ['building_id' => $b->id])->call('create')->assertHasFormErrors(['unit_number']);
        Livewire::test(CreateUnit::class)->fillForm($base)->call('create')->assertHasFormErrors(['unit_number']);
        Livewire::test(CreateUnit::class)->fillForm(array_merge($base, ['unit_number' => '102', 'building_id' => $b->id]))->call('create')->assertHasNoFormErrors();
    }

    public function test_unit_status_rules_and_scoping(): void
    {
        $p = $this->property($this->landlord, 'Mine');
        $u = $this->unit($p);
        $other = $this->unit($this->property($this->landlord2, 'Theirs'), null, '9');
        $this->actingAs($this->landlord);
        Livewire::test(ListUnits::class)->assertCanSeeTableRecords([$u])->assertCanNotSeeTableRecords([$other]);
        $this->get("/portal/units/{$other->id}/edit")->assertNotFound();
        Livewire::test(EditUnit::class, ['record' => $u->id])->fillForm(['status' => 'unavailable'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('unavailable', $u->fresh()->status->value);
        Livewire::test(EditUnit::class, ['record' => $u->id])->set('data.status', 'occupied')->call('save')->assertHasErrors(['data.status']);
        // system-controlled statuses are read-only
        $u->update(['status' => 'occupied']);
        Livewire::test(EditUnit::class, ['record' => $u->id])->assertFormFieldIsDisabled('status')->fillForm(['bedrooms' => 3])->call('save')->assertHasNoErrors();
        Livewire::test(EditUnit::class, ['record' => $u->id])->set('data.status', 'available')->call('save');   // tampering: rejected or ignored
        $this->assertSame('occupied', $u->fresh()->status->value);
        $this->assertSame(3, (int) $u->fresh()->bedrooms);
        $this->actingAs($this->tenant)->get('/portal/units')->assertForbidden();
    }
}
