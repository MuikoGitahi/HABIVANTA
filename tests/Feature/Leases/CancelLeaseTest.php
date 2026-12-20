<?php

namespace Tests\Feature\Leases;

use App\Actions\Leases\ApproveLease;
use App\Actions\Leases\CancelLease;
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

class CancelLeaseTest extends TestCase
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

    private function createTenant(
        Organization $organization
    ): Tenant {
        return $organization->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'status' => 'active',
        ]);
    }

    private function createUnit(
        Organization $organization,
        string $unitNumber = 'A01'
    ): Unit {
        $property = $organization->properties()->create([
            'name' => 'Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);

        return $property->units()->create([
            'unit_number' => $unitNumber,
            'unit_type' => 'one_bedroom',
            'market_rent' => 15000,
            'deposit_required' => 15000,
            'status' => 'available',
        ]);
    }

    private function createLease(
        Organization $organization,
        Tenant $tenant,
        Unit $unit,
        string $startDate = '2027-01-01',
        string $endDate = '2027-12-31'
    ): Lease {
        return app(CreateLease::class)->handle($organization, [
            'tenant_id' => $tenant->id,
            'unit_id' => $unit->id,
            'lease_type' => Lease::TYPE_RESIDENTIAL,
            'lease_term' => Lease::TERM_FIXED,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'rent_amount' => 15000,
            'currency' => 'KES',
            'billing_frequency' => Lease::BILLING_MONTHLY,
            'rent_due_day' => 1,
            'due_at_month_end' => false,
            'deposit_required' => 15000,
        ]);
    }

    private function createPendingLease(
        Organization $organization,
        User $actor,
        Tenant $tenant,
        Unit $unit,
        string $startDate = '2027-01-01',
        string $endDate = '2027-12-31'
    ): Lease {
        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit,
            $startDate,
            $endDate
        );

        return app(SubmitLeaseForApproval::class)->handle(
            $organization,
            $lease,
            $actor
        );
    }

    private function cancel(
        Organization $organization,
        Lease $lease,
        User $actor,
        string $reason = 'Rental agreement no longer proceeding.'
    ): Lease {
        return app(CancelLease::class)->handle(
            $organization,
            $lease,
            $actor,
            $reason
        );
    }

    public function test_owner_can_cancel_draft_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-draft'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $cancelled = $this->cancel(
            $organization,
            $lease,
            $owner
        );

        $this->assertSame(
            Lease::STATUS_CANCELLED,
            $cancelled->status
        );

        $this->assertSame($owner->id, $cancelled->cancelled_by);

        $this->assertNotNull($cancelled->cancelled_at);

        $this->assertSame(
            'Rental agreement no longer proceeding.',
            $cancelled->cancellation_reason
        );
    }

    public function test_owner_can_cancel_pending_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-pending'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $cancelled = $this->cancel(
            $organization,
            $lease,
            $owner
        );

        $this->assertSame(
            Lease::STATUS_CANCELLED,
            $cancelled->status
        );
    }

    public function test_owner_can_cancel_rejected_lease_without_erasing_rejection_history(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-rejected'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        app(RejectLease::class)->handle(
            $organization,
            $lease,
            $owner,
            'Missing supporting documentation.'
        );

        $rejected = $organization->leases()->findOrFail($lease->id);

        $cancelled = $this->cancel(
            $organization,
            $rejected,
            $owner
        );

        $this->assertSame(
            Lease::STATUS_CANCELLED,
            $cancelled->status
        );

        $this->assertSame(
            'Missing supporting documentation.',
            $cancelled->rejection_reason
        );

        $this->assertDatabaseHas('lease_rejections', [
            'lease_id' => $lease->id,
            'reason' => 'Missing supporting documentation.',
        ]);

        $this->assertDatabaseHas('lease_cancellations', [
            'lease_id' => $lease->id,
            'reason' => 'Rental agreement no longer proceeding.',
        ]);
    }

    public function test_owner_can_cancel_approved_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-approved'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $approved = app(ApproveLease::class)->handle(
            $organization,
            $lease,
            $owner
        );

        $cancelled = $this->cancel(
            $organization,
            $approved,
            $owner
        );

        $this->assertSame(
            Lease::STATUS_CANCELLED,
            $cancelled->status
        );

        $this->assertSame($owner->id, $cancelled->approved_by);
        $this->assertNotNull($cancelled->approved_at);
    }

    public function test_admin_can_cancel_lease(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'cancel-admin'
        );

        $this->createMembership(
            $organization,
            $admin,
            'admin'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $cancelled = $this->cancel(
            $organization,
            $lease,
            $admin
        );

        $this->assertSame(
            Lease::STATUS_CANCELLED,
            $cancelled->status
        );

        $this->assertSame($admin->id, $cancelled->cancelled_by);
    }

    public function test_manager_can_cancel_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'cancel-manager'
        );

        $this->createMembership(
            $organization,
            $manager,
            'manager'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $cancelled = $this->cancel(
            $organization,
            $lease,
            $manager
        );

        $this->assertSame(
            Lease::STATUS_CANCELLED,
            $cancelled->status
        );

        $this->assertSame($manager->id, $cancelled->cancelled_by);
    }

    public function test_regular_member_cannot_cancel_lease(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'cancel-member'
        );

        $this->createMembership(
            $organization,
            $member,
            'member'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $this->expectException(AuthorizationException::class);

        $this->cancel(
            $organization,
            $lease,
            $member
        );
    }

    public function test_inactive_membership_cannot_cancel_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'cancel-inactive-member'
        );

        $this->createMembership(
            $organization,
            $manager,
            'manager',
            'inactive'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $this->expectException(AuthorizationException::class);

        $this->cancel(
            $organization,
            $lease,
            $manager
        );
    }

    public function test_cancellation_reason_is_required(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-empty-reason'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $this->expectException(ValidationException::class);

        $this->cancel(
            $organization,
            $lease,
            $owner,
            '   '
        );
    }

    public function test_cancellation_reason_is_trimmed_before_storage(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-trim'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $cancelled = $this->cancel(
            $organization,
            $lease,
            $owner,
            '  Agreement withdrawn.  '
        );

        $this->assertSame(
            'Agreement withdrawn.',
            $cancelled->cancellation_reason
        );

        $this->assertDatabaseHas('lease_cancellations', [
            'lease_id' => $lease->id,
            'reason' => 'Agreement withdrawn.',
        ]);
    }

    public function test_active_lease_cannot_be_cancelled(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-active'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $lease->status = Lease::STATUS_ACTIVE;
        $lease->save();

        $this->expectException(ValidationException::class);

        $this->cancel(
            $organization,
            $lease,
            $owner
        );
    }

    public function test_expired_lease_cannot_be_cancelled(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-expired'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $lease->status = Lease::STATUS_EXPIRED;
        $lease->save();

        $this->expectException(ValidationException::class);

        $this->cancel(
            $organization,
            $lease,
            $owner
        );
    }

    public function test_terminated_lease_cannot_be_cancelled(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-terminated'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $lease->status = Lease::STATUS_TERMINATED;
        $lease->save();

        $this->expectException(ValidationException::class);

        $this->cancel(
            $organization,
            $lease,
            $owner
        );
    }

    public function test_already_cancelled_lease_cannot_be_cancelled_again(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-twice'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $cancelled = $this->cancel(
            $organization,
            $lease,
            $owner
        );

        $this->expectException(ValidationException::class);

        $this->cancel(
            $organization,
            $cancelled,
            $owner,
            'Second cancellation attempt.'
        );
    }

    public function test_cancellation_does_not_change_unit_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-unit-status'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $this->cancel(
            $organization,
            $lease,
            $owner
        );

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'available',
        ]);
    }

    public function test_cancelled_approved_lease_no_longer_blocks_unit_reservation(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-reservation'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $firstLease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        $approved = app(ApproveLease::class)->handle(
            $organization,
            $firstLease,
            $owner
        );

        $this->cancel(
            $organization,
            $approved,
            $owner
        );

        $secondLease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        $secondApproved = app(ApproveLease::class)->handle(
            $organization,
            $secondLease,
            $owner
        );

        $this->assertSame(
            Lease::STATUS_APPROVED,
            $secondApproved->status
        );
    }

    public function test_foreign_organization_lease_cannot_be_cancelled(): void
    {
        $owner = User::factory()->create();

        $firstOrganization = $this->createOrganization(
            $owner,
            'cancel-first-org'
        );

        $secondOrganization = $this->createOrganization(
            $owner,
            'cancel-second-org'
        );

        $tenant = $this->createTenant($secondOrganization);
        $unit = $this->createUnit($secondOrganization);

        $lease = $this->createLease(
            $secondOrganization,
            $tenant,
            $unit
        );

        $this->expectException(ModelNotFoundException::class);

        $this->cancel(
            $firstOrganization,
            $lease,
            $owner
        );
    }

    public function test_inactive_organization_cannot_cancel_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-inactive-org'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $organization->update([
            'status' => 'inactive',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->cancel(
            $organization,
            $lease,
            $owner
        );
    }

    public function test_cancellation_is_recorded_in_lease_and_audit_history(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'cancel-audit'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $cancelled = $this->cancel(
            $organization,
            $lease,
            $owner,
            'Tenant withdrew from the agreement.'
        );

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_CANCELLED,
            'cancelled_by' => $owner->id,
            'cancellation_reason' => 'Tenant withdrew from the agreement.',
        ]);

        $this->assertDatabaseHas('lease_cancellations', [
            'lease_id' => $lease->id,
            'cancelled_by' => $owner->id,
            'reason' => 'Tenant withdrew from the agreement.',
        ]);

        $this->assertNotNull($cancelled->cancelled_at);
    }

    public function test_cancellation_history_is_preserved_when_canceller_is_deleted(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'cancel-deleted-user'
        );

        $this->createMembership(
            $organization,
            $admin,
            'admin'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $tenant,
            $unit
        );

        $this->cancel(
            $organization,
            $lease,
            $admin,
            'Cancellation audit retention test.'
        );

        $admin->delete();

        $this->assertDatabaseHas('lease_cancellations', [
            'lease_id' => $lease->id,
            'cancelled_by' => null,
            'reason' => 'Cancellation audit retention test.',
        ]);

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'cancelled_by' => null,
            'status' => Lease::STATUS_CANCELLED,
        ]);
    }
}