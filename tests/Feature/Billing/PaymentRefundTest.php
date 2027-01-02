<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\ReversePayment;
use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentReversal;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentRefundTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Refund Test Organization',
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
            'name' => 'Refund Test Property',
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

    private function createReversal(
        array $scenario,
        Payment $payment,
        string $amount = '5000.00'
    ): PaymentReversal {
        return app(ReversePayment::class)->handle(
            $scenario['organization'],
            $payment,
            [
                'amount' => $amount,
                'unallocated_amount' => $amount,
                'reason' => 'Refund following an overpayment.',
            ],
            $scenario['owner']
        );
    }

    private function recordRefund(
        array $scenario,
        PaymentReversal $reversal,
        array $data,
        ?User $actor = null
    ): PaymentRefund {
        return app(RecordPaymentRefund::class)->handle(
            $scenario['organization'],
            $reversal,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    private function validRefundData(array $overrides = []): array
    {
        return array_merge([
            'amount' => '2000.00',
            'refund_method' => 'mpesa',
            'refund_reference' => 'REFUND-001',
            'refunded_at' => '2027-01-02T10:30:00+03:00',
            'notes' => 'Refund sent to tenant.',
        ], $overrides);
    }

    public function test_authorized_user_can_record_a_payment_refund(): void
    {
        $scenario = $this->createScenario('refund-valid');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $refund = $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData()
        );

        $this->assertDatabaseHas('payment_refunds', [
            'id' => $refund->id,
            'organization_id' => $scenario['organization']->id,
            'payment_reversal_id' => $reversal->id,
            'amount' => '2000.00',
            'refund_method' => 'mpesa',
            'refund_reference' => 'REFUND-001',
            'notes' => 'Refund sent to tenant.',
            'recorded_by' => $scenario['owner']->id,
        ]);

        $this->assertSame(
            $reversal->id,
            $refund->paymentReversal->id
        );

        $this->assertSame(
            $refund->id,
            $reversal->refunds()->first()->id
        );
    }

    public function test_refund_timestamp_is_normalized_to_utc(): void
    {
        $scenario = $this->createScenario('refund-utc');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $refund = $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData([
                'refunded_at' => '2027-01-02T10:30:00+03:00',
            ])
        );

        $this->assertSame(
            '2027-01-02 07:30:00',
            $refund->refunded_at->utc()->format('Y-m-d H:i:s')
        );
    }

    public function test_payment_reversal_can_be_refunded_in_multiple_installments(): void
    {
        $scenario = $this->createScenario('refund-installments');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $firstRefund = $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData([
                'amount' => '2000.00',
                'refund_reference' => 'REFUND-001',
            ])
        );

        $secondRefund = $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData([
                'amount' => '3000.00',
                'refund_reference' => 'REFUND-002',
            ])
        );

        $this->assertDatabaseCount('payment_refunds', 2);

        $this->assertSame(
            '5000.00',
            bcadd(
                (string) $firstRefund->amount,
                (string) $secondRefund->amount,
                2
            )
        );
    }

    public function test_refund_cannot_exceed_remaining_reversal_amount(): void
    {
        $scenario = $this->createScenario('refund-exceeds-balance');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData([
                'amount' => '3000.00',
            ])
        );

        $this->expectException(ValidationException::class);

        $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData([
                'amount' => '2500.00',
                'refund_reference' => 'REFUND-002',
            ])
        );
    }

    public function test_refund_cannot_exceed_the_full_reversal_amount(): void
    {
        $scenario = $this->createScenario('refund-exceeds-total');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $this->expectException(ValidationException::class);

        $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData([
                'amount' => '5000.01',
            ])
        );
    }

    public function test_refund_requires_a_valid_positive_amount(): void
    {
        $scenario = $this->createScenario('refund-invalid-amount');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $invalidAmounts = [
            '0',
            '0.00',
            '-100.00',
            '100.999',
            'invalid',
            '1e3',
        ];

        foreach ($invalidAmounts as $amount) {
            try {
                $this->recordRefund(
                    $scenario,
                    $reversal,
                    $this->validRefundData([
                        'amount' => $amount,
                        'refund_reference' => null,
                    ])
                );

                $this->fail('An invalid refund amount was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_refunds', 0);
            }
        }
    }

    public function test_refund_requires_a_valid_method(): void
    {
        $scenario = $this->createScenario('refund-invalid-method');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $invalidMethods = [
            '',
            '   ',
            str_repeat('a', 31),
        ];

        foreach ($invalidMethods as $method) {
            try {
                $this->recordRefund(
                    $scenario,
                    $reversal,
                    $this->validRefundData([
                        'refund_method' => $method,
                    ])
                );

                $this->fail('An invalid refund method was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_refunds', 0);
            }
        }
    }

    public function test_refund_requires_a_timestamp_with_timezone_offset(): void
    {
        $scenario = $this->createScenario('refund-invalid-time');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $invalidTimestamps = [
            '2027-01-02 10:30:00',
            '2027-01-02T10:30:00',
            'not-a-date',
            '',
        ];

        foreach ($invalidTimestamps as $timestamp) {
            try {
                $this->recordRefund(
                    $scenario,
                    $reversal,
                    $this->validRefundData([
                        'refunded_at' => $timestamp,
                    ])
                );

                $this->fail('A timestamp without a valid timezone was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_refunds', 0);
            }
        }
    }

    public function test_duplicate_refund_reference_is_rejected_within_same_method_and_organization(): void
    {
        $scenario = $this->createScenario('refund-duplicate-reference');

        $firstPayment = $this->createPayment(
            $scenario,
            '5000.00',
            'PAY-2027-000001'
        );

        $secondPayment = $this->createPayment(
            $scenario,
            '5000.00',
            'PAY-2027-000002'
        );

        $firstReversal = $this->createReversal(
            $scenario,
            $firstPayment,
            '2000.00'
        );

        $secondReversal = $this->createReversal(
            $scenario,
            $secondPayment,
            '2000.00'
        );

        $this->recordRefund(
            $scenario,
            $firstReversal,
            $this->validRefundData([
                'amount' => '1000.00',
                'refund_reference' => 'DUPLICATE-001',
            ])
        );

        $this->expectException(ValidationException::class);

        $this->recordRefund(
            $scenario,
            $secondReversal,
            $this->validRefundData([
                'amount' => '1000.00',
                'refund_reference' => 'DUPLICATE-001',
            ])
        );
    }

    public function test_same_reference_can_be_used_with_a_different_refund_method(): void
    {
        $scenario = $this->createScenario('refund-different-method');
        $firstPayment = $this->createPayment(
            $scenario,
            '5000.00',
            'PAY-2027-000001'
        );

        $secondPayment = $this->createPayment(
            $scenario,
            '5000.00',
            'PAY-2027-000002'
        );

        $firstReversal = $this->createReversal(
            $scenario,
            $firstPayment,
            '2000.00'
        );

        $secondReversal = $this->createReversal(
            $scenario,
            $secondPayment,
            '2000.00'
        );

        $this->recordRefund(
            $scenario,
            $firstReversal,
            $this->validRefundData([
                'amount' => '1000.00',
                'refund_method' => 'mpesa',
                'refund_reference' => 'SHARED-REFERENCE',
            ])
        );

        $this->recordRefund(
            $scenario,
            $secondReversal,
            $this->validRefundData([
                'amount' => '1000.00',
                'refund_method' => 'bank',
                'refund_reference' => 'SHARED-REFERENCE',
            ])
        );

        $this->assertDatabaseCount('payment_refunds', 2);
    }

    public function test_null_refund_references_can_be_reused(): void
    {
        $scenario = $this->createScenario('refund-null-reference');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData([
                'amount' => '1000.00',
                'refund_reference' => null,
            ])
        );

        $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData([
                'amount' => '1000.00',
                'refund_reference' => null,
            ])
        );

        $this->assertDatabaseCount('payment_refunds', 2);
    }

    public function test_unauthorized_user_cannot_record_payment_refund(): void
    {
        $scenario = $this->createScenario('refund-unauthorized');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData(),
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_record_payment_refund(): void
    {
        $scenario = $this->createScenario('refund-inactive-org');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '5000.00'
        );

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData()
        );
    }

    public function test_reversal_from_another_organization_cannot_be_refunded(): void
    {
        $scenario = $this->createScenario('refund-cross-org-target');
        $otherScenario = $this->createScenario('refund-cross-org-source');

        $payment = $this->createPayment($otherScenario);
        $reversal = $this->createReversal(
            $otherScenario,
            $payment,
            '5000.00'
        );

        $this->expectException(ModelNotFoundException::class);

        $this->recordRefund(
            $scenario,
            $reversal,
            $this->validRefundData()
        );
    }

    public function test_failed_refund_does_not_create_partial_records(): void
    {
        $scenario = $this->createScenario('refund-rollback');
        $payment = $this->createPayment($scenario);
        $reversal = $this->createReversal(
            $scenario,
            $payment,
            '1000.00'
        );

        try {
            $this->recordRefund(
                $scenario,
                $reversal,
                $this->validRefundData([
                    'amount' => '2000.00',
                ])
            );

            $this->fail('An excessive refund was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_refunds', 0);
        }
    }
}
