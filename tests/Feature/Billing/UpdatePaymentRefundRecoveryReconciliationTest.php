<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\RecordPaymentRefundCorrection;
use App\Actions\Billing\RecordPaymentRefundRecovery;
use App\Actions\Billing\RecordPaymentRefundRecoveryReconciliation;
use App\Actions\Billing\RecordPaymentRefundReconciliationReview;
use App\Actions\Billing\ReversePayment;
use App\Actions\Billing\SubmitPaymentRefundReconciliationForReview;
use App\Actions\Billing\UpdatePaymentRefundRecoveryReconciliation;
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

class UpdatePaymentRefundRecoveryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Reconciliation Update Test Organization',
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
            'name' => 'Reconciliation Update Test Property',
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

    private function createRecovery(array $scenario): PaymentRefundRecovery
    {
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
                'amount' => '4000.00',
                'recovery_method' => 'mpesa',
                'recovery_reference' => 'RECOVERY-001',
                'recovered_at' => '2027-01-05T10:30:00+03:00',
                'notes' => 'Original recovery.',
            ],
            $scenario['owner']
        );
    }

    private function validData(array $overrides = []): array
    {
        return array_merge([
            'amount' => '1000.00',
            'reconciliation_method' => PaymentRefundRecoveryReconciliation::METHOD_MPESA_STATEMENT,
            'reference' => 'RECON-001',
            'evidence_notes' => 'Verified against the relevant M-Pesa statement.',
        ], $overrides);
    }

    private function createDraft(
        array $scenario,
        ?User $creator = null
    ): PaymentRefundRecoveryReconciliation {
        $recovery = $this->createRecovery($scenario);

        return app(RecordPaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $recovery,
            $this->validData(),
            $creator ?? $scenario['owner']
        );
    }

    private function update(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation,
        array $data,
        ?User $actor = null
    ): PaymentRefundRecoveryReconciliation {
        return app(UpdatePaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $reconciliation,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    public function test_original_creator_can_update_a_draft(): void
    {
        $scenario = $this->createScenario('reconciliation-update-creator');
        $draft = $this->createDraft($scenario);

        $updated = $this->update(
            $scenario,
            $draft,
            $this->validData([
                'amount' => '1500.00',
                'reference' => 'RECON-UPDATED-001',
                'evidence_notes' => 'Updated statement verification notes.',
            ])
        );

        $this->assertSame('1500.00', $updated->amount);
        $this->assertSame('RECON-UPDATED-001', $updated->reference);
        $this->assertSame(
            'Updated statement verification notes.',
            $updated->evidence_notes
        );
        $this->assertSame(2, $updated->revision);
        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
            $updated->status
        );
        $this->assertSame($scenario['owner']->id, $updated->created_by);
    }

    public function test_material_edit_increments_revision_only_once(): void
    {
        $scenario = $this->createScenario('reconciliation-update-revision');
        $draft = $this->createDraft($scenario);

        $updated = $this->update(
            $scenario,
            $draft,
            $this->validData([
                'amount' => '1250.00',
                'reference' => 'RECON-REVISION-002',
            ])
        );

        $this->assertSame(2, $updated->revision);

        $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
            'id' => $draft->id,
            'revision' => 2,
            'amount' => '1250.00',
            'reference' => 'RECON-REVISION-002',
        ]);
    }

    public function test_no_op_update_does_not_increment_revision(): void
    {
        $scenario = $this->createScenario('reconciliation-update-no-op');
        $draft = $this->createDraft($scenario);

        $updated = $this->update(
            $scenario,
            $draft,
            $this->validData()
        );

        $this->assertSame(1, $updated->revision);
        $this->assertSame('1000.00', $updated->amount);
    }

    public function test_no_op_update_is_rejected_after_changes_requested_review(): void
    {
        $scenario = $this->createScenario('reconciliation-update-reviewed-no-op');
        $draft = $this->createDraft($scenario);

        $submitted = app(SubmitPaymentRefundReconciliationForReview::class)
            ->handle(
                $scenario['organization'],
                $draft,
                $scenario['owner']
            );

        app(RecordPaymentRefundReconciliationReview::class)->handle(
            $scenario['organization'],
            $submitted,
            [
                'review_result' => PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
                'review_notes' => 'Please clarify the evidence reference.',
            ],
            $scenario['owner']
        );

        $this->expectException(ValidationException::class);

        $this->update(
            $scenario,
            $draft,
            $this->validData()
        );
    }

    public function test_material_edit_after_changes_requested_preserves_review_history(): void
    {
        $scenario = $this->createScenario('reconciliation-update-history');
        $draft = $this->createDraft($scenario);

        $submitted = app(SubmitPaymentRefundReconciliationForReview::class)
            ->handle(
                $scenario['organization'],
                $draft,
                $scenario['owner']
            );

        $review = app(RecordPaymentRefundReconciliationReview::class)->handle(
            $scenario['organization'],
            $submitted,
            [
                'review_result' => PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
                'review_notes' => 'Please clarify the evidence reference.',
            ],
            $scenario['owner']
        );

        $updated = $this->update(
            $scenario,
            $draft,
            $this->validData([
                'reference' => 'RECON-CORRECTED-001',
            ])
        );

        $this->assertSame(2, $updated->revision);
        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
            $updated->status
        );

        $this->assertDatabaseHas('payment_refund_reconciliation_reviews', [
            'id' => $review->id,
            'reconciliation_revision' => 1,
            'review_result' => PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
        ]);

        $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
            'id' => $draft->id,
            'revision' => 2,
            'reference' => 'RECON-CORRECTED-001',
        ]);
    }

    public function test_another_authorized_organization_member_cannot_edit_the_draft(): void
    {
        $scenario = $this->createScenario('reconciliation-update-non-creator');
        $draft = $this->createDraft($scenario);

        $otherOwner = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $otherOwner->id,
            'role' => OrganizationMembership::ROLE_OWNER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->update(
            $scenario,
            $draft,
            $this->validData([
                'amount' => '1500.00',
            ]),
            $otherOwner
        );
    }

    public function test_unauthorized_user_cannot_edit_a_draft(): void
    {
        $scenario = $this->createScenario('reconciliation-update-unauthorized');
        $draft = $this->createDraft($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->update(
            $scenario,
            $draft,
            $this->validData([
                'amount' => '1500.00',
            ]),
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_update_a_draft(): void
    {
        $scenario = $this->createScenario('reconciliation-update-inactive-org');
        $draft = $this->createDraft($scenario);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->update(
            $scenario,
            $draft,
            $this->validData([
                'amount' => '1500.00',
            ])
        );
    }

    public function test_reconciliation_under_review_cannot_be_updated(): void
    {
        $scenario = $this->createScenario('reconciliation-update-under-review');
        $draft = $this->createDraft($scenario);

        $submitted = app(SubmitPaymentRefundReconciliationForReview::class)
            ->handle(
                $scenario['organization'],
                $draft,
                $scenario['owner']
            );

        $this->expectException(ValidationException::class);

        $this->update(
            $scenario,
            $submitted,
            $this->validData([
                'amount' => '1500.00',
            ])
        );
    }

    public function test_reconciliation_from_another_organization_cannot_be_updated(): void
    {
        $scenario = $this->createScenario('reconciliation-update-target-org');
        $otherScenario = $this->createScenario('reconciliation-update-source-org');

        $draft = $this->createDraft($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->update(
            $scenario,
            $draft,
            $this->validData([
                'amount' => '1500.00',
            ])
        );
    }

    public function test_invalid_amount_is_rejected_without_mutating_draft(): void
    {
        $scenario = $this->createScenario('reconciliation-update-invalid-amount');
        $draft = $this->createDraft($scenario);

        foreach ([
            '0',
            '0.00',
            '-100.00',
            '100.999',
            'invalid',
            '1e3',
        ] as $amount) {
            try {
                $this->update(
                    $scenario,
                    $draft,
                    $this->validData([
                        'amount' => $amount,
                    ])
                );

                $this->fail('An invalid reconciliation amount was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseHas(
                    'payment_refund_recovery_reconciliations',
                    [
                        'id' => $draft->id,
                        'amount' => '1000.00',
                        'revision' => 1,
                    ]
                );
            }
        }
    }

    public function test_unsupported_reconciliation_method_is_rejected(): void
    {
        $scenario = $this->createScenario('reconciliation-update-invalid-method');
        $draft = $this->createDraft($scenario);

        $this->expectException(ValidationException::class);

        $this->update(
            $scenario,
            $draft,
            $this->validData([
                'reconciliation_method' => 'unsupported_method',
            ])
        );
    }

    public function test_evidence_notes_remain_required_without_attachments(): void
    {
        $scenario = $this->createScenario('reconciliation-update-evidence');
        $draft = $this->createDraft($scenario);

        $this->expectException(ValidationException::class);

        $this->update(
            $scenario,
            $draft,
            $this->validData([
                'evidence_notes' => '   ',
            ])
        );
    }

    public function test_reference_cannot_exceed_100_characters(): void
    {
        $scenario = $this->createScenario('reconciliation-update-reference');
        $draft = $this->createDraft($scenario);

        $this->expectException(ValidationException::class);

        $this->update(
            $scenario,
            $draft,
            $this->validData([
                'reference' => str_repeat('R', 101),
            ])
        );
    }
}
