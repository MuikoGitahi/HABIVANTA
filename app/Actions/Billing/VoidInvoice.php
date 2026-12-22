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
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to void invoices.'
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

            // Lock the invoice before checking its payment history.
            // AllocatePayment also locks this invoice before creating
            // an allocation, preventing a concurrent allocation from
            // slipping through while this transaction is voiding it.
            $invoice = $organization->invoices()
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $invoice->isIssued()) {
                throw ValidationException::withMessages([
                    'invoice' => 'Only issued invoices can be voided. Draft or already voided invoices cannot be voided.',
                ]);
            }

            // Payment allocation history is permanent. Even if an
            // allocation has subsequently been reversed, the invoice
            // must not be voided because it has participated in a
            // recorded financial transaction.
            if ($invoice->paymentAllocations()->exists()) {
                throw ValidationException::withMessages([
                    'invoice' => 'This invoice cannot be voided because it has payment allocation history. Reverse or correct the relevant financial transactions instead.',
                ]);
            }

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
