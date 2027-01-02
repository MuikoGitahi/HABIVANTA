<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\RecordPaymentRefundCorrection;
use App\Actions\Billing\RecordPaymentRefundRecovery;
use App\Actions\Billing\RecordPaymentRefundRecoveryReconciliation;
use App\Actions\Billing\ReversePayment;
use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecovery;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentRefundRecoveryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Recovery Reconciliation Test Organization',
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
            'name' => 'Recovery Reconciliation Test Property',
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
                'amount' => '5000.00',
                'unallocated_amount' => '5000.00',
                'reason' => 'Refund following an overpayment.',
            ],
            $scenario['owner']
        );

        $refund = app(RecordPaymentRefund::class)->handle(
            $scenario['organization'],
            $reversal,
            [
                'amount' => '5000.00',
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
                'amount' => '5000.00',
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

    private function recordDraft(
        array $scenario,
        PaymentRefundRecovery $recovery,
        array $data,
        ?User $actor = null
    ): PaymentRefundRecoveryReconciliation {
        return app(RecordPaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $recovery,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    private function validDraftData(array $overrides = []): array
    {
        return array_merge([
            'amount' => '1000.00',
            'reconciliation_method' => PaymentRefundRecoveryReconciliation::METHOD_MPESA_STATEMENT,
            'reference' => 'RECON-001',
            'evidence_notes' => 'Verified against the relevant M-Pesa statement.',
        ], $overrides);
    }

    public function test_authorized_user_can_record_a_reconciliation_draft(): void
    {
        $scenario = $this->createScenario('reconciliation-draft-valid');
        $recovery = $this->createRecovery($scenario);

        $draft = $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData()
        );

        $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
            'id' => $draft->id,
            'organization_id' => $scenario['organization']->id,
            'payment_refund_recovery_id' => $recovery->id,
            'amount' => '1000.00',
            'reconciliation_method' => PaymentRefundRecoveryReconciliation::METHOD_MPESA_STATEMENT,
            'reference' => 'RECON-001',
            'status' => PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
            'revision' => 1,
            'reconciled_at' => null,
            'reconciled_by' => null,
            'cancelled_at' => null,
            'cancelled_by' => null,
            'cancellation_reason' => null,
        ]);

        $this->assertSame(
            $recovery->id,
            $draft->paymentRefundRecovery->id
        );
    }

    public function test_new_reconciliation_draft_starts_at_revision_one(): void
    {
        $scenario = $this->createScenario('reconciliation-draft-revision');
        $recovery = $this->createRecovery($scenario);

        $draft = $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData()
        );

        $this->assertSame(1, $draft->revision);
    }

    public function test_all_approved_reconciliation_methods_are_accepted(): void
    {
        $methods = [
            PaymentRefundRecoveryReconciliation::METHOD_BANK_STATEMENT,
            PaymentRefundRecoveryReconciliation::METHOD_MPESA_STATEMENT,
            PaymentRefundRecoveryReconciliation::METHOD_CASH_RECEIPT,
            PaymentRefundRecoveryReconciliation::METHOD_CHEQUE_CONFIRMATION,
            PaymentRefundRecoveryReconciliation::METHOD_OTHER,
        ];

        foreach ($methods as $index => $method) {
            $scenario = $this->createScenario(
                'reconciliation-method-' . $index
            );

            $recovery = $this->createRecovery($scenario);

            $draft = $this->recordDraft(
                $scenario,
                $recovery,
                $this->validDraftData([
                    'reconciliation_method' => $method,
                ])
            );

            $this->assertSame($method, $draft->reconciliation_method);
        }
    }

    public function test_multiple_drafts_do_not_reserve_or_consume_recovery_balance(): void
    {
        $scenario = $this->createScenario('reconciliation-no-reservation');
        $recovery = $this->createRecovery($scenario, '4000.00');

        $first = $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData([
                'amount' => '3000.00',
                'reference' => 'RECON-001',
            ])
        );

        $second = $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData([
                'amount' => '3000.00',
                'reference' => 'RECON-002',
            ])
        );

        $this->assertDatabaseCount(
            'payment_refund_recovery_reconciliations',
            2
        );

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
            $first->status
        );

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
            $second->status
        );

        $this->assertSame(
            '4000.00',
            (string) $recovery->fresh()->amount
        );
    }

    public function test_draft_amount_may_exceed_current_recovery_balance_because_finalization_checks_it(): void
    {
        $scenario = $this->createScenario('reconciliation-draft-excess');
        $recovery = $this->createRecovery($scenario, '4000.00');

        $draft = $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData([
                'amount' => '5000.00',
            ])
        );

        $this->assertSame('5000.00', $draft->amount);
        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
            $draft->status
        );
    }

    public function test_reconciliation_requires_a_valid_positive_amount(): void
    {
        $scenario = $this->createScenario('reconciliation-invalid-amount');
        $recovery = $this->createRecovery($scenario);

        foreach ([
            '0',
            '0.00',
            '-100.00',
            '100.999',
            'invalid',
            '1e3',
        ] as $amount) {
            try {
                $this->recordDraft(
                    $scenario,
                    $recovery,
                    $this->validDraftData([
                        'amount' => $amount,
                    ])
                );

                $this->fail('An invalid reconciliation amount was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_recovery_reconciliations',
                    0
                );
            }
        }
    }

    public function test_reconciliation_method_is_required(): void
    {
        $scenario = $this->createScenario('reconciliation-method-required');
        $recovery = $this->createRecovery($scenario);

        $this->expectException(ValidationException::class);

        $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData([
                'reconciliation_method' => '',
            ])
        );
    }

    public function test_unsupported_reconciliation_method_is_rejected(): void
    {
        $scenario = $this->createScenario('reconciliation-method-invalid');
        $recovery = $this->createRecovery($scenario);

        $this->expectException(ValidationException::class);

        $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData([
                'reconciliation_method' => 'unsupported_method',
            ])
        );
    }

    public function test_reference_is_optional(): void
    {
        $scenario = $this->createScenario('reconciliation-reference-optional');
        $recovery = $this->createRecovery($scenario);

        $draft = $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData([
                'reference' => '',
            ])
        );

        $this->assertNull($draft->reference);
    }

    public function test_reference_cannot_exceed_100_characters(): void
    {
        $scenario = $this->createScenario('reconciliation-reference-long');
        $recovery = $this->createRecovery($scenario);

        $this->expectException(ValidationException::class);

        $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData([
                'reference' => str_repeat('R', 101),
            ])
        );
    }

    public function test_evidence_notes_are_required_without_attachments(): void
    {
        $scenario = $this->createScenario('reconciliation-evidence-required');
        $recovery = $this->createRecovery($scenario);

        foreach (['', '   '] as $notes) {
            try {
                $this->recordDraft(
                    $scenario,
                    $recovery,
                    $this->validDraftData([
                        'evidence_notes' => $notes,
                    ])
                );

                $this->fail('Empty evidence notes were accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_recovery_reconciliations',
                    0
                );
            }
        }
    }

    public function test_unauthorized_user_cannot_record_reconciliation_draft(): void
    {
        $scenario = $this->createScenario('reconciliation-unauthorized');
        $recovery = $this->createRecovery($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData(),
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_record_reconciliation_draft(): void
    {
        $scenario = $this->createScenario('reconciliation-inactive-org');
        $recovery = $this->createRecovery($scenario);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData()
        );
    }

    public function test_recovery_from_another_organization_cannot_be_reconciled(): void
    {
        $scenario = $this->createScenario('reconciliation-cross-org-target');
        $otherScenario = $this->createScenario('reconciliation-cross-org-source');

        $recovery = $this->createRecovery($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->recordDraft(
            $scenario,
            $recovery,
            $this->validDraftData()
        );
    }

    public function test_failed_draft_creation_does_not_create_partial_records(): void
    {
        $scenario = $this->createScenario('reconciliation-rollback');
        $recovery = $this->createRecovery($scenario);

        try {
            $this->recordDraft(
                $scenario,
                $recovery,
                $this->validDraftData([
                    'amount' => '0.00',
                ])
            );

            $this->fail('An invalid reconciliation draft was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount(
                'payment_refund_recovery_reconciliations',
                0
            );
        }
    }
}
