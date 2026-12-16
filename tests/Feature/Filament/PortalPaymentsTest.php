<?php

namespace Tests\Feature\Filament;

use App\Enums\Role;
use App\Filament\Resources\Instalments\Pages\ListInstalments;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Models\Instalment;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\User;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsDomain;
use Tests\TestCase;

class PortalPaymentsTest extends TestCase
{
    use RefreshDatabase, BuildsDomain;

    private User $landlord; private User $tenant; private User $tenant2; private User $admin; private Rental $rental; private Rental $rental2; private Instalment $first;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase();
        Carbon::setTestNow('2026-06-15 10:00:00');
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        [$this->landlord, , $unit] = $this->marketplace();
        [, , $unit2] = $this->marketplace();
        $this->tenant = $this->makeUser(Role::Tenant);
        $this->tenant2 = $this->makeUser(Role::Tenant);
        $this->admin = $this->admin();
        $this->rental = $this->registerMidterm($unit, $this->tenant);
        $this->rental2 = $this->registerMidterm($unit2, $this->tenant2);
        $this->first = $this->rental->instalments()->orderBy('due_date')->first();
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    public function test_pay_now_success_records_payment_receipt_and_settles_the_instalment(): void
    {
        $this->actingAs($this->tenant);
        Livewire::test(ListInstalments::class)->assertTableActionVisible('pay', $this->first)->assertTableActionHidden('record_manual', $this->first)->assertTableActionHidden('set_status', $this->first)
            ->callTableAction('pay', $this->first, ['method' => 'dummy_card', 'outcome' => 'success', 'idempotency_key' => 'abc-1', 'confirm' => true])->assertHasNoTableActionErrors();
        $p = Payment::firstOrFail();
        $this->assertSame('succeeded', $p->status->value);
        $this->assertSame($this->tenant->id, $p->payer_id);
        $this->assertNotNull($p->receipt_number);
        $this->assertSame('paid', $this->first->refresh()->status->value);
        $this->get(route('payments.receipt', $p))->assertOk();
        // settled: no more Pay now
        Livewire::test(ListInstalments::class)->assertTableActionHidden('pay', $this->first);
        Livewire::test(ListPayments::class)->assertCanSeeTableRecords([$p])->assertTableActionVisible('receipt', $p);
    }

    public function test_pay_now_failure_keeps_the_instalment_due_and_can_be_retried(): void
    {
        $this->actingAs($this->tenant);
        foreach (['card_declined', 'insufficient_funds', 'network_error'] as $i => $outcome) {
            Livewire::test(ListInstalments::class)->callTableAction('pay', $this->first, ['method' => 'dummy_bank', 'outcome' => $outcome, 'idempotency_key' => 'k'.$i, 'confirm' => true]);
        }
        $this->assertSame(3, Payment::where('status', 'failed')->count());
        $this->assertNotNull(Payment::first()->failure_reason);
        $this->assertSame('0.00', (string) $this->first->refresh()->paid_amount);
        Livewire::test(ListInstalments::class)->assertTableActionVisible('pay', $this->first)->callTableAction('pay', $this->first, ['method' => 'dummy_card', 'outcome' => 'success', 'idempotency_key' => 'k9', 'confirm' => true]);
        $this->assertSame('paid', $this->first->refresh()->status->value);
        Livewire::test(ListPayments::class)->assertTableActionHidden('receipt', Payment::where('status', 'failed')->first());
    }

    public function test_double_submission_with_the_same_key_creates_a_single_payment(): void
    {
        $this->actingAs($this->tenant);
        $data = ['method' => 'dummy_card', 'outcome' => 'success', 'idempotency_key' => 'same-key', 'confirm' => true];
        Livewire::test(ListInstalments::class)->callTableAction('pay', $this->first, $data);
        // a second identical submission (double click / replay) is a no-op for the ledger
        app(\App\Services\PaymentService::class)->payNow($this->first->refresh(), $this->tenant, 'success', 'dummy_card', $this->tenant->id.'-same-key');
        $this->assertSame(1, Payment::count());
        $this->assertSame('30000.00', (string) $this->first->refresh()->paid_amount);
    }

