<?php

namespace Tests\Feature\Portfolio;

use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\LeaseActivation;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\Portfolio\PortfolioOccupancyService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PortfolioOccupancyServiceTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $today;

    private int $unitNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->today = CarbonImmutable::parse(
            '2026-12-23',
            'Africa/Nairobi'
        );

        CarbonImmutable::setTestNow($this->today);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function createOrganization(): Organization
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Test Organization',
            'slug' => 'test-organization-' . uniqid(),
            'created_by' => $owner->id,
            'status' => 'active',
            'timezone' => 'Africa/Nairobi',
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

    private function createTenant(
        Organization $organization
    ): Tenant {
        return $organization->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'status' => 'active',
        ]);
    }

    private function createProperty(
        Organization $organization,
        string $status = 'active'
    ) {
        return $organization->properties()->create([
            'name' => 'Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => $status,
        ]);
    }

    private function createUnit(
        Organization $organization,
        string $status = 'available',
        ?string $propertyStatus = 'active'
    ): Unit {
        $property = $this->createProperty(
            $organization,
            $propertyStatus
        );

        $this->unitNumber++;

        return $property->units()->create([
            'unit_number' => 'A' . str_pad(
                (string) $this->unitNumber,
                3,
                '0',
                STR_PAD_LEFT
            ),
            'unit_type' => 'one_bedroom',
            'market_rent' => 15000,
            'deposit_required' => 15000,
            'status' => $status,
        ]);
    }

    private function createLease(
        Organization $organization,
        Unit $unit,
        string $startDate,
        ?string $endDate,
        string $status = Lease::STATUS_APPROVED
    ): Lease {
        $tenant = $this->createTenant($organization);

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

        $lease->forceFill([
            'status' => $status,
        ])->save();

        return $lease->refresh();
    }

    private function activateLease(
        Lease $lease,
        string $possessionDate
    ): LeaseActivation {
        return LeaseActivation::create([
            'lease_id' => $lease->id,
            'activated_by' => null,
            'activated_at' => now(),
            'possession_date' => $possessionDate,
            'notes' => null,
        ]);
    }

    private function occupancy(
        Organization $organization
    ): array {
        return app(PortfolioOccupancyService::class)
            ->calculate($organization);
    }

    public function test_current_approved_lease_counts_as_reserved(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $this->createLease(
            $organization,
            $unit,
            '2026-12-01',
            '2027-11-30'
        );

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(1, $result['reserved_units']);
        $this->assertSame(0, $result['vacant_units']);
        $this->assertSame(0.0, $result['occupancy_rate']);
    }

    public function test_approved_lease_remains_reserved_after_contractual_end_date(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $this->createLease(
            $organization,
            $unit,
            '2025-01-01',
            '2025-12-31'
        );

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(1, $result['reserved_units']);
        $this->assertSame(0, $result['vacant_units']);
    }

    public function test_current_active_lease_counts_as_occupied(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $unit,
            '2026-12-01',
            '2027-11-30',
            Lease::STATUS_ACTIVE
        );

        $this->activateLease($lease, '2026-12-10');

        $result = $this->occupancy($organization);

        $this->assertSame(1, $result['occupied_units']);
        $this->assertSame(0, $result['reserved_units']);
        $this->assertSame(0, $result['vacant_units']);
    }

    public function test_active_lease_uses_possession_date_instead_of_contractual_start_date(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $unit,
            '2026-12-01',
            '2027-11-30',
            Lease::STATUS_ACTIVE
        );

        $this->activateLease($lease, '2026-12-24');

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(1, $result['reserved_units']);
        $this->assertSame(0, $result['vacant_units']);
    }

    public function test_active_lease_without_activation_is_excluded_and_logs_warning(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->with(
                'Active lease has no activation record.',
                \Mockery::on(function (array $context): bool {
                    return isset(
                        $context['lease_id'],
                        $context['organization_id']
                    );
                })
            );

        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $this->createLease(
            $organization,
            $unit,
            '2026-12-01',
            '2027-11-30',
            Lease::STATUS_ACTIVE
        );

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(0, $result['reserved_units']);
        $this->assertSame(1, $result['vacant_units']);
    }

    public function test_future_approved_lease_counts_as_reserved(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $this->createLease(
            $organization,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(1, $result['reserved_units']);
        $this->assertSame(0, $result['vacant_units']);
        $this->assertSame(0.0, $result['occupancy_rate']);
    }

    public function test_multiple_approved_leases_for_same_unit_count_as_one_reservation(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $this->createLease(
            $organization,
            $unit,
            '2026-01-01',
            '2026-12-31'
        );

        $this->createLease(
            $organization,
            $unit,
            '2027-01-01',
            '2027-12-31'
        );

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(1, $result['reserved_units']);
        $this->assertSame(0, $result['vacant_units']);
    }

    public function test_terminated_lease_counts_as_occupied_only_through_actual_end_date(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $lease = $this->createLease(
            $organization,
            $unit,
            '2026-01-01',
            '2027-12-31',
            Lease::STATUS_TERMINATED
        );

        $this->activateLease($lease, '2026-01-01');

        $lease->forceFill([
            'actual_end_date' => '2026-12-23',
        ])->save();

        $result = $this->occupancy($organization);

        $this->assertSame(1, $result['occupied_units']);

        $lease->forceFill([
            'actual_end_date' => '2026-12-22',
        ])->save();

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(1, $result['vacant_units']);
    }

    public function test_terminated_lease_without_activation_history_does_not_count_as_occupied(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $this->createLease(
            $organization,
            $unit,
            '2026-01-01',
            '2027-12-31',
            Lease::STATUS_TERMINATED
        );

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(0, $result['reserved_units']);
        $this->assertSame(1, $result['vacant_units']);
    }

    public function test_expired_lease_does_not_count_as_occupied_or_reserved(): void
    {
        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $this->createLease(
            $organization,
            $unit,
            '2026-12-01',
            '2027-11-30',
            Lease::STATUS_EXPIRED
        );

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(0, $result['reserved_units']);
        $this->assertSame(1, $result['vacant_units']);
    }

    public function test_maintenance_and_inactive_units_are_counted_separately(): void
    {
        $organization = $this->createOrganization();

        $this->createUnit($organization, 'maintenance');
        $this->createUnit($organization, 'maintenance');
        $this->createUnit($organization, 'inactive');
        $this->createUnit($organization, 'available');

        $result = $this->occupancy($organization);

        $this->assertSame(4, $result['total_units']);
        $this->assertSame(1, $result['rentable_units']);
        $this->assertSame(2, $result['maintenance_units']);
        $this->assertSame(1, $result['inactive_units']);
        $this->assertSame(3, $result['unavailable_units']);
        $this->assertSame(1, $result['vacant_units']);
        $this->assertSame(0, $result['occupied_units']);
    }

    public function test_units_in_inactive_properties_are_excluded(): void
    {
        $organization = $this->createOrganization();

        $this->createUnit($organization);
        $this->createUnit(
            $organization,
            'available',
            'inactive'
        );

        $result = $this->occupancy($organization);

        $this->assertSame(1, $result['total_units']);
        $this->assertSame(1, $result['rentable_units']);
        $this->assertSame(1, $result['vacant_units']);
    }

    public function test_units_without_qualifying_leases_are_vacant(): void
    {
        $organization = $this->createOrganization();

        $this->createUnit($organization);
        $this->createUnit($organization);

        $result = $this->occupancy($organization);

        $this->assertSame(2, $result['total_units']);
        $this->assertSame(2, $result['vacant_units']);
        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(0, $result['reserved_units']);
    }

    public function test_empty_portfolio_returns_zero_occupancy(): void
    {
        $organization = $this->createOrganization();

        $result = $this->occupancy($organization);

        $this->assertSame(0, $result['total_units']);
        $this->assertSame(0, $result['rentable_units']);
        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(0, $result['reserved_units']);
        $this->assertSame(0, $result['vacant_units']);
        $this->assertSame(0, $result['maintenance_units']);
        $this->assertSame(0, $result['inactive_units']);
        $this->assertSame(0, $result['unavailable_units']);
        $this->assertSame(0.0, $result['occupancy_rate']);
    }

    public function test_all_unit_classifications_reconcile_with_total_units(): void
    {
        $organization = $this->createOrganization();

        $occupied = $this->createUnit($organization);
        $reserved = $this->createUnit($organization);

        $this->createUnit($organization);
        $this->createUnit($organization, 'maintenance');
        $this->createUnit($organization, 'inactive');

        $activeLease = $this->createLease(
            $organization,
            $occupied,
            '2026-01-01',
            '2027-12-31',
            Lease::STATUS_ACTIVE
        );

        $this->activateLease($activeLease, '2026-01-01');

        $this->createLease(
            $organization,
            $reserved,
            '2027-01-01',
            '2027-12-31'
        );

        $result = $this->occupancy($organization);

        $classifiedUnits =
            $result['occupied_units']
            + $result['reserved_units']
            + $result['vacant_units']
            + $result['maintenance_units']
            + $result['inactive_units'];

        $this->assertSame(
            $result['total_units'],
            $classifiedUnits
        );

        $this->assertSame(5, $result['total_units']);
        $this->assertSame(1, $result['occupied_units']);
        $this->assertSame(1, $result['reserved_units']);
        $this->assertSame(1, $result['vacant_units']);
        $this->assertSame(1, $result['maintenance_units']);
        $this->assertSame(1, $result['inactive_units']);
        $this->assertSame(2, $result['unavailable_units']);
    }

    public function test_occupancy_uses_organization_timezone(): void
    {
        CarbonImmutable::setTestNow(
            CarbonImmutable::parse(
                '2026-12-22 21:30:00',
                'UTC'
            )
        );

        $organization = $this->createOrganization();
        $unit = $this->createUnit($organization);

        $this->createLease(
            $organization,
            $unit,
            '2026-12-23',
            '2027-12-22'
        );

        $result = $this->occupancy($organization);

        $this->assertSame('2026-12-23', $result['date']);
        $this->assertSame('Africa/Nairobi', $result['timezone']);
        $this->assertSame(0, $result['occupied_units']);
        $this->assertSame(1, $result['reserved_units']);
    }
}
