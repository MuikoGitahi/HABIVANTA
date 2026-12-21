<?php

namespace Tests\Unit\Billing;

use App\Models\Lease;
use App\Services\Billing\BillingScheduleCalculator;
use Tests\TestCase;

class BillingScheduleCalculatorExtendedTest extends TestCase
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
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'actual_end_date' => null,
            'billing_frequency' => Lease::BILLING_MONTHLY,
            'first_recurring_due_date' => '2027-01-01',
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

    public function test_semi_annual_month_end_schedule_preserves_anchor(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-31',
            'end_date' => '2028-01-31',
            'billing_frequency' => Lease::BILLING_SEMI_ANNUALLY,
            'first_recurring_due_date' => '2027-01-31',
            'rent_due_day' => 31,
            'due_at_month_end' => true,
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame([
            ['2027-01-31', '2027-07-30'],
            ['2027-07-31', '2028-01-30'],
            ['2028-01-31', '2028-01-31'],
        ], $this->dates($periods));
    }

    public function test_annual_month_end_schedule_handles_leap_year(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-02-28',
            'end_date' => '2029-02-28',
            'billing_frequency' => Lease::BILLING_ANNUALLY,
            'first_recurring_due_date' => '2027-02-28',
            'rent_due_day' => 28,
            'due_at_month_end' => true,
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame([
            ['2027-02-28', '2028-02-28'],
            ['2028-02-29', '2029-02-27'],
            ['2029-02-28', '2029-02-28'],
        ], $this->dates($periods));
    }

    public function test_monthly_schedule_includes_february_29_in_leap_year(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2028-01-15',
            'end_date' => '2028-03-01',
            'first_recurring_due_date' => '2028-02-01',
            'rent_due_day' => 1,
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame([
            ['2028-01-15', '2028-01-31'],
            ['2028-02-01', '2028-02-29'],
            ['2028-03-01', '2028-03-01'],
        ], $this->dates($periods));
    }

    public function test_lease_ending_on_recurring_due_date_gets_final_one_day_period(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-01',
            'first_recurring_due_date' => '2027-01-01',
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame([
            ['2027-01-01', '2027-01-31'],
            ['2027-02-01', '2027-02-28'],
            ['2027-03-01', '2027-03-01'],
        ], $this->dates($periods));

        $this->assertTrue($periods[2]['is_final']);
        $this->assertTrue($periods[2]['is_partial']);
    }

    public function test_open_ended_lease_through_date_on_due_date_includes_final_day(): void
    {
        $lease = $this->makeLease([
            'start_date' => '2028-01-01',
            'end_date' => null,
            'first_recurring_due_date' => '2028-01-01',
        ]);

        $periods = $this->calculator->calculate(
            $lease,
            '2028-03-01'
        );

        $this->assertSame([
            ['2028-01-01', '2028-01-31'],
            ['2028-02-01', '2028-02-29'],
            ['2028-03-01', '2028-03-01'],
        ], $this->dates($periods));

        $this->assertTrue($periods[2]['is_final']);
        $this->assertTrue($periods[2]['is_partial']);
    }
}