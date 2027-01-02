<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\FinalizePaymentRefundRecoveryReconciliation;
use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\RecordPaymentRefundCorrection;
use App\Actions\Billing\RecordPaymentRefundRecovery;
use App\Actions\Billing\RecordPaymentRefundRecoveryCorrection;
use App\Actions\Billing\RecordPaymentRefundRecoveryReconciliation;
use App\Actions\Billing\RecordPaymentRefundReconciliationReview;
use App\Actions\Billing\ReversePayment;
use App\Actions\Billing\ReversePaymentRefundRecoveryCorrection;
use App\Actions\Billing\SubmitPaymentRefundReconciliationForReview;
use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecovery;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\PaymentRefundReconciliationReview;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentRefundRecoveryCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Recovery Correction Test Organization',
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
            'name' => 'Recovery Correction Test Property',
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

    private function createRecovery(
        array $scenario,
        string $refundAmount = '5000.00',
        string $refundCorrectionAmount = '5000.00',
        string $recoveryAmount = '4000.00'
    ): PaymentRefundRecovery {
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

        $refundCorrection = app(RecordPaymentRefundCorrection::class)->handle(
            $scenario['organization'],
            $refund,
            [
                'amount' => $refundCorrectionAmount,
                'reason' => 'Correction of an incorrectly recorded refund.',
                'corrected_at' => '2027-01-03T10:30:00+03:00',
            ],
            $scenario['owner']
        );

        return app(RecordPaymentRefundRecovery::class)->handle(
            $scenario['organization'],
            $refundCorrection,
            [
                'amount' => $recoveryAmount,
                'recovery_method' => 'mpesa',
                'recovery_reference' => 'RECOVERY-001',
                'recovered_at' => '2027-01-05T10:30:00+03:00',
                'notes' => 'Original recovery.',
            ],
            $scenario['owner']
        );
    }

    private function correct(
        array $scenario,
        PaymentRefundRecovery $recovery,
        array $data,
        ?User $actor = null
    ) {
        return app(RecordPaymentRefundRecoveryCorrection::class)->handle(
            $scenario['organization'],
            $recovery,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    private function validCorrectionData(array $overrides = []): array
    {
        return array_merge([
            'amount' => '1000.00',
            'reason' => 'Correction of an incorrectly recorded recovery.',
            'corrected_at' => '2027-01-06T10:30:00+03:00',
        ], $overrides);
    }

    private function finalizeReconciliation(
        array $scenario,
        PaymentRefundRecovery $recovery,
        string $amount = '1000.00',
        string $reference = 'RECON-001'
    ): PaymentRefundRecoveryReconciliation {
        $reconciliation = app(
            RecordPaymentRefundRecoveryReconciliation::class
        )->handle(
            $scenario['organization'],
            $recovery,
            [
                'amount' => $amount,
                'reconciliation_method' => PaymentRefundRecoveryReconciliation::METHOD_MPESA_STATEMENT,
                'reference' => $reference,
                'evidence_notes' => 'Verified against the relevant M-Pesa statement.',
            ],
            $scenario['owner']
        );

        app(SubmitPaymentRefundReconciliationForReview::class)->handle(
            $scenario['organization'],
            $reconciliation,
            $scenario['owner']
        );

        app(RecordPaymentRefundReconciliationReview::class)->handle(
            $scenario['organization'],
            $reconciliation,
            [
                'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
                'review_notes' => 'Evidence and reconciliation amount verified.',
            ],
            $scenario['owner']
        );

        return app(
            FinalizePaymentRefundRecoveryReconciliation::class
        )->handle(
            $scenario['organization'],
            $reconciliation,
            $scenario['owner']
        );
    }

    public function test_authorized_user_can_record_a_recovery_correction(): void
    {
        $scenario = $this->createScenario('recovery-correction-valid');
        $recovery = $this->createRecovery($scenario);

        $correction = $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData()
        );

        $this->assertDatabaseHas('payment_refund_recovery_corrections', [
            'id' => $correction->id,
            'organization_id' => $scenario['organization']->id,
            'payment_refund_recovery_id' => $recovery->id,
            'amount' => '1000.00',
            'reason' => 'Correction of an incorrectly recorded recovery.',
            'recorded_by' => $scenario['owner']->id,
        ]);

        $this->assertSame(
            $recovery->id,
            $correction->paymentRefundRecovery->id
        );

        $this->assertSame(
            $correction->id,
            $recovery->corrections()->first()->id
        );
    }

    public function test_recovery_correction_timestamp_is_normalized_to_utc(): void
    {
        $scenario = $this->createScenario('recovery-correction-utc');
        $recovery = $this->createRecovery($scenario);

        $correction = $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData()
        );

        $this->assertSame(
            '2027-01-06 07:30:00',
            $correction->corrected_at->utc()->format('Y-m-d H:i:s')
        );
    }

    public function test_recovery_can_be_corrected_in_multiple_installments(): void
    {
        $scenario = $this->createScenario('recovery-correction-installments');
        $recovery = $this->createRecovery($scenario);

        $first = $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '1500.00',
            ])
        );

        $second = $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '2500.00',
            ])
        );

        $this->assertDatabaseCount(
            'payment_refund_recovery_corrections',
            2
        );

        $this->assertSame(
            '4000.00',
            bcadd(
                (string) $first->amount,
                (string) $second->amount,
                2
            )
        );
    }

    public function test_cumulative_corrections_cannot_exceed_original_recovery(): void
    {
        $scenario = $this->createScenario('recovery-correction-exceeds');
        $recovery = $this->createRecovery($scenario);

        $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '3000.00',
            ])
        );

        $this->expectException(ValidationException::class);

        $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '1000.01',
            ])
        );
    }

    public function test_single_correction_cannot_exceed_original_recovery(): void
    {
        $scenario = $this->createScenario('recovery-correction-total');
        $recovery = $this->createRecovery($scenario);

        $this->expectException(ValidationException::class);

        $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '4000.01',
            ])
        );
    }

    public function test_recovery_correction_does_not_modify_original_recovery(): void
    {
        $scenario = $this->createScenario('recovery-correction-history');
        $recovery = $this->createRecovery($scenario);

        $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '1000.00',
            ])
        );

        $this->assertDatabaseHas('payment_refund_recoveries', [
            'id' => $recovery->id,
            'amount' => '4000.00',
        ]);
    }

    public function test_recovery_correction_requires_a_valid_positive_amount(): void
    {
        $scenario = $this->createScenario('recovery-correction-invalid-amount');
        $recovery = $this->createRecovery($scenario);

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
                $this->correct(
                    $scenario,
                    $recovery,
                    $this->validCorrectionData([
                        'amount' => $amount,
                    ])
                );

                $this->fail('An invalid recovery correction amount was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_recovery_corrections',
                    0
                );
            }
        }
    }

    public function test_recovery_correction_requires_a_nonempty_reason(): void
    {
        $scenario = $this->createScenario('recovery-correction-empty-reason');
        $recovery = $this->createRecovery($scenario);

        foreach (['', '   '] as $reason) {
            try {
                $this->correct(
                    $scenario,
                    $recovery,
                    $this->validCorrectionData([
                        'reason' => $reason,
                    ])
                );

                $this->fail('An empty correction reason was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_recovery_corrections',
                    0
                );
            }
        }
    }

    public function test_recovery_correction_reason_cannot_exceed_5000_characters(): void
    {
        $scenario = $this->createScenario('recovery-correction-long-reason');
        $recovery = $this->createRecovery($scenario);

        $this->expectException(ValidationException::class);

        $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'reason' => str_repeat('a', 5001),
            ])
        );
    }

    public function test_recovery_correction_requires_timestamp_with_timezone_offset(): void
    {
        $scenario = $this->createScenario('recovery-correction-invalid-time');
        $recovery = $this->createRecovery($scenario);

        $invalidTimestamps = [
            '2027-01-06 10:30:00',
            '2027-01-06T10:30:00',
            'not-a-date',
            '',
        ];

        foreach ($invalidTimestamps as $timestamp) {
            try {
                $this->correct(
                    $scenario,
                    $recovery,
                    $this->validCorrectionData([
                        'corrected_at' => $timestamp,
                    ])
                );

                $this->fail('An invalid correction timestamp was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_recovery_corrections',
                    0
                );
            }
        }
    }

    public function test_unauthorized_user_cannot_record_recovery_correction(): void
    {
        $scenario = $this->createScenario('recovery-correction-unauthorized');
        $recovery = $this->createRecovery($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData(),
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_record_recovery_correction(): void
    {
        $scenario = $this->createScenario('recovery-correction-inactive-org');
        $recovery = $this->createRecovery($scenario);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData()
        );
    }

    public function test_recovery_from_another_organization_cannot_be_corrected(): void
    {
        $scenario = $this->createScenario('recovery-correction-cross-org-target');
        $otherScenario = $this->createScenario('recovery-correction-cross-org-source');

        $recovery = $this->createRecovery($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData()
        );
    }

    public function test_failed_recovery_correction_does_not_create_partial_records(): void
    {
        $scenario = $this->createScenario('recovery-correction-rollback');
        $recovery = $this->createRecovery($scenario);

        try {
            $this->correct(
                $scenario,
                $recovery,
                $this->validCorrectionData([
                    'amount' => '4000.01',
                ])
            );

            $this->fail('An excessive recovery correction was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount(
                'payment_refund_recovery_corrections',
                0
            );
        }
    }

    public function test_recovery_correction_cannot_reduce_recovery_below_finalized_reconciliations(): void
    {
        $scenario = $this->createScenario(
            'recovery-correction-protects-reconciled'
        );

        $recovery = $this->createRecovery($scenario);

        $this->finalizeReconciliation(
            $scenario,
            $recovery,
            '3000.00'
        );

        try {
            $this->correct(
                $scenario,
                $recovery,
                $this->validCorrectionData([
                    'amount' => '1000.01',
                ])
            );

            $this->fail(
                'A correction that would reduce the recovery below its finalized reconciliations was accepted.'
            );
        } catch (ValidationException) {
            $this->assertDatabaseCount(
                'payment_refund_recovery_corrections',
                0
            );
        }
    }

    public function test_recovery_correction_can_use_only_the_unreconciled_balance(): void
    {
        $scenario = $this->createScenario(
            'recovery-correction-unreconciled-balance'
        );

        $recovery = $this->createRecovery($scenario);

        $this->finalizeReconciliation(
            $scenario,
            $recovery,
            '3000.00'
        );

        $correction = $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '1000.00',
            ])
        );

        $this->assertDatabaseHas('payment_refund_recovery_corrections', [
            'id' => $correction->id,
            'payment_refund_recovery_id' => $recovery->id,
            'amount' => '1000.00',
        ]);
    }

    public function test_reversing_a_recovery_correction_restores_correctable_balance_without_reducing_finalized_reconciliations(): void
    {
        $scenario = $this->createScenario(
            'recovery-correction-reversal-restores-balance'
        );

        $recovery = $this->createRecovery($scenario);

        $originalCorrection = $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '500.00',
            ])
        );

        $this->finalizeReconciliation(
            $scenario,
            $recovery,
            '3000.00'
        );

        $correctionReversal = app(
            ReversePaymentRefundRecoveryCorrection::class
        )->handle(
            $scenario['organization'],
            $originalCorrection,
            [
                'amount' => '500.00',
                'reason' => 'Reverse the incorrectly recorded recovery correction.',
                'reversed_at' => '2027-01-07T10:30:00+03:00',
            ],
            $scenario['owner']
        );

        $this->assertDatabaseHas(
            'payment_refund_recovery_correction_reversals',
            [
                'id' => $correctionReversal->id,
                'payment_refund_recovery_correction_id' => $originalCorrection->id,
                'amount' => '500.00',
            ]
        );

        $restoredCorrection = $this->correct(
            $scenario,
            $recovery,
            $this->validCorrectionData([
                'amount' => '1000.00',
            ])
        );

        $this->assertDatabaseHas('payment_refund_recovery_corrections', [
            'id' => $restoredCorrection->id,
            'payment_refund_recovery_id' => $recovery->id,
            'amount' => '1000.00',
        ]);

        $this->assertDatabaseCount(
            'payment_refund_recovery_reconciliations',
            1
        );

        $this->assertDatabaseHas(
            'payment_refund_recovery_reconciliations',
            [
                'payment_refund_recovery_id' => $recovery->id,
                'amount' => '3000.00',
                'status' => PaymentRefundRecoveryReconciliation::STATUS_RECONCILED,
            ]
        );
    }
}
