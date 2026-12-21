<?php

namespace Tests\Feature\Workflows;

use App\Enums\ApprovalType;
use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Enums\VerificationStatus;
use App\Mail\NotificationMail;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\NotificationService;
use App\Services\Sms\ArraySmsDriver;
use App\Services\VerificationService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class ApprovalAndNotificationTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    protected function setUp(): void { parent::setUp(); $this->seedBase(); ArraySmsDriver::reset(); Carbon::setTestNow('2026-06-15 10:00:00'); }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function newApplication(): array
    {
        [$landlord, , $unit] = $this->marketplace();
        $tenant = $this->makeUser(Role::Tenant);
        $app = app(\App\Services\RentalApplicationService::class)->submit($tenant, $unit, ['desired_start_date' => today()->addWeek()->toDateString(), 'duration_months' => 12, 'instalment_count' => 2, 'occupants_count' => 1]);
        return [$landlord, $tenant, $app, $this->pendingApproval($app, $landlord)];
    }

    // ---- notifications ----
    public function test_email_notification_is_sent_and_logged_with_status(): void
    {
        Mail::fake();
        $u = $this->makeUser(Role::Tenant);
        $logs = app(NotificationService::class)->notify($u, 'test', 'Hello', 'Body text', 'https://example.test/x');
        Mail::assertSent(NotificationMail::class, fn ($m) => $m->hasTo($u->email) && $m->mailSubject === 'Hello');
        $this->assertSame(['in_app', 'email'], collect($logs)->pluck('channel')->all());
        $this->assertSame('sent', collect($logs)->firstWhere('channel', 'email')->status);
    }

    public function test_sms_driver_sends_when_preferred_and_both_channels_when_both(): void
    {
        $sms = $this->makeUser(Role::Tenant, ['notification_preference' => 'sms']);
        app(NotificationService::class)->notify($sms, 'test', 'Subject', 'Body');
        $this->assertSame($sms->phone, ArraySmsDriver::last()['to']);
        $this->assertStringContainsString('Subject', ArraySmsDriver::last()['message']);

        Mail::fake(); ArraySmsDriver::reset();
        $both = $this->makeUser(Role::Tenant, ['notification_preference' => 'both']);
        app(NotificationService::class)->notify($both, 'test', 'S', 'B');
        Mail::assertSent(NotificationMail::class, 1);
        $this->assertCount(1, ArraySmsDriver::$sent);
    }

    public function test_preference_falls_back_to_a_verified_contact_and_unverified_contacts_are_never_used(): void
    {
        $u = $this->makeUser(Role::Tenant, ['notification_preference' => 'sms', 'phone_verified_at' => null]);
        $this->assertSame(['email'], app(NotificationService::class)->channelsFor($u));
        $none = $this->makeUser(Role::Tenant, ['email_verified_at' => null, 'phone_verified_at' => null]);
        $this->assertSame([], app(NotificationService::class)->channelsFor($none));
    }

    public function test_failed_delivery_is_recorded_and_can_be_resent(): void
    {
        $u = $this->makeUser(Role::Tenant);
        $svc = app(NotificationService::class);
        $log = NotificationLog::create(['user_id' => $u->id, 'type' => 'test', 'channel' => 'email', 'destination' => 'not-a-valid-address', 'subject' => 'S', 'body' => 'B', 'status' => 'queued']);
        $svc->send($log);
        $this->assertSame('failed', $log->refresh()->status);
        $this->assertNotEmpty($log->error);

        $log->update(['destination' => $u->email]);
        Mail::fake();
        $svc->send($log);
        $this->assertSame('sent', $log->refresh()->status);
        $this->assertNull($log->error);
        Mail::assertSent(NotificationMail::class);
    }

    public function test_sms_log_driver_writes_locally_and_masks_digits_outside_local(): void
    {
        $driver = new \App\Services\Sms\LogSmsDriver;
        $path = storage_path('logs/sms.log');
        @unlink($path);
        $this->assertTrue($driver->send('+971500000000', 'code 482913')['ok']);
        $this->assertStringContainsString('482913', file_get_contents($path), 'testing env logs the message locally');
        @unlink($path);
        $this->app['env'] = 'production';
        $driver->send('+971500000000', 'code 482913');
        $this->assertStringNotContainsString('482913', file_get_contents($path), 'OTP digits are masked in production');
        @unlink($path);
    }

    public function test_twilio_driver_reports_missing_credentials_instead_of_pretending(): void
    {
        config(['sms.twilio' => ['sid' => null, 'token' => null, 'from' => null]]);
        $r = (new \App\Services\Sms\TwilioSmsDriver)->send('+971500000000', 'x');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('credentials', $r['error']);
    }

    public function test_otp_notification_goes_out_by_mail_and_sms_without_logging_the_code(): void
    {
        $n = app(NotificationService::class);
        $log = $n->sendOtp('sms', '+971500000000', '654321', 'login');
        $this->assertStringContainsString('654321', ArraySmsDriver::last()['message']);
        $this->assertStringNotContainsString('654321', $log->body);
    }

    // ---- approvals ----
    public function test_approval_request_notifies_the_approver_with_a_secure_link(): void
    {
        [$landlord, , , $approval] = $this->newApplication();
        $log = NotificationLog::where('approval_id', $approval->id)->where('channel', 'email')->firstOrFail();
        $this->assertStringContainsString('/approvals/t/', $log->url);
        $this->assertSame($landlord->email, $log->destination);
        $token = basename($log->url);
        $this->assertSame($approval->id, app(ApprovalService::class)->findByToken($token)->id);
        $this->assertNotSame($token, $approval->token_hash, 'only a hash of the token is stored');
    }

    public function test_decision_records_approver_comment_timestamp_and_audit(): void
    {
        [$landlord, , , $approval] = $this->newApplication();
        $this->decide($approval, 'approved', 'Looks great');
        $approval->refresh();
        $this->assertSame($landlord->id, $approval->decided_by);
        $this->assertSame('Looks great', $approval->comment);
        $this->assertNotNull($approval->decided_at);
        $this->assertTrue(AuditLog::where('action', 'approval.approved')->where('subject_id', $approval->id)->exists());
    }

    public function test_nobody_can_approve_on_behalf_of_another_user(): void
    {
        [, $tenant, , $approval] = $this->newApplication();
        foreach ([$tenant, $this->makeUser(Role::Landlord), $this->admin([])] as $u) {
            try { app(ApprovalService::class)->decide($approval, $u, 'approved', 'sneaky', '123456'); $this->fail('impersonated approval'); }
            catch (AuthorizationException|ValidationException) { $this->addToAssertionCount(1); }
        }
        $this->assertSame('pending', $approval->refresh()->status->value);
    }

    public function test_otp_step_up_is_mandatory_and_wrong_codes_are_refused(): void
    {
        config(['prms.defaults.approval_otp_required' => true]); // enforcement is opt-in
        [$landlord, , , $approval] = $this->newApplication();
        $svc = app(ApprovalService::class);
        try { $svc->decide($approval, $landlord, 'approved', 'ok', null); $this->fail('no otp'); } catch (ValidationException $e) { $this->assertArrayHasKey('otp', $e->errors()); }
        $this->plantOtp($landlord->email, 'approval', '123456', $approval->id);
        try { $svc->decide($approval, $landlord, 'approved', 'ok', '000000'); $this->fail('wrong otp'); } catch (ValidationException $e) { $this->assertArrayHasKey('otp', $e->errors()); }
        $this->assertSame('pending', $approval->refresh()->status->value);
        $svc->decide($approval, $landlord, 'approved', 'ok', '123456');
        $this->assertSame('approved', $approval->refresh()->status->value);
    }

    public function test_an_otp_for_one_approval_cannot_be_used_for_another(): void
    {
        config(['prms.defaults.approval_otp_required' => true]); // enforcement is opt-in
        [$landlord, , $app, $a1] = $this->newApplication();
        $other = $this->makeUser(Role::Tenant);
        $this->plantOtp($landlord->email, 'approval', '123456', 99999);
        $this->expectException(ValidationException::class);
        app(ApprovalService::class)->decide($a1, $landlord, 'approved', 'ok', '123456');
    }

    public function test_challenge_sends_a_fresh_otp_to_the_approver_only(): void
    {
        Mail::fake();
        [$landlord, $tenant, , $approval] = $this->newApplication();
        Mail::fake();
        app(ApprovalService::class)->sendChallenge($approval, $landlord);
        Mail::assertSent(\App\Mail\OtpMail::class, fn ($m) => $m->hasTo($landlord->email));
        $this->expectException(AuthorizationException::class);
        app(ApprovalService::class)->sendChallenge($approval, $tenant);
    }

    public function test_reject_and_request_info_need_a_comment(): void
    {
        [$landlord, , , $approval] = $this->newApplication();
        foreach (['rejected', 'info_requested'] as $d) {
            $this->plantOtp($landlord->email, 'approval', '123456', $approval->id);
            try { app(ApprovalService::class)->decide($approval, $landlord, $d, '', '123456'); $this->fail($d); } catch (ValidationException $e) { $this->assertArrayHasKey('comment', $e->errors()); }
        }
    }

    public function test_a_decided_request_cannot_be_decided_again(): void
    {
        [, , , $approval] = $this->newApplication();
        $this->decide($approval, 'rejected', 'Not suitable');
        $this->expectException(ValidationException::class);
        $this->decide($approval->refresh(), 'approved');
    }

    public function test_expired_approvals_cannot_be_decided_and_are_swept_by_the_command(): void
    {
        [$landlord, , , $approval] = $this->newApplication();
        Carbon::setTestNow(now()->addDays(8));
        $this->plantOtp($landlord->email, 'approval', '123456', $approval->id);
        try { app(ApprovalService::class)->decide($approval, $landlord, 'approved', 'ok', '123456'); $this->fail(); } catch (ValidationException $e) { $this->assertStringContainsString('expired', $e->errors()['approval'][0]); }
        $this->artisan('prms:expire-approvals')->assertSuccessful();
        $this->assertSame('expired', $approval->refresh()->status->value);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $landlord->id, 'type' => 'approval_expired']);
    }

    public function test_resend_issues_a_new_link_and_extends_a_pending_request(): void
    {
        [$landlord, $tenant, , $approval] = $this->newApplication();
        $old = $approval->token_hash;
        app(ApprovalService::class)->resend($approval, $tenant);
        $this->assertNotSame($old, $approval->refresh()->token_hash);
        $this->assertSame(2, NotificationLog::where('approval_id', $approval->id)->where('channel', 'email')->count());
        $this->decide($approval, 'approved');
        $this->expectException(ValidationException::class);
        app(ApprovalService::class)->resend($approval->refresh(), $tenant);
    }

    public function test_admin_intervention_requires_permission_and_a_reason_and_is_audited(): void
    {
        [$landlord, , $app, $approval] = $this->newApplication();
        $svc = app(ApprovalService::class);
        $superadmin = $this->makeUser(Role::Superadmin);
        try { $svc->decide($approval, $superadmin, 'rejected', 'Policy breach noted', null, [], ''); $this->fail('no reason'); } catch (ValidationException $e) { $this->assertArrayHasKey('intervention_reason', $e->errors()); }
        try { $svc->decide($approval, $this->makeUser(Role::Tenant), 'rejected', 'Policy breach noted', null, [], 'Because I can'); $this->fail(); } catch (AuthorizationException) { $this->addToAssertionCount(1); }

        $svc->decide($approval, $superadmin, 'rejected', 'Policy breach noted', null, [], 'Landlord unreachable for 10 days');
        $approval->refresh();
        $this->assertSame($superadmin->id, $approval->decided_by);
        $this->assertSame('Landlord unreachable for 10 days', $approval->intervention_reason);
        $this->assertSame('rejected', $app->refresh()->status->value);
        $this->assertTrue(AuditLog::where('action', 'approval.rejected')->where('user_id', $superadmin->id)->where('reason', 'Landlord unreachable for 10 days')->exists());
    }

    public function test_admin_without_intervene_permission_cannot_intervene(): void
    {
        [, , , $approval] = $this->newApplication();
        $admin = $this->makeUser(Role::Admin);
        $admin->revokePermissionTo('approvals.intervene');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->expectException(AuthorizationException::class);
        app(ApprovalService::class)->decide($approval, $admin->refresh(), 'rejected', 'Not allowed', null, [], 'I want to');
    }

    public function test_nobody_can_sign_an_agreement_on_behalf_of_a_party(): void
    {
        [$landlord, $tenant, $app, $approval] = $this->newApplication();
        $this->decide($approval, 'approved');
        $ag = $app->refresh()->rental->agreements()->first();
        $signing = $this->pendingApproval($ag, $tenant);
        $this->expectException(AuthorizationException::class);
        app(ApprovalService::class)->decide($signing, $this->makeUser(Role::Superadmin), 'approved', null, null, ['signature_name' => $tenant->name], 'Signing for them');
    }

    public function test_signature_name_must_match_the_signer(): void
    {
        [$landlord, $tenant, $app, $approval] = $this->newApplication();
        $this->decide($approval, 'approved');
        $ag = $app->refresh()->rental->agreements()->first();
        try { $this->decide($this->pendingApproval($ag, $tenant), 'approved', null, ['signature_name' => 'Somebody Else']); $this->fail(); }
        catch (ValidationException $e) { $this->assertArrayHasKey('signature_name', $e->errors()); }
        $this->assertNull($ag->refresh()->tenant_signed_at);
    }

    public function test_landlord_and_property_verification_flow_with_first_admin_decision_winning(): void
    {
        $admin1 = $this->makeUser(Role::Admin); $admin2 = $this->makeUser(Role::Admin);
        $landlord = $this->makeUser(Role::Landlord);
        $landlord->landlordDetail->update(['verification_status' => VerificationStatus::Pending]);
        $landlord->profile->update(['id_number' => '784-1']);
        app(VerificationService::class)->submitLandlord($landlord);
        $this->assertSame(2, ApprovalRequest::where('type', 'landlord_verification')->where('status', 'pending')->count());
        $this->decide(ApprovalRequest::where('approver_id', $admin1->id)->firstOrFail(), 'approved', 'ID checked');
        $this->assertSame(VerificationStatus::Verified, $landlord->landlordDetail->refresh()->verification_status);
        $this->assertSame('cancelled', ApprovalRequest::where('approver_id', $admin2->id)->first()->status->value);

        $p = $this->makeProperty($landlord, PropertyStatus::Draft);
        $this->attachTitleDeed($p);
        app(VerificationService::class)->submitProperty($p, $landlord);
        $this->assertSame(PropertyStatus::PendingVerification, $p->refresh()->status);
        $this->decide(ApprovalRequest::where('subject_id', $p->id)->where('approver_id', $admin2->id)->where('status', 'pending')->firstOrFail(), 'approved', 'Deed verified');
        $this->assertSame(PropertyStatus::Verified, $p->refresh()->status);
        $this->assertNotNull($p->verified_at);
    }

    public function test_property_submission_rules(): void
    {
        $this->makeUser(Role::Admin);
        $svc = app(VerificationService::class);
        $unverified = $this->makeUser(Role::Landlord);
        $unverified->landlordDetail->update(['verification_status' => VerificationStatus::Pending]);
        $p = $this->makeProperty($unverified, PropertyStatus::Draft);
        try { $svc->submitProperty($p, $unverified); $this->fail('unverified landlord'); } catch (ValidationException $e) { $this->assertArrayHasKey('property', $e->errors()); }

        $landlord = $this->makeUser(Role::Landlord);
        $noDeed = \App\Models\Property::create(['owner_id' => $landlord->id, 'name' => 'No deed', 'type' => 'villa', 'address_line' => 'x', 'city' => 'Dubai', 'status' => PropertyStatus::Draft]);
        try { $svc->submitProperty($noDeed, $landlord); $this->fail('no title deed'); } catch (ValidationException $e) { $this->assertStringContainsString('title deed', $e->errors()['property'][0]); }

        $ok = $this->makeProperty($landlord, PropertyStatus::Verified);
        try { $svc->submitProperty($ok, $landlord); $this->fail('already verified'); } catch (ValidationException) { $this->addToAssertionCount(1); }
    }

    public function test_rejected_property_stays_hidden_and_info_request_is_communicated(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $landlord = $this->makeUser(Role::Landlord);
        $p = $this->makeProperty($landlord, PropertyStatus::Draft);
        $this->attachTitleDeed($p);
        app(VerificationService::class)->submitProperty($p, $landlord);
        $this->decide($this->pendingApproval($p, $admin), 'info_requested', 'Upload the title deed copy');
        $this->assertSame(PropertyStatus::InfoRequested, $p->refresh()->status);
        $this->assertSame('Upload the title deed copy', $p->verification_notes);
        $this->makeUnit($p);
        $this->assertSame(0, \App\Models\Unit::searchable()->count(), 'unverified property units are not searchable');
        app(VerificationService::class)->submitProperty($p, $landlord);
        $this->decide($this->pendingApproval($p, $admin), 'rejected', 'Deed does not match the owner');
        $this->assertSame(PropertyStatus::Rejected, $p->refresh()->status);
        $this->assertSame(0, \App\Models\Unit::searchable()->count());
    }

    public function test_by_default_the_signed_in_approver_decides_without_an_extra_code(): void
    {
        [$landlord, , , $approval] = $this->newApplication();
        $done = app(ApprovalService::class)->decide($approval, $landlord, 'approved', null, null);
        $this->assertSame('approved', $done->decision);
    }

    public function test_failed_code_delivery_tells_the_user_why(): void
    {
        $u = $this->makeUser(Role::Tenant);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        \Illuminate\Support\Facades\Mail::purge();
        try { app(\App\Services\OtpService::class)->issue($u->email, 'login', $u); $this->fail('expected failure'); }
        catch (\App\Exceptions\OtpException $e) { $this->assertStringContainsString('could not send the code', $e->getMessage()); $this->assertStringContainsString('not reachable', $e->getMessage()); }
    }
}
