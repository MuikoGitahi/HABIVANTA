<?php

namespace App\Actions\Leases;

use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ActivateLease
{
    public function handle(
        Organization $organization,
        Lease $lease,
        User $actor,
        string $possessionDate,
        ?string $notes = null
    ): Lease {
        $timezone = $organization->timezone ?: config('app.timezone');

        $localToday = CarbonImmutable::now($timezone)->toDateString();

        Validator::make(
            [
                'possession_date' => $possessionDate,
                'notes' => $notes,
            ],
            [
                'possession_date' => [
                    'required',
                    'date_format:Y-m-d',
                ],
                'notes' => [
                    'nullable',
                    'string',
                    'max:5000',
                ],
            ]
        )->validate();

        return DB::transaction(function () use (
            $organization,
            $lease,
            $actor,
            $possessionDate,
            $notes,
            $localToday
        ) {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to activate leases.'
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

            // Lock the unit first to preserve the existing lease
            // transaction locking order.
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

            if ($lease->status !== Lease::STATUS_APPROVED) {
                throw ValidationException::withMessages([
                    'status' => 'Only approved leases can be activated.',
                ]);
            }

            $startDate = $lease->start_date->toDateString();

            if ($possessionDate < $startDate) {
                throw ValidationException::withMessages([
                    'possession_date' => 'The possession date cannot be before the lease commencement date.',
                ]);
            }

            if ($possessionDate > $localToday) {
                throw ValidationException::withMessages([
                    'possession_date' => 'The possession date cannot be later than the activation date.',
                ]);
            }

            $lease->activations()->create([
                'activated_by' => $actor->id,
                'activated_at' => now(),
                'possession_date' => $possessionDate,
                'notes' => $notes,
            ]);

            $lease->status = Lease::STATUS_ACTIVE;
            $lease->save();

            return $lease;
        });
    }
}
