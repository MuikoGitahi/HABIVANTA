<?php

namespace App\Actions\Billing;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentAllocationReversal;
use App\Models\PaymentReversal;
use App\Models\User;
use App\Services\Billing\PaymentBalanceCalculator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReversePayment
{
    private const SCALE = 2;

    public function __construct(
        private readonly PaymentBalanceCalculator $balanceCalculator
    ) {
    }

    public function handle(
        Organization $organization,
        Payment $payment,
        array $data,
        User $actor
    ): PaymentReversal {
        return DB::transaction(function () use (
            $organization,
            $payment,
            $data,
            $actor
        ): PaymentReversal {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to reverse payments.'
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

            foreach (['amount', 'unallocated_amount'] as $field) {
                if (
                    isset($data[$field])
                    && is_string($data[$field])
                ) {
                    $data[$field] = trim($data[$field]);
                }
            }

            if (isset($data['reason']) && is_string($data['reason'])) {
                $data['reason'] = trim($data['reason']);
            }

            if (
                isset($data['refund_reference'])
                && is_string($data['refund_reference'])
            ) {
                $data['refund_reference'] = trim(
                    $data['refund_reference']
                );
            }

            $validated = Validator::make($data, [
                'amount' => [
                    'required',
                    'string',
                    'regex:/\A\d+(?:\.\d{1,2})?\z/',
                ],
                'unallocated_amount' => [
                    'required',
                    'string',
                    'regex:/\A\d+(?:\.\d{1,2})?\z/',
                ],
                'reason' => [
                    'required',
                    'string',
                    'max:5000',
                ],
                'refund_reference' => [
                    'nullable',
                    'string',
                    'max:100',
                ],
                'allocation_reversals' => [
                    'sometimes',
                    'array',
                ],
                'allocation_reversals.*.payment_allocation_id' => [
                    'required',
                    'integer',
                    'distinct',
                ],
                'allocation_reversals.*.amount' => [
                    'required',
                    'string',
                    'regex:/\A\d+(?:\.\d{1,2})?\z/',
                ],
            ])->validate();

            if (
                bccomp($validated['amount'], '0', self::SCALE) <= 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The reversal amount must be greater than zero.',
                ]);
            }

            if (
                bccomp(
                    $validated['unallocated_amount'],
                    '0',
                    self::SCALE
                ) < 0
            ) {
                throw ValidationException::withMessages([
                    'unallocated_amount' => 'The unallocated reversal amount cannot be negative.',
                ]);
            }

            if ($validated['reason'] === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A reversal reason is required.',
                ]);
            }

            $allocationInputs = $validated['allocation_reversals'] ?? [];

            // Always lock the payment first. Allocation actions use
            // the same lock order.
            $payment = $organization->payments()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $allocationIds = collect($allocationInputs)
                ->pluck('payment_allocation_id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values();

            // Lock the requested allocations in a consistent order.
            $allocations = $allocationIds->isEmpty()
                ? collect()
                : $payment->allocations()
                    ->whereIn('id', $allocationIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

            if ($allocations->count() !== $allocationIds->count()) {
                throw ValidationException::withMessages([
                    'allocation_reversals' => 'One or more allocations do not belong to this payment.',
                ]);
            }

            // Lock affected invoices in ascending ID order.
            $invoiceIds = $allocations
                ->pluck('invoice_id')
                ->unique()
                ->sort()
                ->values();

            $invoices = $invoiceIds->isEmpty()
                ? collect()
                : Invoice::query()
                    ->where('organization_id', $organization->id)
                    ->whereIn('id', $invoiceIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($invoices->count() !== $invoiceIds->count()) {
                throw ValidationException::withMessages([
                    'allocation_reversals' => 'An affected invoice could not be found in this organization.',
                ]);
            }

            $allocationReversalTotal = '0.00';

            foreach ($allocationInputs as $input) {
                $allocation = $allocations->firstWhere(
                    'id',
                    (int) $input['payment_allocation_id']
                );

                $invoice = $invoices->get($allocation->invoice_id);

                if (! $invoice->isIssued()) {
                    throw ValidationException::withMessages([
                        'allocation_reversals' => 'Allocations can only be reversed against invoices that remain issued.',
                    ]);
                }

                if (
                    bccomp($input['amount'], '0', self::SCALE) <= 0
                ) {
                    throw ValidationException::withMessages([
                        'allocation_reversals' => 'Each allocation reversal amount must be greater than zero.',
                    ]);
                }

                $previouslyReversed = $this->sumAmounts(
                    $allocation->reversals()->get(['amount'])
                );

                $remainingAllocation = bcsub(
                    (string) $allocation->amount,
                    $previouslyReversed,
                    self::SCALE
                );

                if (
                    bccomp(
                        $input['amount'],
                        $remainingAllocation,
                        self::SCALE
                    ) > 0
                ) {
                    throw ValidationException::withMessages([
                        'allocation_reversals' => 'An allocation reversal exceeds the remaining allocated amount.',
                    ]);
                }

                $allocationReversalTotal = bcadd(
                    $allocationReversalTotal,
                    $input['amount'],
                    self::SCALE
                );
            }

            // The reversal must reconcile exactly.
            $reconciledAmount = bcadd(
                $validated['unallocated_amount'],
                $allocationReversalTotal,
                self::SCALE
            );

            if (
                bccomp(
                    $validated['amount'],
                    $reconciledAmount,
                    self::SCALE
                ) !== 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The reversal amount must equal the unallocated amount plus all allocation reversals.',
                ]);
            }

            // Check the payment's total unreversed value.
            $previouslyReversed = $this->sumAmounts(
                $payment->reversals()->get(['amount'])
            );

            $remainingPayment = bcsub(
                (string) $payment->amount,
                $previouslyReversed,
                self::SCALE
            );

            if (
                bccomp(
                    $validated['amount'],
                    $remainingPayment,
                    self::SCALE
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The reversal amount exceeds the payment amount remaining after previous reversals.',
                ]);
            }

            // Only genuinely unallocated funds can be reversed
            // through the unallocated portion.
            $availableUnallocated = $this->balanceCalculator
                ->paymentAvailableBalance($payment);

            if (
                bccomp(
                    $validated['unallocated_amount'],
                    $availableUnallocated,
                    self::SCALE
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'unallocated_amount' => 'The unallocated reversal exceeds the payment available balance of '
                        . $availableUnallocated . ' ' . $payment->currency . '.',
                ]);
            }

            $reversal = $payment->reversals()->create([
                'amount' => $validated['amount'],
                'unallocated_amount' => $validated['unallocated_amount'],
                'reason' => $validated['reason'],
                'refund_reference' => $validated['refund_reference'] ?? null,
                'reversed_by' => $actor->id,
                'reversed_at' => now(),
            ]);

            foreach ($allocationInputs as $input) {
                $allocation = $allocations->firstWhere(
                    'id',
                    (int) $input['payment_allocation_id']
                );

                $reversal->allocationReversals()->create([
                    'payment_allocation_id' => $allocation->id,
                    'amount' => $input['amount'],
                ]);
            }

            return $reversal;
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
