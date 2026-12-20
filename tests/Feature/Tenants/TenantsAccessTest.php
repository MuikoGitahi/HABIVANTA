<?php

namespace Tests\Feature\Tenants;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantsAccessTest extends TestCase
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

    private function createIndividualTenant(
        Organization $organization,
        string $firstName,
        string $phone
    ): Tenant {
        return $organization->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => $firstName,
            'last_name' => 'Kamau',
            'phone' => $phone,
            'status' => 'active',
        ]);
    }

    public function test_active_member_can_access_their_organizations_tenants_page(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenants-workspace'
        );

        $this->createIndividualTenant(
            $organization,
            'John',
            '+254712345678'
        );

        $response = $this->actingAs($owner)
            ->get(route('organizations.tenants.index', $organization->slug));

        $response->assertOk()
            ->assertSee('Tenants')
            ->assertSee('John Kamau')
            ->assertSee('+254712345678');
    }

    public function test_non_member_cannot_access_another_organizations_tenants_page(): void
    {
        $owner = User::factory()->create();
        $nonMember = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'protected-tenants'
        );

        $this->createIndividualTenant(
            $organization,
            'Private',
            '+254711111111'
        );

        $response = $this->actingAs($nonMember)
            ->get(route('organizations.tenants.index', $organization->slug));

        $response->assertForbidden();
    }

    public function test_inactive_member_cannot_access_tenants_page(): void
    {
        $owner = User::factory()->create();
        $inactiveMember = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'inactive-member-tenants'
        );

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $inactiveMember->id,
            'role' => 'manager',
            'status' => 'inactive',
            'joined_at' => now(),
        ]);

        $response = $this->actingAs($inactiveMember)
            ->get(route('organizations.tenants.index', $organization->slug));

        $response->assertForbidden();
    }

    public function test_tenants_page_does_not_display_another_organizations_tenants(): void
    {
        $firstOwner = User::factory()->create();
        $secondOwner = User::factory()->create();

        $firstOrganization = $this->createOrganization(
            $firstOwner,
            'first-tenants-workspace'
        );

        $secondOrganization = $this->createOrganization(
            $secondOwner,
            'second-tenants-workspace'
        );

        $this->createIndividualTenant(
            $firstOrganization,
            'First Tenant',
            '+254711111111'
        );

        $this->createIndividualTenant(
            $secondOrganization,
            'Secret Tenant',
            '+254722222222'
        );

        $response = $this->actingAs($firstOwner)
            ->get(route(
                'organizations.tenants.index',
                $firstOrganization->slug
            ));

        $response->assertOk()
            ->assertSee('First Tenant Kamau')
            ->assertDontSee('Secret Tenant')
            ->assertDontSee('+254722222222');
    }

    public function test_inactive_organization_tenants_page_cannot_be_accessed(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'inactive-tenants-workspace'
        );

        $organization->update([
            'status' => 'inactive',
        ]);

        $response = $this->actingAs($owner)
            ->get(route('organizations.tenants.index', $organization->slug));

        $response->assertNotFound();
    }

    public function test_guest_is_redirected_to_login_from_tenants_page(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'guest-tenants-workspace'
        );

        $response = $this->get(
            route('organizations.tenants.index', $organization->slug)
        );

        $response->assertRedirect(route('login'));
    }
}