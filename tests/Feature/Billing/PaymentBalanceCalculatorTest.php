<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\GenerateRentInvoice;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Leases\CreateLease;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentAllocationReversal;
use App\Models\PaymentReversal;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\PaymentBalanceCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentBalanceCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Balance Test Organization',
            'slug' => $slug,
            'created_by' => $owner->id,
            'status' => 'active',
        ]);

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $owner->id,
            'role' => OrganizationMembership::ROLE_OWNER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $tenant = $organization->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'email' => 'john@example.com',
            'address' => 'Nakuru, Kenya',
            'status' => 'active',
        ]);

        $property = $organization->properties()->create([
            'name' => 'Balance Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);

        $unit = $property->units()->create([
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'market_rent' => 15000,
            'deposit_required' => 15000,
            'status' => 'available',
        ]);

        $lease = app(CreateLease::class)->handle(
            $organization,
            [
                'tenant_id' => $tenant->id,
                'unit_id' => $unit->id,
                'lease_type' => Lease::TYPE_RESIDENTIAL,
                'lease_term' => Lease::TERM_FIXED,
                'start_date' => '2027-01-01',
                'end_date' => '2027-12-31',
                'rent_amount' => 15000,
                'currency' => 'KES',
                'billing_frequency' => Lease::BILLING_MONTHLY,
                'rent_due_day' => 1,
                'due_at_month_end' => false,
                'deposit_required' => 15000,
            ]
        );

        $lease->status = Lease::STATUS_APPROVED;
        $lease->save();

        return compact('owner', 'organization', 'tenant', 'lease');
    }

    private function createPayment(
        array $scenario,
        string $amount = '15000.00',
        string $currency = 'KES',
        string $number = 'PAY-2027-000001'
    ): Payment {
        return $scenario['organization']->payments()->create([
            'tenant_id' => $scenario['tenant']->id,
            'payment_number' => $number,
            'amount' => $amount,
            'currency' => $currency,
            'payment_method' => Payment::METHOD_MPESA,
            'payment_date' => '2027-01-01',
            'recorded_by' => $scenario['owner']->id,
        ]);
    }

    private function createIssuedInvoice(array $scenario): Invoice
    {
        $invoice = app(GenerateRentInvoice::class)->handle(
            $scenario['organization'],
            $scenario['lease'],
            $scenario['owner'],
            '2027-01-01'
        );

        return app(IssueInvoice::class)->handle(
            $scenario['organization'],
            $invoice,
            $scenario['owner']
        );
    }

    private function allocate(
        Payment $payment,
        Invoice $invoice,
        User $actor,
        string $amount
    ): PaymentAllocation {
        return $payment->allocations()->create([
            'organization_id' => $payment->organization_id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'allocated_by' => $actor->id,
        ]);
    }

    private function reversePayment(
        Payment $payment,
        User $actor,
        string $amount,
        string $unallocatedAmount,
        string $reason = 'Test payment reversal'
    ): PaymentReversal {
        return $payment->reversals()->create([
            'organization_id' => $payment->organization_id,
            'amount' => $amount,
            'unallocated_amount' => $unallocatedAmount,
            'reason' => $reason,
            'reversed_by' => $actor->id,
            'reversed_at' => now(),
        ]);
    }

    private function reverseAllocation(
        PaymentReversal $reversal,
        PaymentAllocation $allocation,
        string $amount
    ): PaymentAllocationReversal {
        return $reversal->allocationReversals()->create([
            'organization_id' => $reversal->organization_id,
            'payment_allocation_id' => $allocation->id,
            'amount' => $amount,
        ]);
    }

    public function test_payment_without_allocations_has_full_available_balance(): void
    {
        $scenario = $this->createScenario('balance-unallocated');
        $payment = $this->createPayment($scenario);

        $balance = app(PaymentBalanceCalculator::class)
            ->paymentAvailableBalance($payment);

        $this->assertSame('15000.00', $balance);
    }

    public function test_partially_allocated_payment_has_remaining_available_balance(): void
    {
        $scenario = $this->createScenario('balance-partial-allocation');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $this->allocate(
            $payment,
            $invoice,
            $scenario['owner'],
            '10000.00'
        );

        $balance = app(PaymentBalanceCalculator::class)
            ->paymentAvailableBalance($payment);

        $this->assertSame('5000.00', $balance);
    }

    public function test_allocation_reversal_releases_amount_back_to_available_balance(): void
    {
        $scenario = $this->createScenario('balance-allocation-reversal');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $payment,
            $invoice,
            $scenario['owner'],
            '10000.00'
        );

        $reversal = $this->reversePayment(
            $payment,
            $scenario['owner'],
            '2000.00',
            '0.00'
        );

        $this->reverseAllocation(
            $reversal,
            $allocation,
            '2000.00'
        );

        $balance = app(PaymentBalanceCalculator::class)
            ->paymentAvailableBalance($payment);

        $this->assertSame('5000.00', $balance);
    }

    public function test_reversal_of_unallocated_amount_reduces_available_balance(): void
    {
        $scenario = $this->createScenario('balance-unallocated-reversal');
        $payment = $this->createPayment($scenario);

        $this->reversePayment(
            $payment,
            $scenario['owner'],
            '2000.00',
            '2000.00'
        );

        $balance = app(PaymentBalanceCalculator::class)
            ->paymentAvailableBalance($payment);

        $this->assertSame('13000.00', $balance);
    }

    public function test_allocated_refund_releases_invoice_balance_without_inflating_credit(): void
    {
        $scenario = $this->createScenario('balance-allocated-refund');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $payment,
            $invoice,
            $scenario['owner'],
            '10000.00'
        );

        $reversal = $this->reversePayment(
            $payment,
            $scenario['owner'],
            '2000.00',
            '0.00'
        );

        $this->reverseAllocation(
            $reversal,
            $allocation,
            '2000.00'
        );

        $calculator = app(PaymentBalanceCalculator::class);

        $this->assertSame(
            '5000.00',
            $calculator->paymentAvailableBalance($payment)
        );

        $this->assertSame(
            '7000.00',
            $calculator->invoiceOutstandingBalance($invoice)
        );
    }

    public function test_partially_paid_invoice_has_correct_outstanding_balance(): void
    {
        $scenario = $this->createScenario('balance-invoice-partial');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $this->allocate(
            $payment,
            $invoice,
            $scenario['owner'],
            '6000.00'
        );

        $balance = app(PaymentBalanceCalculator::class)
            ->invoiceOutstandingBalance($invoice);

        $this->assertSame('9000.00', $balance);
    }

    public function test_fully_paid_invoice_has_zero_outstanding_balance(): void
    {
        $scenario = $this->createScenario('balance-invoice-paid');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $this->allocate(
            $payment,
            $invoice,
            $scenario['owner'],
            '15000.00'
        );

        $balance = app(PaymentBalanceCalculator::class)
            ->invoiceOutstandingBalance($invoice);

        $this->assertSame('0.00', $balance);
    }

    public function test_draft_and_voided_invoices_have_zero_collectible_balance(): void
    {
        $scenario = $this->createScenario('balance-invoice-status');

        $draftInvoice = app(GenerateRentInvoice::class)->handle(
            $scenario['organization'],
            $scenario['lease'],
            $scenario['owner'],
            '2027-01-01'
        );

        $voidedInvoice = $this->createIssuedInvoice($scenario);

        $voidedInvoice->update([
            'status' => Invoice::STATUS_VOIDED,
        ]);

        $calculator = app(PaymentBalanceCalculator::class);

        $this->assertSame(
            '0.00',
            $calculator->invoiceOutstandingBalance($draftInvoice)
        );

        $this->assertSame(
            '0.00',
            $calculator->invoiceOutstandingBalance($voidedInvoice)
        );
    }

    public function test_tenant_credit_sums_available_balances_across_payments(): void
    {
        $scenario = $this->createScenario('balance-tenant-credit');

        $firstPayment = $this->createPayment(
            $scenario,
            '15000.00',
            'KES',
            'PAY-2027-000001'
        );

        $secondPayment = $this->createPayment(
            $scenario,
            '5000.00',
            'KES',
            'PAY-2027-000002'
        );

        $invoice = $this->createIssuedInvoice($scenario);

        $this->allocate(
            $firstPayment,
            $invoice,
            $scenario['owner'],
            '10000.00'
        );

        $credit = app(PaymentBalanceCalculator::class)
            ->tenantCredit($scenario['tenant']);

        $this->assertSame([
            'KES' => '10000.00',
        ], $credit);
    }

    public function test_tenant_credit_is_grouped_by_currency(): void
    {
        $scenario = $this->createScenario('balance-multi-currency');

        $this->createPayment(
            $scenario,
            '15000.00',
            'KES',
            'PAY-2027-000001'
        );

        $this->createPayment(
            $scenario,
            '100.00',
            'USD',
            'PAY-2027-000002'
        );

        $credit = app(PaymentBalanceCalculator::class)
            ->tenantCredit($scenario['tenant']);

        $this->assertSame([
            'KES' => '15000.00',
            'USD' => '100.00',
        ], $credit);
    }
}