    public function test_pay_form_requires_confirmation_and_a_valid_outcome(): void
    {
        $this->actingAs($this->tenant);
        Livewire::test(ListInstalments::class)->callTableAction('pay', $this->first, ['method' => 'dummy_card', 'outcome' => 'success', 'idempotency_key' => 'z', 'confirm' => false])->assertHasTableActionErrors(['confirm']);
        Livewire::test(ListInstalments::class)->callTableAction('pay', $this->first, ['method' => 'visa', 'outcome' => 'success', 'idempotency_key' => 'z', 'confirm' => true])->assertHasTableActionErrors(['method']);
        $this->assertSame(0, Payment::count());
    }

    public function test_tenant_cannot_see_or_pay_another_tenants_instalment(): void
    {
        $theirs = $this->rental2->instalments()->orderBy('due_date')->first();
        $this->actingAs($this->tenant);
        Livewire::test(ListInstalments::class)->assertCanNotSeeTableRecords([$theirs]);
        $this->assertFalse($this->tenant->can('pay', $theirs));
        $this->expectException(AuthorizationException::class);
        app(\App\Services\PaymentService::class)->payNow($theirs, $this->tenant);
    }

    public function test_landlord_sees_own_payments_read_only_and_cannot_pay_or_record(): void
    {
        app(\App\Services\PaymentService::class)->payNow($this->first, $this->tenant);
        $mine = Payment::firstOrFail();
        $this->actingAs($this->landlord);
        Livewire::test(ListPayments::class)->assertCanSeeTableRecords([$mine]);
        $open = $this->rental->instalments()->where('status', 'scheduled')->first();
        Livewire::test(ListInstalments::class)->assertCanSeeTableRecords([$open])->assertTableActionHidden('pay', $open)->assertTableActionHidden('record_manual', $open)->assertTableActionHidden('set_status', $open);
        $this->actingAs($this->tenant2);
        Livewire::test(ListPayments::class)->assertCanNotSeeTableRecords([$mine]);
    }

    public function test_staff_record_manual_payment_and_change_status_with_reasons(): void
    {
        $open = $this->rental->instalments()->where('status', 'scheduled')->orderBy('due_date')->first();
        $this->actingAs($this->admin);
        $t = fn () => Livewire::test(ListInstalments::class);
        $t()->assertCanSeeTableRecords([$open, $this->rental2->instalments()->first()])->assertTableActionVisible('record_manual', $open)->assertTableActionHidden('pay', $open);
        $t()->callTableAction('record_manual', $open, ['amount' => '99999.00', 'paid_at' => today()->toDateString(), 'reason' => 'Bank transfer received', 'confirm' => true])->assertHasTableActionErrors(['amount']);
        $t()->callTableAction('record_manual', $open, ['amount' => '10000.00', 'paid_at' => today()->toDateString(), 'reason' => 'ab', 'confirm' => true])->assertHasTableActionErrors(['reason']);
        $t()->callTableAction('record_manual', $open, ['amount' => '10000.00', 'paid_at' => today()->toDateString(), 'reason' => 'Bank transfer ref 123', 'confirm' => true]);
        $this->assertSame('partially_paid', $open->refresh()->status->value);
        $this->assertDatabaseHas('payments', ['method' => 'manual', 'recorded_by' => $this->admin->id, 'amount' => '10000.00']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.recorded_manually']);

        $t()->callTableAction('set_status', $open, ['status' => 'waived', 'reason' => 'x'])->assertHasTableActionErrors(['reason']);
        $t()->callTableAction('set_status', $open, ['status' => 'waived', 'reason' => 'Goodwill after complaint']);
        $this->assertSame('waived', $open->refresh()->status->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'instalment.status_changed', 'reason' => 'Goodwill after complaint']);
        $t()->callTableAction('set_status', $open, ['status' => 'scheduled', 'reason' => 'Reopened by mistake']);
        $this->assertSame('scheduled', $open->refresh()->status->value);
    }

    public function test_overdue_filter_and_display_status(): void
    {
        $due = $this->rental->instalments()->where('status', 'scheduled')->orderBy('due_date')->first();
        $due->update(['due_date' => today()->subDays(3)]);
        $this->assertSame('overdue', $due->refresh()->display_status->value);
        $this->actingAs($this->tenant);
        Livewire::test(ListInstalments::class)->filterTable('overdue', true)->assertCanSeeTableRecords([$due])->assertCanNotSeeTableRecords($this->rental->instalments()->where('id', '!=', $due->id)->get());
        Livewire::test(ListInstalments::class)->filterTable('status', 'overdue')->assertCanSeeTableRecords([$due]);
        $this->get('/portal')->assertOk();
    }
}
