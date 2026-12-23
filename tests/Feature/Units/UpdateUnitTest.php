<?php

namespace Tests\Feature\Units;

use App\Actions\Leases\ApproveLease;
use App\Actions\Leases\CreateLease;
use App\Actions\Leases\SubmitLeaseForApproval;
use App\Actions\Units\UpdateUnit;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class UpdateUnitTest extends TestCase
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

    private function createProperty(Organization $organization): Property
    {
        return $organization->properties()->create([
            'name' => 'Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);
    }

    private function createUnit(Property $property): Unit
    {
        return $property->units()->create([
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'floor' => 'First Floor',
            'bedrooms' => 1,
            'bathrooms' => 1,
            'area_sqm' => 65.50,
            'market_rent' => 15000,
            'deposit_required' => 15000,
            'status' => 'available',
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

    private function createApprovedLease(
        Organization $organization,
        User $actor,
        Tenant $tenant,
        Unit $unit,
        string $startDate,
        ?string $endDate
    ): Lease {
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

        $lease = app(SubmitLeaseForApproval::class)->handle(
            $organization,
            $lease,
            $actor
        );

        return app(ApproveLease::class)->handle(
            $organization,
            $lease,
            $actor
        );
    }

    private function update(
        Organization $organization,
        Unit $unit,
        User $actor,
        array $overrides = []
    ): Unit {
        $this->actingAs($actor);

        return app(UpdateUnit::class)->handle(
            $organization,
            $unit,
            array_merge([
                'unit_number' => 'A01',
                'unit_type' => 'one_bedroom',
                'floor' => 'Second Floor',
                'bedrooms' => 2,
                'bathrooms' => 1,
                'area_sqm' => 75.50,
                'market_rent' => 18000,
                'deposit_required' => 18000,
                'status' => 'available',
                'description' => 'Updated unit details.',
            ], $overrides)
        );
    }

    public function test_owner_can_update_unit(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-owner');
        $property = $this->createProperty($organization);
        $unit = $this->createUnit($property);

        $updated = $this->update($organization, $unit, $owner);

        $this->assertSame('Second Floor', $updated->floor);
        $this->assertSame('2', (string) $updated->bedrooms);
        $this->assertSame('18000.00', $updated->market_rent);
        $this->assertSame('Updated unit details.', $updated->description);

        $this->assertDatabaseHas('units', [
            'id' => $unit->id,
            'floor' => 'Second Floor',
            'market_rent' => 18000,
            'status' => 'available',
        ]);
    }

    public function test_admin_can_update_unit(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();

        $organization = $this->createOrganization($owner, 'update-admin');
        $this->createMembership($organization, $admin, 'admin');

        $unit = $this->createUnit($this->createProperty($organization));

        $updated = $this->update($organization, $unit, $admin, [
            'unit_number' => 'A02',
        ]);

        $this->assertSame('A02', $updated->unit_number);
    }

    public function test_manager_can_update_unit(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();

        $organization = $this->createOrganization($owner, 'update-manager');
        $this->createMembership($organization, $manager, 'manager');

        $unit = $this->createUnit($this->createProperty($organization));

        $updated = $this->update($organization, $unit, $manager, [
            'unit_number' => 'A03',
        ]);

        $this->assertSame('A03', $updated->unit_number);
    }

    public function test_regular_member_cannot_update_unit(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();

        $organization = $this->createOrganization($owner, 'update-member');
        $this->createMembership($organization, $member, 'member');

        $unit = $this->createUnit($this->createProperty($organization));

        $this->expectException(HttpException::class);

        $this->update($organization, $unit, $member);
    }

    public function test_inactive_member_cannot_update_unit(): void
    {
        $owner = User::factory()->create();
        $manager = User::factory()->create();

        $organization = $this->createOrganization($owner, 'update-inactive');
        $this->createMembership($organization, $manager, 'manager', 'inactive');

        $unit = $this->createUnit($this->createProperty($organization));

        $this->expectException(HttpException::class);

        $this->update($organization, $unit, $manager);
    }

    public function test_accountant_cannot_update_unit(): void
    {
        $owner = User::factory()->create();
        $accountant = User::factory()->create();

        $organization = $this->createOrganization($owner, 'update-accountant');
        $this->createMembership($organization, $accountant, 'accountant');

        $unit = $this->createUnit($this->createProperty($organization));

        $this->expectException(HttpException::class);

        $this->update($organization, $unit, $accountant);
    }

    public function test_guest_cannot_update_unit(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-guest');
        $unit = $this->createUnit($this->createProperty($organization));

        auth()->logout();

        $this->expectException(HttpException::class);

        app(UpdateUnit::class)->handle($organization, $unit, [
            'unit_number' => 'A01',
        ]);
    }

    public function test_inactive_organization_cannot_update_unit(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-org-inactive');
        $unit = $this->createUnit($this->createProperty($organization));

        $organization->update(['status' => 'inactive']);

        $this->expectException(HttpException::class);

        $this->update($organization, $unit, $owner);
    }

    public function test_unit_from_another_organization_cannot_be_updated(): void
    {
        $owner = User::factory()->create();

        $firstOrganization = $this->createOrganization($owner, 'update-first');
        $secondOrganization = $this->createOrganization($owner, 'update-second');

        $unit = $this->createUnit($this->createProperty($secondOrganization));

        $this->expectException(HttpException::class);

        $this->update($firstOrganization, $unit, $owner);
    }

    public function test_unit_property_cannot_be_changed(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-property');

        $property = $this->createProperty($organization);
        $otherProperty = $organization->properties()->create([
            'name' => 'Other Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);

        $unit = $this->createUnit($property);

        $updated = $this->update($organization, $unit, $owner, [
            'property_id' => $otherProperty->id,
        ]);

        $this->assertSame($property->id, $updated->property_id);
    }

    public function test_duplicate_unit_number_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-duplicate');

        $property = $this->createProperty($organization);
        $unit = $this->createUnit($property);

        $property->units()->create([
            'unit_number' => 'A02',
            'unit_type' => 'studio',
            'status' => 'available',
        ]);

        try {
            $this->update($organization, $unit, $owner, [
                'unit_number' => 'A02',
            ]);

            $this->fail('Duplicate unit numbers should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('unit_number', $exception->errors());
        }
    }

    public function test_unit_can_be_marked_as_maintenance_without_reservations(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-maintenance');
        $unit = $this->createUnit($this->createProperty($organization));

        $updated = $this->update($organization, $unit, $owner, [
            'status' => 'maintenance',
        ]);

        $this->assertSame('maintenance', $updated->status);
    }

    public function test_current_approved_lease_prevents_maintenance_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-current-lease');

        $unit = $this->createUnit($this->createProperty($organization));
        $tenant = $this->createTenant($organization);

        $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2026-01-01',
            '2027-12-31'
        );

        try {
            $this->update($organization, $unit, $owner, [
                'status' => 'maintenance',
            ]);

            $this->fail('A current lease should prevent maintenance status.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
    }

    public function test_future_approved_lease_prevents_inactive_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-future-lease');

        $unit = $this->createUnit($this->createProperty($organization));
        $tenant = $this->createTenant($organization);

        $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2027-06-01',
            '2028-05-31'
        );

        try {
            $this->update($organization, $unit, $owner, [
                'status' => 'inactive',
            ]);

            $this->fail('A future lease should prevent inactive status.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
    }

    public function test_past_ended_lease_does_not_prevent_maintenance_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-past-lease');

        $unit = $this->createUnit($this->createProperty($organization));
        $tenant = $this->createTenant($organization);

        $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2026-01-01',
            '2026-06-30'
        );

        $updated = $this->update($organization, $unit, $owner, [
            'status' => 'maintenance',
        ]);

        $this->assertSame('maintenance', $updated->status);
    }

    public function test_open_ended_lease_prevents_inactive_status(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'update-open-lease');

        $unit = $this->createUnit($this->createProperty($organization));
        $tenant = $this->createTenant($organization);

        $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            '2027-01-01',
            null
        );

        try {
            $this->update($organization, $unit, $owner, [
                'status' => 'inactive',
            ]);

            $this->fail('An open-ended lease should prevent inactive status.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
    }
}