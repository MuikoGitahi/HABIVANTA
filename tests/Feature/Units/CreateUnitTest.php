<?php

namespace Tests\Feature\Units;

use App\Actions\Units\CreateUnit;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Property;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreateUnitTest extends TestCase
{
    use RefreshDatabase;

    private function createProperty(User $owner, string $slug): Property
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

        return $organization->properties()->create([
            'name' => 'Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);
    }

    public function test_unit_is_created_successfully(): void
    {
        $owner = User::factory()->create();
        $property = $this->createProperty($owner, 'unit-test-one');

        $unit = app(CreateUnit::class)->handle($property, [
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'floor' => 'First Floor',
            'bedrooms' => 1,
            'bathrooms' => 1,
            'area_sqm' => 65.50,
            'market_rent' => 15000,
            'deposit_required' => 15000,
        ]);

        $this->assertInstanceOf(Unit::class, $unit);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'property_id' => $property->id,
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'status' => 'available',
        ]);
    }

    public function test_unit_is_automatically_assigned_to_the_correct_property(): void
    {
        $owner = User::factory()->create();
        $property = $this->createProperty($owner, 'unit-test-two');

        $unit = app(CreateUnit::class)->handle($property, [
            'unit_number' => 'B01',
            'unit_type' => 'studio',
        ]);

        $this->assertSame($property->id, $unit->property_id);

        $this->assertTrue(
            $property->units()->whereKey($unit->id)->exists()
        );
    }

    public function test_submitted_property_id_cannot_override_unit_ownership(): void
    {
        $owner = User::factory()->create();

        $property = $this->createProperty($owner, 'unit-test-three');

        $otherProperty = $this->createProperty($owner, 'unit-test-four');

        $unit = app(CreateUnit::class)->handle($property, [
            'unit_number' => 'C01',
            'unit_type' => 'office',
            'property_id' => $otherProperty->id,
        ]);

        $this->assertSame($property->id, $unit->property_id);

        $this->assertNotSame(
            $otherProperty->id,
            $unit->property_id
        );
    }

    public function test_commercial_unit_types_are_supported(): void
    {
        $owner = User::factory()->create();
        $property = $this->createProperty($owner, 'unit-test-five');

        $unit = app(CreateUnit::class)->handle($property, [
            'unit_number' => 'SHOP01',
            'unit_type' => 'shop',
            'market_rent' => 25000,
        ]);

        $this->assertSame('shop', $unit->unit_type);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'unit_type' => 'shop',
        ]);
    }

    public function test_duplicate_unit_number_within_same_property_is_rejected(): void
    {
        $owner = User::factory()->create();
        $property = $this->createProperty($owner, 'unit-test-six');

        app(CreateUnit::class)->handle($property, [
            'unit_number' => 'A01',
            'unit_type' => 'studio',
        ]);

        try {
            app(CreateUnit::class)->handle($property, [
                'unit_number' => 'A01',
                'unit_type' => 'office',
            ]);

            $this->fail('Duplicate unit numbers should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'unit_number',
                $exception->errors()
            );
        }
    }

    public function test_invalid_unit_type_is_rejected(): void
    {
        $owner = User::factory()->create();
        $property = $this->createProperty($owner, 'unit-test-seven');

        try {
            app(CreateUnit::class)->handle($property, [
                'unit_number' => 'A01',
                'unit_type' => 'penthouse',
            ]);

            $this->fail('An invalid unit type should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'unit_type',
                $exception->errors()
            );
        }
    }

    public function test_missing_unit_number_is_rejected(): void
    {
        $owner = User::factory()->create();
        $property = $this->createProperty($owner, 'unit-test-eight');

        try {
            app(CreateUnit::class)->handle($property, [
                'unit_type' => 'studio',
            ]);

            $this->fail('A missing unit number should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'unit_number',
                $exception->errors()
            );
        }
    }
}
