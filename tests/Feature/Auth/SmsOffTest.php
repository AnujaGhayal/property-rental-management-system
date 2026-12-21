<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Mail\OtpMail;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Sms\ArraySmsDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

/** SMS is switched off by default (PRMS_SMS_ENABLED=false). The suite turns it on elsewhere; these tests cover the OFF state. */
class SmsOffTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase();
        ArraySmsDriver::reset();
        config(['prms.sms_enabled' => false]);
    }

    public function test_login_and_register_pages_only_offer_email(): void
    {
        $this->get('/login')->assertOk()->assertSee('Email address')->assertDontSee('mobile number')->assertDontSee('+971501234567');
        $this->get('/register')->assertOk()->assertDontSee('SMS code')->assertSee('optional contact number');
    }

    public function test_a_mobile_number_cannot_be_used_to_sign_in(): void
    {
        $this->makeUser(Role::Tenant, ['phone' => '+971501112233', 'phone_verified_at' => now()]);
        $this->post('/login/send', ['identifier' => '+971501112233'])->assertSessionHasErrors('identifier');
        $this->assertSame([], ArraySmsDriver::$sent ?? []);
    }

    public function test_registration_needs_an_email_and_keeps_the_phone_as_contact_detail_only(): void
    {
        Mail::fake();
        $base = ['account_type' => 'tenant', 'name' => 'Rania Test', 'terms' => '1'];
        $this->post('/register', $base + ['phone' => '+971509998877'])->assertSessionHasErrors('email');   // phone alone is not enough
        $this->post('/register', $base + ['email' => 'rania@test.local', 'phone' => '+971509998877', 'verify_via' => 'sms'])->assertRedirect(route('register.verify'));  // 'sms' is ignored
        Mail::assertSent(OtpMail::class);
        $u = User::where('email', 'rania@test.local')->first();
        $this->assertSame('+971509998877', $u->phone);
        $this->assertNull($u->phone_verified_at);
        $this->assertSame('email', $u->notification_preference);
        $this->assertSame([], ArraySmsDriver::$sent ?? []);

        // the phone number must not already belong to another account
        $this->post('/register', $base + ['email' => 'other@test.local', 'phone' => '+971509998877'])->assertSessionHasErrors('phone');
    }

    public function test_notifications_go_by_email_even_if_the_user_preferred_sms(): void
    {
        Mail::fake();
        $u = $this->makeUser(Role::Tenant, ['email' => 'sms.fan@test.local', 'phone' => '+971507776655', 'phone_verified_at' => now(), 'notification_preference' => 'both']);
        $this->assertNull($u->routeFor('sms'));
        $this->assertSame(['email'], app(NotificationService::class)->channelsFor($u));
        app(NotificationService::class)->notify($u, 'test', 'Hello', 'Body');
        $this->assertSame([], ArraySmsDriver::$sent ?? []);
    }

    public function test_profile_only_offers_email_notifications(): void
    {
        $u = $this->makeUser(Role::Tenant);
        $this->actingAs($u)->get('/portal/my-profile')->assertOk()->assertDontSee('E-mail and SMS');
    }
}
