<?php

namespace App\Actions\Leases;

use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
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

            // Resolve and lock the lease within its organization.
            $lease = $organization->leases()
                ->whereKey($lease->id)
                ->lockForUpdate()
                ->firstOrFail();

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