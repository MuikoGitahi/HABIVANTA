<?php

namespace App\Actions\Billing;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IssueInvoice
{
    public function handle(
        Organization $organization,
        Invoice $invoice,
        User $actor
    ): Invoice {
        return DB::transaction(function () use (
            $organization,
            $invoice,
            $actor
        ): Invoice {
            // Only active owners, administrators, and managers
            // may issue invoices.
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to issue invoices.'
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

            // Scope the invoice to the organization and lock it
            // to prevent concurrent issuance.
            $invoice = $organization->invoices()
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $invoice->isDraft()) {
                throw ValidationException::withMessages([
                    'invoice' => 'Only draft invoices can be issued. This invoice has already been issued or voided.',
                ]);
            }

            // Verify the invoice's lease belongs to this organization.
            $lease = $organization->leases()
                ->whereKey($invoice->lease_id)
                ->first();

            if (! $lease) {
                throw ValidationException::withMessages([
                    'lease' => 'The invoice lease could not be verified within this organization.',
                ]);
            }

            // The invoice tenant must belong to the organization
            // and must match the tenant recorded on the lease.
            $tenantExists = $organization->tenants()
                ->whereKey($invoice->tenant_id)
                ->exists();

            if (
                ! $tenantExists
                || (int) $invoice->tenant_id !== (int) $lease->tenant_id
            ) {
                throw ValidationException::withMessages([
                    'tenant' => 'The invoice tenant could not be verified against the lease and organization.',
                ]);
            }

            // Validate invoice identity and essential dates.
            if (
                ! is_string($invoice->invoice_number)
                || trim($invoice->invoice_number) === ''
            ) {
                throw ValidationException::withMessages([
                    'invoice_number' => 'An invoice number is required before issuance.',
                ]);
            }

            $duplicateNumberExists = $organization->invoices()
                ->where('invoice_number', $invoice->invoice_number)
                ->whereKeyNot($invoice->id)
                ->exists();

            if ($duplicateNumberExists) {
                throw ValidationException::withMessages([
                    'invoice_number' => 'This invoice number is already in use within the organization.',
                ]);
            }

            if (
                ! is_string($invoice->currency)
                || ! preg_match('/^[A-Z]{3}$/D', $invoice->currency)
            ) {
                throw ValidationException::withMessages([
                    'currency' => 'The invoice currency must be a valid three-letter uppercase currency code.',
                ]);
            }

            if ($invoice->due_date === null) {
                throw ValidationException::withMessages([
                    'due_date' => 'An invoice due date is required.',
                ]);
            }

            if (
                $invoice->billing_period_start === null
                || $invoice->billing_period_end === null
                || $invoice->billing_period_end->lt(
                    $invoice->billing_period_start
                )
            ) {
                throw ValidationException::withMessages([
                    'billing_period' => 'The invoice billing period must have valid dates, and its end date cannot precede its start date.',
                ]);
            }

            // Lock the line items and validate their financial amounts.
            $items = $invoice->items()
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'An invoice must contain at least one line item before it can be issued.',
                ]);
            }

            $calculatedSubtotal = '0.00';

            foreach ($items as $item) {
                $itemAmount = (string) $item->amount;

                if (
                    ! is_numeric($itemAmount)
                    || bccomp($itemAmount, '0', 2) < 0
                ) {
                    throw ValidationException::withMessages([
                        'items' => 'Every invoice line item must have a valid non-negative amount.',
                    ]);
                }

                $calculatedSubtotal = bcadd(
                    $calculatedSubtotal,
                    $itemAmount,
                    2
                );
            }

            // Validate stored invoice totals. Line-item amount is
            // authoritative; quantity multiplied by unit price is not
            // appropriate for prorated rent.
            if (
                ! is_numeric((string) $invoice->subtotal)
                || bccomp((string) $invoice->subtotal, '0', 2) < 0
                || bccomp(
                    (string) $invoice->subtotal,
                    $calculatedSubtotal,
                    2
                ) !== 0
            ) {
                throw ValidationException::withMessages([
                    'subtotal' => 'The invoice subtotal does not match the sum of its line item amounts.',
                ]);
            }

            if (
                ! is_numeric((string) $invoice->tax_amount)
                || bccomp((string) $invoice->tax_amount, '0', 2) < 0
            ) {
                throw ValidationException::withMessages([
                    'tax_amount' => 'The invoice tax amount must be a valid non-negative amount.',
                ]);
            }

            if (
                ! is_numeric((string) $invoice->total)
                || bccomp(
                    (string) $invoice->total,
                    bcadd(
                        (string) $invoice->subtotal,
                        (string) $invoice->tax_amount,
                        2
                    ),
                    2
                ) !== 0
            ) {
                throw ValidationException::withMessages([
                    'total' => 'The invoice total must equal its subtotal plus tax.',
                ]);
            }

            // Record issuance explicitly. These audit fields are not
            // mass-assigned through the model's fillable attributes.
            $issuedAt = CarbonImmutable::now();

            $invoice->issue_date = $issuedAt->toDateString();
            $invoice->issued_by = $actor->id;
            $invoice->issued_at = $issuedAt;
            $invoice->status = Invoice::STATUS_ISSUED;

            $invoice->save();

            return $invoice->load('items');
        }, 5);
    }
}