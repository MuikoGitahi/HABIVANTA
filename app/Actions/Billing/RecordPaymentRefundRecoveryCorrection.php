<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecovery;
use App\Models\PaymentRefundRecoveryCorrection;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordPaymentRefundRecoveryCorrection
{
    private const SCALE = 2;

    public function handle(
        Organization $organization,
        PaymentRefundRecovery $paymentRefundRecovery,
        array $data,
        User $actor
    ): PaymentRefundRecoveryCorrection {
        return DB::transaction(function () use (
            $organization,
            $paymentRefundRecovery,
            $data,
            $actor
        ): PaymentRefundRecoveryCorrection {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to record payment refund recovery corrections.'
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
                'corrected_at',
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
                'corrected_at' => [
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
                    'amount' => 'The recovery correction amount must be greater than zero.',
                ]);
            }

            if ($validated['reason'] === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A recovery correction reason is required.',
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

            /*
             * Lock existing recovery corrections in ascending ID order.
             * Their reversals are locked in ascending ID order as well.
             */
            $existingCorrections = $recovery->corrections()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $netCorrections = '0.00';

            foreach ($existingCorrections as $existingCorrection) {
                $correctionReversals = $existingCorrection->reversals()
                    ->where('organization_id', $organization->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['amount']);

                $reversedAmount = $this->sumAmounts(
                    $correctionReversals
                );

                $netCorrection = bcsub(
                    (string) $existingCorrection->amount,
                    $reversedAmount,
                    self::SCALE
                );

                if (
                    bccomp($netCorrection, '0', self::SCALE) < 0
                ) {
                    throw ValidationException::withMessages([
                        'amount' => 'The existing recovery correction history contains an invalid negative balance.',
                    ]);
                }

                $netCorrections = bcadd(
                    $netCorrections,
                    $netCorrection,
                    self::SCALE
                );
            }

            /*
             * Lock reconciliation siblings after recovery corrections.
             * Only finalized reconciliations affect the correctable balance.
             */
            $reconciliations = $recovery->reconciliations()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $netReconciliations = '0.00';

            foreach ($reconciliations as $reconciliation) {
                if (
                    $reconciliation->status
                    !== PaymentRefundRecoveryReconciliation::STATUS_RECONCILED
                ) {
                    continue;
                }

                $reconciliationReversals = $reconciliation->reversals()
                    ->where('organization_id', $organization->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['amount']);

                $reversedAmount = $this->sumAmounts(
                    $reconciliationReversals
                );

                $netReconciliation = bcsub(
                    (string) $reconciliation->amount,
                    $reversedAmount,
                    self::SCALE
                );

                if (
                    bccomp($netReconciliation, '0', self::SCALE) < 0
                ) {
                    throw ValidationException::withMessages([
                        'amount' => 'The existing reconciliation history contains an invalid negative balance.',
                    ]);
                }

                $netReconciliations = bcadd(
                    $netReconciliations,
                    $netReconciliation,
                    self::SCALE
                );
            }

            // Calculate the recovery balance not already corrected or reconciled.
            $remainingCorrectable = bcsub(
                (string) $recovery->amount,
                $netCorrections,
                self::SCALE
            );

            $remainingCorrectable = bcsub(
                $remainingCorrectable,
                $netReconciliations,
                self::SCALE
            );

            if (
                bccomp(
                    $remainingCorrectable,
                    '0',
                    self::SCALE
                ) < 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The existing correction and reconciliation history exceeds the original recovery amount.',
                ]);
            }

            if (
                bccomp(
                    $validated['amount'],
                    $remainingCorrectable,
                    self::SCALE
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The correction amount exceeds the remaining correctable recovery balance of '
                        . $remainingCorrectable . ' ' . $payment->currency . '.',
                ]);
            }

            // Preserve the actual correction event as a UTC instant.
            $correctedAt = CarbonImmutable::parse(
                $validated['corrected_at']
            )->utc();

            return $recovery->corrections()->create([
                'organization_id' => $organization->id,
                'amount' => $validated['amount'],
                'reason' => $validated['reason'],
                'corrected_at' => $correctedAt,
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
