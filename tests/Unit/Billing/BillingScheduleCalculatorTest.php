<?php

namespace Tests\Unit\Billing;

use App\Models\Lease;
use App\Services\Billing\BillingScheduleCalculator;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

class BillingScheduleCalculatorTest extends TestCase
{
    private BillingScheduleCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new BillingScheduleCalculator();
    }

    private function makeLease(array $overrides = []): Lease
    {
        return new Lease(array_merge([
            'start_date' => '2027-01-15',
            'end_date' => '2027-04-10',
            'actual_end_date' => null,
            'billing_frequency' => Lease::BILLING_MONTHLY,
            'first_recurring_due_date' => '2027-02-01',
            'rent_due_day' => 1,
            'due_at_month_end' => false,
        ], $overrides));
    }

    private function dates(array $periods): array
    {
        return array_map(
            fn (array $period) => [
                $period['start_date']->toDateString(),
                $period['end_date']->toDateString(),
            ],
            $periods
        );
    }

    public function test_monthly_schedule_includes_initial_and_final_partial_periods(): void
    {
        $periods = $this->calculator->calculate(
            $this->makeLease()
        );

        $this->assertSame([
            ['2027-01-15', '2027-01-31'],
            ['2027-02-01', '2027-02-28'],
            ['2027-03-01', '2027-03-31'],
            ['2027-04-01', '2027-04-10'],
        ], $this->dates($periods));

        $this->assertTrue($periods[0]['is_initial']);
        $this->assertTrue($periods[0]['is_partial']);
        $this->assertTrue($periods[3]['is_final']);
        $this->assertTrue($periods[3]['is_partial']);
    }

    public function test_monthly_schedule_preserves_due_day_after_short_months(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-31',
            'end_date' => '2027-04-30',
            'first_recurring_due_date' => '2027-01-31',
            'rent_due_day' => 31,
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame([
            ['2027-01-31', '2027-02-27'],
            ['2027-02-28', '2027-03-30'],
            ['2027-03-31', '2027-04-29'],
            ['2027-04-30', '2027-04-30'],
        ], $this->dates($periods));
    }

    public function test_month_end_quarterly_schedule_does_not_drift(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-31',
            'end_date' => '2027-10-31',
            'billing_frequency' => Lease::BILLING_QUARTERLY,
            'first_recurring_due_date' => '2027-01-31',
            'rent_due_day' => 31,
            'due_at_month_end' => true,
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame([
            ['2027-01-31', '2027-04-29'],
            ['2027-04-30', '2027-07-30'],
            ['2027-07-31', '2027-10-30'],
            ['2027-10-31', '2027-10-31'],
        ], $this->dates($periods));
    }

    public function test_weekly_schedule_uses_seven_day_periods(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-20',
            'billing_frequency' => Lease::BILLING_WEEKLY,
            'first_recurring_due_date' => '2027-01-01',
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame([
            ['2027-01-01', '2027-01-07'],
            ['2027-01-08', '2027-01-14'],
            ['2027-01-15', '2027-01-20'],
        ], $this->dates($periods));
    }

    public function test_actual_end_date_takes_precedence_over_contractual_end_date(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'actual_end_date' => '2027-03-15',
            'first_recurring_due_date' => '2027-01-01',
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame([
            ['2027-01-01', '2027-01-31'],
            ['2027-02-01', '2027-02-28'],
            ['2027-03-01', '2027-03-15'],
        ], $this->dates($periods));

        $this->assertTrue($periods[2]['is_final']);
        $this->assertTrue($periods[2]['is_partial']);
    }

    public function test_open_ended_lease_requires_through_date(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-01',
            'end_date' => null,
            'first_recurring_due_date' => '2027-01-01',
        ]);

        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate($lease);
    }

    public function test_open_ended_lease_can_be_calculated_through_a_given_date(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-01',
            'end_date' => null,
            'first_recurring_due_date' => '2027-01-01',
        ]);

        $periods = $this->calculator->calculate(
            $lease,
            CarbonImmutable::parse('2027-03-15')
        );

        $this->assertSame([
            ['2027-01-01', '2027-01-31'],
            ['2027-02-01', '2027-02-28'],
            ['2027-03-01', '2027-03-15'],
        ], $this->dates($periods));
    }

    public function test_calculation_through_date_does_not_extend_a_fixed_lease(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-31',
            'first_recurring_due_date' => '2027-01-01',
        ]);

        $periods = $this->calculator->calculate(
            $lease,
            '2027-05-31'
        );

        $this->assertSame(
            '2027-03-31',
            $periods[array_key_last($periods)]['end_date']->toDateString()
        );
    }

    public function test_invalid_effective_end_date_is_rejected(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-03-01',
            'end_date' => '2027-02-28',
            'first_recurring_due_date' => '2027-03-01',
        ]);

        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate($lease);
    }
}