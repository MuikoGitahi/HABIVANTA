<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPaymentRefundRecoveryCorrection;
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
use App\Models\PaymentRefundCorrection;
use App\Models\PaymentRefundRecovery;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentRefundRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Refund Recovery Test Organization',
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
            'name' => 'Refund Recovery Test Property',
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

    private function createCorrection(
        array $scenario,
        string $refundAmount = '5000.00',
        string $correctionAmount = '5000.00'
    ): PaymentRefundCorrection {
        $payment = $scenario['organization']->payments()->create([
            'tenant_id' => $scenario['tenant']->id,
            'payment_number' => 'PAY-2027-000001',
            'amount' => '15000.00',
            'currency' => 'KES',
            'payment_method' => Payment::METHOD_MPESA,
            'payment_date' => '2027-01-01',
            'recorded_by' => $scenario['owner']->id,
        ]);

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

    private function recover(
        array $scenario,
        PaymentRefundCorrection $correction,
        array $data,
        ?User $actor = null
    ): PaymentRefundRecovery {
        return app(RecordPaymentRefundRecovery::class)->handle(
            $scenario['organization'],
            $correction,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    private function validRecoveryData(array $overrides = []): array
    {
        return array_merge([
            'amount' => '2000.00',
            'recovery_method' => 'mpesa',
            'recovery_reference' => 'RECOVERY-001',
            'recovered_at' => '2027-01-05T10:30:00+03:00',
            'notes' => 'Recovery received.',
        ], $overrides);
    }

    public function test_authorized_user_can_record_a_refund_recovery(): void
    {
        $scenario = $this->createScenario('refund-recovery-valid');
        $correction = $this->createCorrection($scenario);

        $recovery = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData()
        );

        $this->assertDatabaseHas('payment_refund_recoveries', [
            'id' => $recovery->id,
            'organization_id' => $scenario['organization']->id,
            'payment_refund_correction_id' => $correction->id,
            'amount' => '2000.00',
            'recovery_method' => 'mpesa',
            'recovery_reference' => 'RECOVERY-001',
            'notes' => 'Recovery received.',
            'recorded_by' => $scenario['owner']->id,
        ]);

        $this->assertSame(
            $correction->id,
            $recovery->paymentRefundCorrection->id
        );

        $this->assertSame(
            $recovery->id,
            $correction->recoveries()->first()->id
        );
    }

    public function test_recovery_timestamp_is_normalized_to_utc(): void
    {
        $scenario = $this->createScenario('refund-recovery-utc');
        $correction = $this->createCorrection($scenario);

        $recovery = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData()
        );

        $this->assertSame(
            '2027-01-05 07:30:00',
            $recovery->recovered_at->utc()->format('Y-m-d H:i:s')
        );
    }

    public function test_correction_can_be_recovered_in_multiple_installments(): void
    {
        $scenario = $this->createScenario('refund-recovery-installments');
        $correction = $this->createCorrection($scenario);

        $first = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '2000.00',
                'recovery_reference' => 'RECOVERY-001',
            ])
        );

        $second = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '3000.00',
                'recovery_reference' => 'RECOVERY-002',
            ])
        );

        $this->assertDatabaseCount('payment_refund_recoveries', 2);

        $this->assertSame(
            '5000.00',
            bcadd(
                (string) $first->amount,
                (string) $second->amount,
                2
            )
        );
    }

    public function test_cumulative_recoveries_cannot_exceed_effective_correction(): void
    {
        $scenario = $this->createScenario('refund-recovery-exceeds');
        $correction = $this->createCorrection($scenario);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '3000.00',
            ])
        );

        $this->expectException(ValidationException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '2000.01',
                'recovery_reference' => 'RECOVERY-002',
            ])
        );
    }

    public function test_single_recovery_cannot_exceed_correction_amount(): void
    {
        $scenario = $this->createScenario('refund-recovery-total');
        $correction = $this->createCorrection($scenario);

        $this->expectException(ValidationException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '5000.01',
            ])
        );
    }

    public function test_recovery_is_limited_by_previous_correction_reversals(): void
    {
        $scenario = $this->createScenario('refund-recovery-after-reversal');
        $correction = $this->createCorrection($scenario);

        app(ReversePaymentRefundCorrection::class)->handle(
            $scenario['organization'],
            $correction,
            [
                'amount' => '2000.00',
                'reason' => 'Reduce the effective correction.',
                'reversed_at' => '2027-01-04T10:30:00+03:00',
            ],
            $scenario['owner']
        );

        $recovery = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '3000.00',
            ])
        );

        $this->assertSame('3000.00', $recovery->amount);
    }

    public function test_recovery_cannot_exceed_correction_after_previous_reversals(): void
    {
        $scenario = $this->createScenario('refund-recovery-exceeds-after-reversal');
        $correction = $this->createCorrection($scenario);

        app(ReversePaymentRefundCorrection::class)->handle(
            $scenario['organization'],
            $correction,
            [
                'amount' => '2000.00',
                'reason' => 'Reduce the effective correction.',
                'reversed_at' => '2027-01-04T10:30:00+03:00',
            ],
            $scenario['owner']
        );

        $this->expectException(ValidationException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '3000.01',
            ])
        );
    }

    public function test_recovery_requires_a_valid_positive_amount(): void
    {
        $scenario = $this->createScenario('refund-recovery-invalid-amount');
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
                $this->recover(
                    $scenario,
                    $correction,
                    $this->validRecoveryData([
                        'amount' => $amount,
                    ])
                );

                $this->fail('An invalid recovery amount was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_refund_recoveries', 0);
            }
        }
    }

    public function test_recovery_requires_a_nonempty_method(): void
    {
        $scenario = $this->createScenario('refund-recovery-invalid-method');
        $correction = $this->createCorrection($scenario);

        foreach (['', '   '] as $method) {
            try {
                $this->recover(
                    $scenario,
                    $correction,
                    $this->validRecoveryData([
                        'recovery_method' => $method,
                    ])
                );

                $this->fail('An empty recovery method was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_refund_recoveries', 0);
            }
        }
    }

    public function test_recovery_method_cannot_exceed_30_characters(): void
    {
        $scenario = $this->createScenario('refund-recovery-long-method');
        $correction = $this->createCorrection($scenario);

        $this->expectException(ValidationException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'recovery_method' => str_repeat('a', 31),
            ])
        );
    }

    public function test_recovery_reference_cannot_exceed_100_characters(): void
    {
        $scenario = $this->createScenario('refund-recovery-long-reference');
        $correction = $this->createCorrection($scenario);

        $this->expectException(ValidationException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'recovery_reference' => str_repeat('a', 101),
            ])
        );
    }

    public function test_duplicate_recovery_reference_is_rejected_for_same_organization_and_method(): void
    {
        $scenario = $this->createScenario('refund-recovery-duplicate-reference');
        $correction = $this->createCorrection($scenario);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '1000.00',
            ])
        );

        $this->expectException(ValidationException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '1000.00',
            ])
        );
    }

    public function test_same_recovery_reference_is_allowed_for_different_methods(): void
    {
        $scenario = $this->createScenario('refund-recovery-different-method');
        $correction = $this->createCorrection($scenario);

        $first = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '1000.00',
                'recovery_method' => 'mpesa',
            ])
        );

        $second = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '1000.00',
                'recovery_method' => 'bank_transfer',
            ])
        );

        $this->assertSame(
            $first->recovery_reference,
            $second->recovery_reference
        );
    }

    public function test_null_recovery_references_can_be_reused(): void
    {
        $scenario = $this->createScenario('refund-recovery-null-reference');
        $correction = $this->createCorrection($scenario);

        $first = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '1000.00',
                'recovery_reference' => null,
            ])
        );

        $second = $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData([
                'amount' => '1000.00',
                'recovery_reference' => null,
            ])
        );

        $this->assertNull($first->recovery_reference);
        $this->assertNull($second->recovery_reference);
    }

    public function test_recovery_requires_timestamp_with_timezone_offset(): void
    {
        $scenario = $this->createScenario('refund-recovery-invalid-time');
        $correction = $this->createCorrection($scenario);

        $invalidTimestamps = [
            '2027-01-05 10:30:00',
            '2027-01-05T10:30:00',
            'not-a-date',
            '',
        ];

        foreach ($invalidTimestamps as $timestamp) {
            try {
                $this->recover(
                    $scenario,
                    $correction,
                    $this->validRecoveryData([
                        'recovered_at' => $timestamp,
                    ])
                );

                $this->fail('An invalid recovery timestamp was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('payment_refund_recoveries', 0);
            }
        }
    }

    public function test_unauthorized_user_cannot_record_recovery(): void
    {
        $scenario = $this->createScenario('refund-recovery-unauthorized');
        $correction = $this->createCorrection($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData(),
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_record_recovery(): void
    {
        $scenario = $this->createScenario('refund-recovery-inactive-org');
        $correction = $this->createCorrection($scenario);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData()
        );
    }

    public function test_correction_from_another_organization_cannot_be_recovered(): void
    {
        $scenario = $this->createScenario('refund-recovery-cross-org-target');
        $otherScenario = $this->createScenario('refund-recovery-cross-org-source');

        $correction = $this->createCorrection($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->recover(
            $scenario,
            $correction,
            $this->validRecoveryData()
        );
    }

    public function test_failed_recovery_does_not_create_partial_records(): void
    {
        $scenario = $this->createScenario('refund-recovery-rollback');
        $correction = $this->createCorrection($scenario, '1000.00', '1000.00');

        try {
            $this->recover(
                $scenario,
                $correction,
                $this->validRecoveryData([
                    'amount' => '1000.01',
                ])
            );

            $this->fail('An excessive recovery was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('payment_refund_recoveries', 0);
        }
    }
    public function test_recovery_correction_restores_available_recoverable_balance(): void
{
    $scenario = $this->createScenario('refund-recovery-after-recovery-correction');
    $correction = $this->createCorrection($scenario);

    $firstRecovery = $this->recover(
        $scenario,
        $correction,
        $this->validRecoveryData([
            'amount' => '2000.00',
            'recovery_reference' => 'RECOVERY-001',
        ])
    );

    app(RecordPaymentRefundRecoveryCorrection::class)->handle(
        $scenario['organization'],
        $firstRecovery,
        [
            'amount' => '500.00',
            'reason' => 'Correct an over-recorded recovery.',
            'corrected_at' => '2027-01-06T10:30:00+03:00',
        ],
        $scenario['owner']
    );

    $secondRecovery = $this->recover(
        $scenario,
        $correction,
        $this->validRecoveryData([
            'amount' => '3500.00',
            'recovery_reference' => 'RECOVERY-002',
        ])
    );

    $this->assertSame('2000.00', $firstRecovery->amount);
    $this->assertSame('3500.00', $secondRecovery->amount);

    $this->assertDatabaseCount('payment_refund_recoveries', 2);
    $this->assertDatabaseCount('payment_refund_recovery_corrections', 1);

    $this->assertSame(
        '5000.00',
        bcadd(
            bcsub(
                (string) $firstRecovery->amount,
                '500.00',
                2
            ),
            (string) $secondRecovery->amount,
            2
        )
    );
}
}
