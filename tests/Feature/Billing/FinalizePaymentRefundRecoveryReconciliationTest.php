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

class FinalizePaymentRefundRecoveryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Reconciliation Finalization Test Organization',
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
            'name' => 'Finalization Test Property',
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

    private function createDraft(
        array $scenario,
        PaymentRefundRecovery $recovery,
        string $amount = '1000.00',
        string $reference = 'RECON-001'
    ): PaymentRefundRecoveryReconciliation {
        return app(RecordPaymentRefundRecoveryReconciliation::class)->handle(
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
    }

    private function submitAndAccept(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation,
        ?User $reviewer = null
    ): void {
        $reviewer ??= $scenario['owner'];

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
            $reviewer
        );
    }

    private function finalize(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation,
        ?User $actor = null
    ): PaymentRefundRecoveryReconciliation {
        return app(FinalizePaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $reconciliation,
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

    public function test_accepted_current_revision_can_be_finalized(): void
    {
        $scenario = $this->createScenario('finalize-success');
        $recovery = $this->createRecovery($scenario);

        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);

        $finalized = $this->finalize($scenario, $draft);

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_RECONCILED,
            $finalized->status
        );

        $this->assertNotNull($finalized->reconciled_at);
        $this->assertSame(
            $scenario['owner']->id,
            $finalized->reconciled_by
        );

        $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
            'id' => $draft->id,
            'status' => PaymentRefundRecoveryReconciliation::STATUS_RECONCILED,
            'reconciled_by' => $scenario['owner']->id,
        ]);
    }

    public function test_admin_can_finalize_after_another_member_accepts_review(): void
    {
        $scenario = $this->createScenario('finalize-admin');

        $admin = $this->addMember(
            $scenario['organization'],
            OrganizationMembership::ROLE_ADMIN
        );

        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);

        $finalized = $this->finalize($scenario, $draft, $admin);

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_RECONCILED,
            $finalized->status
        );

        $this->assertSame($admin->id, $finalized->reconciled_by);
    }

    public function test_manager_can_finalize_reconciliation(): void
    {
        $scenario = $this->createScenario('finalize-manager');

        $manager = $this->addMember(
            $scenario['organization'],
            OrganizationMembership::ROLE_MANAGER
        );

        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);

        $finalized = $this->finalize($scenario, $draft, $manager);

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_RECONCILED,
            $finalized->status
        );

        $this->assertSame($manager->id, $finalized->reconciled_by);
    }

    public function test_draft_cannot_be_finalized_without_submission_and_review(): void
    {
        $scenario = $this->createScenario('finalize-draft');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->expectException(ValidationException::class);

        $this->finalize($scenario, $draft);
    }

    public function test_changes_requested_review_cannot_authorize_finalization(): void
    {
        $scenario = $this->createScenario('finalize-changes-requested');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        app(SubmitPaymentRefundReconciliationForReview::class)->handle(
            $scenario['organization'],
            $draft,
            $scenario['owner']
        );

        app(RecordPaymentRefundReconciliationReview::class)->handle(
            $scenario['organization'],
            $draft,
            [
                'review_result' => PaymentRefundReconciliationReview::RESULT_CHANGES_REQUESTED,
                'review_notes' => 'Please provide clearer supporting evidence.',
            ],
            $scenario['owner']
        );

        $this->expectException(ValidationException::class);

        $this->finalize($scenario, $draft);
    }

    public function test_accepted_review_for_an_old_revision_cannot_authorize_finalization(): void
    {
        $scenario = $this->createScenario('finalize-stale-review');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);

        // Simulate a stale review against a newer material revision.
        $draft->revision = 2;
        $draft->save();

        $this->expectException(ValidationException::class);

        $this->finalize($scenario, $draft);
    }

    public function test_reconciliation_exceeding_effective_recovery_is_rejected(): void
    {
        $scenario = $this->createScenario('finalize-exceeds-recovery');
        $recovery = $this->createRecovery($scenario, '4000.00');
        $draft = $this->createDraft(
            $scenario,
            $recovery,
            '5000.00'
        );

        $this->submitAndAccept($scenario, $draft);

        try {
            $this->finalize($scenario, $draft);

            $this->fail('An excessive reconciliation was finalized.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
                'id' => $draft->id,
                'status' => PaymentRefundRecoveryReconciliation::STATUS_UNDER_REVIEW,
                'reconciled_at' => null,
                'reconciled_by' => null,
            ]);
        }
    }

    public function test_previous_finalized_reconciliation_reduces_available_balance(): void
    {
        $scenario = $this->createScenario('finalize-consumed-balance');
        $recovery = $this->createRecovery($scenario, '4000.00');

        $first = $this->createDraft(
            $scenario,
            $recovery,
            '3000.00',
            'RECON-001'
        );

        $second = $this->createDraft(
            $scenario,
            $recovery,
            '2000.00',
            'RECON-002'
        );

        $this->submitAndAccept($scenario, $first);
        $this->finalize($scenario, $first);

        $this->submitAndAccept($scenario, $second);

        $this->expectException(ValidationException::class);

        $this->finalize($scenario, $second);
    }

    public function test_effective_recovery_corrections_reduce_available_balance(): void
    {
        $scenario = $this->createScenario('finalize-net-corrections');
        $recovery = $this->createRecovery($scenario, '4000.00');

        app(RecordPaymentRefundRecoveryCorrection::class)->handle(
            $scenario['organization'],
            $recovery,
            [
                'amount' => '1000.00',
                'reason' => 'Reduce the previously recorded recovery.',
                'corrected_at' => '2027-01-06T10:30:00+03:00',
            ],
            $scenario['owner']
        );

        $draft = $this->createDraft(
            $scenario,
            $recovery,
            '3500.00'
        );

        $this->submitAndAccept($scenario, $draft);

        $this->expectException(ValidationException::class);

        $this->finalize($scenario, $draft);
    }

    public function test_unauthorized_member_cannot_finalize(): void
    {
        $scenario = $this->createScenario('finalize-unauthorized');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);

        $ordinaryMember = $this->addMember(
            $scenario['organization'],
            OrganizationMembership::ROLE_MEMBER
        );

        $this->expectException(AuthorizationException::class);

        $this->finalize($scenario, $draft, $ordinaryMember);
    }

    public function test_inactive_member_cannot_finalize(): void
    {
        $scenario = $this->createScenario('finalize-inactive-member');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);

        $inactiveManager = $this->addMember(
            $scenario['organization'],
            OrganizationMembership::ROLE_MANAGER,
            null,
            OrganizationMembership::STATUS_INACTIVE
        );

        $this->expectException(AuthorizationException::class);

        $this->finalize($scenario, $draft, $inactiveManager);
    }

    public function test_inactive_organization_cannot_finalize(): void
    {
        $scenario = $this->createScenario('finalize-inactive-org');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->finalize($scenario, $draft);
    }

    public function test_reconciliation_from_another_organization_cannot_be_finalized(): void
    {
        $scenario = $this->createScenario('finalize-cross-org-target');
        $otherScenario = $this->createScenario('finalize-cross-org-source');

        $recovery = $this->createRecovery($otherScenario);
        $draft = $this->createDraft($otherScenario, $recovery);

        $this->submitAndAccept($otherScenario, $draft);

        $this->expectException(ModelNotFoundException::class);

        $this->finalize($scenario, $draft);
    }

    public function test_already_finalized_reconciliation_cannot_be_finalized_again(): void
    {
        $scenario = $this->createScenario('finalize-duplicate');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);

        $this->finalize($scenario, $draft);

        $this->expectException(ValidationException::class);

        $this->finalize($scenario, $draft);
    }
}
