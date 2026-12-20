<?php

namespace Tests\Feature\Organizations;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationAccessTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(User $owner, string $slug = 'habivanta-test'): Organization
    {
        $organization = Organization::create([
            'name' => 'Habivanta Test Workspace',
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

    private function createProperty(Organization $organization, string $name): Property
    {
        return $organization->properties()->create([
            'name' => $name,
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);
    }

    public function test_active_member_can_access_organization_workspace(): void
    {
        $user = User::factory()->create();
        $organization = $this->createOrganization($user);

        $response = $this->actingAs($user)
            ->get(route('organizations.workspace', $organization->slug));

        $response->assertOk()
            ->assertSee('Habivanta Test Workspace');
    }

    public function test_non_member_cannot_access_organization_workspace(): void
    {
        $owner = User::factory()->create();
        $nonMember = User::factory()->create();

        $organization = $this->createOrganization($owner);

        $response = $this->actingAs($nonMember)
            ->get(route('organizations.workspace', $organization->slug));

        $response->assertForbidden();
    }

    public function test_inactive_member_cannot_access_organization_workspace(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();

        $organization = $this->createOrganization($owner);

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $member->id,
            'role' => 'manager',
            'status' => 'inactive',
            'joined_at' => now(),
        ]);

        $response = $this->actingAs($member)
            ->get(route('organizations.workspace', $organization->slug));

        $response->assertForbidden();
    }

    public function test_inactive_organization_cannot_be_accessed(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);

        $organization->update(['status' => 'inactive']);

        $response = $this->actingAs($owner)
            ->get(route('organizations.workspace', $organization->slug));

        $response->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get(
            route('organizations.workspace', 'habivanta-test')
        );

        $response->assertRedirect(route('login'));
    }

    public function test_active_member_can_view_their_organizations_properties(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);

        $this->createProperty($organization, 'TerryMartin Suites');

        $response = $this->actingAs($owner)
            ->get(route('organizations.properties.index', $organization->slug));

        $response->assertOk()
            ->assertSee('TerryMartin Suites');
    }

    public function test_user_cannot_view_another_organizations_properties(): void
    {
        $firstOwner = User::factory()->create();
        $secondOwner = User::factory()->create();

        $firstOrganization = $this->createOrganization($firstOwner, 'first-workspace');
        $secondOrganization = $this->createOrganization($secondOwner, 'second-workspace');

        $this->createProperty($firstOrganization, 'First Organization Property');
        $this->createProperty($secondOrganization, 'Second Organization Property');

        $response = $this->actingAs($firstOwner)
            ->get(route('organizations.properties.index', $secondOrganization->slug));

        $response->assertForbidden();
    }

    public function test_properties_page_does_not_display_another_organizations_data(): void
    {
        $firstOwner = User::factory()->create();
        $secondOwner = User::factory()->create();

        $firstOrganization = $this->createOrganization($firstOwner, 'first-workspace');
        $secondOrganization = $this->createOrganization($secondOwner, 'second-workspace');

        $this->createProperty($firstOrganization, 'First Organization Property');
        $this->createProperty($secondOrganization, 'Second Organization Property');

        $response = $this->actingAs($firstOwner)
            ->get(route('organizations.properties.index', $firstOrganization->slug));

        $response->assertOk()
            ->assertSee('First Organization Property')
            ->assertDontSee('Second Organization Property');
    }

    public function test_inactive_member_cannot_access_properties_page(): void
    {
        $owner = User::factory()->create();
        $inactiveMember = User::factory()->create();

        $organization = $this->createOrganization($owner);

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $inactiveMember->id,
            'role' => 'manager',
            'status' => 'inactive',
            'joined_at' => now(),
        ]);

        $response = $this->actingAs($inactiveMember)
            ->get(route('organizations.properties.index', $organization->slug));

        $response->assertForbidden();
    }
}
