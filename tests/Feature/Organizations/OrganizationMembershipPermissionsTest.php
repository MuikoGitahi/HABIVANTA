<?php

namespace Tests\Feature\Organizations;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationMembershipPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private function createMembership(
        string $role,
        string $status = 'active'
    ): OrganizationMembership {
        $user = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Test Organization',
            'slug' => 'test-organization-' . $user->id,
            'created_by' => $user->id,
            'status' => 'active',
        ]);

        return OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => $status,
            'joined_at' => now(),
        ]);
    }

    public function test_owner_has_all_organization_permissions(): void
    {
        $membership = $this->createMembership('owner');

        $this->assertTrue($membership->isOwner());
        $this->assertTrue($membership->canManageLeases());
        $this->assertTrue($membership->canApproveLeases());
        $this->assertTrue($membership->canManageOrganization());
        $this->assertTrue($membership->canManageMemberships());
    }

    public function test_admin_can_manage_leases_and_organization(): void
    {
        $membership = $this->createMembership('admin');

        $this->assertTrue($membership->isAdmin());
        $this->assertTrue($membership->canManageLeases());
        $this->assertTrue($membership->canApproveLeases());
        $this->assertTrue($membership->canManageOrganization());
        $this->assertTrue($membership->canManageMemberships());
    }

    public function test_manager_can_approve_leases_but_cannot_manage_organization(): void
    {
        $membership = $this->createMembership('manager');

        $this->assertTrue($membership->isManager());
        $this->assertTrue($membership->canManageLeases());
        $this->assertTrue($membership->canApproveLeases());
        $this->assertFalse($membership->canManageOrganization());
        $this->assertFalse($membership->canManageMemberships());
    }

    public function test_regular_member_cannot_approve_leases_or_manage_organization(): void
    {
        $membership = $this->createMembership('member');

        $this->assertFalse($membership->canManageLeases());
        $this->assertFalse($membership->canApproveLeases());
        $this->assertFalse($membership->canManageOrganization());
        $this->assertFalse($membership->canManageMemberships());
    }

    public function test_inactive_membership_has_no_permissions(): void
    {
        $membership = $this->createMembership('owner', 'inactive');

        $this->assertFalse($membership->isActive());
        $this->assertFalse($membership->isOwner());
        $this->assertFalse($membership->canManageLeases());
        $this->assertFalse($membership->canApproveLeases());
        $this->assertFalse($membership->canManageOrganization());
        $this->assertFalse($membership->canManageMemberships());
    }

    public function test_unknown_role_is_denied_all_permissions(): void
    {
        $membership = $this->createMembership('unknown_role');

        $this->assertFalse($membership->isOwner());
        $this->assertFalse($membership->isAdmin());
        $this->assertFalse($membership->isManager());
        $this->assertFalse($membership->canManageLeases());
        $this->assertFalse($membership->canApproveLeases());
        $this->assertFalse($membership->canManageOrganization());
        $this->assertFalse($membership->canManageMemberships());
    }
}