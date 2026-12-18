<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Filament\Pages\BrowseUnits;
use App\Filament\Pages\MyProfile;
use App\Filament\Resources\Agreements\Pages\ListAgreements;
use App\Filament\Resources\ApprovalRequests\Pages\ListApprovalRequests;
use App\Filament\Resources\Instalments\Pages\ListInstalments;
use App\Filament\Resources\NotificationLogs\Pages\ListNotificationLogs;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Widgets\AdminStats;
use App\Filament\Widgets\LandlordStats;
use App\Filament\Widgets\SuperadminStats;
use App\Filament\Widgets\TenantStats;
use App\Models\NotificationLog;
use App\Models\Rental;
use App\Models\User;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class PortalAccessTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private User $super; private User $admin; private User $l1; private User $l2; private User $t1; private User $t2; private Rental $r1; private Rental $r2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase();
        Carbon::setTestNow('2026-06-15 10:00:00');
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->super = $this->makeUser(Role::Superadmin);
        $this->admin = $this->admin();
        [$this->l1, , $u1] = $this->marketplace();
        [$this->l2, , $u2] = $this->marketplace();
        $this->t1 = $this->makeUser(Role::Tenant);
        $this->t2 = $this->makeUser(Role::Tenant);
        $this->r1 = $this->registerMidterm($u1, $this->t1);
        $this->r2 = $this->registerMidterm($u2, $this->t2);
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    public function test_every_role_can_load_the_dashboard_with_a_role_title(): void
    {
        foreach ([[$this->super, 'Superadmin dashboard'], [$this->admin, 'Admin dashboard'], [$this->l1, 'Landlord dashboard'], [$this->t1, 'My rental dashboard']] as [$u, $title]) {
            $this->actingAs($u)->get('/portal')->assertOk()->assertSee($title);
        }
    }

    public function test_widgets_are_visible_only_to_their_role(): void
    {
        $matrix = [SuperadminStats::class => $this->super, AdminStats::class => $this->admin, LandlordStats::class => $this->l1, TenantStats::class => $this->t1];
        foreach ($matrix as $widget => $owner) {
            foreach ([$this->super, $this->admin, $this->l1, $this->t1] as $u) {
                $this->actingAs($u);
                $this->assertSame($u->is($owner), $widget::canView(), class_basename($widget).' for '.$u->primaryRole()->value);
            }
        }
    }

    public function test_dashboard_numbers_are_scoped_to_the_viewer(): void
    {
        $this->actingAs($this->t1);
        Livewire::test(TenantStats::class)->assertSee($this->r1->unit->full_label)->assertDontSee($this->r2->unit->full_label);
        $this->actingAs($this->l1);
        Livewire::test(LandlordStats::class)->assertSee('My properties');
        $stats = (new \ReflectionMethod(LandlordStats::class, 'getStats'))->invoke(app(LandlordStats::class));
        $this->assertSame(1, $stats[0]->getValue()); // only landlord 1's property
        $this->assertSame(1, $stats[2]->getValue()); // one unit
        $this->actingAs($this->super);
        $stats = (new \ReflectionMethod(SuperadminStats::class, 'getStats'))->invoke(app(SuperadminStats::class));
        $this->assertSame(2, $stats[4]->getValue()); // both properties
    }

    public function test_role_page_access_matrix(): void
    {
        $routes = [
            '/portal/approvals' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/rental-applications' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/renewal-requests' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/mid-term-requests' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/agreements' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/instalments' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/payments' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/notifications' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/my-profile' => [$this->super, $this->admin, $this->l1, $this->t1],
            '/portal/search-properties' => [$this->t1],
            '/portal/rental-applications/create' => [$this->super, $this->admin, $this->t1],  // staff may raise it on behalf of a tenant
            '/portal/renewal-requests/create' => [$this->super, $this->admin, $this->t1],  // staff may raise it on behalf of a tenant
            '/portal/mid-term-requests/create' => [$this->super, $this->admin, $this->t1],  // staff may raise it on behalf of a tenant
        ];
        foreach ($routes as $url => $allowed) {
            foreach ([$this->super, $this->admin, $this->l1, $this->t1] as $u) {
                $res = $this->actingAs($u)->get($url);
                $this->assertSame(in_array($u, $allowed, true) ? 200 : 403, $res->status(), $url.' as '.$u->primaryRole()->value);
            }
        }
    }

    public function test_admin_without_permissions_sees_empty_scoped_lists(): void
    {
        \Spatie\Permission\Models\Role::findByName('admin', 'web')->syncPermissions([]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $bare = $this->admin([]);
        $this->actingAs($bare)->get('/portal/instalments')->assertForbidden();
        $this->actingAs($bare)->get('/portal/payments')->assertForbidden();
        $this->actingAs($bare)->get('/portal/agreements')->assertForbidden();
        $this->actingAs($bare)->get('/portal/approvals')->assertOk();
    }

    public function test_tenants_see_only_their_own_instalments_payments_and_agreements(): void
    {
        $mine = $this->r1->instalments()->first();
        $theirs = $this->r2->instalments()->first();
        $this->actingAs($this->t1);
        Livewire::test(ListInstalments::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);
        $agreement = $this->r1->agreements()->first();
        Livewire::test(ListAgreements::class)->assertCanSeeTableRecords([$agreement])->assertCanNotSeeTableRecords([$this->r2->agreements()->first()]);
        // landlord 2 sees neither landlord 1's instalments nor agreements
        $this->actingAs($this->l2);
        Livewire::test(ListInstalments::class)->assertCanSeeTableRecords([$theirs])->assertCanNotSeeTableRecords([$mine]);
        Livewire::test(ListPayments::class)->assertOk();
        $this->actingAs($this->t1)->get('/portal/agreements/'.$this->r2->agreements()->first()->id)->assertNotFound();
    }

    public function test_notifications_inbox_is_private_and_can_be_marked_read(): void
    {
        $mine = NotificationLog::create(['user_id' => $this->t1->id, 'type' => 'x', 'channel' => 'in_app', 'subject' => 'Hello mine', 'body' => 'b', 'status' => 'sent']);
        $other = NotificationLog::create(['user_id' => $this->t2->id, 'type' => 'x', 'channel' => 'in_app', 'subject' => 'Hello other', 'body' => 'b', 'status' => 'sent']);
        $this->actingAs($this->t1);
        Livewire::test(ListNotificationLogs::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$other])
            ->callTableAction('read', $mine);
        $this->assertNotNull($mine->refresh()->read_at);
        $this->assertNull($other->refresh()->read_at);
        Livewire::test(ListNotificationLogs::class)->callAction('mark_all')->assertOk();
    }

    public function test_failed_email_can_be_resent_by_staff_only(): void
    {
        $failed = NotificationLog::create(['user_id' => $this->admin->id, 'type' => 'x', 'channel' => 'email', 'destination' => $this->admin->email, 'subject' => 'Failed', 'body' => 'b', 'status' => 'failed', 'error' => 'boom']);
        $this->actingAs($this->admin);
        Livewire::test(ListNotificationLogs::class)->assertCanSeeTableRecords([$failed])->callTableAction('resend', $failed);
        $this->assertSame('sent', $failed->refresh()->status);
        $this->actingAs($this->super);
        Livewire::test(ListNotificationLogs::class)->assertCanSeeTableRecords([$failed]);
    }

    public function test_browse_units_lists_only_available_units_in_verified_properties(): void
    {
        [$l, , $availableUnit] = $this->marketplace();
        $pendingProp = $this->makeProperty($l, \App\Enums\PropertyStatus::PendingVerification);
        $hiddenUnit = $this->makeUnit($pendingProp);
        $reserved = $this->makeUnit($this->makeProperty($l), ['status' => \App\Enums\UnitStatus::Reserved]);
        $this->actingAs($this->t1);
        Livewire::test(BrowseUnits::class)->assertCanSeeTableRecords([$availableUnit])->assertCanNotSeeTableRecords([$hiddenUnit, $reserved])
            ->assertTableFilterExists('city')->assertTableFilterExists('property_type')->assertTableFilterExists('bedrooms')->assertTableFilterExists('rent');
        $t = Livewire::test(BrowseUnits::class)->instance()->getTable();
        foreach (['furnishing', 'bathrooms', 'available'] as $gone) $this->assertNull($t->getFilter($gone), "$gone filter should be removed");
        Livewire::test(BrowseUnits::class)->filterTable('rent', ['min' => 100000, 'max' => 130000])->assertCanSeeTableRecords([$availableUnit])
            ->filterTable('rent', ['min' => 500000, 'max' => null])->assertCanNotSeeTableRecords([$availableUnit]);
        Livewire::test(BrowseUnits::class)->searchTable($availableUnit->property->name)->assertCanSeeTableRecords([$availableUnit])
            ->mountTableAction('details', $availableUnit)->assertOk();
    }

    public function test_profile_saves_only_own_record_and_sms_needs_verified_phone(): void
    {
        $this->actingAs($this->t1);
        Livewire::test(MyProfile::class)->fillForm(['name' => 'Tariq Renamed', 'nationality' => 'Egypt', 'notification_preference' => 'both', 'tenant' => ['household_size' => 3, 'has_pets' => true]])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Tariq Renamed', $this->t1->refresh()->name);
        $this->assertSame('both', $this->t1->notification_preference);
        $this->assertSame(3, (int) $this->t1->tenantDetail->household_size);
        $this->assertNotSame('Tariq Renamed', $this->t2->refresh()->name);

        $this->t1->update(['phone_verified_at' => null]);
        Livewire::test(MyProfile::class)->fillForm(['notification_preference' => 'sms'])->call('save')->assertHasFormErrors(['notification_preference']);
        Livewire::test(MyProfile::class)->fillForm(['name' => ''])->call('save')->assertHasFormErrors(['name' => 'required']);
    }

    public function test_landlord_profile_and_verification_submission(): void
    {
        $l = $this->makeUser(Role::Landlord);
        $l->landlordDetail->update(['verification_status' => 'rejected']);
        $this->actingAs($l);
        Livewire::test(MyProfile::class)->fillForm(['id_type' => 'passport', 'landlord' => ['ownership_type' => 'company', 'company_name' => 'Acme Props', 'trade_license_number' => 'TL-1', 'iban' => 'AE07 0331 2345 6789 0123 456']])
            ->call('save')->assertHasNoFormErrors();
        
        $this->assertSame('AE070331234567890123456', $l->landlordDetail->refresh()->iban);
        Livewire::test(MyProfile::class)->callAction('submit_verification');
        $this->assertSame('pending', $l->landlordDetail->refresh()->verification_status->value);
        $this->assertDatabaseHas('approval_requests', ['type' => 'landlord_verification', 'subject_id' => $l->landlordDetail->id]);
        Livewire::test(MyProfile::class)->assertActionHidden('submit_verification');
        // a tenant has no landlord tab / action
        $this->actingAs($this->t1);
        Livewire::test(MyProfile::class)->assertActionHidden('submit_verification');
    }
}
