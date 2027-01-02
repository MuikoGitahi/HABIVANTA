<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\CancelPaymentRefundRecoveryReconciliation;
use App\Actions\Billing\FinalizePaymentRefundRecoveryReconciliation;
use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\RecordPaymentRefundCorrection;
use App\Actions\Billing\RecordPaymentRefundRecovery;
use App\Actions\Billing\RecordPaymentRefundRecoveryReconciliation;
use App\Actions\Billing\RecordPaymentRefundReconciliationReview;
use App\Actions\Billing\ReversePayment;
use App\Actions\Billing\ReversePaymentRefundRecoveryReconciliation;
use App\Actions\Billing\SubmitPaymentRefundReconciliationForReview;
use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecovery;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\PaymentRefundReconciliationReview;
use App\Models\PaymentRefundReconciliationReversal;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReversePaymentRefundRecoveryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Reconciliation Reversal Test Organization',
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
            'name' => 'Reconciliation Reversal Test Property',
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
        PaymentRefundRecoveryReconciliation $reconciliation
    ): void {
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
    }

    private function finalize(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation
    ): PaymentRefundRecoveryReconciliation {
        return app(FinalizePaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $reconciliation,
            $scenario['owner']
        );
    }

    private function reverse(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation,
        string $amount,
        ?User $actor = null
    ): PaymentRefundReconciliationReversal {
        return app(ReversePaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $reconciliation,
            [
                'amount' => $amount,
                'reason' => 'Correction of the previously reconciled amount.',
                'reversed_at' => '2027-01-10T14:30:00+03:00',
            ],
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

    public function test_finalized_reconciliation_can_be_partially_reversed(): void
    {
        $scenario = $this->createScenario('recon-reversal-partial');
        $recovery = $this->createRecovery($scenario);

        $draft = $this->createDraft(
            $scenario,
            $recovery,
            '3000.00'
        );

        $this->submitAndAccept($scenario, $draft);
        $this->finalize($scenario, $draft);

        $reversal = $this->reverse(
            $scenario,
            $draft,
            '1000.00'
        );

        $this->assertSame('1000.00', $reversal->amount);
        $this->assertSame(
            $scenario['owner']->id,
            $reversal->recorded_by
        );

        $this->assertSame(
            '2027-01-10 11:30:00',
            $reversal->reversed_at->format('Y-m-d H:i:s')
        );

        $this->assertDatabaseHas('payment_refund_reconciliation_reversals', [
            'id' => $reversal->id,
            'organization_id' => $scenario['organization']->id,
            'payment_refund_recovery_reconciliation_id' => $draft->id,
            'amount' => '1000.00',
            'reason' => 'Correction of the previously reconciled amount.',
            'recorded_by' => $scenario['owner']->id,
        ]);

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_RECONCILED,
            $draft->fresh()->status
        );
    }

    public function test_finalized_reconciliation_can_be_fully_reversed(): void
    {
        $scenario = $this->createScenario('recon-reversal-full');
        $recovery = $this->createRecovery($scenario);

        $draft = $this->createDraft(
            $scenario,
            $recovery,
            '3000.00'
        );

        $this->submitAndAccept($scenario, $draft);
        $this->finalize($scenario, $draft);

        $reversal = $this->reverse(
            $scenario,
            $draft,
            '3000.00'
        );

        $this->assertSame('3000.00', $reversal->amount);

        $this->assertDatabaseHas('payment_refund_reconciliation_reversals', [
            'id' => $reversal->id,
            'payment_refund_recovery_reconciliation_id' => $draft->id,
            'amount' => '3000.00',
        ]);
    }

    public function test_multiple_reversals_cannot_exceed_original_reconciliation_amount(): void
    {
        $scenario = $this->createScenario('recon-reversal-limit');
        $recovery = $this->createRecovery($scenario);

        $draft = $this->createDraft(
            $scenario,
            $recovery,
            '3000.00'
        );

        $this->submitAndAccept($scenario, $draft);
        $this->finalize($scenario, $draft);

        $this->reverse($scenario, $draft, '2000.00');

        try {
            $this->reverse($scenario, $draft, '1000.01');

            $this->fail('Reversals exceeded the original reconciliation amount.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'amount',
                $exception->errors()
            );
        }

        $this->assertDatabaseCount(
            'payment_refund_reconciliation_reversals',
            1
        );
    }

    public function test_draft_reconciliation_cannot_be_reversed(): void
    {
        $scenario = $this->createScenario('recon-reversal-draft');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $draft, '100.00');
    }

    public function test_under_review_reconciliation_cannot_be_reversed(): void
    {
        $scenario = $this->createScenario('recon-reversal-review');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        app(SubmitPaymentRefundReconciliationForReview::class)->handle(
            $scenario['organization'],
            $draft,
            $scenario['owner']
        );

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $draft, '100.00');
    }

    public function test_cancelled_reconciliation_cannot_be_reversed(): void
    {
        $scenario = $this->createScenario('recon-reversal-cancelled');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        app(CancelPaymentRefundRecoveryReconciliation::class)->handle(
            $scenario['organization'],
            $draft,
            'The reconciliation was entered in error.',
            $scenario['owner']
        );

        $this->expectException(ValidationException::class);

        $this->reverse($scenario, $draft, '100.00');
    }

    public function test_unauthorized_member_cannot_reverse_reconciliation(): void
    {
        $scenario = $this->createScenario('recon-reversal-unauthorized');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);
        $this->finalize($scenario, $draft);

        $ordinaryMember = $this->addMember(
            $scenario['organization'],
            OrganizationMembership::ROLE_MEMBER
        );

        $this->expectException(AuthorizationException::class);

        $this->reverse(
            $scenario,
            $draft,
            '100.00',
            $ordinaryMember
        );
    }

    public function test_inactive_member_cannot_reverse_reconciliation(): void
    {
        $scenario = $this->createScenario('recon-reversal-inactive-member');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);
        $this->finalize($scenario, $draft);

        $inactiveManager = $this->addMember(
            $scenario['organization'],
            OrganizationMembership::ROLE_MANAGER,
            null,
            OrganizationMembership::STATUS_INACTIVE
        );

        $this->expectException(AuthorizationException::class);

        $this->reverse(
            $scenario,
            $draft,
            '100.00',
            $inactiveManager
        );
    }

    public function test_inactive_organization_cannot_reverse_reconciliation(): void
    {
        $scenario = $this->createScenario('recon-reversal-inactive-org');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);
        $this->finalize($scenario, $draft);

        $scenario['organization']->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->reverse($scenario, $draft, '100.00');
    }

    public function test_reconciliation_from_another_organization_cannot_be_reversed(): void
    {
        $scenario = $this->createScenario('recon-reversal-cross-org-target');
        $otherScenario = $this->createScenario('recon-reversal-cross-org-source');

        $recovery = $this->createRecovery($otherScenario);
        $draft = $this->createDraft($otherScenario, $recovery);

        $this->submitAndAccept($otherScenario, $draft);
        $this->finalize($otherScenario, $draft);

        $this->expectException(ModelNotFoundException::class);

        $this->reverse($scenario, $draft, '100.00');
    }

    public function test_reversing_reconciliation_releases_balance_for_future_reconciliation(): void
    {
        $scenario = $this->createScenario('recon-reversal-releases-balance');
        $recovery = $this->createRecovery($scenario, '4000.00');

        $first = $this->createDraft(
            $scenario,
            $recovery,
            '3000.00',
            'RECON-001'
        );

        $this->submitAndAccept($scenario, $first);
        $this->finalize($scenario, $first);

        $this->reverse($scenario, $first, '1000.00');

        $second = $this->createDraft(
            $scenario,
            $recovery,
            '2000.00',
            'RECON-002'
        );

        $this->submitAndAccept($scenario, $second);

        $finalized = $this->finalize($scenario, $second);

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_RECONCILED,
            $finalized->status
        );
    }

    public function test_reversal_requires_a_reason(): void
    {
        $scenario = $this->createScenario('recon-reversal-reason');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);
        $this->finalize($scenario, $draft);

        try {
            app(ReversePaymentRefundRecoveryReconciliation::class)->handle(
                $scenario['organization'],
                $draft,
                [
                    'amount' => '100.00',
                    'reason' => '   ',
                    'reversed_at' => '2027-01-10T14:30:00+03:00',
                ],
                $scenario['owner']
            );

            $this->fail('A reversal without a reason was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
    }

    public function test_reversal_amount_must_be_positive(): void
    {
        $scenario = $this->createScenario('recon-reversal-positive');
        $recovery = $this->createRecovery($scenario);
        $draft = $this->createDraft($scenario, $recovery);

        $this->submitAndAccept($scenario, $draft);
        $this->finalize($scenario, $draft);

        try {
            $this->reverse($scenario, $draft, '0.00');

            $this->fail('A zero-value reversal was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
    }
}
