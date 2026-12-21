<?php

namespace Tests\Unit\Billing;

use App\Services\Billing\RentProrationCalculator;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

class RentProrationCalculatorTest extends TestCase
{
    private RentProrationCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new RentProrationCalculator();
    }

    public function test_it_calculates_an_initial_partial_month(): void
    {
        $result = $this->calculator->calculate(
            '15000.00',
            '2027-01-01',
            '2027-01-31',
            '2027-01-15',
            '2027-01-31'
        );

        $this->assertSame([
            'amount' => '8225.81',
            'full_period_days' => 31,
            'chargeable_days' => 17,
            'is_prorated' => true,
        ], $result);
    }

    public function test_it_uses_twenty_eight_days_for_february_in_a_common_year(): void
    {
        $result = $this->calculator->calculate(
            '28000.00',
            '2027-02-01',
            '2027-02-28',
            '2027-02-01',
            '2027-02-28'
        );

        $this->assertSame('28000.00', $result['amount']);
        $this->assertSame(28, $result['full_period_days']);
        $this->assertSame(28, $result['chargeable_days']);
        $this->assertFalse($result['is_prorated']);
    }

    public function test_it_uses_twenty_nine_days_for_february_in_a_leap_year(): void
    {
        $result = $this->calculator->calculate(
            '29000.00',
            '2028-02-01',
            '2028-02-29',
            '2028-02-01',
            '2028-02-29'
        );

        $this->assertSame('29000.00', $result['amount']);
        $this->assertSame(29, $result['full_period_days']);
    }

    public function test_it_calculates_a_quarterly_period_using_actual_calendar_days(): void
    {
        $result = $this->calculator->calculate(
            '90000.00',
            '2027-01-31',
            '2027-04-29',
            '2027-02-01',
            '2027-04-29'
        );

        $this->assertSame(89, $result['full_period_days']);
        $this->assertSame(88, $result['chargeable_days']);
        $this->assertSame('88988.76', $result['amount']);
        $this->assertTrue($result['is_prorated']);
    }

    public function test_it_includes_the_final_occupied_day_when_prorating(): void
    {
        $result = $this->calculator->calculate(
            '15000.00',
            '2027-03-01',
            '2027-03-31',
            '2027-03-01',
            '2027-03-15'
        );

        $this->assertSame(31, $result['full_period_days']);
        $this->assertSame(15, $result['chargeable_days']);
        $this->assertSame('7258.06', $result['amount']);
    }

    public function test_it_does_not_round_the_daily_rate_before_calculating(): void
    {
        $result = $this->calculator->calculate(
            '100.00',
            '2027-01-01',
            '2027-01-31',
            '2027-01-01',
            '2027-01-10'
        );

        $this->assertSame('32.26', $result['amount']);
    }

    public function test_it_rounds_half_a_cent_up(): void
    {
        $result = $this->calculator->calculate(
            '0.05',
            '2027-01-01',
            '2027-01-02',
            '2027-01-01',
            '2027-01-01'
        );

        $this->assertSame('0.03', $result['amount']);
    }

    public function test_it_accepts_carbon_immutable_dates(): void
    {
        $result = $this->calculator->calculate(
            '3100.00',
            CarbonImmutable::parse('2027-01-01'),
            CarbonImmutable::parse('2027-01-31'),
            CarbonImmutable::parse('2027-01-15'),
            CarbonImmutable::parse('2027-01-31')
        );

        $this->assertSame('1700.00', $result['amount']);
    }

    public function test_it_rejects_negative_rent(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate(
            '-100.00',
            '2027-01-01',
            '2027-01-31',
            '2027-01-01',
            '2027-01-31'
        );
    }

    public function test_it_rejects_rent_with_more_than_two_decimal_places(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate(
            '100.001',
            '2027-01-01',
            '2027-01-31',
            '2027-01-01',
            '2027-01-31'
        );
    }

    public function test_it_rejects_rent_above_the_supported_amount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate(
            '10000000000.00',
            '2027-01-01',
            '2027-01-31',
            '2027-01-01',
            '2027-01-31'
        );
    }

    public function test_it_rejects_a_billing_period_with_reversed_dates(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate(
            '15000.00',
            '2027-01-31',
            '2027-01-01',
            '2027-01-01',
            '2027-01-31'
        );
    }

    public function test_it_rejects_reversed_chargeable_dates(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate(
            '15000.00',
            '2027-01-01',
            '2027-01-31',
            '2027-01-20',
            '2027-01-10'
        );
    }

    public function test_it_rejects_chargeable_dates_outside_the_billing_period(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate(
            '15000.00',
            '2027-01-01',
            '2027-01-31',
            '2026-12-31',
            '2027-01-15'
        );
    }
}