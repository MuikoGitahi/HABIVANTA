<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecoveryCorrection;
use App\Models\PaymentRefundRecoveryCorrectionReversal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReversePaymentRefundRecoveryCorrection
{
    private const SCALE = 2;

    public function handle(
        Organization $organization,
        PaymentRefundRecoveryCorrection $paymentRefundRecoveryCorrection,
        array $data,
        User $actor
    ): PaymentRefundRecoveryCorrectionReversal {
        return DB::transaction(function () use (
            $organization,
            $paymentRefundRecoveryCorrection,
            $data,
            $actor
        ): PaymentRefundRecoveryCorrectionReversal {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to reverse payment refund recovery corrections.'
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
                ->whereHas(
                    'reversals.refunds.corrections.recoveries.corrections',
                    function ($query) use ($paymentRefundRecoveryCorrection) {
                        $query->whereKey($paymentRefundRecoveryCorrection->id);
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
                    'refunds.corrections.recoveries.corrections',
                    function ($query) use ($paymentRefundRecoveryCorrection) {
                        $query->whereKey($paymentRefundRecoveryCorrection->id);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund.
            $refund = $reversal->refunds()
                ->whereHas(
                    'corrections.recoveries.corrections',
                    function ($query) use ($paymentRefundRecoveryCorrection) {
                        $query->whereKey($paymentRefundRecoveryCorrection->id);
                    }
                )
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund correction.
            $refundCorrection = $refund->corrections()
                ->whereHas('recoveries.corrections', function ($query) use (
                    $paymentRefundRecoveryCorrection
                ) {
                    $query->whereKey($paymentRefundRecoveryCorrection->id);
                })
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the recovery.
            $recovery = $refundCorrection->recoveries()
                ->whereHas('corrections', function ($query) use (
                    $paymentRefundRecoveryCorrection
                ) {
                    $query->whereKey($paymentRefundRecoveryCorrection->id);
                })
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the recovery correction.
            $correction = $recovery->corrections()
                ->whereKey($paymentRefundRecoveryCorrection->id)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Calculate all previous reversals against this correction.
            $previouslyReversed = $this->sumAmounts(
                $correction->reversals()->get(['amount'])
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