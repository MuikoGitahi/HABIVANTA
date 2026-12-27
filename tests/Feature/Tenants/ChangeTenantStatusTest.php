<?php

namespace Tests\Feature\Tenants;

use App\Actions\Tenants\ChangeTenantStatus;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\TenantStatusHistory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ChangeTenantStatusTest extends TestCase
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
            'role' => OrganizationMembership::ROLE_OWNER,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $organization;
    }

    private function addMembership(
        User $user,
        Organization $organization,
        string $role,
        string $status = 'active'
    ): void {
        OrganizationMembership::create([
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
            'email' => 'john@example.com',
            'status' => 'active',
        ]);
    }

    public function test_owner_can_deactivate_tenant_and_history_is_recorded(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-owner');
        $tenant = $this->createTenant($organization);

        $updatedTenant = app(ChangeTenantStatus::class)->handle(
            $organization,
            $tenant,
            $owner,
            'inactive',
            'Tenant requested account deactivation.'
        );

        $this->assertSame('inactive', $updatedTenant->status);

        $this->assertDatabaseHas('tenant_status_histories', [
            'tenant_id' => $tenant->id,
            'changed_by' => $owner->id,
            'previous_status' => 'active',
            'new_status' => 'inactive',
            'reason' => 'Tenant requested account deactivation.',
        ]);
    }

    public function test_admin_and_manager_can_change_tenant_status(): void
    {
        foreach ([
            OrganizationMembership::ROLE_ADMIN,
            OrganizationMembership::ROLE_MANAGER,
        ] as $role) {
            $owner = User::factory()->create();
            $organization = $this->createOrganization(
                $owner,
                'status-' . $role
            );

            $user = User::factory()->create();

            $this->addMembership($user, $organization, $role);

            $tenant = $this->createTenant($organization);

            app(ChangeTenantStatus::class)->handle(
                $organization,
                $tenant,
                $user,
                'inactive',
                'Deactivation approved.'
            );

            $this->assertDatabaseHas('tenants', [
                'id' => $tenant->id,
                'status' => 'inactive',
            ]);

            $this->assertDatabaseHas('tenant_status_histories', [
                'tenant_id' => $tenant->id,
                'changed_by' => $user->id,
                'new_status' => 'inactive',
            ]);
        }
    }

    public function test_member_cannot_change_tenant_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-member');

        $member = User::factory()->create();

        $this->addMembership(
            $member,
            $organization,
            OrganizationMembership::ROLE_MEMBER
        );

        $tenant = $this->createTenant($organization);

        try {
            app(ChangeTenantStatus::class)->handle(
                $organization,
                $tenant,
                $member,
                'inactive',
                'Unauthorized attempt.'
            );

            $this->fail('Expected authorization exception was not thrown.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('tenants', [
                'id' => $tenant->id,
                'status' => 'active',
            ]);

            $this->assertDatabaseCount('tenant_status_histories', 0);
        }
    }

    public function test_inactive_member_cannot_change_tenant_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-inactive-member');

        $manager = User::factory()->create();

        $this->addMembership(
            $manager,
            $organization,
            OrganizationMembership::ROLE_MANAGER,
            'inactive'
        );

        $tenant = $this->createTenant($organization);

        $this->expectException(AuthorizationException::class);

        app(ChangeTenantStatus::class)->handle(
            $organization,
            $tenant,
            $manager,
            'inactive',
            'Deactivation attempt.'
        );
    }

    public function test_deactivation_requires_a_reason(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-no-reason');
        $tenant = $this->createTenant($organization);

        try {
            app(ChangeTenantStatus::class)->handle(
                $organization,
                $tenant,
                $owner,
                'inactive'
            );

            $this->fail('Expected validation exception was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());

            $this->assertDatabaseHas('tenants', [
                'id' => $tenant->id,
                'status' => 'active',
            ]);

            $this->assertDatabaseCount('tenant_status_histories', 0);
        }
    }

    public function test_reactivation_does_not_require_a_reason(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-reactivate');
        $tenant = $this->createTenant($organization);

        $tenant->update(['status' => 'inactive']);

        $updatedTenant = app(ChangeTenantStatus::class)->handle(
            $organization,
            $tenant,
            $owner,
            'active'
        );

        $this->assertSame('active', $updatedTenant->status);

        $this->assertDatabaseHas('tenant_status_histories', [
            'tenant_id' => $tenant->id,
            'changed_by' => $owner->id,
            'previous_status' => 'inactive',
            'new_status' => 'active',
            'reason' => null,
        ]);
    }

    public function test_repeated_status_transition_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-duplicate');
        $tenant = $this->createTenant($organization);

        app(ChangeTenantStatus::class)->handle(
            $organization,
            $tenant,
            $owner,
            'inactive',
            'First deactivation.'
        );

        $this->expectException(ValidationException::class);

        app(ChangeTenantStatus::class)->handle(
            $organization,
            $tenant,
            $owner,
            'inactive',
            'Second deactivation.'
        );
    }

    public function test_tenant_from_another_organization_cannot_be_changed(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'status-original-org'
        );

        $otherOrganization = $this->createOrganization(
            $owner,
            'status-other-org'
        );

        $tenant = $this->createTenant($organization);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        app(ChangeTenantStatus::class)->handle(
            $otherOrganization,
            $tenant,
            $owner,
            'inactive',
            'Attempt to change another organization tenant.'
        );
    }

    public function test_invalid_target_status_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-invalid');
        $tenant = $this->createTenant($organization);

        $this->expectException(ValidationException::class);

        app(ChangeTenantStatus::class)->handle(
            $organization,
            $tenant,
            $owner,
            'suspended'
        );
    }

    public function test_deactivation_reason_is_trimmed_before_storage(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-trim-reason');
        $tenant = $this->createTenant($organization);

        app(ChangeTenantStatus::class)->handle(
            $organization,
            $tenant,
            $owner,
            'inactive',
            '  Tenant requested deactivation.  '
        );

        $this->assertDatabaseHas('tenant_status_histories', [
            'tenant_id' => $tenant->id,
            'reason' => 'Tenant requested deactivation.',
        ]);
    }

    public function test_history_is_not_created_when_status_change_fails(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'status-failed');
        $tenant = $this->createTenant($organization);

        try {
            app(ChangeTenantStatus::class)->handle(
                $organization,
                $tenant,
                $owner,
                'inactive',
                ''
            );

            $this->fail('Expected validation exception was not thrown.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('tenants', [
                'id' => $tenant->id,
                'status' => 'active',
            ]);

            $this->assertDatabaseCount('tenant_status_histories', 0);
        }
    }
}
