<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CancelPaymentRefundRecoveryReconciliation
{
    public function handle(
        Organization $organization,
        PaymentRefundRecoveryReconciliation $reconciliation,
        string $reason,
        User $actor
    ): PaymentRefundRecoveryReconciliation {
        return DB::transaction(function () use (
            $organization,
            $reconciliation,
            $reason,
            $actor
        ): PaymentRefundRecoveryReconciliation {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to cancel payment refund reconciliations.'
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

            $validated = Validator::make([
                'reason' => trim($reason),
            ], [
                'reason' => [
                    'required',
                    'string',
                    'max:5000',
                ],
            ])->validate();

            // Lock the parent payment first.
            $payment = $organization->payments()
                ->whereHas(
                    'reversals.refunds.corrections.recoveries.reconciliations',
                    function ($query) use ($reconciliation) {
                        $query->whereKey($reconciliation->id);
                    }
                )
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw (new ModelNotFoundException())
                    ->setModel(Payment::class);
            }

            // Lock the payment reversal.
            $reversal = $payment->reversals()
                ->whereHas(
                    'refunds.corrections.recoveries.reconciliations',
                    function ($query) use ($reconciliation) {
                        $query->whereKey($reconciliation->id);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund.
            $refund = $reversal->refunds()
                ->whereHas(
                    'corrections.recoveries.reconciliations',
                    function ($query) use ($reconciliation) {
                        $query->whereKey($reconciliation->id);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund correction.
            $refundCorrection = $refund->corrections()
                ->whereHas(
                    'recoveries.reconciliations',
                    function ($query) use ($reconciliation) {
                        $query->whereKey($reconciliation->id);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the recovery.
            $recovery = $refundCorrection->recoveries()
                ->whereHas('reconciliations', function ($query) use (
                    $reconciliation
                ) {
                    $query->whereKey($reconciliation->id);
                })
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the reconciliation last.
            $lockedReconciliation = $recovery->reconciliations()
                ->whereKey($reconciliation->id)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedReconciliation->status, [
                PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
                PaymentRefundRecoveryReconciliation::STATUS_UNDER_REVIEW,
            ], true)) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'Only draft or under-review reconciliations can be cancelled.',
                ]);
            }

            $lockedReconciliation->status =
                PaymentRefundRecoveryReconciliation::STATUS_CANCELLED;

            $lockedReconciliation->cancelled_at = now()->utc();
            $lockedReconciliation->cancelled_by = $actor->id;
            $lockedReconciliation->cancellation_reason =
                $validated['reason'];

            $lockedReconciliation->save();

            return $lockedReconciliation;
        }, 5);
    }
}
