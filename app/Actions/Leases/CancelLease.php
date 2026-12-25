<?php

namespace App\Actions\Leases;

use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CancelLease
{
    public function handle(
        Organization $organization,
        Lease $lease,
        User $actor,
        string $reason
    ): Lease {
        $reason = trim($reason);

        $validated = Validator::make(
            ['reason' => $reason],
            [
                'reason' => [
                    'required',
                    'string',
                    'max:5000',
                ],
            ]
        )->validate();

        return DB::transaction(function () use (
            $organization,
            $lease,
            $actor,
            $validated
        ) {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where(
                    'status',
                    OrganizationMembership::STATUS_ACTIVE
                )
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to cancel leases.'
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

            // Lock the unit first to maintain the same locking order
            // used by the other lease lifecycle actions.
            // Do not restrict unit or property status: cancellation
            // must remain possible even if either has been deactivated.
            $unit = Unit::query()
                ->whereKey($scopedLease->unit_id)
                ->whereHas('property', function ($query) use ($organization) {
                    $query->where(
                        'organization_id',
                        $organization->id
                    );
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

            $cancellableStatuses = [
                Lease::STATUS_DRAFT,
                Lease::STATUS_PENDING_APPROVAL,
                Lease::STATUS_REJECTED,
                Lease::STATUS_APPROVED,
            ];

            if (! in_array(
                $lease->status,
                $cancellableStatuses,
                true
            )) {
                throw ValidationException::withMessages([
                    'status' => 'Only draft, pending approval, rejected, or approved leases can be cancelled. Active leases must be terminated instead.',
                ]);
            }

            $cancelledAt = now();

            // Preserve every cancellation as a separate audit record.
            $cancellation = $lease->cancellations()->make([
                'reason' => $validated['reason'],
                'cancelled_at' => $cancelledAt,
            ]);

            $cancellation->cancelled_by = $actor->id;
            $cancellation->save();

            // Update the current lease cancellation decision.
            $lease->status = Lease::STATUS_CANCELLED;
            $lease->cancelled_by = $actor->id;
            $lease->cancelled_at = $cancelledAt;
            $lease->cancellation_reason = $validated['reason'];

            $lease->save();

            return $lease;
        });
    }
}
