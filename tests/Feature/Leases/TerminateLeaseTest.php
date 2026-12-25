<?php

namespace Tests\Feature\Leases;

use App\Actions\Leases\ApproveLease;
use App\Actions\Leases\CreateLease;
use App\Actions\Leases\SubmitLeaseForApproval;
use App\Actions\Leases\TerminateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TerminateLeaseTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(User $owner, string $slug): Organization
    {
        $organization = Organization::create([
            'name' => 'Test Organization',
            'slug' => $slug,
            'created_by' => $owner->id,
            'status' => 'active',
            'timezone' => 'Africa/Nairobi',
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
        ?string $startDate = null,
        ?string $endDate = '2027-12-31'
    ): Lease {
        $startDate ??= '2027-01-01';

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

    private function createActiveLease(
        Organization $organization,
        User $actor,
        Tenant $tenant,
        Unit $unit,
        string $startDate = '2027-01-01',
        ?string $endDate = '2027-12-31'
    ): Lease {
        $lease = $this->createPendingLease(
            $organization,
            $actor,
            $tenant,
            $unit,
            $startDate,
            $endDate
        );

        $lease->status = Lease::STATUS_ACTIVE;
        $lease->save();

        return $lease->fresh();
    }

    private function terminate(
        Organization $organization,
        Lease $lease,
        User $actor,
        string $date = '2027-06-30',
        string $reason = 'Mutual agreement between landlord and tenant.'
    ): Lease {
        return app(TerminateLease::class)->handle(
            $organization,
            $lease,
            $actor,
            $date,
            $reason
        );
    }

    public function test_owner_can_terminate_active_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-owner');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $terminated = $this->terminate(
            $organization,
            $lease,
            $owner
        );

        $this->assertSame(Lease::STATUS_TERMINATED, $terminated->status);
        $this->assertSame($owner->id, $terminated->terminated_by);
        $this->assertSame(
            '2027-06-30',
            $terminated->actual_end_date->toDateString()
        );
        $this->assertNotNull($terminated->terminated_at);
        $this->assertSame(
            'Mutual agreement between landlord and tenant.',
            $terminated->termination_reason
        );
    }

    public function test_admin_can_terminate_active_lease(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-admin');

        $this->createMembership($organization, $admin, 'admin');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $admin,
            $tenant,
            $unit
        );

        $terminated = $this->terminate($organization, $lease, $admin);

        $this->assertSame(Lease::STATUS_TERMINATED, $terminated->status);
    }

    public function test_manager_can_terminate_active_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-manager');

        $this->createMembership($organization, $manager, 'manager');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $manager,
            $tenant,
            $unit
        );

        $terminated = $this->terminate($organization, $lease, $manager);

        $this->assertSame(Lease::STATUS_TERMINATED, $terminated->status);
    }

    public function test_regular_member_cannot_terminate_lease(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-member');

        $this->createMembership($organization, $member, 'member');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(AuthorizationException::class);

        $this->terminate($organization, $lease, $member);
    }

    public function test_inactive_membership_cannot_terminate_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-inactive');

        $this->createMembership(
            $organization,
            $manager,
            'manager',
            'inactive'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(AuthorizationException::class);

        $this->terminate($organization, $lease, $manager);
    }

    public function test_draft_lease_cannot_be_terminated(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-draft');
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

        $this->terminate($organization, $lease, $owner);
    }

    public function test_pending_lease_cannot_be_terminated(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-pending');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(ValidationException::class);

        $this->terminate($organization, $lease, $owner);
    }

    public function test_approved_lease_can_be_terminated_on_commencement_date(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-approved');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            $today
        );

        $lease->status = Lease::STATUS_APPROVED;
        $lease->save();

        $terminated = $this->terminate(
            $organization,
            $lease,
            $owner,
            $today
        );

        $this->assertSame(Lease::STATUS_TERMINATED, $terminated->status);
        $this->assertSame(
            $today,
            $terminated->actual_end_date->toDateString()
        );
    }

    public function test_approved_lease_cannot_be_terminated_before_commencement(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'terminate-approved-future'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $tomorrow = CarbonImmutable::now('Africa/Nairobi')
            ->addDay()
            ->toDateString();

        $lease = $this->createPendingLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            $tomorrow
        );

        $lease->status = Lease::STATUS_APPROVED;
        $lease->save();

        $this->expectException(ValidationException::class);

        $this->terminate(
            $organization,
            $lease,
            $owner,
            $tomorrow
        );
    }

    public function test_expired_lease_cannot_be_terminated(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-expired');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $lease->status = Lease::STATUS_EXPIRED;
        $lease->save();

        $this->expectException(ValidationException::class);

        $this->terminate($organization, $lease, $owner);
    }

    public function test_termination_date_cannot_precede_lease_start_date(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-before-start');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        try {
            $this->terminate(
                $organization,
                $lease,
                $owner,
                '2026-12-31'
            );

            $this->fail('An earlier termination date should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'termination_date',
                $exception->errors()
            );
        }
    }

    public function test_termination_date_cannot_exceed_fixed_term_end_date(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-after-end');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        try {
            $this->terminate(
                $organization,
                $lease,
                $owner,
                '2028-01-01'
            );

            $this->fail('A termination date after the contractual end should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'termination_date',
                $exception->errors()
            );
        }
    }

    public function test_open_ended_lease_can_be_terminated(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-open-ended');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2027-01-01',
            null
        );

        $terminated = $this->terminate(
            $organization,
            $lease,
            $owner,
            '2028-03-31'
        );

        $this->assertSame(Lease::STATUS_TERMINATED, $terminated->status);
        $this->assertSame(
            '2028-03-31',
            $terminated->actual_end_date->toDateString()
        );
        $this->assertNull($terminated->end_date);
    }

    public function test_termination_reason_is_required(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-no-reason');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        try {
            $this->terminate(
                $organization,
                $lease,
                $owner,
                '2027-06-30',
                '   '
            );

            $this->fail('An empty termination reason should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
    }

    public function test_termination_reason_cannot_exceed_5000_characters(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-long-reason');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        try {
            $this->terminate(
                $organization,
                $lease,
                $owner,
                '2027-06-30',
                str_repeat('a', 5001)
            );

            $this->fail('An excessively long termination reason should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }
    }

    public function test_termination_reason_is_trimmed(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-trim-reason');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $terminated = $this->terminate(
            $organization,
            $lease,
            $owner,
            '2027-06-30',
            '  Mutual agreement.  '
        );

        $this->assertSame('Mutual agreement.', $terminated->termination_reason);
    }

    public function test_termination_creates_permanent_audit_history(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-audit');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->terminate(
            $organization,
            $lease,
            $owner,
            '2027-06-30',
            'Tenant requested early termination.'
        );

        $this->assertDatabaseHas('lease_terminations', [
            'lease_id' => $lease->id,
            'terminated_by' => $owner->id,
            'reason' => 'Tenant requested early termination.',
        ]);

        $termination = $lease->terminations()->firstOrFail();

        $this->assertSame(
            '2027-06-30',
            $termination->termination_date->toDateString()
        );

        $this->assertSame(1, $lease->terminations()->count());
    }

    public function test_termination_preserves_original_contractual_end_date(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-preserve-end');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        $terminated = $this->terminate(
            $organization,
            $lease,
            $owner,
            '2027-06-30'
        );

        $this->assertSame(
            '2027-12-31',
            $terminated->end_date->toDateString()
        );

        $this->assertSame(
            '2027-06-30',
            $terminated->actual_end_date->toDateString()
        );
    }

    public function test_termination_does_not_change_unit_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-unit-status');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->terminate($organization, $lease, $owner);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'available',
        ]);
    }

    public function test_new_lease_can_be_approved_from_day_after_termination(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-next-day');
        $unit = $this->createUnit($organization);

        $firstTenant = $this->createTenant($organization);
        $secondTenant = $this->createTenant($organization);

        $firstLease = $this->createActiveLease(
            $organization,
            $owner,
            $firstTenant,
            $unit
        );

        $this->terminate(
            $organization,
            $firstLease,
            $owner,
            '2027-06-30'
        );

        $nextLease = $this->createPendingLease(
            $organization,
            $owner,
            $secondTenant,
            $unit,
            '2027-07-01',
            '2028-06-30'
        );

        $approved = app(ApproveLease::class)->handle(
            $organization,
            $nextLease,
            $owner
        );

        $this->assertSame(Lease::STATUS_APPROVED, $approved->status);
    }

    public function test_new_lease_cannot_start_on_termination_date(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-same-day');
        $unit = $this->createUnit($organization);

        $firstTenant = $this->createTenant($organization);
        $secondTenant = $this->createTenant($organization);

        $firstLease = $this->createActiveLease(
            $organization,
            $owner,
            $firstTenant,
            $unit
        );

        $this->terminate(
            $organization,
            $firstLease,
            $owner,
            '2027-06-30'
        );

        $conflictingLease = $this->createPendingLease(
            $organization,
            $owner,
            $secondTenant,
            $unit,
            '2027-06-30',
            '2028-06-29'
        );

        $this->expectException(ValidationException::class);

        app(ApproveLease::class)->handle(
            $organization,
            $conflictingLease,
            $owner
        );
    }

    public function test_foreign_organization_lease_cannot_be_terminated(): void
    {
        $owner = User::factory()->create();

        $firstOrganization = $this->createOrganization(
            $owner,
            'terminate-first-org'
        );

        $secondOrganization = $this->createOrganization(
            $owner,
            'terminate-second-org'
        );

        $tenant = $this->createTenant($secondOrganization);
        $unit = $this->createUnit($secondOrganization);

        $lease = $this->createActiveLease(
            $secondOrganization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(ModelNotFoundException::class);

        $this->terminate(
            $firstOrganization,
            $lease,
            $owner
        );
    }

    public function test_inactive_organization_cannot_terminate_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-inactive-org');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $organization->update(['status' => 'inactive']);

        $this->expectException(AuthorizationException::class);

        $this->terminate($organization, $lease, $owner);
    }

    public function test_maintenance_unit_does_not_prevent_termination(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-maintenance');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $unit->update(['status' => 'maintenance']);

        $terminated = $this->terminate(
            $organization,
            $lease,
            $owner
        );

        $this->assertSame(Lease::STATUS_TERMINATED, $terminated->status);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'maintenance',
        ]);
    }

    public function test_inactive_property_does_not_prevent_termination(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'terminate-inactive-property');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $unit->property->update(['status' => 'inactive']);

        $terminated = $this->terminate(
            $organization,
            $lease,
            $owner
        );

        $this->assertSame(Lease::STATUS_TERMINATED, $terminated->status);
    }
}
