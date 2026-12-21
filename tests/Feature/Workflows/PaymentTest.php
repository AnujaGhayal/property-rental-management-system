<?php

namespace Tests\Feature\Workflows;

use App\Enums\InstalmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Instalment;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\User;
use App\Services\InstalmentService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private User $tenant; private User $landlord; private Rental $rental; private Instalment $first;

    protected function setUp(): void
    {
        parent::setUp(); $this->seedBase(); Carbon::setTestNow('2026-06-15 10:00:00');
        [$this->landlord, , $unit] = $this->marketplace();
        $this->tenant = $this->makeUser(Role::Tenant);
        $this->rental = $this->registerMidterm($unit, $this->tenant);
        $this->first = $this->rental->instalments()->first();
    }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function pay(?Instalment $i = null, string $outcome = 'success', ?User $by = null, ?string $key = null): Payment
    {
        return app(PaymentService::class)->payNow($i ?? $this->first, $by ?? $this->tenant, $outcome, 'dummy_card', $key);
    }

    public function test_instalment_options_one_to_twelve_all_work_and_amounts_add_up(): void
    {
        $svc = app(\App\Services\InstalmentCalculator::class);
        foreach ([1 => '120000.00', 2 => '60000.00', 4 => '30000.00', 12 => '10000.00'] as $n => $each) {
            $rows = $svc->generate('2026-01-01', 12, '120000', $n);
            $this->assertCount($n, $rows);
            $this->assertSame($each, $rows[0]['amount']);
        }
    }

    public function test_successful_dummy_payment_settles_the_instalment_and_issues_a_receipt(): void
    {
        $p = $this->pay();
        $this->assertSame(PaymentStatus::Succeeded, $p->status);
        $this->assertSame('30000.00', (string) $p->amount);
        $this->assertMatchesRegularExpression('/^RCPT-2026-\d{6}$/', $p->receipt_number);
        $this->assertSame(InstalmentStatus::Paid, $this->first->refresh()->status);
        $this->assertSame('30000.00', (string) $this->first->paid_amount);
        $this->assertNotNull($this->first->paid_at);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->tenant->id, 'type' => 'payment_confirmed']);
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->landlord->id, 'type' => 'payment_received']);
    }

    public function test_simulated_failures_leave_the_instalment_unpaid_and_can_be_retried(): void
    {
        foreach (['card_declined', 'insufficient_funds', 'network_error'] as $o) {
            $p = $this->pay(null, $o);
            $this->assertSame(PaymentStatus::Failed, $p->status);
            $this->assertNotNull($p->failure_reason);
            $this->assertNull($p->receipt_number);
            $this->assertSame(InstalmentStatus::Scheduled, $this->first->refresh()->status);
            $this->assertSame('0.00', (string) $this->first->paid_amount);
        }
        $this->assertDatabaseHas('notification_logs', ['user_id' => $this->tenant->id, 'type' => 'payment_failed']);
        $this->assertSame(PaymentStatus::Succeeded, $this->pay()->status);
        $this->assertSame(4, $this->first->payments()->count());
    }

    public function test_paid_instalment_cannot_be_paid_twice(): void
    {
        $this->pay();
        $this->expectException(ValidationException::class);
        $this->pay();
    }

    public function test_same_idempotency_key_returns_the_original_payment_without_double_charging(): void
    {
        $a = $this->pay(null, 'success', null, 'key-123');
        $b = $this->pay(null, 'success', null, 'key-123');
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, Payment::count());
    }

    public function test_a_payment_already_in_progress_blocks_another(): void
    {
        Payment::create(['instalment_id' => $this->first->id, 'rental_id' => $this->rental->id, 'reference' => 'PAY-PENDING', 'amount' => '30000', 'status' => PaymentStatus::Pending]);
        $this->expectException(ValidationException::class);
        $this->pay();
    }

    public function test_only_the_tenant_or_staff_can_pay(): void
    {
        foreach ([$this->makeUser(Role::Tenant), $this->landlord] as $u) {
            try { $this->pay(null, 'success', $u); $this->fail('unauthorised payer'); } catch (AuthorizationException) { $this->addToAssertionCount(1); }
        }
        $this->assertSame(0, Payment::count());
    }

    public function test_staff_without_payments_permission_cannot_start_a_payment(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $admin->revokePermissionTo('payments.manage');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        try { $this->pay(null, 'success', $admin->fresh()); $this->fail('staff without payments.manage paid'); } catch (AuthorizationException) { $this->addToAssertionCount(1); }
        $this->assertSame(0, Payment::count());
    }

    public function test_status_change_uses_the_current_row_not_a_stale_model(): void
    {
        $stale = Instalment::find($this->first->id);   // loaded before the payment below
        $this->pay();                                   // pays the instalment in full
        $this->expectException(ValidationException::class);
        app(PaymentService::class)->setInstalmentStatus($stale, $this->makeUser(Role::Admin), InstalmentStatus::Waived, 'Goodwill gesture approved');
    }

    public function test_unknown_outcome_or_method_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->pay(null, 'steal_money');
    }

    public function test_balances_and_overdue_status(): void
    {
        $totals = app(InstalmentService::class)->totals($this->rental);
        $this->assertSame(['total' => '120000.00', 'paid' => '0.00', 'outstanding' => '120000.00'], $totals);
        $this->pay();
        $this->assertSame('90000.00', app(InstalmentService::class)->totals($this->rental)['outstanding']);

        $second = $this->rental->instalments()->orderBy('due_date')->get()[1];
        $this->assertSame(InstalmentStatus::Scheduled, $second->display_status);
        Carbon::setTestNow($second->due_date->copy()->addDay());
        $this->assertSame(InstalmentStatus::Overdue, $second->refresh()->display_status);
        Carbon::setTestNow($second->due_date);
        $this->assertSame(InstalmentStatus::Scheduled, $second->refresh()->display_status, 'due today is not yet overdue');
    }

    public function test_receipt_numbers_are_unique(): void
    {
        $numbers = $this->rental->instalments->take(3)->map(fn ($i) => $this->pay($i)->receipt_number);
        $this->assertCount(3, $numbers->unique());
    }

    public function test_admin_can_record_a_manual_payment_with_a_mandatory_reason_and_audit(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $svc = app(PaymentService::class);
        try { $svc->recordManual($this->first, $admin, '30000', 'x'); $this->fail(); } catch (ValidationException $e) { $this->assertArrayHasKey('reason', $e->errors()); }
        try { $svc->recordManual($this->first, $admin, '99999', 'Bank transfer received'); $this->fail(); } catch (ValidationException $e) { $this->assertArrayHasKey('amount', $e->errors()); }
        try { $svc->recordManual($this->first, $this->tenant, '100', 'tenant tries'); $this->fail(); } catch (AuthorizationException) { $this->addToAssertionCount(1); }

        $p = $svc->recordManual($this->first, $admin, '10000', 'Cash received at office');
        $this->assertSame('manual', $p->method);
        $this->assertSame($admin->id, $p->recorded_by);
        $this->assertSame(InstalmentStatus::PartiallyPaid, $this->first->refresh()->status);
        $this->assertSame('20000.00', $this->first->outstanding);
        $svc->recordManual($this->first->refresh(), $admin, '20000', 'Balance received');
        $this->assertSame(InstalmentStatus::Paid, $this->first->refresh()->status);
        $log = AuditLog::where('action', 'payment.recorded_manually')->first();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertNotEmpty($log->reason);
    }

    public function test_waiving_an_instalment_needs_reason_and_permission(): void
    {
        $svc = app(PaymentService::class);
        $admin = $this->makeUser(Role::Admin);
        $svc->setInstalmentStatus($this->first, $admin, InstalmentStatus::Waived, 'Goodwill gesture approved by owner');
        $this->assertSame(InstalmentStatus::Waived, $this->first->refresh()->status);
        $this->assertSame('0.00', $this->first->outstanding);
        $this->assertTrue(AuditLog::where('action', 'instalment.status_changed')->whereNotNull('reason')->exists());
        $this->expectException(AuthorizationException::class);
        $svc->setInstalmentStatus($this->first, $this->landlord, InstalmentStatus::Cancelled, 'landlord tries it');
    }

    public function test_payment_reminders_go_out_7_3_1_days_before_due_once_each(): void
    {
        $svc = app(PaymentService::class);
        $due = $this->rental->instalments()->orderBy('due_date')->get()[1]->due_date; // future instalment
        $this->first->update(['status' => InstalmentStatus::Paid, 'paid_amount' => 30000]);
        $sent = [];
        foreach ([10, 8, 7, 6, 3, 2, 1, 0] as $daysBefore) {
            Carbon::setTestNow($due->copy()->subDays($daysBefore)->setTime(8, 0));
            $sent[$daysBefore] = $svc->sendReminders();
            if ($daysBefore === 7) $this->assertSame(0, $svc->sendReminders(), 'same day is idempotent');
        }
        $this->assertSame([10 => 0, 8 => 0, 7 => 1, 6 => 0, 3 => 1, 2 => 0, 1 => 1, 0 => 0], $sent);
        $this->assertSame(3, \App\Models\NotificationLog::where('type', 'payment_reminder')->where('channel', 'email')->count());
    }

    public function test_overdue_instalments_get_a_weekly_notice(): void
    {
        $svc = app(PaymentService::class);
        Carbon::setTestNow($this->first->due_date->copy()->addDays(7));
        $this->assertSame(1, $svc->sendReminders());
        Carbon::setTestNow($this->first->due_date->copy()->addDays(8));
        $this->assertSame(0, $svc->sendReminders());
        $this->assertDatabaseHas('notification_logs', ['type' => 'payment_reminder', 'subject' => 'Payment overdue']);
    }

    public function test_tenant_can_open_the_receipt_of_their_own_historic_payment_but_not_someone_elses(): void
    {
        $tenant = $this->makeUser(\App\Enums\Role::Tenant); $other = $this->makeUser(\App\Enums\Role::Tenant);
        $rental = $this->registerMidterm($this->makeUnit($this->makeProperty($this->makeUser(\App\Enums\Role::Landlord))), $tenant);
        $pay = \App\Models\Payment::create(['rental_id' => $rental->id, 'instalment_id' => $rental->instalments()->first()->id, 'amount' => '100.00', 'method' => 'dummy_card', 'status' => 'succeeded', 'reference' => 'PAY-HIST', 'paid_at' => now()]);
        $this->actingAs($tenant)->get(route('payments.receipt', $pay))->assertOk();
        $this->assertNotNull($pay->fresh()->receipt_number);
        $this->actingAs($other)->get(route('payments.receipt', $pay))->assertForbidden();
    }
}
