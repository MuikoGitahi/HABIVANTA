<?php

namespace Tests\Feature\Units;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Property;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnitsAccessTest extends TestCase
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

    private function createProperty(
        Organization $organization,
        string $name
    ): Property {
        return $organization->properties()->create([
            'name' => $name,
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);
    }

    private function createUnit(
        Property $property,
        string $unitNumber
    ): Unit {
        return $property->units()->create([
            'unit_number' => $unitNumber,
            'unit_type' => 'one_bedroom',
            'status' => 'available',
            'market_rent' => 15000,
        ]);
    }

    public function test_active_member_can_access_their_organizations_units_page(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'units-workspace'
        );

        $property = $this->createProperty(
            $organization,
            'TerryMartins Suites'
        );

        $this->createUnit($property, 'A101');

        $response = $this->actingAs($owner)
            ->get(route('organizations.units.index', $organization->slug));

        $response->assertOk()
            ->assertSee('Units')
            ->assertSee('TerryMartins Suites')
            ->assertSee('A101');
    }

    public function test_non_member_cannot_access_another_organizations_units_page(): void
    {
        $owner = User::factory()->create();
        $nonMember = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'protected-units'
        );

        $property = $this->createProperty(
            $organization,
            'Private Property'
        );

        $this->createUnit($property, 'A101');

        $response = $this->actingAs($nonMember)
            ->get(route('organizations.units.index', $organization->slug));

        $response->assertForbidden();
    }

    public function test_inactive_member_cannot_access_units_page(): void
    {
        $owner = User::factory()->create();
        $inactiveMember = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'inactive-member-units'
        );

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $inactiveMember->id,
            'role' => 'manager',
            'status' => 'inactive',
            'joined_at' => now(),
        ]);

        $response = $this->actingAs($inactiveMember)
            ->get(route('organizations.units.index', $organization->slug));

        $response->assertForbidden();
    }

    public function test_units_page_does_not_display_another_organizations_units(): void
    {
        $firstOwner = User::factory()->create();
        $secondOwner = User::factory()->create();

        $firstOrganization = $this->createOrganization(
            $firstOwner,
            'first-units-workspace'
        );

        $secondOrganization = $this->createOrganization(
            $secondOwner,
            'second-units-workspace'
        );

        $firstProperty = $this->createProperty(
            $firstOrganization,
            'First Organization Property'
        );

        $secondProperty = $this->createProperty(
            $secondOrganization,
            'Second Organization Property'
        );

        $this->createUnit($firstProperty, 'FIRST-A101');
        $this->createUnit($secondProperty, 'SECRET-B201');

        $response = $this->actingAs($firstOwner)
            ->get(route(
                'organizations.units.index',
                $firstOrganization->slug
            ));

        $response->assertOk()
            ->assertSee('FIRST-A101')
            ->assertSee('First Organization Property')
            ->assertDontSee('SECRET-B201')
            ->assertDontSee('Second Organization Property');
    }

    public function test_inactive_organization_units_page_cannot_be_accessed(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'inactive-units-workspace'
        );

        $organization->update([
            'status' => 'inactive',
        ]);

        $response = $this->actingAs($owner)
            ->get(route('organizations.units.index', $organization->slug));

        $response->assertNotFound();
    }

    public function test_guest_is_redirected_to_login_from_units_page(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'guest-units-workspace'
        );

        $response = $this->get(
            route('organizations.units.index', $organization->slug)
        );

        $response->assertRedirect(route('login'));
    }
}
