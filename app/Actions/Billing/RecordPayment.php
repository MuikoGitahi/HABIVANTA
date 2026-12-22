<?php

namespace App\Actions\Billing;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\PaymentNumberGenerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecordPayment
{
    public function __construct(
        private readonly PaymentNumberGenerator $paymentNumberGenerator
    ) {
    }

    public function handle(
        Organization $organization,
        array $data,
        User $actor
    ): Payment {
        return DB::transaction(function () use (
            $organization,
            $data,
            $actor
        ): Payment {
            // Only active owners, administrators, and managers
            // may record payments.
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to record payments.'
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

            // Normalize user-supplied strings before validation.
            foreach ([
                'amount',
                'currency',
                'payment_method',
                'transaction_reference',
                'payer_name',
                'payment_date',
                'notes',
            ] as $field) {
                if (isset($data[$field]) && is_string($data[$field])) {
                    $data[$field] = trim($data[$field]);
                }
            }

            foreach ([
                'transaction_reference',
                'payer_name',
                'notes',
            ] as $field) {
                if (isset($data[$field]) && $data[$field] === '') {
                    $data[$field] = null;
                }
            }

            // Normalize only strings. Invalid types are left untouched
            // so Laravel validation can reject them safely.
            $currency = $data['currency'] ?? 'KES';

            if (is_string($currency)) {
                $currency = strtoupper($currency);
            }

            $data['currency'] = $currency;

            $paymentMethod = $data['payment_method'] ?? '';

            if (is_string($paymentMethod)) {
                $paymentMethod = strtolower($paymentMethod);
            }

            $data['payment_method'] = $paymentMethod;

            $validated = Validator::make($data, [
                'tenant_id' => [
                    'required',
                    'integer',
                    'min:1',
                ],
                'amount' => [
                    'required',
                    'string',
                    'regex:/\A\d+(?:\.\d{1,2})?\z/',
                ],
                'currency' => [
                    'required',
                    'string',
                    'regex:/\A[A-Z]{3}\z/',
                ],
                'payment_method' => [
                    'required',
                    'string',
                    'in:' . implode(',', Payment::METHODS),
                ],
                'transaction_reference' => [
                    'nullable',
                    'string',
                    'max:100',
                ],
                'payer_name' => [
                    'nullable',
                    'string',
                    'max:255',
                ],
                'payment_date' => [
                    'required',
                    'date',
                ],
                'notes' => [
                    'nullable',
                    'string',
                ],
            ])->validate();

            // BCMath avoids floating-point monetary comparisons.
            if (bccomp($validated['amount'], '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'The payment amount must be greater than zero.',
                ]);
            }

            // Scope and lock the tenant to this organization.
            // Inactive tenants cannot receive new payments.
            $tenant = $organization->tenants()
                ->whereKey($validated['tenant_id'])
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (! $tenant) {
                throw ValidationException::withMessages([
                    'tenant_id' => 'The selected tenant is unavailable or inactive.',
                ]);
            }

            // Generate the number inside this transaction so a failed
            // payment insertion also rolls back the sequence increment.
            $paymentNumber = $this->paymentNumberGenerator->generate(
                $organization,
                $validated['payment_date']
            );

            return $organization->payments()->create([
                'tenant_id' => $tenant->id,
                'payment_number' => $paymentNumber,
                'amount' => $validated['amount'],
                'currency' => $validated['currency'],
                'payment_method' => $validated['payment_method'],
                'transaction_reference' => $validated['transaction_reference'] ?? null,
                'payer_name' => $validated['payer_name'] ?? null,
                'payment_date' => $validated['payment_date'],
                'notes' => $validated['notes'] ?? null,
                'recorded_by' => $actor->id,
            ]);
        }, 5);
    }
}
