<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\AllocatePayment;
use App\Actions\Billing\GenerateRentInvoice;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\ReversePayment;
use App\Actions\Leases\CreateLease;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentReversal;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\PaymentBalanceCalculator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReversePaymentTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Reversal Test Organization',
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
            'name' => 'Reversal Test Property',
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
        string $number = 'PAY-2027-000001'
    ): Payment {
        return $scenario['organization']->payments()->create([
            'tenant_id' => $scenario['tenant']->id,
            'payment_number' => $number,
            'amount' => $amount,
            'currency' => 'KES',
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
        array $scenario,
        Payment $payment,
        Invoice $invoice,
        string $amount
    ): PaymentAllocation {
        return app(AllocatePayment::class)->handle(
            $scenario['organization'],
            $payment,
            $invoice,
            ['amount' => $amount],
            $scenario['owner']
        );
    }

    private function reverse(
        array $scenario,
        Payment $payment,
        array $data,
        ?User $actor = null
    ): PaymentReversal {
        return app(ReversePayment::class)->handle(
            $scenario['organization'],
            $payment,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    public function test_authorized_user_can_reverse_unallocated_payment_funds(): void
    {
        $scenario = $this->createScenario('reverse-unallocated');
        $payment = $this->createPayment($scenario);

        $reversal = $this->reverse($scenario, $payment, [
            'amount' => '3000.00',
            'unallocated_amount' => '3000.00',
            'reason' => 'Refund following an overpayment.',
            'refund_reference' => 'MPESA-REF-123',
        ]);

        $this->assertDatabaseHas('payment_reversals', [
            'id' => $reversal->id,
            'payment_id' => $payment->id,
            'amount' => '3000.00',
            'unallocated_amount' => '3000.00',
            'reason' => 'Refund following an overpayment.',
            'refund_reference' => 'MPESA-REF-123',
            'reversed_by' => $scenario['owner']->id,
        ]);

        $this->assertSame(
            '12000.00',
            app(PaymentBalanceCalculator::class)
                ->paymentAvailableBalance($payment)
        );
    }

    public function test_user_can_reverse_allocated_and_unallocated_funds_together(): void
    {
        $scenario = $this->createScenario('reverse-mixed-funds');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $scenario,
            $payment,
            $invoice,
            '8000.00'
        );

        $reversal = $this->reverse($scenario, $payment, [
            'amount' => '3000.00',
            'unallocated_amount' => '2000.00',
            'reason' => 'Partial refund.',
            'allocation_reversals' => [
                [
                    'payment_allocation_id' => $allocation->id,
                    'amount' => '1000.00',
                ],
            ],
        ]);

        $this->assertDatabaseHas('payment_allocation_reversals', [
            'payment_reversal_id' => $reversal->id,
            'payment_allocation_id' => $allocation->id,
            'amount' => '1000.00',
        ]);

        $calculator = app(PaymentBalanceCalculator::class);

        $this->assertSame(
            '5000.00',
            $calculator->paymentAvailableBalance($payment)
        );

        $this->assertSame(
            '8000.00',
            $calculator->invoiceOutstandingBalance($invoice)
        );
    }

    public function test_user_can_reverse_a_fully_allocated_payment(): void
    {
        $scenario = $this->createScenario('reverse-fully-allocated');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $scenario,
            $payment,
            $invoice,
            '15000.00'
        );

        $this->reverse($scenario, $payment, [
            'amount' => '5000.00',
            'unallocated_amount' => '0.00',
            'reason' => 'Partial refund of allocated funds.',
            'allocation_reversals' => [
                [
                    'payment_allocation_id' => $allocation->id,
                    'amount' => '5000.00',
                ],
            ],
        ]);

        $calculator = app(PaymentBalanceCalculator::class);

        $this->assertSame(
            '0.00',
            $calculator->paymentAvailableBalance($payment)
        );

        $this->assertSame(
            '5000.00',
            $calculator->invoiceOutstandingBalance($invoice)
        );
    }

    public function test_payment_can_be_reversed_in_multiple_installments(): void
    {
        $scenario = $this->createScenario('reverse-multiple');
        $payment = $this->createPayment($scenario);

        $this->reverse($scenario, $payment, [
            'amount' => '3000.00',
            'unallocated_amount' => '3000.00',
            'reason' => 'First refund.',
        ]);

        $this->reverse($scenario, $payment, [
            'amount' => '2000.00',
            'unallocated_amount' => '2000.00',
            'reason' => 'Second refund.',
        ]);

        $this->assertSame(
            '10000.00',
            app(PaymentBalanceCalculator::class)
                ->paymentAvailableBalance($payment)
        );

        $this->assertDatabaseCount('payment_reversals', 2);
    }

    public function test_reversal_cannot_exceed_remaining_unreversed_payment_amount(): void
    {
        $scenario = $this->createScenario('reverse-exceeds-payment');
        $payment = $this->createPayment($scenario, '5000.00');

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '6000.00',
            'unallocated_amount' => '6000.00',
            'reason' => 'Excessive refund.',
        ]);
    }

    public function test_unallocated_reversal_cannot_exceed_available_unallocated_funds(): void
    {
        $scenario = $this->createScenario('reverse-exceeds-unallocated');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $this->allocate($scenario, $payment, $invoice, '10000.00');

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '6000.00',
            'unallocated_amount' => '6000.00',
            'reason' => 'Excessive unallocated refund.',
        ]);
    }

    public function test_allocation_reversal_cannot_exceed_remaining_allocation(): void
    {
        $scenario = $this->createScenario('reverse-exceeds-allocation');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $scenario,
            $payment,
            $invoice,
            '5000.00'
        );

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '6000.00',
            'unallocated_amount' => '0.00',
            'reason' => 'Excessive allocation refund.',
            'allocation_reversals' => [
                [
                    'payment_allocation_id' => $allocation->id,
                    'amount' => '6000.00',
                ],
            ],
        ]);
    }

    public function test_reversal_amount_must_reconcile_with_its_components(): void
    {
        $scenario = $this->createScenario('reverse-reconciliation');
        $payment = $this->createPayment($scenario);

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '3000.00',
            'unallocated_amount' => '2000.00',
            'reason' => 'Incorrectly reconciled refund.',
        ]);
    }

    public function test_allocation_must_belong_to_the_payment_being_reversed(): void
    {
        $scenario = $this->createScenario('reverse-wrong-allocation');
        $payment = $this->createPayment($scenario);
        $otherPayment = $this->createPayment(
            $scenario,
            '5000.00',
            'PAY-2027-000002'
        );

        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $scenario,
            $otherPayment,
            $invoice,
            '5000.00'
        );

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '1000.00',
            'unallocated_amount' => '0.00',
            'reason' => 'Invalid allocation.',
            'allocation_reversals' => [
                [
                    'payment_allocation_id' => $allocation->id,
                    'amount' => '1000.00',
                ],
            ],
        ]);
    }

    public function test_allocation_reversal_cannot_target_a_voided_invoice(): void
    {
        $scenario = $this->createScenario('reverse-voided-invoice');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $scenario,
            $payment,
            $invoice,
            '5000.00'
        );

        $invoice->update([
            'status' => Invoice::STATUS_VOIDED,
        ]);

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '1000.00',
            'unallocated_amount' => '0.00',
            'reason' => 'Invalid invoice state.',
            'allocation_reversals' => [
                [
                    'payment_allocation_id' => $allocation->id,
                    'amount' => '1000.00',
                ],
            ],
        ]);
    }

    public function test_user_without_authorized_membership_cannot_reverse_payment(): void
    {
        $scenario = $this->createScenario('reverse-unauthorized');
        $payment = $this->createPayment($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '1000.00',
            'unallocated_amount' => '1000.00',
            'reason' => 'Unauthorized refund.',
        ], $unauthorizedUser);
    }

    public function test_inactive_organization_cannot_reverse_payment(): void
    {
        $scenario = $this->createScenario('reverse-inactive-org');
        $payment = $this->createPayment($scenario);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '1000.00',
            'unallocated_amount' => '1000.00',
            'reason' => 'Inactive organization refund.',
        ]);
    }

    public function test_payment_from_another_organization_cannot_be_reversed(): void
    {
        $scenario = $this->createScenario('reverse-cross-org-target');
        $otherScenario = $this->createScenario('reverse-cross-org-source');

        $payment = $this->createPayment($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '1000.00',
            'unallocated_amount' => '1000.00',
            'reason' => 'Cross-organization refund.',
        ]);
    }

    public function test_reversal_requires_a_valid_positive_amount_and_reason(): void
    {
        $scenario = $this->createScenario('reverse-invalid-data');
        $payment = $this->createPayment($scenario);

        $invalidCases = [
            [
                'amount' => '0',
                'unallocated_amount' => '0',
                'reason' => 'Invalid amount.',
            ],
            [
                'amount' => '-100.00',
                'unallocated_amount' => '0',
                'reason' => 'Invalid amount.',
            ],
            [
                'amount' => '100.999',
                'unallocated_amount' => '0',
                'reason' => 'Invalid amount.',
            ],
            [
                'amount' => 'invalid',
                'unallocated_amount' => '0',
                'reason' => 'Invalid amount.',
            ],
            [
                'amount' => '100.00',
                'unallocated_amount' => '100.00',
                'reason' => '   ',
            ],
            [
                'amount' => '100.00',
                'unallocated_amount' => '-1.00',
                'reason' => 'Invalid unallocated amount.',
            ],
        ];

        foreach ($invalidCases as $data) {
            try {
                $this->reverse($scenario, $payment, $data);

                $this->fail('Invalid reversal data was accepted.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_duplicate_allocation_ids_are_rejected(): void
    {
        $scenario = $this->createScenario('reverse-duplicate-allocation');
        $payment = $this->createPayment($scenario);
        $invoice = $this->createIssuedInvoice($scenario);

        $allocation = $this->allocate(
            $scenario,
            $payment,
            $invoice,
            '5000.00'
        );

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $payment, [
            'amount' => '2000.00',
            'unallocated_amount' => '0.00',
            'reason' => 'Duplicate allocation.',
            'allocation_reversals' => [
                [
                    'payment_allocation_id' => $allocation->id,
                    'amount' => '1000.00',
                ],
                [
                    'payment_allocation_id' => $allocation->id,
                    'amount' => '1000.00',
                ],
            ],
        ]);
    }

    public function test_failed_reversal_does_not_create_partial_records(): void
    {
        $scenario = $this->createScenario('reverse-rollback');
        $payment = $this->createPayment($scenario);

        try {
            $this->reverse($scenario, $payment, [
                'amount' => '3000.00',
                'unallocated_amount' => '2000.00',
                'reason' => 'Incorrect reconciliation.',
            ]);

            $this->fail('An unreconciled reversal was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_reversals', 0);
            $this->assertDatabaseCount(
                'payment_allocation_reversals',
                0
            );
        }
    }
}
