<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecovery;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdatePaymentRefundRecoveryReconciliation
{
    private const SCALE = 2;

    private const METHODS = [
        PaymentRefundRecoveryReconciliation::METHOD_BANK_STATEMENT,
        PaymentRefundRecoveryReconciliation::METHOD_MPESA_STATEMENT,
        PaymentRefundRecoveryReconciliation::METHOD_CASH_RECEIPT,
        PaymentRefundRecoveryReconciliation::METHOD_CHEQUE_CONFIRMATION,
        PaymentRefundRecoveryReconciliation::METHOD_OTHER,
    ];

    public function handle(
        Organization $organization,
        PaymentRefundRecoveryReconciliation $reconciliation,
        array $data,
        User $actor
    ): PaymentRefundRecoveryReconciliation {
        return DB::transaction(function () use (
            $organization,
            $reconciliation,
            $data,
            $actor
        ): PaymentRefundRecoveryReconciliation {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to update payment refund recovery reconciliations.'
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

            foreach ([
                'amount',
                'reconciliation_method',
                'reference',
                'evidence_notes',
            ] as $field) {
                if (
                    isset($data[$field])
                    && is_string($data[$field])
                ) {
                    $data[$field] = trim($data[$field]);
                }
            }

            if (($data['reference'] ?? null) === '') {
                $data['reference'] = null;
            }

            $validated = Validator::make($data, [
                'amount' => [
                    'required',
                    'string',
                    'regex:/\A\d+(?:\.\d{1,2})?\z/',
                ],
                'reconciliation_method' => [
                    'required',
                    'string',
                    'in:' . implode(',', self::METHODS),
                ],
                'reference' => [
                    'nullable',
                    'string',
                    'max:100',
                ],
                'evidence_notes' => [
                    'required',
                    'string',
                ],
            ])->validate();

            if (
                bccomp($validated['amount'], '0', self::SCALE) <= 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The reconciliation amount must be greater than zero.',
                ]);
            }

            if ($validated['evidence_notes'] === '') {
                throw ValidationException::withMessages([
                    'evidence_notes' => 'Evidence notes are required when no attachments have been supplied.',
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

            if ($lockedReconciliation->created_by !== $actor->id) {
                throw new AuthorizationException(
                    'Only the original creator can update this reconciliation.'
                );
            }

            if (
                $lockedReconciliation->status
                !== PaymentRefundRecoveryReconciliation::STATUS_DRAFT
            ) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'Only draft reconciliations can be updated.',
                ]);
            }

            $amountChanged = bccomp(
                $lockedReconciliation->amount,
                $validated['amount'],
                self::SCALE
            ) !== 0;

            $methodChanged =
                $lockedReconciliation->reconciliation_method
                !== $validated['reconciliation_method'];

            $referenceChanged =
                $lockedReconciliation->reference
                !== ($validated['reference'] ?? null);

            $evidenceNotesChanged =
                $lockedReconciliation->evidence_notes
                !== $validated['evidence_notes'];

            $hasMaterialChanges =
                $amountChanged
                || $methodChanged
                || $referenceChanged
                || $evidenceNotesChanged;

            $hasCurrentRevisionReview = $lockedReconciliation->reviews()
                ->where(
                    'reconciliation_revision',
                    $lockedReconciliation->revision
                )
                ->exists();

            if (! $hasMaterialChanges) {
                if ($hasCurrentRevisionReview) {
                    throw ValidationException::withMessages([
                        'reconciliation' => 'Make a material change before resubmitting a reconciliation that has already been reviewed.',
                    ]);
                }

                return $lockedReconciliation;
            }

            $lockedReconciliation->amount = $validated['amount'];
            $lockedReconciliation->reconciliation_method =
                $validated['reconciliation_method'];
            $lockedReconciliation->reference =
                $validated['reference'] ?? null;
            $lockedReconciliation->evidence_notes =
                $validated['evidence_notes'];
            $lockedReconciliation->revision =
                $lockedReconciliation->revision + 1;

            $lockedReconciliation->save();

            return $lockedReconciliation;
        }, 5);
    }
}
