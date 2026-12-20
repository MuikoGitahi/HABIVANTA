<?php

namespace App\Actions\Leases;

use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApproveLease
{
    public function handle(
        Organization $organization,
        Lease $lease,
        User $actor
    ): Lease {
        return DB::transaction(function () use (
            $organization,
            $lease,
            $actor
        ) {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canApproveLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to approve leases.'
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
            // This prevents cross-organization lease information leakage.
            $scopedLease = $organization->leases()
                ->whereKey($lease->id)
                ->firstOrFail();

            // Lock the unit first. Concurrent approvals for this unit
            // must wait until the current transaction completes.
            $unit = Unit::query()
                ->whereKey($scopedLease->unit_id)
                ->whereNotIn('status', ['maintenance', 'inactive'])
                ->whereHas('property', function ($query) use ($organization) {
                    $query
                        ->where('organization_id', $organization->id)
                        ->where('status', 'active');
                })
                ->lockForUpdate()
                ->first();

            if (! $unit) {
                throw ValidationException::withMessages([
                    'unit_id' => 'The unit is no longer eligible for approval.',
                ]);
            }

            // Lock and re-resolve the lease inside the transaction.
            $lease = $organization->leases()
                ->whereKey($scopedLease->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lease->unit_id !== $unit->id) {
                throw ValidationException::withMessages([
                    'unit_id' => 'The lease unit could not be verified.',
                ]);
            }

            if ($lease->status !== Lease::STATUS_PENDING_APPROVAL) {
                throw ValidationException::withMessages([
                    'status' => 'Only leases pending approval can be approved.',
                ]);
            }

            $tenantIsActive = $organization->tenants()
                ->whereKey($lease->tenant_id)
                ->where('status', 'active')
                ->exists();

            if (! $tenantIsActive) {
                throw ValidationException::withMessages([
                    'tenant_id' => 'The tenant must be active before approval.',
                ]);
            }

            $reservedStatuses = [
                Lease::STATUS_APPROVED,
                Lease::STATUS_ACTIVE,
                Lease::STATUS_EXPIRED,
                Lease::STATUS_TERMINATED,
            ];

            $startDate = $lease->start_date->toDateString();
            $endDate = $lease->end_date?->toDateString();

            $conflictExists = $organization->leases()
                ->where('unit_id', $unit->id)
                ->where('id', '!=', $lease->id)
                ->whereIn('status', $reservedStatuses)

                // Existing lease must start before this lease ends.
                ->when($endDate !== null, function ($query) use ($endDate) {
                    $query->whereDate('start_date', '<=', $endDate);
                })

                // Existing lease must end on or after this lease starts.
                // NULL effective end dates represent an indefinite reservation.
                ->where(function ($query) use ($startDate) {
                    $query
                        ->where(function ($query) {
                            $query
                                ->whereNull('actual_end_date')
                                ->whereNull('end_date');
                        })
                        ->orWhereRaw(
                            'COALESCE(actual_end_date, end_date) >= ?',
                            [$startDate]
                        );
                })
                ->exists();

            if ($conflictExists) {
                throw ValidationException::withMessages([
                    'unit_id' => 'This unit already has an approved or historical lease with overlapping dates.',
                ]);
            }

            $lease->status = Lease::STATUS_APPROVED;
            $lease->approved_by = $actor->id;
            $lease->approved_at = now();

            $lease->rejected_by = null;
            $lease->rejected_at = null;
            $lease->rejection_reason = null;

            $lease->save();

            return $lease;
        });
    }
}
