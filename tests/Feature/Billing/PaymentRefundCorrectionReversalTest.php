<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\RecordPaymentRefundCorrection;
use App\Actions\Billing\RecordPaymentRefundRecovery;
use App\Actions\Billing\ReversePayment;
use App\Actions\Billing\ReversePaymentRefundCorrection;
use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundCorrection;
use App\Models\PaymentRefundCorrectionReversal;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentRefundCorrectionReversalTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Refund Correction Reversal Test Organization',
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
            'name' => 'Refund Correction Reversal Test Property',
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

    private function createCorrection(
        array $scenario,
        string $refundAmount = '5000.00',
        string $correctionAmount = '5000.00'
    ): PaymentRefundCorrection {
        $payment = $this->createPayment($scenario);

        $reversal = app(ReversePayment::class)->handle(
            $scenario['organization'],
            $payment,
            [
                'amount' => $refundAmount,
                'unallocated_amount' => $refundAmount,
                'reason' => 'Refund following an overpayment.',
            ],
            $scenario['owner']
        );

        $refund = app(RecordPaymentRefund::class)->handle(
            $scenario['organization'],
            $reversal,
            [
                'amount' => $refundAmount,
                'refund_method' => 'mpesa',
                'refund_reference' => 'REFUND-001',
                'refunded_at' => '2027-01-02T10:30:00+03:00',
                'notes' => 'Original refund.',
            ],
            $scenario['owner']
        );

        return app(RecordPaymentRefundCorrection::class)->handle(
            $scenario['organization'],
            $refund,
            [
                'amount' => $correctionAmount,
                'reason' => 'Correction of an incorrectly recorded refund.',
                'corrected_at' => '2027-01-03T10:30:00+03:00',
            ],
            $scenario['owner']
        );
    }

    private function reverseCorrection(
        array $scenario,
        PaymentRefundCorrection $correction,
        array $data,
        ?User $actor = null
    ): PaymentRefundCorrectionReversal {
        return app(ReversePaymentRefundCorrection::class)->handle(
            $scenario['organization'],
            $correction,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    private function validReversalData(array $overrides = []): array
    {
        return array_merge([
            'amount' => '2000.00',
            'reason' => 'Reversal of an incorrectly recorded correction.',
            'reversed_at' => '2027-01-04T10:30:00+03:00',
        ], $overrides);
    }

    public function test_authorized_user_can_reverse_a_refund_correction(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-valid');
        $correction = $this->createCorrection($scenario);

        $reversal = $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData()
        );

        $this->assertDatabaseHas('payment_refund_correction_reversals', [
            'id' => $reversal->id,
            'organization_id' => $scenario['organization']->id,
            'payment_refund_correction_id' => $correction->id,
            'amount' => '2000.00',
            'reason' => 'Reversal of an incorrectly recorded correction.',
            'recorded_by' => $scenario['owner']->id,
        ]);

        $this->assertSame(
            $correction->id,
            $reversal->paymentRefundCorrection->id
        );

        $this->assertSame(
            $reversal->id,
            $correction->reversals()->first()->id
        );
    }

    public function test_correction_reversal_timestamp_is_normalized_to_utc(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-utc');
        $correction = $this->createCorrection($scenario);

        $reversal = $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData([
                'reversed_at' => '2027-01-04T10:30:00+03:00',
            ])
        );

        $this->assertSame(
            '2027-01-04 07:30:00',
            $reversal->reversed_at->utc()->format('Y-m-d H:i:s')
        );
    }

    public function test_correction_can_be_reversed_in_multiple_installments(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-installments');
        $correction = $this->createCorrection($scenario);

        $first = $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData([
                'amount' => '2000.00',
            ])
        );

        $second = $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData([
                'amount' => '3000.00',
                'reason' => 'Reversal of the remaining correction balance.',
            ])
        );

        $this->assertDatabaseCount(
            'payment_refund_correction_reversals',
            2
        );

        $this->assertSame(
            '5000.00',
            bcadd(
                (string) $first->amount,
                (string) $second->amount,
                2
            )
        );
    }

    public function test_cumulative_reversals_cannot_exceed_original_correction(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-exceeds');
        $correction = $this->createCorrection($scenario);

        $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData([
                'amount' => '3000.00',
            ])
        );

        $this->expectException(ValidationException::class);

        $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData([
                'amount' => '2000.01',
                'reason' => 'Excessive correction reversal.',
            ])
        );
    }

    public function test_single_reversal_cannot_exceed_original_correction(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-total');
        $correction = $this->createCorrection($scenario);

        $this->expectException(ValidationException::class);

        $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData([
                'amount' => '5000.01',
            ])
        );
    }

    public function test_reversal_requires_a_valid_positive_amount(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-invalid-amount');
        $correction = $this->createCorrection($scenario);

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
                $this->reverseCorrection(
                    $scenario,
                    $correction,
                    $this->validReversalData([
                        'amount' => $amount,
                    ])
                );

                $this->fail('An invalid correction reversal amount was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_correction_reversals',
                    0
                );
            }
        }
    }

    public function test_reversal_requires_a_nonempty_reason(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-invalid-reason');
        $correction = $this->createCorrection($scenario);

        foreach (['', '   '] as $reason) {
            try {
                $this->reverseCorrection(
                    $scenario,
                    $correction,
                    $this->validReversalData([
                        'reason' => $reason,
                    ])
                );

                $this->fail('An empty correction reversal reason was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_correction_reversals',
                    0
                );
            }
        }
    }

    public function test_reversal_reason_cannot_exceed_5000_characters(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-long-reason');
        $correction = $this->createCorrection($scenario);

        $this->expectException(ValidationException::class);

        $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData([
                'reason' => str_repeat('a', 5001),
            ])
        );
    }

    public function test_reversal_requires_timestamp_with_timezone_offset(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-invalid-time');
        $correction = $this->createCorrection($scenario);

        $invalidTimestamps = [
            '2027-01-04 10:30:00',
            '2027-01-04T10:30:00',
            'not-a-date',
            '',
        ];

        foreach ($invalidTimestamps as $timestamp) {
            try {
                $this->reverseCorrection(
                    $scenario,
                    $correction,
                    $this->validReversalData([
                        'reversed_at' => $timestamp,
                    ])
                );

                $this->fail('An invalid correction reversal timestamp was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_correction_reversals',
                    0
                );
            }
        }
    }

    public function test_unauthorized_user_cannot_reverse_refund_correction(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-unauthorized');
        $correction = $this->createCorrection($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData(),
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_reverse_refund_correction(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-inactive-org');
        $correction = $this->createCorrection($scenario);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData()
        );
    }

    public function test_correction_from_another_organization_cannot_be_reversed(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-cross-org-target');
        $otherScenario = $this->createScenario('refund-correction-reversal-cross-org-source');

        $correction = $this->createCorrection($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->reverseCorrection(
            $scenario,
            $correction,
            $this->validReversalData()
        );
    }

    public function test_failed_reversal_does_not_create_partial_records(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-rollback');
        $correction = $this->createCorrection($scenario, '1000.00', '1000.00');

        try {
            $this->reverseCorrection(
                $scenario,
                $correction,
                $this->validReversalData([
                    'amount' => '1000.01',
                ])
            );

            $this->fail('An excessive correction reversal was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount(
                'payment_refund_correction_reversals',
                0
            );
        }
    }

    public function test_correction_cannot_be_reversed_below_effective_recoveries(): void
    {
        $scenario = $this->createScenario('refund-correction-reversal-below-recoveries');
        $correction = $this->createCorrection($scenario);

        app(RecordPaymentRefundRecovery::class)->handle(
            $scenario['organization'],
            $correction,
            [
                'amount' => '4000.00',
                'recovery_method' => 'mpesa',
                'recovery_reference' => 'RECOVERY-001',
                'recovered_at' => '2027-01-05T10:30:00+03:00',
                'notes' => 'Recovery received.',
            ],
            $scenario['owner']
        );

        try {
            $this->reverseCorrection(
                $scenario,
                $correction,
                $this->validReversalData([
                    'amount' => '2000.00',
                ])
            );

            $this->fail(
                'A correction reversal that would invalidate existing recoveries was accepted.'
            );
        } catch (ValidationException) {
            $this->assertDatabaseCount(
                'payment_refund_correction_reversals',
                0
            );
        }

        $this->assertDatabaseCount('payment_refund_recoveries', 1);
    }
}
