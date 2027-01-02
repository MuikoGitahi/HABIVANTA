<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\RecordPaymentRefundCorrection;
use App\Actions\Billing\ReversePayment;
use App\Actions\Billing\ReversePaymentRefundCorrection;
use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundCorrection;
use App\Models\PaymentReversal;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentRefundCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Refund Correction Test Organization',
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
            'name' => 'Refund Correction Test Property',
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
        string $amount = '15000.00'
    ): Payment {
        return $scenario['organization']->payments()->create([
            'tenant_id' => $scenario['tenant']->id,
            'payment_number' => 'PAY-2027-000001',
            'amount' => $amount,
            'currency' => 'KES',
            'payment_method' => Payment::METHOD_MPESA,
            'payment_date' => '2027-01-01',
            'recorded_by' => $scenario['owner']->id,
        ]);
    }

    private function createRefund(
        array $scenario,
        string $amount = '5000.00'
    ): PaymentRefund {
        $payment = $this->createPayment($scenario);

        $reversal = app(ReversePayment::class)->handle(
            $scenario['organization'],
            $payment,
            [
                'amount' => $amount,
                'unallocated_amount' => $amount,
                'reason' => 'Refund following an overpayment.',
            ],
            $scenario['owner']
        );

        return app(RecordPaymentRefund::class)->handle(
            $scenario['organization'],
            $reversal,
            [
                'amount' => $amount,
                'refund_method' => 'mpesa',
                'refund_reference' => 'REFUND-001',
                'refunded_at' => '2027-01-02T10:30:00+03:00',
                'notes' => 'Original refund.',
            ],
            $scenario['owner']
        );
    }

    private function recordCorrection(
        array $scenario,
        PaymentRefund $refund,
        array $data,
        ?User $actor = null
    ): PaymentRefundCorrection {
        return app(RecordPaymentRefundCorrection::class)->handle(
            $scenario['organization'],
            $refund,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    private function validCorrectionData(array $overrides = []): array
    {
        return array_merge([
            'amount' => '2000.00',
            'reason' => 'Correction of an incorrectly recorded refund.',
            'corrected_at' => '2027-01-03T10:30:00+03:00',
        ], $overrides);
    }

    public function test_authorized_user_can_record_a_refund_correction(): void
    {
        $scenario = $this->createScenario('refund-correction-valid');
        $refund = $this->createRefund($scenario);

        $correction = $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData()
        );

        $this->assertDatabaseHas('payment_refund_corrections', [
            'id' => $correction->id,
            'organization_id' => $scenario['organization']->id,
            'payment_refund_id' => $refund->id,
            'amount' => '2000.00',
            'reason' => 'Correction of an incorrectly recorded refund.',
            'recorded_by' => $scenario['owner']->id,
        ]);

        $this->assertSame(
            $refund->id,
            $correction->paymentRefund->id
        );

        $this->assertSame(
            $correction->id,
            $refund->corrections()->first()->id
        );
    }

    public function test_refund_correction_timestamp_is_normalized_to_utc(): void
    {
        $scenario = $this->createScenario('refund-correction-utc');
        $refund = $this->createRefund($scenario);

        $correction = $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'corrected_at' => '2027-01-03T10:30:00+03:00',
            ])
        );

        $this->assertSame(
            '2027-01-03 07:30:00',
            $correction->corrected_at->utc()->format('Y-m-d H:i:s')
        );
    }

    public function test_refund_can_be_corrected_in_multiple_installments(): void
    {
        $scenario = $this->createScenario('refund-correction-installments');
        $refund = $this->createRefund($scenario, '5000.00');

        $first = $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'amount' => '2000.00',
            ])
        );

        $second = $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'amount' => '3000.00',
                'reason' => 'Remaining refund correction.',
            ])
        );

        $this->assertDatabaseCount('payment_refund_corrections', 2);

        $this->assertSame(
            '5000.00',
            bcadd(
                (string) $first->amount,
                (string) $second->amount,
                2
            )
        );
    }

    public function test_reversed_correction_restores_correctable_refund_balance(): void
    {
        $scenario = $this->createScenario('refund-correction-reversed-balance');
        $refund = $this->createRefund($scenario, '5000.00');

        $firstCorrection = $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'amount' => '3000.00',
            ])
        );

        $reversal = app(ReversePaymentRefundCorrection::class)->handle(
            $scenario['organization'],
            $firstCorrection,
            [
                'amount' => '1000.00',
                'reason' => 'Partial reversal of the refund correction.',
                'reversed_at' => '2027-01-04T10:30:00+03:00',
            ],
            $scenario['owner']
        );

        $this->assertDatabaseHas('payment_refund_correction_reversals', [
            'id' => $reversal->id,
            'organization_id' => $scenario['organization']->id,
            'payment_refund_correction_id' => $firstCorrection->id,
            'amount' => '1000.00',
            'recorded_by' => $scenario['owner']->id,
        ]);

        $secondCorrection = $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'amount' => '3000.00',
                'reason' => 'Correction using the balance restored by reversal.',
            ])
        );

        $this->assertDatabaseHas('payment_refund_corrections', [
            'id' => $secondCorrection->id,
            'payment_refund_id' => $refund->id,
            'amount' => '3000.00',
        ]);

        $this->assertDatabaseCount('payment_refund_corrections', 2);
        $this->assertDatabaseCount('payment_refund_correction_reversals', 1);
    }

    public function test_cumulative_corrections_cannot_exceed_original_refund(): void
    {
        $scenario = $this->createScenario('refund-correction-exceeds');
        $refund = $this->createRefund($scenario, '5000.00');

        $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'amount' => '3000.00',
            ])
        );

        $this->expectException(ValidationException::class);

        $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'amount' => '2000.01',
                'reason' => 'Excessive correction.',
            ])
        );
    }

    public function test_correction_cannot_exceed_original_refund_amount(): void
    {
        $scenario = $this->createScenario('refund-correction-total');
        $refund = $this->createRefund($scenario, '5000.00');

        $this->expectException(ValidationException::class);

        $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'amount' => '5000.01',
            ])
        );
    }

    public function test_correction_requires_a_valid_positive_amount(): void
    {
        $scenario = $this->createScenario('refund-correction-invalid-amount');
        $refund = $this->createRefund($scenario);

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
                $this->recordCorrection(
                    $scenario,
                    $refund,
                    $this->validCorrectionData([
                        'amount' => $amount,
                    ])
                );

                $this->fail('An invalid correction amount was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_corrections',
                    0
                );
            }
        }
    }

    public function test_correction_requires_a_nonempty_reason(): void
    {
        $scenario = $this->createScenario('refund-correction-invalid-reason');
        $refund = $this->createRefund($scenario);

        foreach (['', '   '] as $reason) {
            try {
                $this->recordCorrection(
                    $scenario,
                    $refund,
                    $this->validCorrectionData([
                        'reason' => $reason,
                    ])
                );

                $this->fail('An empty correction reason was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_corrections',
                    0
                );
            }
        }
    }

    public function test_correction_reason_cannot_exceed_5000_characters(): void
    {
        $scenario = $this->createScenario('refund-correction-long-reason');
        $refund = $this->createRefund($scenario);

        $this->expectException(ValidationException::class);

        $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData([
                'reason' => str_repeat('a', 5001),
            ])
        );
    }

    public function test_correction_requires_timestamp_with_timezone_offset(): void
    {
        $scenario = $this->createScenario('refund-correction-invalid-time');
        $refund = $this->createRefund($scenario);

        $invalidTimestamps = [
            '2027-01-03 10:30:00',
            '2027-01-03T10:30:00',
            'not-a-date',
            '',
        ];

        foreach ($invalidTimestamps as $timestamp) {
            try {
                $this->recordCorrection(
                    $scenario,
                    $refund,
                    $this->validCorrectionData([
                        'corrected_at' => $timestamp,
                    ])
                );

                $this->fail('An invalid correction timestamp was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_corrections',
                    0
                );
            }
        }
    }

    public function test_unauthorized_user_cannot_record_refund_correction(): void
    {
        $scenario = $this->createScenario('refund-correction-unauthorized');
        $refund = $this->createRefund($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData(),
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_record_refund_correction(): void
    {
        $scenario = $this->createScenario('refund-correction-inactive-org');
        $refund = $this->createRefund($scenario);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData()
        );
    }

    public function test_refund_from_another_organization_cannot_be_corrected(): void
    {
        $scenario = $this->createScenario('refund-correction-cross-org-target');
        $otherScenario = $this->createScenario('refund-correction-cross-org-source');

        $refund = $this->createRefund($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->recordCorrection(
            $scenario,
            $refund,
            $this->validCorrectionData()
        );
    }

    public function test_failed_correction_does_not_create_partial_records(): void
    {
        $scenario = $this->createScenario('refund-correction-rollback');
        $refund = $this->createRefund($scenario, '1000.00');

        try {
            $this->recordCorrection(
                $scenario,
                $refund,
                $this->validCorrectionData([
                    'amount' => '2000.00',
                ])
            );

            $this->fail('An excessive correction was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount(
                'payment_refund_corrections',
                0
            );
        }
    }
}
