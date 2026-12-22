<?php

namespace App\Actions\Billing;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Services\Billing\PaymentBalanceCalculator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AllocatePayment
{
    public function __construct(
        private readonly PaymentBalanceCalculator $balanceCalculator
    ) {
    }

    public function handle(
        Organization $organization,
        Payment $payment,
        Invoice $invoice,
        array $data,
        User $actor
    ): PaymentAllocation {
        return DB::transaction(function () use (
            $organization,
            $payment,
            $invoice,
            $data,
            $actor
        ): PaymentAllocation {
            // Only active owners, administrators, and managers
            // may allocate payments.
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to allocate payments.'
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

            if (
                isset($data['amount'])
                && is_string($data['amount'])
            ) {
                $data['amount'] = trim($data['amount']);
            }

            $validated = Validator::make($data, [
                'amount' => [
                    'required',
                    'string',
                    'regex:/\A\d+(?:\.\d{1,2})?\z/',
                ],
            ])->validate();

            if (bccomp($validated['amount'], '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'The allocation amount must be greater than zero.',
                ]);
            }

            // Always lock the payment first. This lock order must
            // remain consistent across allocation and reversal actions.
            $payment = $organization->payments()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the invoice after the payment.
            $invoice = $organization->invoices()
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $invoice->isIssued()) {
                throw ValidationException::withMessages([
                    'invoice' => 'Payments can only be allocated to issued invoices that have not been voided.',
                ]);
            }

            if ((int) $payment->tenant_id !== (int) $invoice->tenant_id) {
                throw ValidationException::withMessages([
                    'tenant' => 'The payment and invoice must belong to the same tenant.',
                ]);
            }

            if ($payment->currency !== $invoice->currency) {
                throw ValidationException::withMessages([
                    'currency' => 'The payment and invoice must use the same currency.',
                ]);
            }

            $availableBalance = $this->balanceCalculator
                ->paymentAvailableBalance($payment);

            if (
                bccomp(
                    $validated['amount'],
                    $availableBalance,
                    2
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The allocation amount exceeds the payment available balance of '
                        . $availableBalance . ' ' . $payment->currency . '.',
                ]);
            }

            $outstandingBalance = $this->balanceCalculator
                ->invoiceOutstandingBalance($invoice);

            if (
                bccomp(
                    $validated['amount'],
                    $outstandingBalance,
                    2
                ) > 0
            ) {
                throw ValidationException::withMessages([
                    'amount' => 'The allocation amount exceeds the invoice outstanding balance of '
                        . $outstandingBalance . ' ' . $invoice->currency . '.',
                ]);
            }

            return $payment->allocations()->create([
                'invoice_id' => $invoice->id,
                'amount' => $validated['amount'],
                'allocated_by' => $actor->id,
            ]);
        }, 5);
    }
}