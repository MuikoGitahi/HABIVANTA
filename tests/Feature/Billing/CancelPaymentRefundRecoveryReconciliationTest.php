<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\CancelPaymentRefundRecoveryReconciliation;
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
use App\Models\PaymentRefundRecovery;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\PaymentRefundReconciliationReview;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CancelPaymentRefundRecoveryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Reconciliation Cancellation Test Organization',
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
            'name' => 'Cancellation Test Property',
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
        array $scenario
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
                'amount' => '4000.00',
                'recovery_method' => 'mpesa',
                'recovery_reference' => 'RECOVERY-001',
                'recovered_at' => '2027-01-05T10:30:00+03:00',
                'notes' => 'Original recovery.',
            ],
            $scenario['owner']
        );
    }

    private function createDraft(
        array $scenario,
        PaymentRefundRecovery $recovery
    ): PaymentRefundRecoveryReconciliation {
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

    private function submitForReview(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation
    ): void {
        app(SubmitPaymentRefundReconciliationForReview::class)->handle(
            $scenario['organization'],
            $reconciliation,
            $scenario['owner']
        );
    }

    private function cancel(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation,
        string $reason = 'Supporting reconciliation evidence was incorrect.',
        ?User $actor = null
    ): PaymentRefundRecoveryReconciliation {
        return app(CancelPaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $reconciliation,
            $reason,
            $actor ?? $scenario['owner']
        );
    }

    private function addMember(
        Organization $organization,
        string $role,
        ?User $user = null,
        string $status = OrganizationMembership::STATUS_ACTIVE
    ): User {
        $user ??= User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => $status,
            'joined_at' => now(),
        ]);

        return $user;
    }

    public function test_draft_reconciliation_can_be_cancelled(): void
    {
        $scenario = $this->createScenario('cancel-draft');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $cancelled = $this->cancel($scenario, $draft);

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_CANCELLED,
            $cancelled->status
        );

        $this->assertNotNull($cancelled->cancelled_at);

        $this->assertSame(
            $scenario['owner']->id,
            $cancelled->cancelled_by
        );

        $this->assertSame(
            'Supporting reconciliation evidence was incorrect.',
            $cancelled->cancellation_reason
        );

        $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
            'id' => $draft->id,
            'status' => PaymentRefundRecoveryReconciliation::STATUS_CANCELLED,
            'cancelled_by' => $scenario['owner']->id,
            'cancellation_reason' => 'Supporting reconciliation evidence was incorrect.',
        ]);
    }

    public function test_under_review_reconciliation_can_be_cancelled(): void
    {
        $scenario = $this->createScenario('cancel-under-review');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitForReview($scenario, $draft);

        $cancelled = $this->cancel($scenario, $draft);

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_CANCELLED,
            $cancelled->status
        );

        $this->assertNotNull($cancelled->cancelled_at);
    }

    public function test_cancellation_preserves_existing_review_history(): void
    {
        $scenario = $this->createScenario('cancel-preserve-review');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitForReview($scenario, $draft);

        app(RecordPaymentRefundReconciliationReview::class)->handle(
            $scenario['organization'],
            $draft,
            [
                'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
                'review_notes' => 'Evidence was reviewed.',
            ],
            $scenario['owner']
        );

        $this->cancel($scenario, $draft);

        $this->assertDatabaseHas('payment_refund_reconciliation_reviews', [
            'payment_refund_recovery_reconciliation_id' => $draft->id,
            'reconciliation_revision' => 1,
            'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
        ]);

        $this->assertSame(1, $draft->reviews()->count());
    }

    public function test_cancellation_requires_a_nonblank_reason(): void
    {
        $scenario = $this->createScenario('cancel-reason-required');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->expectException(ValidationException::class);

        $this->cancel($scenario, $draft, '   ');
    }

    public function test_reconciled_record_cannot_be_cancelled(): void
    {
        $scenario = $this->createScenario('cancel-reconciled');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitForReview($scenario, $draft);

        app(RecordPaymentRefundReconciliationReview::class)->handle(
            $scenario['organization'],
            $draft,
            [
                'review_result' => PaymentRefundReconciliationReview::RESULT_ACCEPTED,
                'review_notes' => 'Evidence verified.',
            ],
            $scenario['owner']
        );

        app(\App\Actions\Billing\FinalizePaymentRefundRecoveryReconciliation::class)
            ->handle(
                $scenario['organization'],
                $draft,
                $scenario['owner']
            );

        $this->expectException(ValidationException::class);

        $this->cancel($scenario, $draft);
    }

    public function test_cancelled_reconciliation_cannot_be_cancelled_again(): void
    {
        $scenario = $this->createScenario('cancel-repeat');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->cancel($scenario, $draft);

        $this->expectException(ValidationException::class);

        $this->cancel($scenario, $draft);
    }

    public function test_cancelled_reconciliation_cannot_be_submitted_again(): void
    {
        $scenario = $this->createScenario('cancel-no-resubmit');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->cancel($scenario, $draft);

        $this->expectException(ValidationException::class);

        $this->submitForReview($scenario, $draft);
    }

    public function test_unauthorized_member_cannot_cancel_reconciliation(): void
    {
        $scenario = $this->createScenario('cancel-unauthorized');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $ordinaryMember = $this->addMember(
            $scenario['organization'],
            OrganizationMembership::ROLE_MEMBER
        );

        $this->expectException(AuthorizationException::class);

        $this->cancel(
            $scenario,
            $draft,
            'Cancellation reason.',
            $ordinaryMember
        );
    }

    public function test_inactive_member_cannot_cancel_reconciliation(): void
    {
        $scenario = $this->createScenario('cancel-inactive-member');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $inactiveManager = $this->addMember(
            $scenario['organization'],
            OrganizationMembership::ROLE_MANAGER,
            null,
            OrganizationMembership::STATUS_INACTIVE
        );

        $this->expectException(AuthorizationException::class);

        $this->cancel(
            $scenario,
            $draft,
            'Cancellation reason.',
            $inactiveManager
        );
    }

    public function test_inactive_organization_cannot_cancel_reconciliation(): void
    {
        $scenario = $this->createScenario('cancel-inactive-org');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->cancel($scenario, $draft);
    }

    public function test_reconciliation_from_another_organization_cannot_be_cancelled(): void
    {
        $scenario = $this->createScenario('cancel-cross-org-target');
        $otherScenario = $this->createScenario('cancel-cross-org-source');

        $recovery = $this->createRecovery($otherScenario);
        $draft = $this->createDraft($otherScenario, $recovery);

        $this->expectException(ModelNotFoundException::class);

        $this->cancel($scenario, $draft);
    }
}
