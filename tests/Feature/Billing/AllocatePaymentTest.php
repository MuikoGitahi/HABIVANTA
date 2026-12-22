<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\AllocatePayment;
use App\Actions\Billing\GenerateRentInvoice;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Leases\CreateLease;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\PaymentBalanceCalculator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AllocatePaymentTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Allocation Test Organization',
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
            'name' => 'Allocation Test Property',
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
        string $number = 'PAY-2027-000001',
        ?Tenant $tenant = null
    ): Payment {
        return $scenario['organization']->payments()->create([
            'tenant_id' => ($tenant ?? $scenario['tenant'])->id,
            'payment_number' => $number,
            'amount' => $amount,
            'currency' => $currency,
            'payment_method' => Payment::METHOD_MPESA,
            'payment_date' => '2027-01-01',
            'recorded_by' => $scenario['owner']->id,
        ]);
    }

    private function createDraftInvoice(array $scenario): Invoice
    {
        return app(GenerateRentInvoice::class)->handle(
            $scenario['organization'],
            $scenario['lease'],
            $scenario['owner'],
            '2027-01-01'
        );
    }

    private function createIssuedInvoice(array $scenario): Invoice
    {
        $invoice = $this->createDraftInvoice($scenario);

        return app(IssueInvoice::class)->handle(
            $scenario['organization'],
            $invoice,
            $scenario['owner']
        );
    }

    private function allocate(
        array $scenario,
        Payment $payment,
        Invoice $invoice,
        string $amount,
        ?User $actor = null
    ): PaymentAllocation {
        return app(AllocatePayment::class)->handle(
            $scenario['organization'],
            $payment,
            $invoice,
            ['amount' => $amount],
            $actor ?? $scenario['owner']
        );
    }

    public function test_authorized_user_can_allocate_payment_to_issued_invoice(): void
    {
        $scenario = $this->createScenario('allocate-success');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $scenario,
            $payment,
            $invoice,
            '10000.00'
        );

        $this->assertDatabaseHas('payment_allocations', [
            'id' => $allocation->id,
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount' => '10000.00',
            'allocated_by' => $scenario['owner']->id,
        ]);

        $this->assertSame('10000.00', $allocation->amount);

        $this->assertSame(
            '5000.00',
            app(PaymentBalanceCalculator::class)
                ->paymentAvailableBalance($payment)
        );
    }

    public function test_payment_cannot_be_allocated_beyond_available_balance(): void
    {
        $scenario = $this->createScenario('allocate-exceeds-payment');
        $payment = $this->createPayment($scenario, '10000.00');
        $invoice = $this->createIssuedInvoice($scenario);

        $this->expectException(ValidationException::class);

        $this->allocate($scenario, $payment, $invoice, '12000.00');
    }

    public function test_invoice_cannot_receive_allocations_beyond_outstanding_balance(): void
    {
        $scenario = $this->createScenario('allocate-exceeds-invoice');
        $payment = $this->createPayment($scenario, '20000.00');
        $invoice = $this->createIssuedInvoice($scenario);

        $this->expectException(ValidationException::class);

        $this->allocate($scenario, $payment, $invoice, '16000.00');
    }

    public function test_payment_and_invoice_must_belong_to_same_tenant(): void
    {
        $scenario = $this->createScenario('allocate-tenant-mismatch');

        $otherTenant = $scenario['organization']->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'Jane',
            'last_name' => 'Wanjiku',
            'phone' => '+254722345678',
            'email' => 'jane@example.com',
            'address' => 'Nakuru, Kenya',
            'status' => 'active',
        ]);

        $payment = $this->createPayment(
            $scenario,
            '15000.00',
            'KES',
            'PAY-2027-000001',
            $otherTenant
        );

        $invoice = $this->createIssuedInvoice($scenario);

        $this->expectException(ValidationException::class);

        $this->allocate($scenario, $payment, $invoice, '5000.00');
    }

    public function test_payment_and_invoice_must_use_same_currency(): void
    {
        $scenario = $this->createScenario('allocate-currency-mismatch');
        $payment = $this->createPayment($scenario, '15000.00', 'USD');
        $invoice = $this->createIssuedInvoice($scenario);

        $this->expectException(ValidationException::class);

        $this->allocate($scenario, $payment, $invoice, '5000.00');
    }

    public function test_payment_cannot_be_allocated_to_draft_invoice(): void
    {
        $scenario = $this->createScenario('allocate-draft-invoice');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createDraftInvoice($scenario);

        $this->expectException(ValidationException::class);

        $this->allocate($scenario, $payment, $invoice, '5000.00');
    }

    public function test_payment_cannot_be_allocated_to_voided_invoice(): void
    {
        $scenario = $this->createScenario('allocate-voided-invoice');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $invoice->update(['status' => Invoice::STATUS_VOIDED]);

        $this->expectException(ValidationException::class);

        $this->allocate($scenario, $payment, $invoice, '5000.00');
    }

    public function test_user_without_authorized_membership_cannot_allocate_payment(): void
    {
        $scenario = $this->createScenario('allocate-unauthorized');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->allocate(
            $scenario,
            $payment,
            $invoice,
            '5000.00',
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_allocate_payment(): void
    {
        $scenario = $this->createScenario('allocate-inactive-org');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $scenario['organization']->update(['status' => 'inactive']);

        $this->expectException(AuthorizationException::class);

        $this->allocate($scenario, $payment, $invoice, '5000.00');
    }

    public function test_allocation_amount_must_be_positive_and_valid(): void
    {
        $scenario = $this->createScenario('allocate-invalid-amount');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        foreach (['0', '-100.00', '100.999', 'invalid'] as $amount) {
            try {
                $this->allocate($scenario, $payment, $invoice, $amount);

                $this->fail('An invalid allocation amount was accepted.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_payment_from_another_organization_cannot_be_allocated(): void
    {
        $scenario = $this->createScenario('allocate-cross-org-target');
        $otherScenario = $this->createScenario('allocate-cross-org-source');

        $payment = $this->createPayment($otherScenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $this->expectException(ModelNotFoundException::class);

        $this->allocate($scenario, $payment, $invoice, '5000.00');
    }

    public function test_invoice_from_another_organization_cannot_receive_allocation(): void
    {
        $scenario = $this->createScenario('allocate-cross-org-payment');
        $otherScenario = $this->createScenario('allocate-cross-org-invoice');

        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->allocate($scenario, $payment, $invoice, '5000.00');
    }
}