<?php

namespace App\Services\Billing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

class RentProrationCalculator
{
    public function calculate(
        string $fullPeriodRent,
        CarbonImmutable|string $billingPeriodStart,
        CarbonImmutable|string $billingPeriodEnd,
        CarbonImmutable|string $chargeableStart,
        CarbonImmutable|string $chargeableEnd
    ): array {
        $rent = $this->validateRent($fullPeriodRent);

        $periodStart = $this->date($billingPeriodStart);
        $periodEnd = $this->date($billingPeriodEnd);
        $chargeStart = $this->date($chargeableStart);
        $chargeEnd = $this->date($chargeableEnd);

        if ($periodEnd->lt($periodStart)) {
            throw new InvalidArgumentException(
                'The billing period end date cannot precede its start date.'
            );
        }

        if ($chargeEnd->lt($chargeStart)) {
            throw new InvalidArgumentException(
                'The chargeable end date cannot precede its start date.'
            );
        }

        if (
            $chargeStart->lt($periodStart) ||
            $chargeEnd->gt($periodEnd)
        ) {
            throw new InvalidArgumentException(
                'Chargeable dates must fall within the billing period.'
            );
        }

        $fullPeriodDays = (int) $periodStart->diffInDays($periodEnd) + 1;
        $chargeableDays = (int) $chargeStart->diffInDays($chargeEnd) + 1;

        // Calculate at high precision, then apply half-up rounding to cents.
        $unroundedAmount = bcdiv(
            bcmul($rent, (string) $chargeableDays, 12),
            (string) $fullPeriodDays,
            12
        );

        $roundedAmount = bcadd(
            $unroundedAmount,
            '0.005',
            12
        );

        $amount = bcadd($roundedAmount, '0', 2);

        return [
            'amount' => $amount,
            'full_period_days' => $fullPeriodDays,
            'chargeable_days' => $chargeableDays,
            'is_prorated' => $chargeableDays !== $fullPeriodDays,
        ];
    }

    private function validateRent(string $rent): string
    {
        $rent = trim($rent);

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $rent)) {
            throw new InvalidArgumentException(
                'Rent must be a non-negative decimal amount with no more than two decimal places.'
            );
        }

        if (bccomp($rent, '9999999999.99', 2) === 1) {
            throw new InvalidArgumentException(
                'Rent exceeds the supported monetary amount.'
            );
        }

        return bcadd($rent, '0', 2);
    }

    private function date(CarbonImmutable|string $value): CarbonImmutable
    {
        return $value instanceof CarbonImmutable
            ? $value->startOfDay()
            : CarbonImmutable::parse($value)->startOfDay();
    }
}