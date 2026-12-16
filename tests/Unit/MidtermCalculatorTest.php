<?php

namespace Tests\Unit;

use App\Services\InstalmentCalculator;
use App\Services\MidtermCalculator;
use Tests\TestCase;

class MidtermCalculatorTest extends TestCase
{
    private function schedule(): array
    {
        $s = (new InstalmentCalculator)->generate('2026-01-15', 12, '120000', 4);
        $s[0]['paid_amount'] = '30000'; $s[0]['paid_at'] = '2026-01-10';
        $s[1]['paid_amount'] = '30000'; $s[1]['paid_at'] = '2026-04-20';
        return $s;
    }

    private function sum(string $today): array
    {
        return (new MidtermCalculator)->summarise('2026-01-15', '2027-01-14', $this->schedule(), $today);
    }

    public function test_duration_elapsed_and_remaining_use_actual_dates(): void
    {
        $r = $this->sum('2026-06-01');
        $this->assertSame(365, $r['total_days']);
        $this->assertSame('1 year', $r['total_duration']['text']);
        $this->assertSame(138, $r['elapsed_days']);
        $this->assertSame('4 months, 18 days', $r['elapsed']['text']);
        $this->assertSame(227, $r['remaining_days']);
        $this->assertSame(365, $r['elapsed_days'] + $r['remaining_days']);
    }

    public function test_balances_come_from_the_real_schedule(): void
    {
        $r = $this->sum('2026-06-01');
        $this->assertSame('120000.00', $r['contract_total']);
        $this->assertSame('60000.00', $r['amount_paid']);
        $this->assertSame('60000.00', $r['outstanding_balance']);
        $this->assertSame('2026-04-20', $r['last_payment_date']);
        $this->assertSame('2026-07-14', $r['rent_paid_through']);
        $this->assertSame('2026-07-15', $r['next_due_date']);
        $this->assertSame('30000.00', $r['next_instalment_amount']);
        $this->assertSame(2, $r['instalments_paid']);
        $this->assertSame('0.00', $r['overdue_amount']);
        $this->assertCount(2, $r['upcoming']);
    }

    public function test_unpaid_instalment_in_the_past_is_overdue(): void
    {
        $r = $this->sum('2026-08-01');
        $this->assertSame('30000.00', $r['overdue_amount']);
        $this->assertSame('2026-07-15', $r['overdue'][0]['due_date']);
    }

    public function test_unequal_schedule_is_respected(): void
    {
        $rows = [['due_date' => '2026-01-15', 'amount' => '70000', 'paid_amount' => '70000', 'paid_at' => '2026-01-15'], ['due_date' => '2026-07-15', 'amount' => '50000']];
        $r = (new MidtermCalculator)->summarise('2026-01-15', '2027-01-14', $rows, '2026-03-01');
        $this->assertSame('50000.00', $r['outstanding_balance']);
        $this->assertSame('50000.00', $r['next_instalment_amount']);
    }

    public function test_boundaries_before_start_on_start_and_on_end(): void
    {
        $before = $this->sum('2026-01-14');
        $this->assertSame(0, $before['elapsed_days']); $this->assertSame(365, $before['remaining_days']);
        $start = $this->sum('2026-01-15');
        $this->assertSame(1, $start['elapsed_days']); $this->assertSame(364, $start['remaining_days']);
        $end = $this->sum('2027-01-14');
        $this->assertSame(365, $end['elapsed_days']); $this->assertSame(0, $end['remaining_days']);
        $after = $this->sum('2027-03-01');
        $this->assertSame(365, $after['elapsed_days']); $this->assertSame(0, $after['remaining_days']);
    }

    public function test_fully_paid_schedule_has_no_next_payment(): void
    {
        $rows = $this->schedule();
        foreach ($rows as &$r) { $r['paid_amount'] = $r['amount']; $r['paid_at'] = '2026-01-10'; }
        $r = (new MidtermCalculator)->summarise('2026-01-15', '2027-01-14', $rows, '2026-06-01');
        $this->assertSame('0.00', $r['outstanding_balance']);
        $this->assertNull($r['next_due_date']);
        $this->assertSame('2027-01-14', $r['rent_paid_through']);
    }
}
