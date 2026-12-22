<?php

namespace App\Services\Billing;

use App\Models\Lease;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

class BillingScheduleCalculator
{
    public function calculate(
        Lease $lease,
        CarbonImmutable|string|null $throughDate = null
    ): array {
        $startDate = $this->date($lease->start_date);

        $effectiveEndDate = $lease->actual_end_date
            ?? $lease->end_date;

        if ($effectiveEndDate !== null) {
            $effectiveEndDate = $this->date($effectiveEndDate);
        }

        if ($throughDate !== null) {
            $throughDate = $this->date($throughDate);

            if (
                $effectiveEndDate === null ||
                $throughDate->lt($effectiveEndDate)
            ) {
                $effectiveEndDate = $throughDate;
            }
        }

        if ($effectiveEndDate === null) {
            throw new InvalidArgumentException(
                'An end date or calculation-through date is required.'
            );
        }

        if ($effectiveEndDate->lt($startDate)) {
            throw new InvalidArgumentException(
                'The effective lease end date cannot precede the commencement date.'
            );
        }

        $anchor = $this->date($lease->first_recurring_due_date);

        if ($anchor->lt($startDate)) {
            throw new InvalidArgumentException(
                'The first recurring due date cannot precede the lease commencement date.'
            );
        }

        $intervalMonths = $this->intervalMonths(
            $lease->billing_frequency
        );

        if ($intervalMonths === null) {
            return $this->calculateWeekly(
                $startDate,
                $effectiveEndDate,
                $anchor
            );
        }

        return $this->calculateCalendarPeriods(
            $lease,
            $startDate,
            $effectiveEndDate,
            $anchor,
            $intervalMonths
        );
    }

    private function calculateWeekly(
        CarbonImmutable $startDate,
        CarbonImmutable $endDate,
        CarbonImmutable $anchor
    ): array {
        if ($anchor->toDateString() !== $startDate->toDateString()) {
            throw new InvalidArgumentException(
                'A weekly lease billing anchor must equal its commencement date.'
            );
        }

        $periods = [];
        $periodStart = $startDate;

        while ($periodStart->lte($endDate)) {
            $naturalPeriodEnd = $periodStart->addDays(6);

            $periodEnd = $naturalPeriodEnd->gt($endDate)
                ? $endDate
                : $naturalPeriodEnd;

            $isFinal = $periodEnd->toDateString()
                === $endDate->toDateString();

            $periods[] = [
                'start_date' => $periodStart,
                'end_date' => $periodEnd,
                'full_period_start_date' => $periodStart,
                'full_period_end_date' => $naturalPeriodEnd,
                'is_initial' => count($periods) === 0,
                'is_final' => $isFinal,
                'is_partial' => $periodEnd->toDateString()
                    !== $naturalPeriodEnd->toDateString(),
            ];

            $periodStart = $periodStart->addDays(7);
        }

        return $periods;
    }

    private function calculateCalendarPeriods(
        Lease $lease,
        CarbonImmutable $startDate,
        CarbonImmutable $endDate,
        CarbonImmutable $anchor,
        int $intervalMonths
    ): array {
        $periods = [];

        if ($anchor->gt($startDate)) {
            $naturalPeriodStart = $this->recurringDate(
                $lease,
                $anchor,
                -1,
                $intervalMonths
            );

            $naturalPeriodEnd = $anchor->subDay();

            $periodEnd = $naturalPeriodEnd->gt($endDate)
                ? $endDate
                : $naturalPeriodEnd;

            $periods[] = [
                'start_date' => $startDate,
                'end_date' => $periodEnd,
                'full_period_start_date' => $naturalPeriodStart,
                'full_period_end_date' => $naturalPeriodEnd,
                'is_initial' => true,
                'is_final' => $periodEnd->toDateString()
                    === $endDate->toDateString(),
                'is_partial' => true,
            ];

            if ($periodEnd->toDateString() === $endDate->toDateString()) {
                return $periods;
            }
        }

        $periodNumber = 0;

        while (true) {
            $periodStart = $this->recurringDate(
                $lease,
                $anchor,
                $periodNumber,
                $intervalMonths
            );

            if ($periodStart->gt($endDate)) {
                break;
            }

            $nextPeriodStart = $this->recurringDate(
                $lease,
                $anchor,
                $periodNumber + 1,
                $intervalMonths
            );

            $naturalPeriodEnd = $nextPeriodStart->subDay();

            $periodEnd = $naturalPeriodEnd->gt($endDate)
                ? $endDate
                : $naturalPeriodEnd;

            $isFinal = $periodEnd->toDateString()
                === $endDate->toDateString();

            $periods[] = [
                'start_date' => $periodStart,
                'end_date' => $periodEnd,
                'full_period_start_date' => $periodStart,
                'full_period_end_date' => $naturalPeriodEnd,
                'is_initial' => $periodNumber === 0
                    && $startDate->toDateString() === $anchor->toDateString(),
                'is_final' => $isFinal,
                'is_partial' => $periodEnd->toDateString()
                    !== $naturalPeriodEnd->toDateString(),
            ];

            if ($isFinal) {
                break;
            }

            $periodNumber++;
        }

        return $periods;
    }

    private function recurringDate(
        Lease $lease,
        CarbonImmutable $anchor,
        int $periodNumber,
        int $intervalMonths
    ): CarbonImmutable {
        $month = $anchor
            ->startOfMonth()
            ->addMonthsNoOverflow($periodNumber * $intervalMonths);

        if ($lease->due_at_month_end) {
            return $month->endOfMonth()->startOfDay();
        }

        $day = min(
            $lease->rent_due_day,
            $month->daysInMonth
        );

        return $month->setDay($day)->startOfDay();
    }

    private function intervalMonths(string $frequency): ?int
    {
        return match ($frequency) {
            Lease::BILLING_MONTHLY => 1,
            Lease::BILLING_QUARTERLY => 3,
            Lease::BILLING_SEMI_ANNUALLY => 6,
            Lease::BILLING_ANNUALLY => 12,
            Lease::BILLING_WEEKLY => null,
            default => throw new InvalidArgumentException(
                "Unsupported billing frequency: {$frequency}"
            ),
        };
    }

    private function date(mixed $value): CarbonImmutable
    {
        if ($value === null) {
            throw new InvalidArgumentException(
                'A required billing date is missing.'
            );
        }

        return $value instanceof CarbonImmutable
            ? $value->startOfDay()
            : CarbonImmutable::parse($value)->startOfDay();
    }
}