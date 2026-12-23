<?php

namespace Tests\Feature\Units;

use App\Actions\Units\UpdateUnit;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OccupiedUnitUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function createTestUnit(string $status = 'available'): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Test Organization',
            'slug' => 'occupied-update-test',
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

        $property = $organization->properties()->create([
            'name' => 'Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);

        $unit = $property->units()->create([
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'status' => $status,
            'market_rent' => 15000,
        ]);

        return [$owner, $organization, $unit];
    }

    public function test_available_unit_can_be_changed_to_another_operational_status(): void
    {
        [$owner, $organization, $unit] = $this->createTestUnit();

        $this->actingAs($owner);

        $updated = app(UpdateUnit::class)->handle(
            $organization,
            $unit,
            [
                'unit_number' => 'A01',
                'unit_type' => 'two_bedroom',
                'floor' => 'Second Floor',
                'bedrooms' => 2,
                'bathrooms' => 1,
                'area_sqm' => 80,
                'market_rent' => 20000,
                'deposit_required' => 20000,
                'status' => 'maintenance',
                'description' => 'Updated unit.',
            ]
        );

        $this->assertSame('maintenance', $updated->status);
        $this->assertSame('two_bedroom', $updated->unit_type);
        $this->assertSame('Second Floor', $updated->floor);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'maintenance',
            'unit_type' => 'two_bedroom',
            'floor' => 'Second Floor',
        ]);
    }

    public function test_available_unit_cannot_be_manually_changed_to_occupied(): void
    {
        [$owner, $organization, $unit] = $this->createTestUnit();

        $this->actingAs($owner);

        try {
            app(UpdateUnit::class)->handle(
                $organization,
                $unit,
                [
                    'unit_number' => 'A01',
                    'unit_type' => 'one_bedroom',
                    'status' => 'occupied',
                ]
            );

            $this->fail('An available unit must not be manually marked occupied.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'status' => 'available',
        ]);
    }

    public function test_database_rejects_creation_of_a_unit_with_occupied_status(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped(
                'The units status CHECK constraint is PostgreSQL-specific.'
            );
        }

        [, , $unit] = $this->createTestUnit();

        $this->expectException(QueryException::class);

        $unit->property->units()->create([
            'unit_number' => 'A02',
            'unit_type' => 'one_bedroom',
            'status' => 'occupied',
            'market_rent' => 15000,
        ]);
    }
}