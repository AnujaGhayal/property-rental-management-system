<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\ManagePermissions;
use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\Reports;
use App\Filament\Resources\AgreementTemplates\Pages\CreateAgreementTemplate;
use App\Filament\Resources\AgreementTemplates\Pages\EditAgreementTemplate;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Models\AgreementTemplate;
use App\Models\AuditLog;
use App\Services\SettingsService;
use App\Support\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Filament\Concerns\AssignmentAFixtures;
use Tests\TestCase;

class AdminToolsATest extends TestCase
{
    use RefreshDatabase, AssignmentAFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPeople();
    }

    public function test_access_matrix_for_admin_pages(): void
    {
        foreach (['settings', 'permissions'] as $p) {
            $this->actingAs($this->super)->get("/portal/$p")->assertOk();
            foreach ([$this->admin, $this->landlord, $this->tenant] as $u) $this->actingAs($u)->get("/portal/$p")->assertForbidden();
        }
        foreach (['agreement-templates', 'reports'] as $p) {
            $this->actingAs($this->admin)->get("/portal/$p")->assertOk();
            foreach ([$this->landlord, $this->tenant] as $u) $this->actingAs($u)->get("/portal/$p")->assertForbidden();
        }
        // audit.view is not granted to Admin by default
    }

    public function test_audit_log_is_read_only_with_filters_and_detail(): void
    {
        $this->actingAs($this->super);
        $log = Audit::log('thing.changed', $this->landlord, ['a' => 1], ['a' => 2], 'because');
        $other = Audit::log('other.thing', null);
        Livewire::test(ListAuditLogs::class)->assertCanSeeTableRecords([$log, $other])
            ->filterTable('action', 'thing.changed')->assertCanSeeTableRecords([$log])->assertCanNotSeeTableRecords([$other]);
        $this->get('/portal/audit-logs/'.$log->id)->assertOk()->assertSee('because')->assertSee('thing.changed');
        $this->get('/portal/audit-logs/create')->assertNotFound();
        $this->assertFalse(\App\Filament\Resources\AuditLogs\AuditLogResource::canCreate());
        // Admin lacks audit.view until granted
        $this->actingAs($this->admin)->get('/portal/audit-logs')->assertForbidden();
        $this->admin->givePermissionTo('audit.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->admin->fresh())->get('/portal/audit-logs')->assertOk();
    }

    public function test_agreement_template_keeps_a_single_default_per_type(): void
    {
        $this->actingAs($this->admin);
        $a = AgreementTemplate::create(['name' => 'A', 'type' => 'standard', 'body' => '<p>x</p>', 'is_default' => true]);
        Livewire::test(CreateAgreementTemplate::class)->fillForm(['name' => 'B', 'type' => 'standard', 'body' => '<p>{{tenant_name}}</p>', 'is_default' => true])->call('create')->assertHasNoFormErrors();
        $b = AgreementTemplate::where('name', 'B')->first();
        $this->assertFalse($a->fresh()->is_default);
        $this->assertTrue($b->is_default);
        Livewire::test(EditAgreementTemplate::class, ['record' => $a->id])->fillForm(['is_default' => true])->call('save');
        $this->assertTrue($a->fresh()->is_default);
        $this->assertFalse($b->fresh()->is_default);
        $c = AgreementTemplate::create(['name' => 'R', 'type' => 'renewal', 'body' => '<p>r</p>', 'is_default' => true]);
        $this->assertTrue($c->fresh()->is_default);                    // other types untouched
        Livewire::test(CreateAgreementTemplate::class)->fillForm(['name' => '', 'type' => 'standard'])->call('create')->assertHasFormErrors(['name', 'body']);
    }

    public function test_settings_validate_save_and_audit(): void
    {
        $this->actingAs($this->super);
        $t = Livewire::test(ManageSettings::class)->assertFormSet(['currency' => 'AED', 'otp_ttl_minutes' => 10]);
        $t->fillForm(['otp_ttl_minutes' => 0, 'payment_reminder_days' => '7,x', 'currency' => 'DOLLARS'])->call('save', 'a reason')->assertHasErrors(['data.otp_ttl_minutes', 'data.payment_reminder_days', 'data.currency']);

        Livewire::test(ManageSettings::class)->fillForm(['otp_ttl_minutes' => 15, 'payment_reminder_days' => '10, 5,5,2', 'currency' => 'usd', 'max_duration_months' => 24])
            ->callAction('save', data: ['reason' => 'ok'])->assertHasActionErrors(['reason']);
        Livewire::test(ManageSettings::class)->fillForm(['otp_ttl_minutes' => 15, 'payment_reminder_days' => '10, 5,5,2', 'currency' => 'usd', 'max_duration_months' => 24])
            ->callAction('save', data: ['reason' => 'Tighten OTP policy'])->assertHasNoActionErrors();
        $s = app(SettingsService::class);
        $s->forget();
        $this->assertSame(15, (int) $s->get('otp_ttl_minutes'));
        $this->assertSame('10,5,2', $s->get('payment_reminder_days'));
        $this->assertSame('USD', $s->currency());
        $log = AuditLog::where('action', 'settings.updated')->latest('id')->first();
        $this->assertSame('Tighten OTP policy', $log->reason);
        $this->assertEquals(15, $log->new_values['otp_ttl_minutes']);
        $this->assertEquals(10, $log->old_values['otp_ttl_minutes']);
    }

    public function test_permissions_matrix_updates_one_admin_audits_and_flushes_cache(): void
    {
        $this->actingAs($this->super);
        $otherAdmin = $this->person('Other Admin', 'admin2@t.test', '+971500000003', \App\Enums\Role::Admin);
        $this->assertTrue($this->admin->can('reports.view'));
        $keep = array_values(array_diff($this->admin->getDirectPermissions()->pluck('name')->all(), ['reports.view']));
        Livewire::test(ManagePermissions::class)
            ->fillForm(['admin_user_id' => $this->admin->id])
            ->fillForm(['permissions' => $keep])->callAction('save', data: ['reason' => 'Reports are Superadmin-only now'])->assertHasNoActionErrors();
        $this->assertFalse(\App\Models\User::find($this->admin->id)->can('reports.view'));
        $this->assertTrue(\App\Models\User::find($otherAdmin->id)->can('reports.view'), 'Other Admin accounts are unaffected');
        $log = AuditLog::where('action', 'permissions.updated')->latest('id')->first();
        $this->assertSame(['reports.view'], $log->new_values['removed']);
        $this->assertSame('Reports are Superadmin-only now', $log->reason);
        $this->actingAs($this->admin->fresh())->get('/portal/reports')->assertForbidden();
    }

    public function test_reports_render_filter_and_export_csv(): void
    {
        $p = $this->property($this->landlord);
        $unit = $this->unit($p);
        $start = today()->subMonths(4);
        app(\App\Services\RentalService::class)->registerMidterm($this->admin, ['unit_id' => $unit->id, 'tenant_id' => $this->tenant->id, 'original_start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addMonthsNoOverflow(12)->subDay()->toDateString(), 'annual_rent' => '120000', 'security_deposit' => '0', 'instalment_count' => 4]);
        $this->actingAs($this->admin);
        $t = Livewire::test(Reports::class)->assertSuccessful()->assertSee('Overdue instalments')->assertSee('Marina Heights');
        $t->fillForm(['landlord_id' => $this->landlord2->id])->assertDontSee('Marina Heights');
        Livewire::test(Reports::class)->callAction('exportOverdue')->assertFileDownloaded();
        Livewire::test(Reports::class)->callAction('exportRentals')->assertFileDownloaded();
        $this->actingAs($this->landlord)->get('/portal/reports')->assertForbidden();
    }
}
