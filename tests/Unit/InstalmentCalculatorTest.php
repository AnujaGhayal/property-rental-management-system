<?php

namespace Tests\Unit;

use App\Services\InstalmentCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstalmentCalculatorTest extends TestCase
{
    use RefreshDatabase; // error messages format money using the configured currency setting

    private function calc(): InstalmentCalculator { return new InstalmentCalculator; }

    public static function counts(): array
    {
        return ['annual in 1' => [1, '120000.00'], 'in 2' => [2, '60000.00'], 'in 3' => [3, '40000.00'], 'in 4' => [4, '30000.00'], 'in 6' => [6, '20000.00'], 'in 12' => [12, '10000.00']];
    }

    #[DataProvider('counts')]
    public function test_annual_rent_of_120000_splits_exactly(int $n, string $each): void
    {
        $rows = $this->calc()->generate('2026-01-15', 12, '120000', $n);
        $this->assertCount($n, $rows);
        foreach ($rows as $r) $this->assertSame($each, $r['amount']);
        $this->assertSame('120000.00', number_format(array_sum(array_column($rows, 'amount')), 2, '.', ''));
        $this->assertSame('2026-01-15', $rows[0]['due_date']);
        $this->assertSame('2027-01-14', end($rows)['period_end']);
    }

    public function test_every_instalment_count_from_1_to_12_sums_to_the_contract_total(): void
    {
        foreach (range(1, 12) as $n) {
            $rows = $this->calc()->generate('2026-03-31', 12, '99999.99', $n);
            $this->assertCount($n, $rows);
            $this->assertSame('99999.99', number_format(round(array_sum(array_map(fn ($r) => (float) $r['amount'] * 100, $rows))) / 100, 2, '.', ''), "n=$n");
        }
    }

    public function test_remainder_cents_go_to_the_first_instalments(): void
    {
        $rows = $this->calc()->generate('2026-01-01', 12, '100000.00', 3);
        $this->assertSame(['33333.34', '33333.33', '33333.33'], array_column($rows, 'amount'));
    }

    public function test_due_dates_are_spread_across_the_term_and_do_not_overflow_month_ends(): void
    {
        $rows = $this->calc()->generate('2026-01-31', 12, '120000', 12);
        $this->assertSame('2026-02-28', $rows[1]['due_date']);
        $this->assertSame('2026-03-31', $rows[2]['due_date']);
    }

    public function test_partial_year_contract_total_is_prorated_by_months(): void
    {
        $this->assertSame('60000.00', $this->calc()->contractTotal('120000', 6));
        $this->assertSame('240000.00', $this->calc()->contractTotal('120000', 24));
    }

    #[DataProvider('invalid')]
    public function test_invalid_counts_are_rejected(int $count, int $months): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->calc()->generate('2026-01-01', $months, '1000', $count);
    }

    public static function invalid(): array { return ['zero' => [0, 12], 'thirteen' => [13, 12], 'more than months' => [4, 3]]; }

    public function test_explicit_unequal_schedule_validates_against_total(): void
    {
        $rows = [['due_date' => '2026-01-01', 'amount' => '70000'], ['due_date' => '2026-07-01', 'amount' => '50000']];
        $this->assertSame([], $this->calc()->validateSchedule($rows, '120000', '2026-01-01', '2026-12-31'));
        $this->assertNotEmpty($this->calc()->validateSchedule($rows, '130000', '2026-01-01', '2026-12-31'));
    }

    public function test_schedule_validation_catches_bad_rows(): void
    {
        $c = $this->calc();
        $this->assertNotEmpty($c->validateSchedule([], '1', '2026-01-01', '2026-12-31'));
        $this->assertNotEmpty($c->validateSchedule([['due_date' => '2026-07-01', 'amount' => '10'], ['due_date' => '2026-01-01', 'amount' => '10']], '20', '2026-01-01', '2026-12-31'), 'out of order');
        $this->assertNotEmpty($c->validateSchedule([['due_date' => '2026-01-01', 'amount' => '10', 'paid_amount' => '11', 'paid_at' => '2026-01-01']], '10', '2026-01-01', '2026-12-31'), 'overpaid');
        $this->assertNotEmpty($c->validateSchedule([['due_date' => '2026-01-01', 'amount' => '10', 'paid_amount' => '5']], '10', '2026-01-01', '2026-12-31'), 'paid without date');
        $this->assertNotEmpty($c->validateSchedule([['due_date' => '2026-01-01', 'amount' => '0']], '0', '2026-01-01', '2026-12-31'), 'zero amount');
        $thirteen = array_map(fn ($i) => ['due_date' => '2026-01-01', 'amount' => '1'], range(1, 13));
        $this->assertNotEmpty($c->validateSchedule($thirteen, '13', '2026-01-01', '2026-12-31'), 'more than 12');
    }

    public function test_monthly_plan_is_one_payment_per_month_for_any_term_and_sums_exactly(): void
    {
        foreach ([2, 7, 12, 13, 24, 36] as $months) {
            $rows = $this->calc()->generate('2026-01-31', $months, '100000.01', $months);
            $this->assertCount($months, $rows);
            $this->assertSame(round(100000.01 * $months / 12 * 100), round(array_sum(array_map(fn ($r) => (float) $r['amount'] * 100, $rows))), "months=$months");
            $this->assertTrue(InstalmentCalculator::isMonthly($months, $months));
        }
        $this->assertSame('Monthly (24 payments)', InstalmentCalculator::planLabel(24, 24));
        $this->assertSame('6 instalments', InstalmentCalculator::planLabel(6, 24));
        $this->assertSame('1 (pay in full)', InstalmentCalculator::planLabel(1, 1));
        $this->assertSame(24, InstalmentCalculator::countFor('monthly', 24, 3));
        $this->assertSame(3, InstalmentCalculator::countFor('fixed', 24, 3));
    }

    public function test_fixed_plans_stay_capped_at_12_but_monthly_is_allowed_beyond_it(): void
    {
        $this->assertTrue(InstalmentCalculator::validCount(12, 24));
        $this->assertFalse(InstalmentCalculator::validCount(13, 24));   // neither fixed (<=12) nor monthly (24)
        $this->assertTrue(InstalmentCalculator::validCount(24, 24));
        $this->assertFalse(InstalmentCalculator::validCount(25, 24));
        $this->expectException(InvalidArgumentException::class);
        $this->calc()->generate('2026-01-01', 24, '120000', 13);
    }
}
