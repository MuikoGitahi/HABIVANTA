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

class SubmitLeaseForApproval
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
            $activeMembership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (
                ! $activeMembership ||
                ! $activeMembership->canManageLeases()
            ) {
                throw new AuthorizationException(
                    'You are not authorized to submit leases for approval.'
                );
            }

            $activeOrganization = Organization::query()
                ->whereKey($organization->id)
                ->where('status', 'active')
                ->exists();

            if (! $activeOrganization) {
                throw new AuthorizationException(
                    'This organization is not active.'
                );
            }

            // Verify organization ownership before accessing the unit.
            $scopedLease = $organization->leases()
                ->whereKey($lease->id)
                ->firstOrFail();

            // Lock the unit first, matching the approval lock order.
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
                    'unit_id' => 'The unit is no longer eligible for this lease.',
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
                Lease::STATUS_DRAFT,
                Lease::STATUS_REJECTED,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Only draft or rejected leases can be submitted for approval.',
                ]);
            }

            $tenantIsActive = $organization->tenants()
                ->whereKey($lease->tenant_id)
                ->where('status', 'active')
                ->exists();

            if (! $tenantIsActive) {
                throw ValidationException::withMessages([
                    'tenant_id' => 'The tenant must be active before submitting this lease.',
                ]);
            }

            $lease->status = Lease::STATUS_PENDING_APPROVAL;

            // Clear the previous rejection decision when resubmitting.
            $lease->rejected_by = null;
            $lease->rejected_at = null;
            $lease->rejection_reason = null;

            $lease->save();

            // Preserve every submission, including resubmissions.
            $lease->submissions()->create([
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
            ]);

            return $lease;
        });
    }
}
