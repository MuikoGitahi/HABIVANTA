<?php

namespace Tests\Feature\Properties;

use App\Actions\Properties\CreateProperty;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreatePropertyTest extends TestCase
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

    public function test_property_is_created_successfully(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'test-org-one');

        $property = app(CreateProperty::class)->handle($organization, [
            'name' => 'Sunrise Apartments',
            'property_type' => 'residential',
            'address_line' => 'Kenyatta Avenue',
            'town' => 'Nakuru',
            'county' => 'Nakuru',
        ]);

        $this->assertInstanceOf(Property::class, $property);

        $this->assertDatabaseHas('properties', [
            'id' => $property->id,
            'name' => 'Sunrise Apartments',
            'property_type' => 'residential',
            'organization_id' => $organization->id,
            'country' => 'Kenya',
            'status' => 'active',
        ]);
    }

    public function test_property_is_automatically_assigned_to_the_correct_organization(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'test-org-two');

        $property = app(CreateProperty::class)->handle($organization, [
            'name' => 'Green Valley Apartments',
            'property_type' => 'residential',
        ]);

        $this->assertSame(
            $organization->id,
            $property->organization_id
        );

        $this->assertTrue(
            $organization->properties()->whereKey($property->id)->exists()
        );
    }

    public function test_submitted_organization_id_cannot_override_property_ownership(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization($owner, 'test-org-three');

        $otherOrganization = Organization::create([
            'name' => 'Other Organization',
            'slug' => 'other-test-org',
            'created_by' => $owner->id,
            'status' => 'active',
        ]);

        $property = app(CreateProperty::class)->handle($organization, [
            'name' => 'Secure Property',
            'property_type' => 'commercial',
            'organization_id' => $otherOrganization->id,
        ]);

        $this->assertSame(
            $organization->id,
            $property->organization_id
        );

        $this->assertNotSame(
            $otherOrganization->id,
            $property->organization_id
        );
    }

    public function test_invalid_property_type_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'test-org-four');

        try {
            app(CreateProperty::class)->handle($organization, [
                'name' => 'Invalid Property',
                'property_type' => 'industrial',
            ]);

            $this->fail('An invalid property type should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'property_type',
                $exception->errors()
            );
        }
    }

    public function test_missing_property_name_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'test-org-five');

        try {
            app(CreateProperty::class)->handle($organization, [
                'property_type' => 'residential',
            ]);

            $this->fail('A missing property name should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'name',
                $exception->errors()
            );
        }
    }
}
