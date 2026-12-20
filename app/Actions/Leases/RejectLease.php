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

class RejectLease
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
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canApproveLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to reject leases.'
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

            $lease = $organization->leases()
                ->whereKey($lease->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lease->status !== Lease::STATUS_PENDING_APPROVAL) {
                throw ValidationException::withMessages([
                    'status' => 'Only leases pending approval can be rejected.',
                ]);
            }

            $rejectedAt = now();

            // Preserve every rejection as a separate audit record.
            $rejection = $lease->rejections()->make([
                'reason' => $validated['reason'],
                'rejected_at' => $rejectedAt,
            ]);

            $rejection->rejected_by = $actor->id;
            $rejection->save();

            // Keep the latest rejection decision on the lease itself.
            $lease->status = Lease::STATUS_REJECTED;
            $lease->rejected_by = $actor->id;
            $lease->rejected_at = $rejectedAt;
            $lease->rejection_reason = $validated['reason'];
            $lease->save();

            return $lease;
        });
    }
}