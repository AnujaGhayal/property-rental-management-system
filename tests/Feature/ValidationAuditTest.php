<?php

namespace Tests\Feature;

use App\Filament\Pages\MyProfile;
use App\Filament\Resources\Units\Pages\CreateUnit;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\Unit;
use App\Models\User;
use App\Rules\EmiratesId;
use App\Rules\InternationalPhone;
use App\Rules\PersonName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\AssignmentAFixtures;
use Tests\TestCase;

/** Validation audit (Dec 2026): field formats, numeric bounds, regex rule syntax, and server-side enforcement. */
class ValidationAuditTest extends TestCase
{
    use RefreshDatabase, AssignmentAFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPeople();
    }

    private function passes(object $rule, mixed $value): bool
    {
        return Validator::make(['f' => $value], ['f' => [$rule]])->passes();
    }

    public function test_phone_rule(): void
    {
        foreach (['+971501234567', '+971 50 123 4567', '+971-50-123-4567', '+44 20 7946 0958', null, ''] as $ok) $this->assertTrue($this->passes(new InternationalPhone, $ok), (string) $ok);
        foreach (['0501234567', '+971abc1234567', 'phone', '+0123456789', '+1234', ['+971501234567']] as $bad) $this->assertFalse($this->passes(new InternationalPhone, $bad), json_encode($bad));
    }

    public function test_emirates_id_rule(): void
    {
        foreach (['784-1990-1234567-1', '784199012345671', '784 1990 1234567 1'] as $ok) $this->assertTrue($this->passes(new EmiratesId, $ok), $ok);
        foreach (['785-1990-1234567-1', '784-1990-123456-1', '784-ABCD-1234567-1', 'P1234567'] as $bad) $this->assertFalse($this->passes(new EmiratesId, $bad), $bad);
    }

    public function test_person_name_rule(): void
    {
        foreach (["Mary O'Neil", 'Jean-Luc Picard', 'محمد العلي', 'Dr. A. Khan'] as $ok) $this->assertTrue($this->passes(new PersonName, $ok), $ok);
        foreach (['Agent 007', 'Robert<script>', 'name@x', '12345'] as $bad) $this->assertFalse($this->passes(new PersonName, $bad), $bad);
    }

    /** Guards against the BadMethodCallException: a regex inside a pipe-delimited rule string is split on its own "|". */
    public function test_no_regex_rule_is_written_in_pipe_string_form(): void
    {
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') continue;
            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match('/[\'"][^\'"]*\|\s*(not_)?regex:|[\'"](not_)?regex:[^\'"]*\|[a-z_]+(:|[\'"])/', $line)) $offenders[] = $file->getFilename().':'.($n + 1);
            }
        }
        $this->assertSame([], $offenders, 'Use an array of rules or Rule::regex() for regex rules.');
    }

    public function test_registration_rejects_digits_in_name_and_malformed_phone(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class); // several posts in one test; throttling is tested elsewhere
        $base = ['account_type' => 'tenant', 'email' => 'new@test.local', 'verify_via' => 'email', 'terms' => '1'];
        $this->post('/register', array_merge($base, ['name' => 'Agent 007']))->assertSessionHasErrors('name');
        $this->post('/register', array_merge($base, ['name' => 'Rania Test', 'phone' => '+971abc']))->assertSessionHasErrors('phone');
        $this->post('/register', array_merge($base, ['name' => 'Rania Test', 'email' => 'not-an-email']))->assertSessionHasErrors('email');
        $this->post('/register', array_merge($base, ['name' => 'Rania Test', 'email' => 't1@t.test']))->assertSessionHasErrors('email'); // duplicate
        $this->post('/register', array_merge($base, ['name' => 'Rania Test', 'account_type' => 'admin']))->assertSessionHasErrors('account_type'); // enum
        $this->assertSame(0, User::where('name', 'Rania Test')->count());
    }

    public function test_profile_rejects_bad_name_phone_emirates_id_and_overflowing_income(): void
    {
        $this->actingAs($this->tenant);
        Livewire::test(MyProfile::class)->fillForm(['name' => 'Tariq 2'])->call('save')->assertHasFormErrors(['name']);
        Livewire::test(MyProfile::class)->fillForm(['emergency_contact_phone' => 'call me'])->call('save')->assertHasFormErrors(['emergency_contact_phone']);
        Livewire::test(MyProfile::class)->fillForm(['id_type' => 'emirates_id', 'id_number' => '12345'])->call('save')->assertHasFormErrors(['id_number']);
        Livewire::test(MyProfile::class)->fillForm(['id_type' => 'passport', 'id_number' => 'P1234567'])->call('save')->assertHasNoFormErrors();
        Livewire::test(MyProfile::class)->fillForm(['tenant' => ['household_size' => 1, 'monthly_income' => 1e15]])->call('save')->assertHasFormErrors(['tenant.monthly_income']);
        Livewire::test(MyProfile::class)->fillForm(['tenant' => ['household_size' => 1, 'monthly_income' => '1000.123']])->call('save')->assertHasFormErrors(['tenant.monthly_income']);
        Livewire::test(MyProfile::class)->fillForm(['date_of_birth' => today()->subYears(5)->toDateString()])->call('save')->assertHasFormErrors(['date_of_birth']);

        Livewire::test(MyProfile::class)->fillForm(['emergency_contact_phone' => '+971 50 999 8888', 'id_type' => 'emirates_id', 'id_number' => '784-1990-1234567-1'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('+971509998888', $this->tenant->fresh()->profile->emergency_contact_phone);
    }

    public function test_existing_legacy_name_does_not_block_saving_the_profile(): void
    {
        $this->tenant->update(['name' => 'Unit 7 Tenant']);   // e.g. created by staff before the name rule existed
        $this->actingAs($this->tenant->fresh());
        Livewire::test(MyProfile::class)->fillForm(['nationality' => 'Egypt'])->call('save')->assertHasNoFormErrors();
        Livewire::test(MyProfile::class)->fillForm(['name' => 'Unit 8 Tenant'])->call('save')->assertHasFormErrors(['name']);
    }

    public function test_admin_can_edit_a_user_with_a_legacy_name_but_not_set_a_new_invalid_one(): void
    {
        $this->tenant->update(['name' => 'Unit 7 Tenant']);
        $this->actingAs($this->admin);
        Livewire::test(\App\Filament\Resources\Users\Pages\EditUser::class, ['record' => $this->tenant->id])
            ->fillForm(['profile' => ['nationality' => 'Egypt']])->call('save')->assertHasNoFormErrors();
        Livewire::test(\App\Filament\Resources\Users\Pages\EditUser::class, ['record' => $this->tenant->id])
            ->fillForm(['name' => 'Unit 8 Tenant'])->call('save')->assertHasFormErrors(['name']);
        $this->assertSame('Unit 7 Tenant', $this->tenant->fresh()->name);
    }

    public function test_admin_user_form_validates_emirates_id_and_name(): void
    {
        $this->actingAs($this->admin);
        $data = ['name' => 'New Person', 'email' => 'new@t.test', 'roles' => ['tenant'], 'status' => 'active', 'notification_preference' => 'email'];
        Livewire::test(CreateUser::class)->fillForm($data + ['profile' => ['id_type' => 'emirates_id', 'id_number' => 'ABC']])->call('create')->assertHasFormErrors(['profile.id_number']);
        Livewire::test(CreateUser::class)->fillForm(array_merge($data, ['name' => 'X<b>1</b>']))->call('create')->assertHasFormErrors(['name']);
        $this->assertSame(0, User::where('email', 'new@t.test')->count());
    }

    public function test_unit_rent_bounds_and_precision_are_enforced_server_side(): void
    {
        $p = $this->property($this->landlord);
        $this->actingAs($this->landlord);
        $base = ['property_id' => $p->id, 'unit_number' => '1', 'bedrooms' => 1, 'bathrooms' => 1, 'furnishing' => 'furnished', 'security_deposit' => 0, 'status' => 'available'];
        Livewire::test(CreateUnit::class)->fillForm($base + ['annual_rent' => 99999999999])->call('create')->assertHasFormErrors(['annual_rent']);
        Livewire::test(CreateUnit::class)->fillForm($base + ['annual_rent' => '50000.555'])->call('create')->assertHasFormErrors(['annual_rent']);
        Livewire::test(CreateUnit::class)->fillForm($base + ['annual_rent' => 'abc'])->call('create')->assertHasFormErrors(['annual_rent']);
        $this->assertSame(0, Unit::count());
        Livewire::test(CreateUnit::class)->fillForm($base + ['annual_rent' => '50000.50'])->call('create')->assertHasNoFormErrors();
    }

    public function test_tenant_cannot_reach_staff_forms_directly(): void
    {
        $this->actingAs($this->tenant);
        $this->get('/portal/users/create')->assertForbidden();
        Livewire::test(CreateUser::class)->assertForbidden();
    }
}
