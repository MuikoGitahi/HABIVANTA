<?php

namespace App\Actions\Billing;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class VoidInvoice
{
    public function handle(
        Organization $organization,
        Invoice $invoice,
        User $actor,
        string $reason
    ): Invoice {
        // Normalize the reason before validating and storing it.
        $reason = trim($reason);

        Validator::make(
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
            $invoice,
            $actor,
            $reason
        ): Invoice {
            // Only active owners, administrators, and managers
            // may void invoices.
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to void invoices.'
                );
            }

            // The organization must still be active.
            $organizationIsActive = Organization::query()
                ->whereKey($organization->id)
                ->where('status', 'active')
                ->exists();

            if (! $organizationIsActive) {
                throw new AuthorizationException(
                    'This organization is not active.'
                );
            }

            // Scope the invoice to the organization and lock it
            // to prevent concurrent voiding.
            $invoice = $organization->invoices()
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Only issued invoices may be voided.
            if (! $invoice->isIssued()) {
                throw ValidationException::withMessages([
                    'invoice' => 'Only issued invoices can be voided. Draft or already voided invoices cannot be voided.',
                ]);
            }

            // Record a single permanent audit entry.
            // The unique invoice constraint provides an additional
            // database-level safeguard against duplicate records.
            $voidedAt = CarbonImmutable::now();

            $invoice->voided_by = $actor->id;
            $invoice->voided_at = $voidedAt;
            $invoice->void_reason = $reason;
            $invoice->status = Invoice::STATUS_VOIDED;

            $invoice->save();

            $invoice->voidings()->create([
                'organization_id' => $organization->id,
                'voided_by' => $actor->id,
                'voided_at' => $voidedAt,
                'reason' => $reason,
            ]);

            return $invoice->load('items', 'voidings');
        }, 5);
    }
}
