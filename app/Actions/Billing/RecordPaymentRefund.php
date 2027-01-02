<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentReversal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordPaymentRefund
{
    private const SCALE = 2;

    public function handle(
        Organization $organization,
        PaymentReversal $paymentReversal,
        array $data,
        User $actor
    ): PaymentRefund {
        return DB::transaction(function () use (
            $organization,
            $paymentReversal,
            $data,
            $actor
        ): PaymentRefund {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to record payment refunds.'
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
                'refund_method',
                'refund_reference',
                'refunded_at',
                'notes',
            ] as $field) {
                if (
                    isset($data[$field])
                    && is_string($data[$field])
                ) {
                    $data[$field] = trim($data[$field]);
                }
            }

            if (($data['refund_reference'] ?? null) === '') {
                $data['refund_reference'] = null;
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
                'refund_method' => [
                    'required',
                    'string',
                    'max:30',
                ],
                'refund_reference' => [
                    'nullable',
                    'string',
                    'max:100',
                ],
                'refunded_at' => [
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
                    'amount' => 'The refund amount must be greater than zero.',
                ]);
            }

            if ($validated['refund_method'] === '') {
                throw ValidationException::withMessages([
                    'refund_method' => 'A refund method is required.',
                ]);
            }

            // Always lock the payment first, following the payment hierarchy.
            $payment = $organization->payments()
                ->whereKey($paymentReversal->payment_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the reversal after its parent payment.
            $reversal = $payment->reversals()
                ->whereKey($paymentReversal->id)
                ->where('organization_id', $organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Check whether the external refund reference is already used.
            if ($validated['refund_reference'] !== null) {
                $duplicateReference = PaymentRefund::query()
                    ->where('organization_id', $organization->id)
                    ->where('refund_method', $validated['refund_method'])
                    ->where('refund_reference', $validated['refund_reference'])
                    ->exists();

                if ($duplicateReference) {
                    throw ValidationException::withMessages([
                        'refund_reference' => 'This refund reference has already been recorded for this organization and refund method.',
                    ]);
                }
            }

            // Sum all actual refunds already recorded against this reversal.
            $previouslyRefunded = $this->sumAmounts(
                $reversal->refunds()->get(['amount'])
            );

            $remainingRefundable = bcsub(
                (string) $reversal->amount,
                $previouslyRefunded,
                self::SCALE
            );

            if (
                bccomp(
                    $validated['amount'],
                    $remainingRefundable,
                    self::SCALE
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The refund amount exceeds the remaining refundable reversal balance of '
                        . $remainingRefundable . ' ' . $payment->currency . '.',
                ]);
            }

            // Preserve the actual event moment as a UTC instant.
            $refundedAt = CarbonImmutable::parse(
                $validated['refunded_at']
            )->utc();

            return $reversal->refunds()->create([
                'organization_id' => $organization->id,
                'amount' => $validated['amount'],
                'refund_method' => $validated['refund_method'],
                'refund_reference' => $validated['refund_reference'] ?? null,
                'refunded_at' => $refundedAt,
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
