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
use Illuminate\Validation\ValidationException;

class FinalizePaymentRefundRecoveryReconciliation
{
    private const SCALE = 2;

    public function handle(
        Organization $organization,
        PaymentRefundRecoveryReconciliation $reconciliation,
        User $actor
    ): PaymentRefundRecoveryReconciliation {
        return DB::transaction(function () use (
            $organization,
            $reconciliation,
            $actor
        ): PaymentRefundRecoveryReconciliation {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to finalize payment refund reconciliations.'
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
            // This serializes balance-changing operations for this recovery.
            $recovery = $refundCorrection->recoveries()
                ->whereHas('reconciliations', function ($query) use (
                    $reconciliation
                ) {
                    $query->whereKey($reconciliation->id);
                })
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock recovery corrections in ascending ID order.
            $recoveryCorrections = $recovery->corrections()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Calculate effective recovery corrections after reversals.
            $effectiveRecoveryCorrections = '0.00';

            foreach ($recoveryCorrections as $correction) {
                $correctionReversals = $correction->reversals()
                    ->where('organization_id', $organization->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['amount']);

                $reversedAmount = $this->sumAmounts(
                    $correctionReversals
                );

                $effectiveCorrection = bcsub(
                    (string) $correction->amount,
                    $reversedAmount,
                    self::SCALE
                );

                $effectiveRecoveryCorrections = bcadd(
                    $effectiveRecoveryCorrections,
                    $effectiveCorrection,
                    self::SCALE
                );
            }

            // Calculate the effective recovery balance.
            $effectiveRecovery = bcsub(
                (string) $recovery->amount,
                $effectiveRecoveryCorrections,
                self::SCALE
            );

            if (bccomp($effectiveRecovery, '0.00', self::SCALE) < 0) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'The effective recovery balance cannot be negative.',
                ]);
            }

            // Lock reconciliation siblings in ascending ID order.
            $reconciliations = $recovery->reconciliations()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedReconciliation = $reconciliations->firstWhere(
                'id',
                $reconciliation->id
            );

            if (! $lockedReconciliation) {
                throw (new ModelNotFoundException())
                    ->setModel(PaymentRefundRecoveryReconciliation::class);
            }

            if (
                $lockedReconciliation->status
                !== PaymentRefundRecoveryReconciliation::STATUS_UNDER_REVIEW
            ) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'Only reconciliations under review can be finalized.',
                ]);
            }

            // An accepted review must authorize this exact revision.
            $acceptedReview = $lockedReconciliation->reviews()
                ->where('organization_id', $organization->id)
                ->where(
                    'reconciliation_revision',
                    $lockedReconciliation->revision
                )
                ->where(
                    'review_result',
                    PaymentRefundReconciliationReview::RESULT_ACCEPTED
                )
                ->lockForUpdate()
                ->first();

            if (! $acceptedReview) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'An accepted review for the current reconciliation revision is required before finalization.',
                ]);
            }

            // Only the net amount of finalized reconciliations consumes
            // recovery balance. Reversals release the reversed amount.
            $previouslyReconciled = '0.00';

            foreach ($reconciliations as $existingReconciliation) {
                if (
                    $existingReconciliation->status
                    !== PaymentRefundRecoveryReconciliation::STATUS_RECONCILED
                ) {
                    continue;
                }

                // Lock each reconciliation's reversals in ascending ID order.
                $reconciliationReversals = $existingReconciliation
                    ->reversals()
                    ->where('organization_id', $organization->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['amount']);

                $reversedAmount = $this->sumAmounts(
                    $reconciliationReversals
                );

                $effectiveReconciledAmount = bcsub(
                    (string) $existingReconciliation->amount,
                    $reversedAmount,
                    self::SCALE
                );

                if (
                    bccomp(
                        $effectiveReconciledAmount,
                        '0.00',
                        self::SCALE
                    ) < 0
                ) {
                    throw ValidationException::withMessages([
                        'reconciliation' => 'The effective reconciled amount cannot be negative.',
                    ]);
                }

                $previouslyReconciled = bcadd(
                    $previouslyReconciled,
                    $effectiveReconciledAmount,
                    self::SCALE
                );
            }

            $availableBalance = bcsub(
                $effectiveRecovery,
                $previouslyReconciled,
                self::SCALE
            );

            if (bccomp($availableBalance, '0.00', self::SCALE) < 0) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'The available unreconciled recovery balance cannot be negative.',
                ]);
            }

            if (
                bccomp(
                    (string) $lockedReconciliation->amount,
                    $availableBalance,
                    self::SCALE
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The reconciliation amount exceeds the available unreconciled recovery balance of '
                        . $availableBalance . ' ' . $payment->currency . '.',
                ]);
            }

            $lockedReconciliation->status =
                PaymentRefundRecoveryReconciliation::STATUS_RECONCILED;

            $lockedReconciliation->reconciled_at = now()->utc();
            $lockedReconciliation->reconciled_by = $actor->id;

            $lockedReconciliation->save();

            return $lockedReconciliation;
        }, 5);
    }

    private function sumAmounts(iterable $records): string
    {
        $total = '0.00';

        foreach ($records as $record) {
            $total = bcadd(
                $total,
                (string) $record->amount,
                self::SCALE
            );
        }

        return $total;
    }
}
