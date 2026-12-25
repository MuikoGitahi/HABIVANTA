<?php

namespace App\Actions\Leases;


use App\Models\Lease;
use App\Models\LeaseTermination;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;


class TerminateLease
{
    public function handle(
        Organization $organization,
        Lease $lease,
        User $actor,
        string $terminationDate,
        string $reason
    ): Lease {
        $reason = trim($reason);

        Validator::make(
            [
                'termination_date' => $terminationDate,
                'reason' => $reason,
            ],
            [
                'termination_date' => [
                    'required',
                    'date_format:Y-m-d',
                ],
                'reason' => [
                    'required',
                    'string',
                    'max:5000',
                ],
            ],
            [
                'termination_date.date_format' =>
                    'The termination date must be a valid date in YYYY-MM-DD format.',
                'reason.required' =>
                    'A termination reason is required.',
                'reason.max' =>
                    'The termination reason may not exceed 5000 characters.',
            ]
        )->validate();

        $timezone = $organization->timezone ?: config('app.timezone');

        $localToday = CarbonImmutable::now($timezone)->toDateString();

        return DB::transaction(function () use (
            $organization,
            $lease,
            $actor,
            $terminationDate,
            $reason,
            $localToday
        ) {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to terminate leases.'
                );
            }

            $organizationIsActive = Organization::query()
                ->whereKey($organization->id)
                ->where('status', 'active')
                ->exists();

            if (! $organizationIsActive) {
                throw new AuthorizationException(
                    'This organization is not active.'
                );
            }

            // Verify organization ownership before accessing the unit.
            $scopedLease = $organization->leases()
                ->whereKey($lease->id)
                ->firstOrFail();

            // Lock the unit first to maintain the same lock order
            // used by the other lease lifecycle actions.
            // Unit and property availability must not prevent termination.
            $unit = Unit::query()
                ->whereKey($scopedLease->unit_id)
                ->whereHas('property', function ($query) use ($organization) {
                    $query->where('organization_id', $organization->id);
                })
                ->lockForUpdate()
                ->first();

            if (! $unit) {
                throw ValidationException::withMessages([
                    'unit_id' => 'The lease unit could not be verified.',
                ]);
            }

            // Lock and re-resolve the lease after acquiring the unit lock.
            $lease = $organization->leases()
                ->whereKey($scopedLease->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lease->unit_id !== $unit->id) {
                throw ValidationException::withMessages([
                    'unit_id' => 'The lease unit could not be verified.',
                ]);
            }

            if (! in_array($lease->status, [
                Lease::STATUS_APPROVED,
                Lease::STATUS_ACTIVE,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Only approved or active leases can be terminated.',
                ]);
            }

            $startDate = $lease->start_date->toDateString();
            $contractualEndDate = $lease->end_date?->toDateString();

            // An approved lease can only be terminated once its
            // contractual commencement date has arrived.
            if (
                $lease->status === Lease::STATUS_APPROVED
                && $startDate > $localToday
            ) {
                throw ValidationException::withMessages([
                    'status' => 'An approved lease cannot be terminated before its commencement date.',
                ]);
            }

            if ($terminationDate < $startDate) {
                throw ValidationException::withMessages([
                    'termination_date' =>
                        'The termination date cannot be before the lease commencement date.',
                ]);
            }

            if (
                $contractualEndDate !== null
                && $terminationDate > $contractualEndDate
            ) {
                throw ValidationException::withMessages([
                    'termination_date' =>
                        'The termination date cannot be after the contractual lease end date.',
                ]);
            }

            $terminatedAt = now();

            // Append permanent termination history.
            $termination = new LeaseTermination([
                'termination_date' => $terminationDate,
                'reason' => $reason,
                'terminated_at' => $terminatedAt,
            ]);

            $termination->terminated_by = $actor->id;

            $lease->terminations()->save($termination);

            // Preserve the original contractual end_date.
            $lease->actual_end_date = $terminationDate;
            $lease->status = Lease::STATUS_TERMINATED;
            $lease->terminated_by = $actor->id;
            $lease->terminated_at = $terminatedAt;
            $lease->termination_reason = $reason;

            $lease->save();

            return $lease;
        });
    }
}
