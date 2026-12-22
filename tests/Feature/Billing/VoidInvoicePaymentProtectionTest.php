<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\AllocatePayment;
use App\Actions\Billing\GenerateRentInvoice;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\ReversePayment;
use App\Actions\Billing\VoidInvoice;
use App\Actions\Leases\CreateLease;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VoidInvoicePaymentProtectionTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug, string $paymentAmount): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Payment Protection Test Organization',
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
            'name' => 'Payment Protection Property',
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

        $invoice = app(GenerateRentInvoice::class)->handle(
            $organization,
            $lease,
            $owner,
            '2027-01-01'
        );

        $invoice = app(IssueInvoice::class)->handle(
            $organization,
            $invoice,
            $owner
        );

        $payment = app(RecordPayment::class)->handle(
            $organization,
            [
                'tenant_id' => $tenant->id,
                'amount' => $paymentAmount,
                'currency' => 'KES',
                'payment_method' => 'mpesa',
                'payment_date' => '2027-01-01',
            ],
            $owner
        );

        return compact(
            'owner',
            'organization',
            'tenant',
            'lease',
            'invoice',
            'payment'
        );
    }

    public function test_invoice_with_partial_payment_allocation_cannot_be_voided(): void
    {
        $scenario = $this->createScenario(
            'void-partial-allocation',
            '5000.00'
        );

        app(AllocatePayment::class)->handle(
            $scenario['organization'],
            $scenario['payment'],
            $scenario['invoice'],
            ['amount' => '5000.00'],
            $scenario['owner']
        );

        try {
            app(VoidInvoice::class)->handle(
                $scenario['organization'],
                $scenario['invoice'],
                $scenario['owner'],
                'Attempt to void an invoice with a payment.'
            );

            $this->fail('An invoice with a payment allocation must not be voided.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }

        $this->assertSame(
            Invoice::STATUS_ISSUED,
            $scenario['invoice']->fresh()->status
        );

        $this->assertDatabaseCount('invoice_voidings', 0);

        $this->assertDatabaseHas('payment_allocations', [
            'payment_id' => $scenario['payment']->id,
            'invoice_id' => $scenario['invoice']->id,
            'amount' => '5000.00',
        ]);
    }

    public function test_fully_allocated_invoice_cannot_be_voided(): void
    {
        $scenario = $this->createScenario(
            'void-full-allocation',
            '15000.00'
        );

        app(AllocatePayment::class)->handle(
            $scenario['organization'],
            $scenario['payment'],
            $scenario['invoice'],
            ['amount' => '15000.00'],
            $scenario['owner']
        );

        try {
            app(VoidInvoice::class)->handle(
                $scenario['organization'],
                $scenario['invoice'],
                $scenario['owner'],
                'Attempt to void a fully paid invoice.'
            );

            $this->fail('A fully allocated invoice must not be voided.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }

        $this->assertSame(
            Invoice::STATUS_ISSUED,
            $scenario['invoice']->fresh()->status
        );

        $this->assertDatabaseCount('invoice_voidings', 0);
    }

    public function test_invoice_cannot_be_voided_after_its_payment_allocation_is_reversed(): void
    {
        $scenario = $this->createScenario(
            'void-reversed-allocation',
            '5000.00'
        );

        $allocation = app(AllocatePayment::class)->handle(
            $scenario['organization'],
            $scenario['payment'],
            $scenario['invoice'],
            ['amount' => '5000.00'],
            $scenario['owner']
        );

        app(ReversePayment::class)->handle(
            $scenario['organization'],
            $scenario['payment'],
            [
                'amount' => '5000.00',
                'unallocated_amount' => '0.00',
                'reason' => 'Refund of the allocated payment.',
                'allocation_reversals' => [
                    [
                        'payment_allocation_id' => $allocation->id,
                        'amount' => '5000.00',
                    ],
                ],
            ],
            $scenario['owner']
        );

        // The allocation remains in the database as permanent
        // financial history, even though its net allocated amount
        // is now zero.
        $this->assertDatabaseHas('payment_allocations', [
            'id' => $allocation->id,
            'payment_id' => $scenario['payment']->id,
            'invoice_id' => $scenario['invoice']->id,
            'amount' => '5000.00',
        ]);

        $this->assertDatabaseHas('payment_allocation_reversals', [
            'payment_allocation_id' => $allocation->id,
            'amount' => '5000.00',
        ]);

        try {
            app(VoidInvoice::class)->handle(
                $scenario['organization'],
                $scenario['invoice'],
                $scenario['owner'],
                'Attempt to void an invoice after its payment was reversed.'
            );

            $this->fail(
                'An invoice with historical payment allocations must not be voided.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }

        $this->assertSame(
            Invoice::STATUS_ISSUED,
            $scenario['invoice']->fresh()->status
        );

        $this->assertDatabaseCount('invoice_voidings', 0);

        $this->assertDatabaseCount('payment_reversals', 1);
        $this->assertDatabaseCount('payment_allocation_reversals', 1);
    }
}
