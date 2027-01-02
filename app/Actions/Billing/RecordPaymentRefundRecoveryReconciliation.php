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

class RecordPaymentRefundRecoveryReconciliation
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
        PaymentRefundRecovery $paymentRefundRecovery,
        array $data,
        User $actor
    ): PaymentRefundRecoveryReconciliation {
        return DB::transaction(function () use (
            $organization,
            $paymentRefundRecovery,
            $data,
            $actor
        ): PaymentRefundRecoveryReconciliation {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to record payment refund recovery reconciliations.'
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
                    'reversals.refunds.corrections.recoveries',
                    function ($query) use ($paymentRefundRecovery) {
                        $query->whereKey($paymentRefundRecovery->id);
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
                    'refunds.corrections.recoveries',
                    function ($query) use ($paymentRefundRecovery) {
                        $query->whereKey($paymentRefundRecovery->id);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund.
            $refund = $reversal->refunds()
                ->whereHas(
                    'corrections.recoveries',
                    function ($query) use ($paymentRefundRecovery) {
                        $query->whereKey($paymentRefundRecovery->id);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund correction.
            $refundCorrection = $refund->corrections()
                ->whereHas('recoveries', function ($query) use (
                    $paymentRefundRecovery
                ) {
                    $query->whereKey($paymentRefundRecovery->id);
                })
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the recovery.
            $recovery = $refundCorrection->recoveries()
                ->whereKey($paymentRefundRecovery->id)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Drafts do not reserve recovery balance.
            // The available balance is rechecked during finalization.
            return $recovery->reconciliations()->create([
                'organization_id' => $organization->id,
                'created_by' => $actor->id,
                'amount' => $validated['amount'],
                'reconciliation_method' => $validated['reconciliation_method'],
                'reference' => $validated['reference'] ?? null,
                'evidence_notes' => $validated['evidence_notes'],
                'status' => PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
                'revision' => 1,
            ]);
        }, 5);
    }
}
