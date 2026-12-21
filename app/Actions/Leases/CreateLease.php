<?php

namespace App\Actions\Leases;

use App\Models\Lease;
use App\Models\Organization;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreateLease
{
    public function handle(
        Organization $organization,
        array $data
    ): Lease {
        $validated = Validator::make($data, [
            'tenant_id' => ['required', 'integer'],
            'unit_id' => ['required', 'integer'],

            'lease_type' => [
                'required',
                'string',
                Rule::in([
                    Lease::TYPE_RESIDENTIAL,
                    Lease::TYPE_COMMERCIAL,
                    Lease::TYPE_OTHER,
                ]),
            ],

            'lease_term' => [
                'required',
                'string',
                Rule::in([
                    Lease::TERM_FIXED,
                    Lease::TERM_OPEN_ENDED,
                ]),
            ],

            'start_date' => ['required', 'date'],

            'end_date' => [
                'required_if:lease_term,fixed',
                'prohibited_if:lease_term,open_ended',
                'nullable',
                'date',
                'after:start_date',
            ],

            'rent_amount' => [
                'required',
                'numeric',
                'gt:0',
                'max:9999999999.99',
            ],

            'currency' => [
                'nullable',
                'string',
                'size:3',
                'regex:/^[A-Za-z]{3}$/',
            ],

            'billing_frequency' => [
                'required',
                'string',
                Rule::in([
                    Lease::BILLING_WEEKLY,
                    Lease::BILLING_MONTHLY,
                    Lease::BILLING_QUARTERLY,
                    Lease::BILLING_SEMI_ANNUALLY,
                    Lease::BILLING_ANNUALLY,
                ]),
            ],

            'rent_due_day' => [
                'nullable',
                'integer',
                'between:1,31',
            ],

            'due_at_month_end' => ['nullable', 'boolean'],

            'deposit_required' => [
                'nullable',
                'numeric',
                'min:0',
                'max:9999999999.99',
            ],

            'renewed_from_lease_id' => [
                'nullable',
                'integer',
            ],

            'notes' => ['nullable', 'string'],
        ])->validate();

        return DB::transaction(function () use (
            $organization,
            $validated
        ) {
            $tenant = $organization->tenants()
                ->where('status', 'active')
                ->whereKey($validated['tenant_id'])
                ->firstOrFail();

            $unit = Unit::query()
                ->whereKey($validated['unit_id'])
                ->whereNotIn('status', ['maintenance', 'inactive'])
                ->whereHas('property', function ($query) use ($organization) {
                    $query
                        ->where('organization_id', $organization->id)
                        ->where('status', 'active');
                })
                ->firstOrFail();

            $renewedFrom = null;

            if (! empty($validated['renewed_from_lease_id'])) {
                $renewedFrom = $organization->leases()
                    ->whereKey($validated['renewed_from_lease_id'])
                    ->firstOrFail();

                if (
                    $renewedFrom->tenant_id !== $tenant->id ||
                    $renewedFrom->unit_id !== $unit->id
                ) {
                    throw ValidationException::withMessages([
                        'renewed_from_lease_id' =>
                            'A renewal must belong to the same tenant and unit as the previous lease.',
                    ]);
                }

                if (! in_array($renewedFrom->status, [
                    Lease::STATUS_APPROVED,
                    Lease::STATUS_ACTIVE,
                    Lease::STATUS_EXPIRED,
                    Lease::STATUS_TERMINATED,
                ], true)) {
                    throw ValidationException::withMessages([
                        'renewed_from_lease_id' =>
                            'Only an approved, active, expired, or terminated lease can be renewed.',
                    ]);
                }
            }

            $firstRecurringDueDate = $this->calculateFirstRecurringDueDate(
                $validated
            );

            $lease = $organization->leases()->make([
                'tenant_id' => $tenant->id,
                'unit_id' => $unit->id,
                'lease_type' => $validated['lease_type'],
                'lease_term' => $validated['lease_term'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'] ?? null,
                'rent_amount' => $validated['rent_amount'],
                'currency' => strtoupper($validated['currency'] ?? 'KES'),
                'billing_frequency' => $validated['billing_frequency'],
                'rent_due_day' => $validated['rent_due_day'] ?? 1,
                'due_at_month_end' => $validated['due_at_month_end'] ?? false,
                'first_recurring_due_date' => $firstRecurringDueDate,
                'deposit_required' => $validated['deposit_required'] ?? 0,
                'renewed_from_lease_id' => $renewedFrom?->id,
                'notes' => $validated['notes'] ?? null,
            ]);

            // System-generated fields are assigned directly.
            $lease->lease_reference = $this->generateReference();
            $lease->status = Lease::STATUS_DRAFT;

            $lease->save();

            return $lease;
        });
    }

    private function calculateFirstRecurringDueDate(
        array $data
    ): CarbonImmutable {
        $startDate = CarbonImmutable::parse($data['start_date'])
            ->startOfDay();

        if ($data['billing_frequency'] === Lease::BILLING_WEEKLY) {
            return $startDate;
        }

        $dueAtMonthEnd = $data['due_at_month_end'] ?? false;

        $dueDay = $data['rent_due_day'] ?? 1;

        $candidate = $this->dateInBillingMonth(
            $startDate,
            $dueDay,
            $dueAtMonthEnd
        );

        if ($candidate->lt($startDate)) {
            $nextMonth = $startDate
                ->addMonthNoOverflow()
                ->startOfMonth();

            $candidate = $this->dateInBillingMonth(
                $nextMonth,
                $dueDay,
                $dueAtMonthEnd
            );
        }

        return $candidate;
    }

    private function dateInBillingMonth(
        CarbonImmutable $month,
        int $dueDay,
        bool $dueAtMonthEnd
    ): CarbonImmutable {
        $month = $month->startOfMonth();

        if ($dueAtMonthEnd) {
            return $month->endOfMonth();
        }

        $day = min($dueDay, $month->daysInMonth);

        return $month->setDay($day);
    }

    private function generateReference(): string
    {
        return 'HV-' . now()->format('Ymd') . '-' . Str::upper(
            Str::random(8)
        );
    }
}
