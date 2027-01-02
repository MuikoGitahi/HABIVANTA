<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\PaymentRefundReconciliationReview;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordPaymentRefundReconciliationReview
{
    private const RESULTS = [
        PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
    ];

    public function handle(
        Organization $organization,
        PaymentRefundRecoveryReconciliation $reconciliation,
        array $data,
        User $actor
    ): PaymentRefundReconciliationReview {
        return DB::transaction(function () use (
            $organization,
            $reconciliation,
            $data,
            $actor
        ): PaymentRefundReconciliationReview {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to review payment refund reconciliations.'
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

            foreach (['review_result', 'review_notes'] as $field) {
                if (
                    isset($data[$field])
                    && is_string($data[$field])
                ) {
                    $data[$field] = trim($data[$field]);
                }
            }

            $validated = Validator::make($data, [
                'review_result' => [
                    'required',
                    'string',
                    'in:' . implode(',', self::RESULTS),
                ],
                'review_notes' => [
                    'nullable',
                    'string',
                ],
            ])->validate();

            if (
                $validated['review_result']
                === PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED
                && trim($validated['review_notes'] ?? '') === ''
            ) {
                throw ValidationException::withMessages([
                    'review_notes' => 'A reason is required when requesting changes.',
                ]);
            }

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

            if (
                $lockedReconciliation->status
                !== PaymentRefundRecoveryReconciliation::STATUS_UNDER_REVIEW
            ) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'Only reconciliations under review can receive a review decision.',
                ]);
            }

            $existingReview = $lockedReconciliation->reviews()
                ->where(
                    'reconciliation_revision',
                    $lockedReconciliation->revision
                )
                ->exists();

            if ($existingReview) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'This reconciliation revision has already been reviewed. A material change is required before another review.',
                ]);
            }

            $review = $lockedReconciliation->reviews()->create([
                'organization_id' => $organization->id,
                'reconciliation_revision' => $lockedReconciliation->revision,
                'review_result' => $validated['review_result'],
                'review_notes' => $validated['review_notes'] ?? null,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now()->utc(),
            ]);

            if (
                $validated['review_result']
                === PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED
            ) {
                $lockedReconciliation->status =
                    PaymentRefundRecoveryReconciliation::STATUS_DRAFT;

                $lockedReconciliation->save();
            }

            return $review;
        }, 5);
    }
}
