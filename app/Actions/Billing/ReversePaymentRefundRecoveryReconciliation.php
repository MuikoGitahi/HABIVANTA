<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\PaymentRefundReconciliationReversal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReversePaymentRefundRecoveryReconciliation
{
    private const SCALE = 2;

    public function handle(
        Organization $organization,
        PaymentRefundRecoveryReconciliation $paymentRefundRecoveryReconciliation,
        array $data,
        User $actor
    ): PaymentRefundReconciliationReversal {
        return DB::transaction(function () use (
            $organization,
            $paymentRefundRecoveryReconciliation,
            $data,
            $actor
        ): PaymentRefundReconciliationReversal {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to reverse payment refund reconciliations.'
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
                'reason',
                'reversed_at',
            ] as $field) {
                if (
                    isset($data[$field])
                    && is_string($data[$field])
                ) {
                    $data[$field] = trim($data[$field]);
                }
            }

            $validated = Validator::make($data, [
                'amount' => [
                    'required',
                    'string',
                    'regex:/\A\d+(?:\.\d{1,2})?\z/',
                ],
                'reason' => [
                    'required',
                    'string',
                    'max:5000',
                ],
                'reversed_at' => [
                    'required',
                    'string',
                    'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/',
                    'date',
                ],
            ])->validate();

            if (
                bccomp($validated['amount'], '0', self::SCALE) <= 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The reversal amount must be greater than zero.',
                ]);
            }

            if ($validated['reason'] === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A reversal reason is required.',
                ]);
            }

            // Read the reconciliation to identify its recovery.
            // This is not a lock; parent records are locked first.
            $reconciliationReference = PaymentRefundRecoveryReconciliation::query()
                ->whereKey($paymentRefundRecoveryReconciliation->id)
                ->where('organization_id', $organization->id)
                ->first();

            if (! $reconciliationReference) {
                throw (new ModelNotFoundException())
                    ->setModel(PaymentRefundRecoveryReconciliation::class);
            }

            $recoveryId = $reconciliationReference->payment_refund_recovery_id;

            // Lock the parent payment first.
            $payment = $organization->payments()
                ->whereHas(
                    'reversals.refunds.corrections.recoveries',
                    function ($query) use ($recoveryId) {
                        $query->whereKey($recoveryId);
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
                    function ($query) use ($recoveryId) {
                        $query->whereKey($recoveryId);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund.
            $refund = $reversal->refunds()
                ->whereHas(
                    'corrections.recoveries',
                    function ($query) use ($recoveryId) {
                        $query->whereKey($recoveryId);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund correction.
            $refundCorrection = $refund->corrections()
                ->whereHas('recoveries', function ($query) use ($recoveryId) {
                    $query->whereKey($recoveryId);
                })
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the recovery.
            $recovery = $refundCorrection->recoveries()
                ->whereKey($recoveryId)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock recovery corrections in ascending ID order.
            $recoveryCorrections = $recovery->corrections()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Lock each recovery correction's reversals in ascending ID order.
            foreach ($recoveryCorrections as $recoveryCorrection) {
                $recoveryCorrection->reversals()
                    ->where('organization_id', $organization->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            // Lock all reconciliation siblings in ascending ID order.
            $reconciliations = $recovery->reconciliations()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $reconciliation = $reconciliations->firstWhere(
                'id',
                $paymentRefundRecoveryReconciliation->id
            );

            if (! $reconciliation) {
                throw (new ModelNotFoundException())
                    ->setModel(PaymentRefundRecoveryReconciliation::class);
            }

            if (
                $reconciliation->status
                !== PaymentRefundRecoveryReconciliation::STATUS_RECONCILED
            ) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'Only finalized reconciliations can be reversed.',
                ]);
            }

            // Lock reconciliation reversal siblings in ascending ID order.
            $reconciliationReversals = collect();

            foreach ($reconciliations as $reconciliationSibling) {
                $siblingReversals = $reconciliationSibling->reversals()
                    ->where('organization_id', $organization->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($reconciliationSibling->id === $reconciliation->id) {
                    $reconciliationReversals = $siblingReversals;
                }
            }

            // Calculate the remaining reversible reconciliation balance.
            $previouslyReversed = $this->sumAmounts(
                $reconciliationReversals
            );

            $remainingReversible = bcsub(
                (string) $reconciliation->amount,
                $previouslyReversed,
                self::SCALE
            );

            if (
                bccomp(
                    $validated['amount'],
                    $remainingReversible,
                    self::SCALE
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The reversal amount exceeds the remaining reversible reconciliation balance of '
                        . $remainingReversible . ' ' . $payment->currency . '.',
                ]);
            }

            // Preserve the actual reversal event as a UTC instant.
            $reversedAt = CarbonImmutable::parse(
                $validated['reversed_at']
            )->utc();

            return $reconciliation->reversals()->create([
                'organization_id' => $organization->id,
                'amount' => $validated['amount'],
                'reason' => $validated['reason'],
                'reversed_at' => $reversedAt,
                'recorded_by' => $actor->id,
            ]);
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
