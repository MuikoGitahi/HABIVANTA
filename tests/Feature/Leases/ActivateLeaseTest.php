<?php

namespace Tests\Feature\Leases;

use App\Actions\Leases\ActivateLease;
use App\Actions\Leases\ApproveLease;
use App\Actions\Leases\CreateLease;
use App\Actions\Leases\SubmitLeaseForApproval;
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

class ActivateLeaseTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(User $owner, string $slug): Organization
    {
        return Organization::create([
            'name' => 'Test Organization',
            'slug' => $slug,
            'created_by' => $owner->id,
            'status' => 'active',
            'timezone' => 'Africa/Nairobi',
        ]);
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

    private function createApprovedLease(
        Organization $organization,
        User $actor,
        Tenant $tenant,
        Unit $unit,
        ?string $startDate = null,
        ?string $endDate = null
    ): Lease {
        $today = CarbonImmutable::now(
            $organization->timezone
        )->toDateString();

        $startDate ??= $today;
        $endDate ??= CarbonImmutable::parse($startDate)
            ->addYear()
            ->toDateString();

        $lease = app(CreateLease::class)->handle($organization, [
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

        $pending = app(SubmitLeaseForApproval::class)->handle(
            $organization,
            $lease,
            $actor
        );

        return app(ApproveLease::class)->handle(
            $organization,
            $pending,
            $actor
        );
    }

    private function activate(
        Organization $organization,
        Lease $lease,
        User $actor,
        string $possessionDate,
        ?string $notes = null
    ): Lease {
        return app(ActivateLease::class)->handle(
            $organization,
            $lease,
            $actor,
            $possessionDate,
            $notes
        );
    }

    public function test_owner_can_activate_approved_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'activate-owner');

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $activated = $this->activate(
            $organization,
            $lease,
            $owner,
            $today
        );

        $this->assertSame(Lease::STATUS_ACTIVE, $activated->status);

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_ACTIVE,
        ]);

        $this->assertDatabaseHas('lease_activations', [
            'lease_id' => $lease->id,
            'activated_by' => $owner->id,
            'possession_date' => $today,
        ]);
    }

    public function test_admin_can_activate_approved_lease(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'activate-admin'
        );

        $this->createMembership($organization, $owner, 'owner');
        $this->createMembership($organization, $admin, 'admin');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $admin,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $activated = $this->activate(
            $organization,
            $lease,
            $admin,
            $today
        );

        $this->assertSame(Lease::STATUS_ACTIVE, $activated->status);
    }

    public function test_manager_can_activate_approved_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'activate-manager'
        );

        $this->createMembership($organization, $owner, 'owner');
        $this->createMembership($organization, $manager, 'manager');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $manager,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $activated = $this->activate(
            $organization,
            $lease,
            $manager,
            $today
        );

        $this->assertSame(Lease::STATUS_ACTIVE, $activated->status);
    }

    public function test_regular_member_cannot_activate_lease(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'activate-member'
        );

        $this->createMembership($organization, $owner, 'owner');
        $this->createMembership($organization, $member, 'member');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->expectException(AuthorizationException::class);

        $this->activate(
            $organization,
            $lease,
            $member,
            $today
        );
    }

    public function test_inactive_membership_cannot_activate_lease(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'activate-inactive-member'
        );

        $this->createMembership($organization, $owner, 'owner');
        $this->createMembership(
            $organization,
            $manager,
            'manager',
            'inactive'
        );

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->expectException(AuthorizationException::class);

        $this->activate(
            $organization,
            $lease,
            $manager,
            $today
        );
    }

    public function test_draft_lease_cannot_be_activated(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-draft'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = app(CreateLease::class)->handle($organization, [
            'tenant_id' => $tenant->id,
            'unit_id' => $unit->id,
            'lease_type' => Lease::TYPE_RESIDENTIAL,
            'lease_term' => Lease::TERM_FIXED,
            'start_date' => CarbonImmutable::now()->toDateString(),
            'end_date' => CarbonImmutable::now()->addYear()->toDateString(),
            'rent_amount' => 15000,
            'billing_frequency' => Lease::BILLING_MONTHLY,
        ]);

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->expectException(ValidationException::class);

        $this->activate(
            $organization,
            $lease,
            $owner,
            $today
        );
    }

    public function test_future_approved_lease_can_be_activated_only_on_or_after_commencement(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-future'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $tomorrow = CarbonImmutable::now('Africa/Nairobi')
            ->addDay()
            ->toDateString();

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            $tomorrow
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->expectException(ValidationException::class);

        $this->activate(
            $organization,
            $lease,
            $owner,
            $today
        );
    }

    public function test_possession_date_cannot_precede_lease_commencement(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-before-start'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $startDate = CarbonImmutable::parse($today)
            ->addDay()
            ->toDateString();

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            $startDate
        );

        $this->expectException(ValidationException::class);

        $this->activate(
            $organization,
            $lease,
            $owner,
            $today
        );
    }

    public function test_possession_date_cannot_be_in_the_future(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-future-possession'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $futureDate = CarbonImmutable::parse($today)
            ->addDay()
            ->toDateString();

        $this->expectException(ValidationException::class);

        $this->activate(
            $organization,
            $lease,
            $owner,
            $futureDate
        );
    }

    public function test_invalid_possession_date_format_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-invalid-date'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(ValidationException::class);

        $this->activate(
            $organization,
            $lease,
            $owner,
            'not-a-date'
        );
    }

    public function test_activation_records_optional_notes(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-notes'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->activate(
            $organization,
            $lease,
            $owner,
            $today,
            'Tenant received the keys.'
        );

        $this->assertDatabaseHas('lease_activations', [
            'lease_id' => $lease->id,
            'notes' => 'Tenant received the keys.',
        ]);
    }

    public function test_activation_does_not_change_unit_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-unit-status'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->activate(
            $organization,
            $lease,
            $owner,
            $today
        );

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'available',
        ]);
    }

    public function test_lease_cannot_be_activated_more_than_once(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-twice'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->activate(
            $organization,
            $lease,
            $owner,
            $today
        );

        $this->expectException(ValidationException::class);

        $this->activate(
            $organization,
            $lease,
            $owner,
            $today
        );
    }

    public function test_foreign_organization_lease_cannot_be_activated(): void
    {
        $owner = User::factory()->create();

        $firstOrganization = $this->createOrganization(
            $owner,
            'activate-first-org'
        );

        $secondOrganization = $this->createOrganization(
            $owner,
            'activate-second-org'
        );

        $this->createMembership(
            $firstOrganization,
            $owner,
            'owner'
        );

        $this->createMembership(
            $secondOrganization,
            $owner,
            'owner'
        );

        $tenant = $this->createTenant($secondOrganization);
        $unit = $this->createUnit($secondOrganization);

        $lease = $this->createApprovedLease(
            $secondOrganization,
            $owner,
            $tenant,
            $unit
        );

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->expectException(ModelNotFoundException::class);

        $this->activate(
            $firstOrganization,
            $lease,
            $owner,
            $today
        );
    }

    public function test_inactive_organization_cannot_activate_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'activate-inactive-org'
        );

        $this->createMembership($organization, $owner, 'owner');

        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $organization->update(['status' => 'inactive']);

        $today = CarbonImmutable::now('Africa/Nairobi')->toDateString();

        $this->expectException(AuthorizationException::class);

        $this->activate(
            $organization,
            $lease,
            $owner,
            $today
        );
    }
}
