<?php

namespace Tests\Feature\Leases;

use App\Actions\Leases\CreateLease;
use App\Actions\Leases\SubmitLeaseForApproval;
use App\Models\Lease;
use App\Models\LeaseSubmission;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SubmitLeaseForApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(User $owner, string $slug): Organization
    {
        $organization = Organization::create([
            'name' => 'Test Organization',
            'slug' => $slug,
            'created_by' => $owner->id,
            'status' => 'active',
        ]);

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $organization;
    }

    private function createMembership(
        Organization $organization,
        User $user,
        string $role,
        string $status = 'active'
    ): OrganizationMembership {
        return OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => $status,
            'joined_at' => now(),
        ]);
    }

    private function createTenant(Organization $organization): Tenant
    {
        return $organization->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'status' => 'active',
        ]);
    }

    private function createUnit(Organization $organization): Unit
    {
        $property = $organization->properties()->create([
            'name' => 'Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);

        return $property->units()->create([
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'market_rent' => 15000,
            'deposit_required' => 15000,
            'status' => 'available',
        ]);
    }

    private function createDraftLease(
        Organization $organization,
        Tenant $tenant,
        Unit $unit
    ): Lease {
        return app(CreateLease::class)->handle($organization, [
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
        ]);
    }

    private function submit(
        Organization $organization,
        Lease $lease,
        User $actor
    ): Lease {
        return app(SubmitLeaseForApproval::class)->handle(
            $organization,
            $lease,
            $actor
        );
    }

    public function test_owner_can_submit_draft_lease_for_approval(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-owner');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $submitted = $this->submit($organization, $lease, $owner);

        $this->assertSame(Lease::STATUS_PENDING_APPROVAL, $submitted->status);
        $this->assertNull($submitted->approved_by);
        $this->assertNull($submitted->approved_at);

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_PENDING_APPROVAL,
        ]);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'available',
        ]);
    }

    public function test_initial_submission_creates_submission_history(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-history');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $this->submit($organization, $lease, $owner);

        $this->assertDatabaseCount('lease_submissions', 1);

        $this->assertDatabaseHas('lease_submissions', [
            'lease_id' => $lease->id,
            'submitted_by' => $owner->id,
        ]);

        $submission = LeaseSubmission::query()
            ->where('lease_id', $lease->id)
            ->firstOrFail();

        $this->assertNotNull($submission->submitted_at);
    }

    public function test_resubmission_creates_new_history_without_overwriting_previous_submission(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-resubmit-history');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        // Record the initial submission.
        $this->submit($organization, $lease, $owner);

        $firstSubmission = LeaseSubmission::query()
            ->where('lease_id', $lease->id)
            ->firstOrFail();

        $firstSubmissionId = $firstSubmission->id;
        $firstSubmittedAt = $firstSubmission->submitted_at->toDateTimeString();

        // Simulate the lease being rejected before resubmission.
        $lease->status = Lease::STATUS_REJECTED;
        $lease->rejected_by = $owner->id;
        $lease->rejected_at = now();
        $lease->rejection_reason = 'Please correct the agreement.';
        $lease->save();

        // Submit the rejected lease again.
        $this->submit($organization, $lease, $owner);

        $this->assertDatabaseCount('lease_submissions', 2);

        $this->assertDatabaseHas('lease_submissions', [
            'id' => $firstSubmissionId,
            'lease_id' => $lease->id,
            'submitted_by' => $owner->id,
            'submitted_at' => $firstSubmittedAt,
        ]);

        $secondSubmission = LeaseSubmission::query()
            ->where('lease_id', $lease->id)
            ->where('id', '!=', $firstSubmissionId)
            ->firstOrFail();

        $this->assertSame($owner->id, $secondSubmission->submitted_by);
        $this->assertNotNull($secondSubmission->submitted_at);
        $this->assertSame(
            Lease::STATUS_PENDING_APPROVAL,
            $lease->fresh()->status
        );
    }

    public function test_admin_can_submit_draft_lease_for_approval(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-admin');

        $this->createMembership($organization, $admin, 'admin');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $submitted = $this->submit($organization, $lease, $admin);

        $this->assertSame(Lease::STATUS_PENDING_APPROVAL, $submitted->status);
    }

    public function test_manager_can_submit_draft_lease_for_approval(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-manager');

        $this->createMembership($organization, $manager, 'manager');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $submitted = $this->submit($organization, $lease, $manager);

        $this->assertSame(Lease::STATUS_PENDING_APPROVAL, $submitted->status);
    }

    public function test_regular_member_cannot_submit_lease(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-member');

        $this->createMembership($organization, $member, 'member');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $this->expectException(AuthorizationException::class);

        $this->submit($organization, $lease, $member);
    }

    public function test_inactive_membership_cannot_submit_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-inactive');

        $this->createMembership(
            $organization,
            $manager,
            'manager',
            'inactive'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $this->expectException(AuthorizationException::class);

        $this->submit($organization, $lease, $manager);
    }

    public function test_rejected_lease_can_be_resubmitted(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-rejected');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $lease->status = Lease::STATUS_REJECTED;
        $lease->rejected_by = $owner->id;
        $lease->rejected_at = now();
        $lease->rejection_reason = 'Please correct the agreement.';
        $lease->save();

        $submitted = $this->submit($organization, $lease, $owner);

        $this->assertSame(Lease::STATUS_PENDING_APPROVAL, $submitted->status);
        $this->assertNull($submitted->rejected_by);
        $this->assertNull($submitted->rejected_at);
        $this->assertNull($submitted->rejection_reason);
    }

    public function test_pending_approval_lease_cannot_be_submitted_again(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-twice');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $this->submit($organization, $lease, $owner);

        $this->expectException(ValidationException::class);

        $this->submit($organization, $lease, $owner);
    }

    public function test_inactive_tenant_cannot_be_submitted(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-tenant');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $tenant->update(['status' => 'inactive']);

        $this->expectException(ValidationException::class);

        $this->submit($organization, $lease, $owner);
    }

    public function test_maintenance_unit_cannot_be_submitted(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'submit-maintenance');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);
        $lease = $this->createDraftLease($organization, $tenant, $unit);

        $unit->update(['status' => 'maintenance']);

        $this->expectException(ValidationException::class);

        $this->submit($organization, $lease, $owner);
    }

    public function test_lease_from_another_organization_cannot_be_submitted(): void
    {
        $owner = User::factory()->create();
        $firstOrganization = $this->createOrganization($owner, 'submit-first');
        $secondOrganization = $this->createOrganization($owner, 'submit-second');

        $tenant = $this->createTenant($secondOrganization);
        $unit = $this->createUnit($secondOrganization);

        $lease = $this->createDraftLease(
            $secondOrganization,
            $tenant,
            $unit
        );

        $this->expectException(ModelNotFoundException::class);

        $this->submit($firstOrganization, $lease, $owner);
    }
}
