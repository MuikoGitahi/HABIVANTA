<?php

namespace Tests\Feature\Leases;

use App\Actions\Leases\CreateLease;
use App\Actions\Leases\RejectLease;
use App\Actions\Leases\SubmitLeaseForApproval;
use App\Models\Lease;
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

class RejectLeaseTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(
        User $owner,
        string $slug
    ): Organization {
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

    private function createPendingLease(
        Organization $organization,
        User $actor,
        Tenant $tenant,
        Unit $unit
    ): Lease {
        $lease = app(CreateLease::class)->handle($organization, [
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

        return app(SubmitLeaseForApproval::class)->handle(
            $organization,
            $lease,
            $actor
        );
    }

    private function reject(
        Organization $organization,
        Lease $lease,
        User $actor,
        string $reason = 'Incomplete supporting documentation.'
    ): Lease {
        return app(RejectLease::class)->handle(
            $organization,
            $lease,
            $actor,
            $reason
        );
    }

    public function test_owner_can_reject_pending_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-owner');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $rejected = $this->reject($organization, $lease, $owner);

        $this->assertSame(Lease::STATUS_REJECTED, $rejected->status);
        $this->assertSame($owner->id, $rejected->rejected_by);
        $this->assertNotNull($rejected->rejected_at);
        $this->assertSame(
            'Incomplete supporting documentation.',
            $rejected->rejection_reason
        );

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_REJECTED,
            'rejected_by' => $owner->id,
        ]);

        $this->assertDatabaseHas('lease_rejections', [
            'lease_id' => $lease->id,
            'rejected_by' => $owner->id,
            'reason' => 'Incomplete supporting documentation.',
        ]);
    }

    public function test_admin_can_reject_pending_lease(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-admin');

        $this->createMembership($organization, $admin, 'admin');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $rejected = $this->reject($organization, $lease, $admin);

        $this->assertSame(Lease::STATUS_REJECTED, $rejected->status);
        $this->assertSame($admin->id, $rejected->rejected_by);
    }

    public function test_manager_can_reject_pending_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-manager');

        $this->createMembership($organization, $manager, 'manager');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $rejected = $this->reject($organization, $lease, $manager);

        $this->assertSame(Lease::STATUS_REJECTED, $rejected->status);
        $this->assertSame($manager->id, $rejected->rejected_by);
    }

    public function test_regular_member_cannot_reject_lease(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-member');

        $this->createMembership($organization, $member, 'member');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(AuthorizationException::class);

        $this->reject($organization, $lease, $member);
    }

    public function test_inactive_membership_cannot_reject_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-inactive');

        $this->createMembership(
            $organization,
            $manager,
            'manager',
            'inactive'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(AuthorizationException::class);

        $this->reject($organization, $lease, $manager);
    }

    public function test_draft_lease_cannot_be_rejected_directly(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-draft');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = app(CreateLease::class)->handle($organization, [
            'tenant_id' => $tenant->id,
            'unit_id' => $unit->id,
            'lease_type' => Lease::TYPE_RESIDENTIAL,
            'lease_term' => Lease::TERM_FIXED,
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'rent_amount' => 15000,
            'billing_frequency' => Lease::BILLING_MONTHLY,
        ]);

        $this->expectException(ValidationException::class);

        $this->reject($organization, $lease, $owner);
    }

    public function test_rejection_reason_is_required(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-empty');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(ValidationException::class);

        $this->reject($organization, $lease, $owner, '   ');
    }

    public function test_rejection_reason_is_trimmed_before_storage(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-trim');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $rejected = $this->reject(
            $organization,
            $lease,
            $owner,
            '  Missing signed agreement.  '
        );

        $this->assertSame(
            'Missing signed agreement.',
            $rejected->rejection_reason
        );

        $this->assertDatabaseHas('lease_rejections', [
            'lease_id' => $lease->id,
            'reason' => 'Missing signed agreement.',
        ]);
    }

    public function test_rejection_does_not_change_unit_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-unit');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->reject($organization, $lease, $owner);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'available',
        ]);
    }

    public function test_rejection_history_survives_resubmission_and_records_each_rejection(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-history');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->reject(
            $organization,
            $lease,
            $owner,
            'First rejection reason.'
        );

        $resubmitted = app(SubmitLeaseForApproval::class)->handle(
            $organization,
            $lease,
            $owner
        );

        $this->assertSame(
            Lease::STATUS_PENDING_APPROVAL,
            $resubmitted->status
        );

        $this->assertNull($resubmitted->rejected_by);
        $this->assertNull($resubmitted->rejected_at);
        $this->assertNull($resubmitted->rejection_reason);

        $this->assertDatabaseHas('lease_rejections', [
            'lease_id' => $lease->id,
            'reason' => 'First rejection reason.',
        ]);

        $this->reject(
            $organization,
            $resubmitted,
            $owner,
            'Second rejection reason.'
        );

        $this->assertDatabaseCount('lease_rejections', 2);

        $this->assertDatabaseHas('lease_rejections', [
            'lease_id' => $lease->id,
            'reason' => 'First rejection reason.',
        ]);

        $this->assertDatabaseHas('lease_rejections', [
            'lease_id' => $lease->id,
            'reason' => 'Second rejection reason.',
        ]);

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_REJECTED,
            'rejection_reason' => 'Second rejection reason.',
        ]);
    }

    public function test_foreign_organization_lease_cannot_be_rejected(): void
    {
        $owner = User::factory()->create();

        $firstOrganization = $this->createOrganization(
            $owner,
            'reject-first'
        );

        $secondOrganization = $this->createOrganization(
            $owner,
            'reject-second'
        );

        $tenant = $this->createTenant($secondOrganization);
        $unit = $this->createUnit($secondOrganization);

        $lease = $this->createPendingLease(
            $secondOrganization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(ModelNotFoundException::class);

        $this->reject($firstOrganization, $lease, $owner);
    }

    public function test_inactive_organization_cannot_reject_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'reject-org-inactive');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $organization->update(['status' => 'inactive']);

        $this->expectException(AuthorizationException::class);

        $this->reject($organization, $lease, $owner);
    }
}