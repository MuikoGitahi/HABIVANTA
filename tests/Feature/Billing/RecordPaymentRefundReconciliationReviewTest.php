<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\RecordPaymentRefundCorrection;
use App\Actions\Billing\RecordPaymentRefundRecovery;
use App\Actions\Billing\RecordPaymentRefundRecoveryReconciliation;
use App\Actions\Billing\RecordPaymentRefundReconciliationReview;
use App\Actions\Billing\ReversePayment;
use App\Actions\Billing\SubmitPaymentRefundReconciliationForReview;
use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\PaymentRefundReconciliationReview;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RecordPaymentRefundReconciliationReviewTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Reconciliation Review Test Organization',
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
            'name' => 'Reconciliation Review Test Property',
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

    private function createDraft(array $scenario): PaymentRefundRecoveryReconciliation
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

        $recovery = app(RecordPaymentRefundRecovery::class)->handle(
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

        return app(RecordPaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $recovery,
            [
                'amount' => '1000.00',
                'reconciliation_method' => PaymentRefundRecoveryReconciliation::METHOD_MPESA_STATEMENT,
                'reference' => 'RECON-001',
                'evidence_notes' => 'Verified against the relevant M-Pesa statement.',
            ],
            $scenario['owner']
        );
    }

    private function submitDraft(
        array $scenario,
        PaymentRefundRecoveryReconciliation $draft
    ): PaymentRefundRecoveryReconciliation {
        return app(SubmitPaymentRefundReconciliationForReview::class)->handle(
            $scenario['organization'],
            $draft,
            $scenario['owner']
        );
    }

    private function review(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation,
        array $data,
        ?User $actor = null
    ): PaymentRefundReconciliationReview {
        return app(RecordPaymentRefundReconciliationReview::class)->handle(
            $scenario['organization'],
            $reconciliation,
            $data,
            $actor ?? $scenario['owner']
        );
    }

    public function test_authorized_user_can_accept_reconciliation_review(): void
    {
        $scenario = $this->createScenario('reconciliation-review-accepted');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        $review = $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
            'review_notes' => 'Evidence verified and amounts agree.',
        ]);

        $this->assertDatabaseHas('payment_refund_reconciliation_reviews', [
            'id' => $review->id,
            'organization_id' => $scenario['organization']->id,
            'payment_refund_recovery_reconciliation_id' => $draft->id,
            'reconciliation_revision' => 1,
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
            'review_notes' => 'Evidence verified and amounts agree.',
            'reviewed_by' => $scenario['owner']->id,
        ]);

        $this->assertSame(1, $review->reconciliation_revision);
        $this->assertSame(
            $scenario['owner']->id,
            $review->reviewedBy->id
        );
        $this->assertSame(
            $draft->id,
            $review->reconciliation->id
        );
    }

    public function test_authorized_user_can_request_changes_with_a_reason(): void
    {
        $scenario = $this->createScenario('reconciliation-review-changes');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        $review = $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
            'review_notes' => 'Please provide a clearer statement reference.',
        ]);

        $this->assertSame(
            PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
            $review->review_result
        );

        $this->assertSame(
            'Please provide a clearer statement reference.',
            $review->review_notes
        );

        $this->assertDatabaseHas('payment_refund_reconciliation_reviews', [
            'id' => $review->id,
            'payment_refund_recovery_reconciliation_id' => $draft->id,
            'reconciliation_revision' => 1,
            'review_result' => PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
        ]);

        $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
            'id' => $draft->id,
            'status' => PaymentRefundRecoveryReconciliation::STATUS_DRAFT,
            'revision' => 1,
        ]);
    }

    public function test_changes_requested_requires_a_meaningful_reason(): void
    {
        $scenario = $this->createScenario('reconciliation-review-reason');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        foreach (['', '   '] as $notes) {
            try {
                $this->review($scenario, $submitted, [
                    'review_result' => PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
                    'review_notes' => $notes,
                ]);

                $this->fail('A changes-requested review without a reason was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount(
                    'payment_refund_reconciliation_reviews',
                    0
                );
            }
        }
    }

    public function test_accepted_review_notes_are_optional(): void
    {
        $scenario = $this->createScenario('reconciliation-review-optional-notes');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        $review = $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        ]);

        $this->assertNull($review->review_notes);
    }

    public function test_review_result_must_be_supported(): void
    {
        $scenario = $this->createScenario('reconciliation-review-invalid-result');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        $this->expectException(ValidationException::class);

        $this->review($scenario, $submitted, [
            'review_result' => 'rejected',
            'review_notes' => 'Unsupported result.',
        ]);
    }

    public function test_only_reconciliations_under_review_can_be_reviewed(): void
    {
        $scenario = $this->createScenario('reconciliation-review-draft-only');
        $draft = $this->createDraft($scenario);

        $this->expectException(ValidationException::class);

        $this->review($scenario, $draft, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        ]);
    }

    public function test_same_revision_cannot_receive_a_second_review_decision(): void
    {
        $scenario = $this->createScenario('reconciliation-review-duplicate');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
            'review_notes' => 'Please correct the evidence notes.',
        ]);

        $this->expectException(ValidationException::class);

        $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        ]);
    }

    public function test_accepted_review_does_not_change_reconciliation_revision_or_status(): void
    {
        $scenario = $this->createScenario('reconciliation-review-no-mutation');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        ]);

        $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
            'id' => $draft->id,
            'status' => PaymentRefundRecoveryReconciliation::STATUS_UNDER_REVIEW,
            'revision' => 1,
        ]);
    }

    public function test_unauthorized_user_cannot_review_reconciliation(): void
    {
        $scenario = $this->createScenario('reconciliation-review-unauthorized');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->review(
            $scenario,
            $submitted,
            [
                'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
            ],
            $unauthorizedUser
        );
    }

    public function test_inactive_organization_cannot_receive_review_decision(): void
    {
        $scenario = $this->createScenario('reconciliation-review-inactive-org');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        ]);
    }

    public function test_reconciliation_from_another_organization_cannot_be_reviewed(): void
    {
        $scenario = $this->createScenario('reconciliation-review-target-org');
        $otherScenario = $this->createScenario('reconciliation-review-source-org');

        $draft = $this->createDraft($otherScenario);
        $submitted = $this->submitDraft($otherScenario, $draft);

        $this->expectException(ModelNotFoundException::class);

        $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        ]);
    }

    public function test_review_history_is_created_without_updated_at(): void
    {
        $scenario = $this->createScenario('reconciliation-review-immutable');
        $draft = $this->createDraft($scenario);
        $submitted = $this->submitDraft($scenario, $draft);

        $review = $this->review($scenario, $submitted, [
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        ]);

        $this->assertNotNull($review->created_at);
        $this->assertNull($review->updated_at);

        $this->assertDatabaseHas('payment_refund_reconciliation_reviews', [
            'id' => $review->id,
        ]);
    }
}
