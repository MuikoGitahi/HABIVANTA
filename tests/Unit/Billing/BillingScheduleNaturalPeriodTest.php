<?php

namespace Tests\Unit\Billing;

use App\Models\Lease;
use App\Services\Billing\BillingScheduleCalculator;
use Tests\TestCase;

class BillingScheduleNaturalPeriodTest extends TestCase
{
    private BillingScheduleCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new BillingScheduleCalculator();
    }

    public function test_initial_partial_period_uses_preceding_due_date_cycle(): void
    {
        $lease = new Lease([
            'start_date' => '2027-01-20',
            'end_date' => '2027-06-30',
            'billing_frequency' => Lease::BILLING_MONTHLY,
            'first_recurring_due_date' => '2027-02-15',
            'rent_due_day' => 15,
            'due_at_month_end' => false,
        ]);

        $periods = $this->calculator->calculate($lease);

        $this->assertSame(
            '2027-01-20',
            $periods[0]['start_date']->toDateString()
        );

        $this->assertSame(
            '2027-02-14',
            $periods[0]['end_date']->toDateString()
        );

        $this->assertSame(
            '2027-01-15',
            $periods[0]['full_period_start_date']->toDateString()
        );

        $this->assertSame(
            '2027-02-14',
            $periods[0]['full_period_end_date']->toDateString()
        );

        $this->assertSame(
            31,
            (int) $periods[0]['full_period_start_date']->diffInDays(
                $periods[0]['full_period_end_date']
            ) + 1
        );

        $this->assertSame(
            26,
            (int) $periods[0]['start_date']->diffInDays(
                $periods[0]['end_date']
            ) + 1
        );

        $this->assertTrue($periods[0]['is_initial']);
        $this->assertTrue($periods[0]['is_partial']);
    }

    public function test_final_partial_period_preserves_natural_period_end(): void
    {
        $lease = new Lease([
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-15',
            'billing_frequency' => Lease::BILLING_MONTHLY,
            'first_recurring_due_date' => '2027-01-01',
            'rent_due_day' => 1,
            'due_at_month_end' => false,
        ]);

        $periods = $this->calculator->calculate($lease);

        $finalPeriod = $periods[array_key_last($periods)];

        $this->assertSame(
            '2027-03-01',
            $finalPeriod['start_date']->toDateString()
        );

        $this->assertSame(
            '2027-03-15',
            $finalPeriod['end_date']->toDateString()
        );

        $this->assertSame(
            '2027-03-01',
            $finalPeriod['full_period_start_date']->toDateString()
        );

        $this->assertSame(
            '2027-03-31',
            $finalPeriod['full_period_end_date']->toDateString()
        );

        $this->assertSame(
            31,
            (int) $finalPeriod['full_period_start_date']->diffInDays(
                $finalPeriod['full_period_end_date']
            ) + 1
        );

        $this->assertSame(
            15,
            (int) $finalPeriod['start_date']->diffInDays(
                $finalPeriod['end_date']
            ) + 1
        );

        $this->assertTrue($finalPeriod['is_final']);
        $this->assertTrue($finalPeriod['is_partial']);
    }

    public function test_final_weekly_period_preserves_seven_day_natural_cycle(): void
    {
        $lease = new Lease([
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-18',
            'billing_frequency' => Lease::BILLING_WEEKLY,
            'first_recurring_due_date' => '2027-01-01',
        ]);

        $periods = $this->calculator->calculate($lease);

        $finalPeriod = $periods[array_key_last($periods)];

        $this->assertSame(
            '2027-01-15',
            $finalPeriod['full_period_start_date']->toDateString()
        );

        $this->assertSame(
            '2027-01-21',
            $finalPeriod['full_period_end_date']->toDateString()
        );

        $this->assertSame(
            '2027-01-18',
            $finalPeriod['end_date']->toDateString()
        );

        $this->assertTrue($finalPeriod['is_partial']);
    }
}