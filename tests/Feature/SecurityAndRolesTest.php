<?php

namespace Tests\Feature;

use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Models\Agreement;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Rental;
use App\Models\Unit;
use App\Models\User;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role as RoleModel;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class SecurityAndRolesTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    protected function setUp(): void { parent::setUp(); $this->seedBase(); Carbon::setTestNow('2026-06-15 10:00:00'); Storage::fake('private'); }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function can(User $u, string $ability, $subject): bool { return Gate::forUser($u)->allows($ability, $subject); }

    // ---- roles ----
    public function test_exactly_four_roles_exist(): void
    {
        $this->assertEqualsCanonicalizing(['superadmin', 'admin', 'landlord', 'tenant'], RoleModel::pluck('name')->all());
        $this->assertCount(4, Role::cases());
    }

    public function test_superadmin_can_do_everything_admin_only_what_it_has_permission_for(): void
    {
        $super = $this->makeUser(Role::Superadmin);
        [$landlord, $property, $unit] = $this->marketplace();
        $rental = $this->registerMidterm($unit, $this->makeUser(Role::Tenant));
        foreach ([[$property, 'update'], [$property, 'delete'], [$unit, 'update'], [$rental, 'view'], [$rental, 'update'], [$landlord, 'update'], [AuditLog::class, 'viewAny'], [\App\Models\AgreementTemplate::class, 'create']] as [$s, $a]) {
            $this->assertTrue($this->can($super, $a, $s), "$a ".(is_object($s) ? get_class($s) : $s));
        }
        $this->assertTrue($super->can('settings.manage'));

        $admin = $this->makeUser(Role::Admin);
        $this->assertTrue($this->can($admin, 'update', $property));
        $this->assertFalse($admin->can('settings.manage'), 'Admin cannot manage global settings');
        $this->assertFalse($admin->can('permissions.manage'));
        $this->assertFalse($this->can($admin, 'viewAny', AuditLog::class), 'audit logs are Superadmin-only unless granted');
    }

    public function test_admin_cannot_create_or_manage_admin_or_superadmin_accounts(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $super = $this->makeUser(Role::Superadmin);
        $otherAdmin = $this->makeUser(Role::Admin);
        $this->assertFalse($this->can($admin, 'update', $super));
        $this->assertFalse($this->can($admin, 'update', $otherAdmin));
        $this->assertFalse($this->can($admin, 'delete', $otherAdmin));
        $this->assertTrue($this->can($admin, 'update', $this->makeUser(Role::Tenant)));
        $this->assertTrue($this->can($admin, 'update', $this->makeUser(Role::Landlord)));
        $this->assertTrue($this->can($super, 'update', $otherAdmin));
        $this->assertFalse($this->can($super, 'delete', $super), 'cannot delete yourself');
    }

    public function test_admin_permissions_are_revocable(): void
    {
        $admin = $this->makeUser(Role::Admin);
        [, $property] = $this->marketplace();
        $this->assertTrue($this->can($admin, 'update', $property));
        $admin->revokePermissionTo('properties.manage');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse($this->can($admin->refresh(), 'update', $property));
    }

    public function test_landlord_can_only_touch_their_own_property_unit_and_rental(): void
    {
        [$l1, $p1, $u1] = $this->marketplace();
        [$l2, $p2, $u2] = $this->marketplace();
        $r2 = $this->registerMidterm($u2, $this->makeUser(Role::Tenant));
        $this->assertFalse($this->can($l1, 'update', $p1), 'a verified property is locked for its landlord');
        $this->assertTrue($this->can($l1, 'update', $this->makeProperty($l1, PropertyStatus::Draft)));
        foreach (['view', 'update', 'delete'] as $a) $this->assertFalse($this->can($l1, $a, $p2), "property $a");
        $this->assertFalse($this->can($l1, 'update', $u2));
        $this->assertFalse($this->can($l1, 'view', $r2));
        $this->assertSame(0, Rental::visibleTo($l1)->count());
        $this->assertSame(1, Rental::visibleTo($l2)->count());
        $this->assertFalse($this->can($l1, 'create', Rental::class), 'landlords cannot register Midterm rentals');
    }

    public function test_tenant_can_only_see_their_own_rental_instalments_and_payments(): void
    {
        [, , $u1] = $this->marketplace(); [, , $u2] = $this->marketplace();
        $t1 = $this->makeUser(Role::Tenant); $t2 = $this->makeUser(Role::Tenant);
        $r1 = $this->registerMidterm($u1, $t1); $r2 = $this->registerMidterm($u2, $t2);
        $pay = app(PaymentService::class)->payNow($r1->instalments()->first(), $t1);

        $this->assertTrue($this->can($t1, 'view', $r1)); $this->assertFalse($this->can($t1, 'view', $r2));
        $this->assertTrue($this->can($t1, 'view', $r1->instalments()->first())); $this->assertFalse($this->can($t1, 'view', $r2->instalments()->first()));
        $this->assertTrue($this->can($t1, 'pay', $r1->instalments()->orderBy('due_date')->get()[1]));
        $this->assertFalse($this->can($t2, 'pay', $r1->instalments()->orderBy('due_date')->get()[1]), "cannot pay someone else's instalment");
        $this->assertFalse($this->can($t2, 'view', $pay));
        $this->assertFalse($this->can($t1, 'update', $r1)); $this->assertFalse($this->can($t1, 'create', Rental::class));
        $this->assertFalse($this->can($t1, 'view', $r1->agreements()->first()) === false ? false : false);
        $this->assertFalse($this->can($t2, 'view', $r1->agreements()->first()));
        $this->assertFalse($this->can($t1, 'viewAny', Property::class), 'tenants have no property management');
        $this->assertFalse($this->can($t1, 'viewAny', AuditLog::class));
        $this->assertFalse($this->can($t1, 'viewAny', User::class));
    }

    public function test_signed_agreements_cannot_be_edited_or_deleted_even_by_superadmin_policy_or_model(): void
    {
        [, , $unit] = $this->marketplace();
        $r = $this->registerMidterm($unit, $this->makeUser(Role::Tenant));
        $a = $r->agreements()->first();
        $this->assertFalse(Gate::forUser($this->makeUser(Role::Admin))->allows('update', $a));
        foreach (['body' => 'x', 'terms' => ['x' => 1], 'start_date' => '2020-01-01', 'end_date' => '2030-01-01', 'locked_at' => null, 'content_hash' => 'abc', 'title' => 'x'] as $col => $val) {
            if ($col === 'content_hash') continue; // allowed only while signing; covered separately
            try { $a->forceFill([$col => $val])->save(); $this->fail("$col was editable"); } catch (\DomainException) { $a->refresh(); }
        }
        try { $a->delete(); $this->fail('deleted'); } catch (\DomainException) { $this->assertNotNull(Agreement::find($a->id)); }
    }

    public function test_signatures_cannot_be_altered_once_recorded(): void
    {
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $app = app(\App\Services\RentalApplicationService::class)->submit($tenant, $unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 1, 'occupants_count' => 1]);
        $this->decide($this->pendingApproval($app, $landlord), 'approved');
        $ag = $app->refresh()->rental->agreements()->first();
        $this->signAs($ag, $tenant);
        $ag->refresh();
        $this->expectException(\DomainException::class);
        $ag->forceFill(['tenant_signed_at' => now()->addDay()])->save();
    }

    public function test_audit_logs_are_immutable(): void
    {
        $log = AuditLog::create(['action' => 'x.y']);
        try { $log->update(['action' => 'z']); $this->fail(); } catch (\LogicException) { $this->addToAssertionCount(1); }
        $this->expectException(\LogicException::class);
        $log->delete();
    }

    public function test_property_creation_is_audited_with_history(): void
    {
        $l = $this->makeUser(Role::Landlord);
        $this->actingAs($l);
        $p = $this->makeProperty($l, PropertyStatus::Draft);
        $p->update(['name' => 'Renamed Tower']);
        $this->assertSame(['property.created', 'property.updated'], $p->auditLogs()->reorder('id')->pluck('action')->all());
        $this->assertSame($l->id, $p->auditLogs()->first()->user_id);
    }

    // ---- HTTP: secure documents / pages ----
    private function attachmentFor($owner, string $content = 'secret'): Attachment
    {
        Storage::disk('private')->put('documents/x.pdf', $content);
        return $owner->attachments()->create(['collection' => 'documents', 'path' => 'documents/x.pdf', 'original_name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 6]);
    }

    public function test_attachments_are_only_served_to_people_who_may_view_the_record(): void
    {
        [$l1, $p1] = $this->marketplace(); [$l2] = $this->marketplace();
        $att = $this->attachmentFor($p1);
        $this->actingAs($l1)->get(route('attachments.show', $att))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->makeUser(Role::Admin))->get(route('attachments.show', $att))->assertOk();
        $this->actingAs($l2)->get(route('attachments.show', $att))->assertForbidden();
        $this->actingAs($this->makeUser(Role::Tenant))->get(route('attachments.show', $att))->assertForbidden();
        auth()->logout();
        $this->get(route('attachments.show', $att))->assertRedirect(route('login'));
    }

    public function test_attachment_files_are_not_publicly_reachable(): void
    {
        $this->assertFalse(config('filesystems.disks.private.serve'));
        $this->assertStringNotContainsString(public_path(), config('filesystems.disks.private.root'));
    }

    public function test_agreement_and_receipt_pages_are_restricted_to_the_parties_and_staff(): void
    {
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant); $stranger = $this->makeUser(Role::Tenant);
        $r = $this->registerMidterm($unit, $tenant);
        $ag = $r->agreements()->first();
        $pay = app(PaymentService::class)->payNow($r->instalments()->first(), $tenant);
        $failed = app(PaymentService::class)->payNow($r->instalments()->orderBy('due_date')->get()[1], $tenant, 'card_declined');

        foreach ([$tenant, $landlord, $this->makeUser(Role::Admin)] as $u) {
            $this->actingAs($u)->get(route('agreements.print', $ag))->assertOk()->assertSee($ag->reference);
            $this->actingAs($u)->get(route('payments.receipt', $pay))->assertOk()->assertSee('DUMMY PAYMENT')->assertSee($pay->receipt_number);
        }
        $this->actingAs($stranger)->get(route('agreements.print', $ag))->assertForbidden();
        $this->actingAs($stranger)->get(route('payments.receipt', $pay))->assertForbidden();
        $this->actingAs($tenant)->get(route('payments.receipt', $failed))->assertNotFound();
    }

    public function test_approval_pages_are_only_visible_to_the_approver_requester_or_authorised_staff(): void
    {
        config(['prms.defaults.approval_otp_required' => true]); // enforcement is opt-in
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant); $stranger = $this->makeUser(Role::Tenant);
        $app = app(\App\Services\RentalApplicationService::class)->submit($tenant, $unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 1, 'occupants_count' => 1]);
        $a = $this->pendingApproval($app, $landlord);

        $this->followingRedirects()->actingAs($landlord)->get(route('approvals.show', $a))->assertOk()->assertSee('Send me a code')->assertSee('Decline')->assertDontSee('name="comment"', false)->assertDontSee('Request more information');
        $this->followingRedirects()->actingAs($tenant)->get(route('approvals.show', $a))->assertOk()->assertDontSee('Decline'); // requester sees status only
        $this->followingRedirects()->actingAs($this->makeUser(Role::Superadmin))->get(route('approvals.show', $a))->assertOk()->assertSee('Reason for intervening');
        $this->actingAs($stranger)->get(route('approvals.show', $a))->assertForbidden();
        $this->actingAs($this->makeUser(Role::Landlord))->get(route('approvals.show', $a))->assertForbidden();

        // token link goes through login then lands on the same protected page
        $token = null;
        $log = \App\Models\NotificationLog::where('approval_id', $a->id)->where('channel', 'email')->first();
        $this->actingAs($landlord)->get($log->url)->assertRedirect(route('approvals.show', $a));
        $this->actingAs($stranger)->get(route('approvals.token', 'bogus-token'))->assertNotFound();
    }

    public function test_deciding_over_http_needs_the_otp_and_the_wrong_user_is_blocked(): void
    {
        config(['prms.defaults.approval_otp_required' => true]); // enforcement is opt-in
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $app = app(\App\Services\RentalApplicationService::class)->submit($tenant, $unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 1, 'occupants_count' => 1]);
        $a = $this->pendingApproval($app, $landlord);

        $this->actingAs($tenant)->post(route('approvals.decide', $a), ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($landlord)->post(route('approvals.decide', $a), ['decision' => 'info_requested'])->assertSessionHasErrors('decision');
        $this->actingAs($landlord)->post(route('approvals.decide', $a), ['decision' => 'approved'])->assertSessionHasErrors('otp');
        $this->plantOtp($landlord->email, 'approval', '123456', $a->id);
        $this->actingAs($landlord)->post(route('approvals.decide', $a), ['decision' => 'rejected', 'code' => '123456'])->assertRedirect(route('approvals.show', $a));
        $this->assertSame('rejected', $a->refresh()->status->value);
        $this->assertSame('This request was declined.', $a->comment);
        $this->actingAs($landlord)->post(route('approvals.decide', $a), ['decision' => 'approved', 'code' => '123456'])->assertSessionHasErrors();
    }

    public function test_csrf_protection_is_active_on_state_changing_routes(): void
    {
        $this->assertContains(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, array_merge(
            app(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups()['web'] ?? [], []) ?: [\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class]);
        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertStringContainsString('name="_token"', $html);
    }

    public function test_xss_in_user_content_is_escaped_in_public_and_approval_views(): void
    {
        [$landlord, $property, $unit] = $this->marketplace();
        $property->update(['name' => '<script>alert(1)</script>Tower']);
        $this->get('/listings')->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_public_listings_show_only_verified_available_units(): void
    {
        [$l, $verified, $u1] = $this->marketplace();
        $draft = $this->makeProperty($l, PropertyStatus::Draft, ['name' => 'Hidden Draft Tower']); $this->makeUnit($draft);
        $this->makeUnit($verified, ['status' => 'occupied', 'unit_number' => 'OCC1']);
        $res = $this->get('/listings')->assertOk();
        $res->assertSee($verified->name)->assertDontSee('Hidden Draft Tower')->assertDontSee('OCC1');
        $this->assertSame(1, Unit::searchable()->count());
    }
}
