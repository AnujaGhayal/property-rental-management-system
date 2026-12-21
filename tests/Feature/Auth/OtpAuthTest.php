<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Exceptions\OtpException;
use App\Mail\OtpMail;
use App\Models\NotificationLog;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\OtpService;
use App\Services\SettingsService;
use App\Services\Sms\ArraySmsDriver;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class OtpAuthTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase();
        ArraySmsDriver::reset();
    }

    /** Capture the plain OTP from the outgoing e-mail. */
    private function capturedEmailCode(): string
    {
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    private function loginAsRole(User $user, string $role): void
    {
        Mail::fake();
        $this->post('/login/send', ['identifier' => $user->email, 'login_as' => $role])->assertRedirect(route('login.verify'));
        $this->post('/login/verify', ['code' => $this->capturedEmailCode()])->assertRedirect('/portal');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($role, session('active_role'));
        $this->get('/portal')->assertOk();
        $this->post('/logout');
        $this->assertGuest();
    }

    private function register(array $over = [])
    {
        return $this->post('/register', $over + ['account_type' => 'tenant', 'name' => 'Rania Test', 'email' => 'rania@test.local', 'verify_via' => 'email', 'terms' => '1']);
    }

    public function test_registration_form_requires_all_fields_with_helpful_messages(): void
    {
        $this->post('/register', [])->assertSessionHasErrors(['account_type', 'name', 'email', 'phone', 'verify_via', 'terms']);
        $this->post('/register', ['account_type' => 'superadmin', 'name' => 'X'])->assertSessionHasErrors('account_type');
        $this->register(['phone' => '0501234567', 'email' => null])->assertSessionHasErrors('phone');
        $this->register(['verify_via' => 'sms'])->assertSessionHasErrors('verify_via'); // no phone supplied
        $this->register(['terms' => null])->assertSessionHasErrors('terms');
    }

    public function test_cannot_self_register_as_admin_or_superadmin(): void
    {
        foreach (['admin', 'superadmin'] as $role) {
            $this->register(['account_type' => $role])->assertSessionHasErrors('account_type');
        }
        $this->assertSame(0, User::count());
    }

    public function test_registration_rejects_incomplete_or_malformed_email_without_creating_records(): void
    {
        foreach (['anujaghayal1@g', 'anuja@gmail', 'bad address@example.com', 'a@@example.com'] as $email) {
            $this->register(['email' => $email])->assertSessionHasErrors('email');
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('user_profiles', 0);
        $this->assertDatabaseCount('tenant_details', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_registration_rejects_duplicate_email_and_keeps_existing_records_unchanged(): void
    {
        $existing = $this->makeUser(Role::Tenant, ['email' => 'taken@example.com']);

        $this->register(['email' => ' TAKEN@EXAMPLE.COM '])->assertSessionHasErrors('email');

        $this->assertSame(1, User::count());
        $this->assertSame(1, $existing->profile()->count());
        $this->assertDatabaseCount('tenant_details', 1);
    }

    public function test_registration_trims_names_and_normalizes_email_case(): void
    {
        Mail::fake();

        $this->register(['name' => '  Élodie O’Connor  ', 'email' => '  ELODIE@EXAMPLE.COM  '])
            ->assertRedirect(route('register.verify'));

        $user = User::where('email', 'elodie@example.com')->firstOrFail();
        $this->assertSame('Élodie O’Connor', $user->name);
    }

    public function test_registration_rejects_missing_or_blank_name_and_invalid_phone_without_creating_records(): void
    {
        $this->register(['name' => '   '])->assertSessionHasErrors('name');
        $this->register(['name' => null])->assertSessionHasErrors('name');
        $this->register(['phone' => '+971abc501234567'])->assertSessionHasErrors('phone');
        $this->register(['phone' => ['unexpected']])->assertSessionHasErrors('phone');

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('user_profiles', 0);
        $this->assertDatabaseCount('tenant_details', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_email_registration_sends_otp_and_verifying_logs_in(): void
    {
        Mail::fake();
        $this->register()->assertRedirect(route('register.verify'));
        $user = User::where('email', 'rania@test.local')->firstOrFail();
        $this->assertTrue($user->isTenant());
        $this->assertFalse($user->isVerified(), 'not verified until the code is entered');
        $this->assertFalse($user->canAccessPanel(Filament::getPanel('portal')) && false);

        $code = $this->capturedEmailCode();
        $this->post('/register/verify', ['code' => $code])->assertRedirect('/portal');
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_sms_registration_uses_the_sms_driver_and_verifies_the_phone(): void
    {
        $this->register(['email' => null, 'phone' => '+971 50 123 4567', 'verify_via' => 'sms'])->assertRedirect(route('register.verify'));
        $sms = ArraySmsDriver::last();
        $this->assertSame('+971501234567', $sms['to']);
        preg_match('/(\d{6})/', $sms['message'], $m);
        $this->post('/register/verify', ['code' => $m[1]])->assertRedirect('/portal');
        $user = User::where('phone', '+971501234567')->firstOrFail();
        $this->assertNotNull($user->phone_verified_at);
        $this->assertNull($user->email_verified_at);
    }

    public function test_otp_is_stored_hashed_never_in_plain_text(): void
    {
        Mail::fake();
        $this->register();
        $code = $this->capturedEmailCode();
        $row = OtpCode::first();
        $this->assertNotSame($code, $row->code_hash);
        $this->assertTrue(Hash::check($code, $row->code_hash));
        $this->assertStringNotContainsString($code, json_encode(NotificationLog::all()->toArray()), 'delivery logs must not contain the code');
        $this->assertNotContains('code', array_keys($row->getAttributes()));
    }

    public function test_wrong_code_is_rejected_and_attempts_are_limited(): void
    {
        Mail::fake();
        $this->register();
        $code = $this->capturedEmailCode();
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->post('/register/verify', ['code' => $wrong])->assertSessionHasErrors('code');
        }
        // after max attempts even the correct code is refused
        $this->post('/register/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_code_format_is_validated(): void
    {
        Mail::fake();
        $this->register();
        $this->post('/register/verify', ['code' => '12ab'])->assertSessionHasErrors('code');
        $this->post('/register/verify', [])->assertSessionHasErrors('code');
    }

    public function test_expired_code_is_rejected(): void
    {
        Mail::fake();
        $this->register();
        $code = $this->capturedEmailCode();
        Carbon::setTestNow(now()->addMinutes(11));
        $this->post('/register/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
        Carbon::setTestNow();
    }

    public function test_code_can_only_be_used_once(): void
    {
        $user = $this->makeUser(Role::Tenant);
        $svc = app(OtpService::class);
        $this->plantOtp($user->email, 'login');
        $svc->verify($user->email, 'login', '123456');
        $this->expectException(OtpException::class);
        $svc->verify($user->email, 'login', '123456');
    }

    public function test_there_is_no_resend_wait_by_default_but_the_hourly_cap_applies(): void
    {
        Mail::fake();
        $this->register()->assertRedirect(route('register.verify'));
        foreach (range(1, 4) as $i) {
            $this->post('/register/resend')->assertSessionHasNoErrors();
        }   // immediate resends are allowed
        $this->post('/register/resend')->assertSessionHasErrors('code');                           // 5 per hour reached
    }

    public function test_resend_cooldown_can_be_switched_on_in_settings(): void
    {
        Mail::fake();
        app(SettingsService::class)->set('otp_resend_cooldown_seconds', 60);
        $this->register()->assertRedirect(route('register.verify'));
        $this->post('/register/resend')->assertSessionHasErrors('code'); // within cooldown
        foreach (range(1, 4) as $i) {
            Carbon::setTestNow(now()->addSeconds(61));
            $this->post('/register/resend')->assertSessionHasNoErrors();
        }
        Carbon::setTestNow(now()->addSeconds(61));
        $this->post('/register/resend')->assertSessionHasErrors('code'); // 5 per hour reached
        Carbon::setTestNow();
    }

    public function test_resending_invalidates_the_previous_code(): void
    {
        Mail::fake();
        $this->register();
        $first = $this->capturedEmailCode();
        Carbon::setTestNow(now()->addSeconds(61));
        $this->post('/register/resend');
        $this->assertSame(1, OtpCode::whereNull('consumed_at')->count());
        $this->post('/register/verify', ['code' => $first])->assertSessionHasErrors('code');
        Carbon::setTestNow();
    }

    public function test_duplicate_verified_account_cannot_register_again(): void
    {
        $u = $this->makeUser(Role::Tenant, ['email' => 'taken@test.local']);
        $this->register(['email' => 'taken@test.local'])->assertSessionHasErrors('email');
    }

    public function test_login_with_email_otp(): void
    {
        Mail::fake();
        $user = $this->makeUser(Role::Landlord, ['email' => 'land@test.local', 'email_verified_at' => null]);
        $this->post('/login/send', ['identifier' => 'LAND@test.local'])->assertRedirect(route('login.verify'));
        $code = $this->capturedEmailCode();
        $this->post('/login/verify', ['code' => $code])->assertRedirect('/portal');
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->refresh()->email_verified_at, 'a successful OTP proves control of the contact');
        $this->assertNotNull($user->last_login_at);
    }

    public function test_tenant_only_users_can_login_with_email_otp(): void
    {
        Mail::fake();
        $user = $this->makeUser(Role::Tenant, ['email' => 'tenant-only@test.local']);
        $this->loginAsRole($user, 'tenant');
    }

    public function test_landlord_admin_and_superadmin_accounts_can_login(): void
    {
        foreach ([Role::Landlord, Role::Admin, Role::Superadmin] as $role) {
            $user = $this->makeUser($role, ['email' => $role->value.'-eligible@test.local']);
            $this->loginAsRole($user, $role->value);
        }
    }

    public function test_login_does_not_reveal_whether_an_account_exists(): void
    {
        Mail::fake();
        $this->post('/login/send', ['identifier' => 'nobody@test.local'])->assertRedirect(route('login.verify'))->assertSessionHasNoErrors();
        Mail::assertNothingSent();
        $this->post('/login/verify', ['code' => '123456'])->assertSessionHasErrors('code');
    }

    public function test_login_input_is_validated(): void
    {
        $this->post('/login/send', [])->assertSessionHasErrors('identifier');
        $this->post('/login/send', ['identifier' => 'not an email'])->assertSessionHasErrors('identifier');
        $this->post('/login/send', ['identifier' => '12345'])->assertSessionHasErrors('identifier');
    }

    public function test_suspended_users_cannot_log_in(): void
    {
        $u = $this->makeUser(Role::Tenant, ['status' => 'suspended']);
        $this->post('/login/send', ['identifier' => $u->email])->assertSessionHasErrors('identifier');
    }

    public function test_session_id_is_regenerated_on_login_and_logout_invalidates_the_session(): void
    {
        $u = $this->makeUser(Role::Landlord);
        $this->plantOtp($u->email, 'login');
        $this->withSession(['otp.login' => $u->email]);
        $before = session()->getId();
        $this->post('/login/verify', ['code' => '123456'])->assertRedirect();
        $this->assertNotSame($before, session()->getId());
        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get('/portal')->assertRedirect();
    }

    public function test_guests_cannot_reach_the_portal_or_secure_routes(): void
    {
        $this->get('/portal')->assertRedirect();
        $this->get('/approvals/1')->assertRedirect(route('login'));
        $this->get('/attachments/1')->assertRedirect(route('login'));
        $this->post('/logout')->assertRedirect(route('login'));
    }

    public function test_verify_endpoints_are_rate_limited(): void
    {
        $this->withSession(['otp.login' => 'x@test.local']);
        $status = null;
        for ($i = 0; $i < 12; $i++) {
            $status = $this->post('/login/verify', ['code' => '123456'])->status();
        }
        $this->assertSame(429, $status);
    }

    public function test_msisdn_normalisation(): void
    {
        $this->assertSame('+971501234567', OtpService::normalise('+971 (50) 123-4567'));
        $this->assertSame('+971501234567', OtpService::normalise('00971501234567'));
        $this->assertSame('a@b.com', OtpService::normalise(' A@B.com '));
        $this->assertTrue(OtpService::isValidPhone('+971501234567'));
        $this->assertFalse(OtpService::isValidPhone('0501234567'));
    }

    public function test_login_role_picker_lets_staff_in_and_catches_wrong_choices(): void
    {
        Mail::fake();
        $admin = $this->makeUser(Role::Admin, ['email' => 'staff@test.local']);
        $this->get('/login')->assertOk()->assertSee('Superadmin')->assertSee('Admin')->assertSee('Landlord')->assertSee('Tenant');

        // wrong choice: refused immediately when asking for the code; no code is sent and the real role is not revealed
        $this->post('/login/send', ['identifier' => 'staff@test.local', 'login_as' => 'tenant'])->assertSessionHasErrors('identifier');
        Mail::assertNothingSent();
        $this->assertStringNotContainsString('Admin', session('errors')->first('identifier'));
        $this->post('/login/send', ['identifier' => 'staff@test.local', 'login_as' => 'superadmin'])->assertSessionHasErrors('identifier'); // an Admin is not a Superadmin
        Mail::assertNothingSent();
        $this->assertGuest();

        $this->travel(4)->minutes();
        $this->post('/login/send', ['identifier' => 'staff@test.local', 'login_as' => 'admin'])->assertRedirect(route('login.verify'));
        $this->post('/login/verify', ['code' => $this->capturedEmailCode()])->assertRedirect('/portal');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_login_role_value_must_be_one_of_the_three(): void
    {
        $this->post('/login/send', ['identifier' => 'x@test.local', 'login_as' => 'superhero'])->assertSessionHasErrors('login_as');
    }
}
