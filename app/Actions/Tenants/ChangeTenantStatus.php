<?php

namespace App\Actions\Tenants;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\TenantStatusHistory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ChangeTenantStatus
{
    public function handle(
        Organization $organization,
        Tenant $tenant,
        User $actor,
        string $newStatus,
        ?string $reason = null
    ): Tenant {
        $validated = Validator::make(
            [
                'new_status' => $newStatus,
                'reason' => $reason,
            ],
            [
                'new_status' => ['required', 'string', 'in:active,inactive'],
                'reason' => ['nullable', 'string', 'max:5000'],
            ]
        )->validate();

        $reason = isset($validated['reason'])
            ? trim($validated['reason'])
            : null;

        if ($reason === '') {
            $reason = null;
        }

        if ($validated['new_status'] === 'inactive' && $reason === null) {
            throw ValidationException::withMessages([
                'reason' => 'A reason is required when deactivating a tenant.',
            ]);
        }

        return DB::transaction(function () use (
            $organization,
            $tenant,
            $actor,
            $validated,
            $reason
        ) {
            $membership = OrganizationMembership::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $actor->id)
                ->where('status', 'active')
                ->first();

            if ($membership?->canChangeTenantStatus() !== true) {
                throw new AuthorizationException(
                    'You are not authorized to change tenant status.'
                );
            }

            $tenant = $organization->tenants()
                ->whereKey($tenant->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $newStatus = $validated['new_status'];

            if ($tenant->status === $newStatus) {
                throw ValidationException::withMessages([
                    'status' => 'The tenant already has this status.',
                ]);
            }

            $previousStatus = $tenant->status;

            $tenant->status = $newStatus;
            $tenant->save();

            TenantStatusHistory::create([
                'tenant_id' => $tenant->id,
                'changed_by' => $actor->id,
                'previous_status' => $previousStatus,
                'new_status' => $newStatus,
                'reason' => $reason,
            ]);

            return $tenant->refresh();
        });
    }
}
