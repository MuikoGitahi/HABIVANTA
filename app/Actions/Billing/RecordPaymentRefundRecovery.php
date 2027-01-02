<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundCorrection;
use App\Models\PaymentRefundRecovery;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordPaymentRefundRecovery
{
    private const SCALE = 2;

    public function handle(
        Organization $organization,
        PaymentRefundCorrection $paymentRefundCorrection,
        array $data,
        User $actor
    ): PaymentRefundRecovery {
        return DB::transaction(function () use (
            $organization,
            $paymentRefundCorrection,
            $data,
            $actor
        ): PaymentRefundRecovery {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to record payment refund recoveries.'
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
                'recovery_method',
                'recovery_reference',
                'recovered_at',
                'notes',
            ] as $field) {
                if (
                    isset($data[$field])
                    && is_string($data[$field])
                ) {
                    $data[$field] = trim($data[$field]);
                }
            }

            if (($data['recovery_reference'] ?? null) === '') {
                $data['recovery_reference'] = null;
            }

            if (($data['notes'] ?? null) === '') {
                $data['notes'] = null;
            }

            $validated = Validator::make($data, [
                'amount' => [
                    'required',
                    'string',
                    'regex:/\A\d+(?:\.\d{1,2})?\z/',
                ],
                'recovery_method' => [
                    'required',
                    'string',
                    'max:30',
                ],
                'recovery_reference' => [
                    'nullable',
                    'string',
                    'max:100',
                ],
                'recovered_at' => [
                    'required',
                    'string',
                    'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/',
                    'date',
                ],
                'notes' => [
                    'nullable',
                    'string',
                ],
            ])->validate();

            if (
                bccomp($validated['amount'], '0', self::SCALE) <= 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The recovery amount must be greater than zero.',
                ]);
            }

            if ($validated['recovery_method'] === '') {
                throw ValidationException::withMessages([
                    'recovery_method' => 'A recovery method is required.',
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

            // Lock correction reversals in ascending ID order.
            $correctionReversals = $correction->reversals()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'amount']);

            $previouslyReversed = $this->sumAmounts(
                $correctionReversals
            );

            $effectiveCorrection = bcsub(
                (string) $correction->amount,
                $previouslyReversed,
                self::SCALE
            );

            if (
                bccomp($effectiveCorrection, '0', self::SCALE) < 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The refund correction has an invalid effective balance.',
                ]);
            }

            // Lock all existing recoveries in ascending ID order.
            $recoveries = $correction->recoveries()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $previouslyRecovered = '0.00';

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
                            'amount' => 'An existing recovery correction has an invalid effective balance.',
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
                        'amount' => 'An existing recovery has an invalid effective balance.',
                    ]);
                }

                $previouslyRecovered = bcadd(
                    $previouslyRecovered,
                    $effectiveRecovery,
                    self::SCALE
                );
            }

            $remainingRecoverable = bcsub(
                $effectiveCorrection,
                $previouslyRecovered,
                self::SCALE
            );

            if (
                bccomp(
                    $remainingRecoverable,
                    '0',
                    self::SCALE
                ) < 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'Existing effective recoveries exceed the effective refund correction balance.',
                ]);
            }

            // Check whether the recovery reference is already used.
            if ($validated['recovery_reference'] !== null) {
                $duplicateReference = PaymentRefundRecovery::query()
                    ->where('organization_id', $organization->id)
                    ->where('recovery_method', $validated['recovery_method'])
                    ->where('recovery_reference', $validated['recovery_reference'])
                    ->exists();

                if ($duplicateReference) {
                    throw ValidationException::withMessages([
                        'recovery_reference' => 'This recovery reference has already been recorded for this organization and recovery method.',
                    ]);
                }
            }

            if (
                bccomp(
                    $validated['amount'],
                    $remainingRecoverable,
                    self::SCALE
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The recovery amount exceeds the remaining recoverable balance of '
                        . $remainingRecoverable . ' ' . $payment->currency . '.',
                ]);
            }

            // Preserve the actual recovery event as a UTC instant.
            $recoveredAt = CarbonImmutable::parse(
                $validated['recovered_at']
            )->utc();

            return $correction->recoveries()->create([
                'organization_id' => $organization->id,
                'amount' => $validated['amount'],
                'recovery_method' => $validated['recovery_method'],
                'recovery_reference' => $validated['recovery_reference'] ?? null,
                'recovered_at' => $recoveredAt,
                'notes' => $validated['notes'] ?? null,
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
