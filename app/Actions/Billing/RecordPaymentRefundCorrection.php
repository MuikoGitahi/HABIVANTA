<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundCorrection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordPaymentRefundCorrection
{
    private const SCALE = 2;

    public function handle(
        Organization $organization,
        PaymentRefund $paymentRefund,
        array $data,
        User $actor
    ): PaymentRefundCorrection {
        return DB::transaction(function () use (
            $organization,
            $paymentRefund,
            $data,
            $actor
        ): PaymentRefundCorrection {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to record payment refund corrections.'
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
                    'amount' => 'The correction amount must be greater than zero.',
                ]);
            }

            if ($validated['reason'] === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A correction reason is required.',
                ]);
            }

            // Lock the parent payment first.
            $payment = $organization->payments()
                ->whereHas('reversals', function ($query) use ($paymentRefund) {
                    $query->whereKey($paymentRefund->payment_reversal_id);
                })
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw (new ModelNotFoundException())
                    ->setModel(Payment::class);
            }

            // Lock the payment reversal after its parent payment.
            $reversal = $payment->reversals()
                ->whereKey($paymentRefund->payment_reversal_id)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the refund after its payment reversal.
            $refund = $reversal->refunds()
                ->whereKey($paymentRefund->id)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock existing refund corrections in ascending ID order.
            $corrections = $refund->corrections()
                ->where('organization_id', $organization->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Calculate net corrections after correction reversals.
            $netPreviouslyCorrected = '0.00';

            foreach ($corrections as $correction) {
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

                if (
                    bccomp(
                        $effectiveCorrection,
                        '0.00',
                        self::SCALE
                    ) < 0
                ) {
                    throw ValidationException::withMessages([
                        'amount' => 'An existing refund correction has an invalid negative effective balance.',
                    ]);
                }

                $netPreviouslyCorrected = bcadd(
                    $netPreviouslyCorrected,
                    $effectiveCorrection,
                    self::SCALE
                );
            }

            $remainingCorrectable = bcsub(
                (string) $refund->amount,
                $netPreviouslyCorrected,
                self::SCALE
            );

            if (
                bccomp(
                    $remainingCorrectable,
                    '0.00',
                    self::SCALE
                ) < 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The remaining correctable refund balance cannot be negative.',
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
                    'amount' => 'The correction amount exceeds the remaining correctable refund balance of '
                        . $remainingCorrectable . ' ' . $payment->currency . '.',
                ]);
            }

            // Preserve the actual correction event as a UTC instant.
            $correctedAt = CarbonImmutable::parse(
                $validated['corrected_at']
            )->utc();

            return $refund->corrections()->create([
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
