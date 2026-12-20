<?php

namespace Tests\Feature\Leases;

use App\Actions\Leases\ApproveLease;
use App\Actions\Leases\CreateLease;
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

class ApproveLeaseTest extends TestCase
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

    private function createPendingLease(
        Organization $organization,
        User $actor,
        Tenant $tenant,
        Unit $unit,
        string $startDate = '2027-01-01',
        ?string $endDate = '2027-12-31'
    ): Lease {
        $lease = app(CreateLease::class)->handle($organization, [
            'tenant_id' => $tenant->id,
            'unit_id' => $unit->id,
            'lease_type' => Lease::TYPE_RESIDENTIAL,
            'lease_term' => $endDate === null
                ? Lease::TERM_OPEN_ENDED
                : Lease::TERM_FIXED,
            'start_date' => $startDate,
            'end_date' => $endDate,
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

    private function approve(
        Organization $organization,
        Lease $lease,
        User $actor
    ): Lease {
        return app(ApproveLease::class)->handle(
            $organization,
            $lease,
            $actor
        );
    }

    public function test_owner_can_approve_pending_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-owner');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $approved = $this->approve($organization, $lease, $owner);

        $this->assertSame(Lease::STATUS_APPROVED, $approved->status);
        $this->assertSame($owner->id, $approved->approved_by);
        $this->assertNotNull($approved->approved_at);

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_APPROVED,
            'approved_by' => $owner->id,
        ]);
    }

    public function test_admin_can_approve_pending_lease(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-admin');

        $this->createMembership($organization, $admin, 'admin');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $admin,
            $tenant,
            $unit
        );

        $approved = $this->approve($organization, $lease, $admin);

        $this->assertSame(Lease::STATUS_APPROVED, $approved->status);
    }

    public function test_manager_can_approve_pending_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-manager');

        $this->createMembership($organization, $manager, 'manager');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $manager,
            $tenant,
            $unit
        );

        $approved = $this->approve($organization, $lease, $manager);

        $this->assertSame(Lease::STATUS_APPROVED, $approved->status);
    }

    public function test_regular_member_cannot_approve_lease(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-member');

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

        $this->approve($organization, $lease, $member);
    }

    public function test_inactive_membership_cannot_approve_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-inactive');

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

        $this->approve($organization, $lease, $manager);
    }

    public function test_draft_lease_cannot_be_approved_directly(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-draft');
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

        $this->approve($organization, $lease, $owner);
    }

    public function test_overlapping_approved_lease_prevents_approval(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-overlap');
        $unit = $this->createUnit($organization);

        $firstTenant = $this->createTenant($organization);
        $secondTenant = $this->createTenant($organization);

        $firstLease = $this->createPendingLease(
            $organization,
            $owner,
            $firstTenant,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        $this->approve($organization, $firstLease, $owner);

        $secondLease = $this->createPendingLease(
            $organization,
            $owner,
            $secondTenant,
            $unit,
            '2027-06-01',
            '2028-05-31'
        );

        $this->expectException(ValidationException::class);

        $this->approve($organization, $secondLease, $owner);
    }

    public function test_non_overlapping_lease_can_be_approved(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-nonoverlap');
        $unit = $this->createUnit($organization);

        $firstTenant = $this->createTenant($organization);
        $secondTenant = $this->createTenant($organization);

        $firstLease = $this->createPendingLease(
            $organization,
            $owner,
            $firstTenant,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        $this->approve($organization, $firstLease, $owner);

        $secondLease = $this->createPendingLease(
            $organization,
            $owner,
            $secondTenant,
            $unit,
            '2028-01-01',
            '2028-12-31'
        );

        $approved = $this->approve($organization, $secondLease, $owner);

        $this->assertSame(Lease::STATUS_APPROVED, $approved->status);
    }

    public function test_future_approved_lease_does_not_change_unit_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-future');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2028-01-01',
            '2028-12-31'
        );

        $this->approve($organization, $lease, $owner);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'available',
        ]);
    }

    public function test_inactive_tenant_cannot_be_approved(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-tenant');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $tenant->update(['status' => 'inactive']);

        $this->expectException(ValidationException::class);

        $this->approve($organization, $lease, $owner);
    }

    public function test_maintenance_unit_cannot_be_approved(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-maintenance');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $unit->update(['status' => 'maintenance']);

        $this->expectException(ValidationException::class);

        $this->approve($organization, $lease, $owner);
    }

    public function test_foreign_organization_lease_cannot_be_approved(): void
    {
        $owner = User::factory()->create();

        $firstOrganization = $this->createOrganization(
            $owner,
            'approve-first'
        );

        $secondOrganization = $this->createOrganization(
            $owner,
            'approve-second'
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

        $this->approve($firstOrganization, $lease, $owner);
    }

    public function test_expired_lease_does_not_block_a_future_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-expired');
        $unit = $this->createUnit($organization);

        $firstTenant = $this->createTenant($organization);
        $secondTenant = $this->createTenant($organization);

        $previousLease = $this->createPendingLease(
            $organization,
            $owner,
            $firstTenant,
            $unit,
            '2027-01-01',
            '2027-06-30'
        );

        $this->approve($organization, $previousLease, $owner);

        $previousLease->update([
            'status' => Lease::STATUS_EXPIRED,
        ]);

        $newLease = $this->createPendingLease(
            $organization,
            $owner,
            $secondTenant,
            $unit,
            '2027-07-01',
            '2028-06-30'
        );

        $approved = $this->approve($organization, $newLease, $owner);

        $this->assertSame(Lease::STATUS_APPROVED, $approved->status);
    }

    public function test_terminated_lease_uses_actual_end_date_for_reservation(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-terminated');
        $unit = $this->createUnit($organization);

        $firstTenant = $this->createTenant($organization);
        $secondTenant = $this->createTenant($organization);

        $previousLease = $this->createPendingLease(
            $organization,
            $owner,
            $firstTenant,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        $this->approve($organization, $previousLease, $owner);

        $previousLease->update([
            'status' => Lease::STATUS_TERMINATED,
            'actual_end_date' => '2027-06-30',
        ]);

        $newLease = $this->createPendingLease(
            $organization,
            $owner,
            $secondTenant,
            $unit,
            '2027-07-01',
            '2028-06-30'
        );

        $approved = $this->approve($organization, $newLease, $owner);

        $this->assertSame(Lease::STATUS_APPROVED, $approved->status);
    }

    public function test_open_ended_approved_lease_blocks_future_reservations(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'approve-open-ended');
        $unit = $this->createUnit($organization);

        $firstTenant = $this->createTenant($organization);
        $secondTenant = $this->createTenant($organization);

        $openEndedLease = $this->createPendingLease(
            $organization,
            $owner,
            $firstTenant,
            $unit,
            '2027-01-01',
            null
        );

        $this->approve($organization, $openEndedLease, $owner);

        $futureLease = $this->createPendingLease(
            $organization,
            $owner,
            $secondTenant,
            $unit,
            '2028-01-01',
            '2028-12-31'
        );

        $this->expectException(ValidationException::class);

        $this->approve($organization, $futureLease, $owner);
    }
}
