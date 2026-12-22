<?php

namespace App\Actions\Billing;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Unit;
use App\Models\User;
use App\Services\Billing\BillingScheduleCalculator;
use App\Services\Billing\InvoiceNumberGenerator;
use App\Services\Billing\RentProrationCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GenerateRentInvoice
{
    public function __construct(
        private readonly BillingScheduleCalculator $scheduleCalculator,
        private readonly RentProrationCalculator $prorationCalculator,
        private readonly InvoiceNumberGenerator $invoiceNumberGenerator,
    ) {
    }

    public function handle(
        Organization $organization,
        Lease $lease,
        User $actor,
        CarbonImmutable|string $periodStart,
        bool $manual = true
    ): Invoice {
        $requestedPeriodStart = $periodStart instanceof CarbonImmutable
            ? $periodStart->startOfDay()
            : CarbonImmutable::parse($periodStart)->startOfDay();

        return DB::transaction(function () use (
            $organization,
            $lease,
            $actor,
            $requestedPeriodStart,
            $manual
        ): Invoice {
            $membership = $organization->memberships()
                ->where('user_id', $actor->id)
                ->where('status', OrganizationMembership::STATUS_ACTIVE)
                ->first();

            if (! $membership || ! $membership->canManageLeases()) {
                throw new AuthorizationException(
                    'You are not authorized to generate rent invoices.'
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

            // Resolve and lock the lease through the organization.
            $lease = $organization->leases()
                ->whereKey($lease->id)
                ->lockForUpdate()
                ->firstOrFail();

            $eligibleStatuses = [
                Lease::STATUS_APPROVED,
                Lease::STATUS_ACTIVE,
                Lease::STATUS_EXPIRED,
                Lease::STATUS_TERMINATED,
            ];

            if (! in_array($lease->status, $eligibleStatuses, true)) {
                throw ValidationException::withMessages([
                    'lease' => 'Only approved, active, expired, or terminated leases can generate rent invoices.',
                ]);
            }

            // A terminated lease must have an explicitly recorded
            // actual end date. Never fall back to its contractual end date.
            if (
                $lease->status === Lease::STATUS_TERMINATED
                && $lease->actual_end_date === null
            ) {
                throw ValidationException::withMessages([
                    'lease' => 'A terminated lease must have an actual termination date before rent invoices can be generated.',
                ]);
            }

            // Confirm that the lease's unit belongs to this organization.
            $unitExists = Unit::query()
                ->whereKey($lease->unit_id)
                ->whereHas('property', function ($query) use ($organization) {
                    $query->where(
                        'organization_id',
                        $organization->id
                    );
                })
                ->exists();

            if (! $unitExists) {
                throw ValidationException::withMessages([
                    'lease' => 'The lease unit could not be verified within this organization.',
                ]);
            }

            // Confirm tenant ownership without requiring the tenant to
            // remain active after a valid lease has already been approved.
            $tenant = $organization->tenants()
                ->whereKey($lease->tenant_id)
                ->first();

            if (! $tenant) {
                throw ValidationException::withMessages([
                    'lease' => 'The lease tenant could not be verified within this organization.',
                ]);
            }

            if (! $manual) {
                $latestAutomatedStart = CarbonImmutable::today()
                    ->addDays(7);

                if ($requestedPeriodStart->gt($latestAutomatedStart)) {
                    throw ValidationException::withMessages([
                        'period_start' => 'Automated rent invoices can only be generated within seven days of the billing period start.',
                    ]);
                }
            }

            // Open-ended leases require a calculation-through date.
            // A year beyond the requested start safely includes the target
            // billing period for all supported billing frequencies.
            $throughDate = $lease->end_date === null
                && $lease->actual_end_date === null
                    ? $requestedPeriodStart->addYear()
                    : null;

            $periods = $this->scheduleCalculator->calculate(
                $lease,
                $throughDate
            );

            $period = null;

            foreach ($periods as $candidate) {
                if (
                    $candidate['start_date']->toDateString()
                    === $requestedPeriodStart->toDateString()
                ) {
                    $period = $candidate;
                    break;
                }
            }

            if ($period === null) {
                throw ValidationException::withMessages([
                    'period_start' => 'The requested date is not the start of a valid billing period for this lease.',
                ]);
            }

            $chargeableStart = $period['start_date'];
            $chargeableEnd = $period['end_date'];

            $fullPeriodStart = $period['full_period_start_date'];
            $fullPeriodEnd = $period['full_period_end_date'];

            // An existing invoice must never be silently replaced.
            $existingInvoice = $organization->invoices()
                ->where('lease_id', $lease->id)
                ->whereDate('billing_period_start', $chargeableStart->toDateString())
                ->whereDate('billing_period_end', $chargeableEnd->toDateString())
                ->where('invoice_type', Invoice::TYPE_RENT)
                ->lockForUpdate()
                ->first();

            if ($existingInvoice) {
                if ($existingInvoice->isVoided()) {
                    throw ValidationException::withMessages([
                        'invoice' => 'A voided invoice already exists for this billing period. An audited replacement workflow is required.',
                    ]);
                }

                // Returning an existing draft or issued invoice makes
                // repeated requests idempotent.
                return $existingInvoice->load('items');
            }

            $calculation = $this->prorationCalculator->calculate(
                (string) $lease->rent_amount,
                $fullPeriodStart,
                $fullPeriodEnd,
                $chargeableStart,
                $chargeableEnd
            );

            $amount = $calculation['amount'];

            $calculationMethod = $calculation['is_prorated']
                ? InvoiceItem::CALCULATION_PRORATED
                : InvoiceItem::CALCULATION_FULL_PERIOD;

            // Invoice numbering uses the creation date, not the future
            // billing period date.
            $invoiceNumber = $this->invoiceNumberGenerator->generate(
                $organization,
                now()
            );

            $invoice = $organization->invoices()->make([
                'lease_id' => $lease->id,
                'tenant_id' => $tenant->id,
                'invoice_number' => $invoiceNumber,
                'invoice_type' => Invoice::TYPE_RENT,
                'status' => Invoice::STATUS_DRAFT,
                'currency' => $lease->currency,
                'issue_date' => null,
                'due_date' => $chargeableStart->toDateString(),
                'billing_period_start' => $chargeableStart->toDateString(),
                'billing_period_end' => $chargeableEnd->toDateString(),

                // Preserve tenant details as they existed when
                // this invoice was generated.
                'tenant_name' => $tenant->display_name,
                'tenant_contact_person' => $tenant->contact_person,
                'tenant_email' => $tenant->email,
                'tenant_phone' => $tenant->phone,
                'tenant_address' => $tenant->address,

                'subtotal' => $amount,
                'tax_amount' => '0.00',
                'total' => $amount,
            ]);

            // Audit fields are intentionally assigned explicitly.
            $invoice->created_by = $actor->id;
            $invoice->save();

            $invoice->items()->create([
                'item_type' => InvoiceItem::TYPE_RENT,
                'description' => sprintf(
                    'Rent for %s to %s',
                    $chargeableStart->format('d M Y'),
                    $chargeableEnd->format('d M Y')
                ),
                'quantity' => '1.0000',
                'unit_price' => $lease->rent_amount,
                'amount' => $amount,
                'calculation_method' => $calculationMethod,
                'full_period_rent' => $lease->rent_amount,
                'full_period_days' => $calculation['full_period_days'],
                'chargeable_days' => $calculation['chargeable_days'],
                'chargeable_start_date' => $chargeableStart->toDateString(),
                'chargeable_end_date' => $chargeableEnd->toDateString(),
                'calculated_amount' => $amount,
            ]);

            return $invoice->load('items');
        }, 5);
    }
}