<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\RecordPaymentRefund;
use App\Actions\Billing\RecordPaymentRefundCorrection;
use App\Actions\Billing\RecordPaymentRefundRecovery;
use App\Actions\Billing\RecordPaymentRefundRecoveryReconciliation;
use App\Actions\Billing\ReversePayment;
use App\Actions\Billing\SubmitPaymentRefundReconciliationForReview;
use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\PaymentRefundRecoveryReconciliation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SubmitPaymentRefundReconciliationForReviewTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Reconciliation Submission Test Organization',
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
            'name' => 'Reconciliation Submission Test Property',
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

    private function submit(
        array $scenario,
        PaymentRefundRecoveryReconciliation $reconciliation,
        ?User $actor = null
    ): PaymentRefundRecoveryReconciliation {
        return app(SubmitPaymentRefundReconciliationForReview::class)->handle(
            $scenario['organization'],
            $reconciliation,
            $actor ?? $scenario['owner']
        );
    }

    public function test_authorized_user_can_submit_draft_for_review(): void
    {
        $scenario = $this->createScenario('reconciliation-submit-valid');
        $draft = $this->createDraft($scenario);

        $submitted = $this->submit($scenario, $draft);

        $this->assertSame(
            PaymentRefundRecoveryReconciliation::STATUS_UNDER_REVIEW,
            $submitted->status
        );

        $this->assertDatabaseHas('payment_refund_recovery_reconciliations', [
            'id' => $draft->id,
            'organization_id' => $scenario['organization']->id,
            'status' => PaymentRefundRecoveryReconciliation::STATUS_UNDER_REVIEW,
            'revision' => 1,
        ]);
    }

    public function test_submission_preserves_current_reconciliation_revision(): void
    {
        $scenario = $this->createScenario('reconciliation-submit-revision');
        $draft = $this->createDraft($scenario);

        $this->assertSame(1, $draft->revision);

        $submitted = $this->submit($scenario, $draft);

        $this->assertSame(1, $submitted->revision);
    }

    public function test_reconciliation_cannot_be_submitted_twice(): void
    {
        $scenario = $this->createScenario('reconciliation-submit-twice');
        $draft = $this->createDraft($scenario);

        $this->submit($scenario, $draft);

        $this->expectException(ValidationException::class);

        $this->submit($scenario, $draft);
    }

    public function test_unauthorized_user_cannot_submit_reconciliation_for_review(): void
    {
        $scenario = $this->createScenario('reconciliation-submit-unauthorized');
        $draft = $this->createDraft($scenario);
        $unauthorizedUser = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->submit($scenario, $draft, $unauthorizedUser);
    }

    public function test_reconciliation_from_another_organization_cannot_be_submitted(): void
    {
        $scenario = $this->createScenario('reconciliation-submit-target');
        $otherScenario = $this->createScenario('reconciliation-submit-source');

        $draft = $this->createDraft($otherScenario);

        $this->expectException(ModelNotFoundException::class);

        $this->submit($scenario, $draft);
    }
}
