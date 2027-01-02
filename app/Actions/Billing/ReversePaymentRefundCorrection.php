<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundCorrection;
use App\Models\PaymentRefundCorrectionReversal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReversePaymentRefundCorrection
{
    private const SCALE = 2;

    public function handle(
        Organization $organization,
        PaymentRefundCorrection $paymentRefundCorrection,
        array $data,
        User $actor
    ): PaymentRefundCorrectionReversal {
        return DB::transaction(function () use (
            $organization,
            $paymentRefundCorrection,
            $data,
            $actor
        ): PaymentRefundCorrectionReversal {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to reverse payment refund corrections.'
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

            // Lock the parent payment first.
            $payment = $organization->payments()
                ->whereHas('reversals.refunds.corrections', function ($query) use (
                    $paymentRefundCorrection
                ) {
                    $query->whereKey($paymentRefundCorrection->id);
                })
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw (new ModelNotFoundException())
                    ->setModel(Payment::class);
            }

            // Lock the payment reversal.
            $reversal = $payment->reversals()
                ->whereHas('refunds.corrections', function ($query) use (
                    $paymentRefundCorrection
                ) {
                    $query->whereKey($paymentRefundCorrection->id);
                })
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund.
            $refund = $reversal->refunds()
                ->whereHas('corrections', function ($query) use (
                    $paymentRefundCorrection
                ) {
                    $query->whereKey($paymentRefundCorrection->id);
                })
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund correction.
            $correction = $refund->corrections()
                ->whereKey($paymentRefundCorrection->id)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock and calculate previous correction reversals.
            $previousReversals = $correction->reversals()
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'amount']);

            $previouslyReversed = $this->sumAmounts(
                $previousReversals
            );

            $remainingReversible = bcsub(
                (string) $correction->amount,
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
                    'amount' => 'The reversal amount exceeds the remaining reversible correction balance of '
                        . $remainingReversible . ' ' . $payment->currency . '.',
                ]);
            }

            // Calculate the correction balance that would remain
            // after this proposed reversal.
            $effectiveCorrectionAfterReversal = bcsub(
                $remainingReversible,
                $validated['amount'],
                self::SCALE
            );

            // Lock all recoveries belonging to this correction.
            $recoveries = $correction->recoveries()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $effectiveRecoveriesTotal = '0.00';

            foreach ($recoveries as $recovery) {
                // Lock recovery corrections in ascending ID order.
                $recoveryCorrections = $recovery->corrections()
                    ->where('organization_id', $organization->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $netRecoveryCorrections = '0.00';

                foreach ($recoveryCorrections as $recoveryCorrection) {
                    // Lock correction reversals in ascending ID order.
                    $correctionReversals = $recoveryCorrection->reversals()
                        ->where('organization_id', $organization->id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get(['id', 'amount']);

                    $reversedCorrectionAmount = $this->sumAmounts(
                        $correctionReversals
                    );

                    $effectiveRecoveryCorrection = bcsub(
                        (string) $recoveryCorrection->amount,
                        $reversedCorrectionAmount,
                        self::SCALE
                    );

                    if (
                        bccomp(
                            $effectiveRecoveryCorrection,
                            '0',
                            self::SCALE
                        ) < 0
                    ) {
                        throw ValidationException::withMessages([
                            'amount' => 'An existing recovery correction has an invalid effective balance. The refund correction cannot be reversed.',
                        ]);
                    }

                    $netRecoveryCorrections = bcadd(
                        $netRecoveryCorrections,
                        $effectiveRecoveryCorrection,
                        self::SCALE
                    );
                }

                $effectiveRecovery = bcsub(
                    (string) $recovery->amount,
                    $netRecoveryCorrections,
                    self::SCALE
                );

                if (
                    bccomp(
                        $effectiveRecovery,
                        '0',
                        self::SCALE
                    ) < 0
                ) {
                    throw ValidationException::withMessages([
                        'amount' => 'An existing recovery has an invalid effective balance. The refund correction cannot be reversed.',
                    ]);
                }

                $effectiveRecoveriesTotal = bcadd(
                    $effectiveRecoveriesTotal,
                    $effectiveRecovery,
                    self::SCALE
                );
            }

            // A correction cannot be reversed below recoveries
            // that remain effective against it.
            if (
                bccomp(
                    $effectiveCorrectionAfterReversal,
                    $effectiveRecoveriesTotal,
                    self::SCALE
                ) < 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The reversal would reduce the effective refund correction below the total effective recoveries already recorded against it ('
                        . $effectiveRecoveriesTotal . ' ' . $payment->currency . ').',
                ]);
            }

            // Preserve the actual reversal event as a UTC instant.
            $reversedAt = CarbonImmutable::parse(
                $validated['reversed_at']
            )->utc();

            return $correction->reversals()->create([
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
