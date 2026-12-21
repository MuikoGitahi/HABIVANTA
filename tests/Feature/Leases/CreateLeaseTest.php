<?php

namespace Tests\Feature\Leases;

use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreateLeaseTest extends TestCase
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

    private function createProperty(Organization $organization): Property
    {
        return $organization->properties()->create([
            'name' => 'Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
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

    private function createUnit(Property $property): Unit
    {
        return $property->units()->create([
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'market_rent' => 15000,
            'deposit_required' => 15000,
            'status' => 'available',
        ]);
    }

    private function validLeaseData(Tenant $tenant, Unit $unit): array
    {
        return [
            'tenant_id' => $tenant->id,
            'unit_id' => $unit->id,
            'lease_type' => Lease::TYPE_RESIDENTIAL,
            'lease_term' => Lease::TERM_FIXED,
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'rent_amount' => 15000,
            'currency' => 'KES',
            'billing_frequency' => Lease::BILLING_MONTHLY,
            'rent_due_day' => 1,
            'due_at_month_end' => false,
            'deposit_required' => 15000,
        ];
    }

    public function test_fixed_term_lease_is_created_successfully(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-one');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $lease = app(CreateLease::class)->handle(
            $organization,
            $this->validLeaseData($tenant, $unit)
        );

        $this->assertInstanceOf(Lease::class, $lease);

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'organization_id' => $organization->id,
            'tenant_id' => $tenant->id,
            'unit_id' => $unit->id,
            'lease_type' => 'residential',
            'lease_term' => 'fixed',
            'rent_amount' => 15000,
            'currency' => 'KES',
            'status' => 'draft',
        ]);

        $this->assertNotEmpty($lease->lease_reference);
        $this->assertNull($lease->approved_by);
        $this->assertNull($lease->approved_at);
    }

    public function test_open_ended_lease_is_created_successfully(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-two');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);
        $data['lease_term'] = Lease::TERM_OPEN_ENDED;
        $data['end_date'] = null;

        $lease = app(CreateLease::class)->handle($organization, $data);

        $this->assertSame(Lease::TERM_OPEN_ENDED, $lease->lease_term);
        $this->assertNull($lease->end_date);
        $this->assertSame(Lease::STATUS_DRAFT, $lease->status);
    }

    public function test_lease_is_automatically_assigned_to_the_correct_organization(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-three');
        $otherOrganization = $this->createOrganization($owner, 'lease-test-four');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);
        $data['organization_id'] = $otherOrganization->id;

        $lease = app(CreateLease::class)->handle($organization, $data);

        $this->assertSame($organization->id, $lease->organization_id);
        $this->assertNotSame($otherOrganization->id, $lease->organization_id);
    }

    public function test_submitted_status_and_approval_fields_cannot_be_used(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-five');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);
        $data['status'] = Lease::STATUS_ACTIVE;
        $data['approved_by'] = $owner->id;
        $data['approved_at'] = now();

        $lease = app(CreateLease::class)->handle($organization, $data);

        $this->assertSame(Lease::STATUS_DRAFT, $lease->status);
        $this->assertNull($lease->approved_by);
        $this->assertNull($lease->approved_at);
    }

    public function test_tenant_from_another_organization_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-six');
        $otherOrganization = $this->createOrganization($owner, 'lease-test-seven');
        $tenant = $this->createTenant($otherOrganization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);

        $this->expectException(ModelNotFoundException::class);

        app(CreateLease::class)->handle($organization, $data);
    }

    public function test_unit_from_another_organization_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-eight');
        $otherOrganization = $this->createOrganization($owner, 'lease-test-nine');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($otherOrganization));

        $data = $this->validLeaseData($tenant, $unit);

        $this->expectException(ModelNotFoundException::class);

        app(CreateLease::class)->handle($organization, $data);
    }

    public function test_fixed_term_lease_requires_an_end_date(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-ten');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);
        $data['end_date'] = null;

        try {
            app(CreateLease::class)->handle($organization, $data);
            $this->fail('A fixed-term lease must have an end date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('end_date', $exception->errors());
        }
    }

    public function test_end_date_must_be_after_start_date(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-eleven');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);
        $data['end_date'] = $data['start_date'];

        try {
            app(CreateLease::class)->handle($organization, $data);
            $this->fail('The end date must be after the start date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('end_date', $exception->errors());
        }
    }

    public function test_open_ended_lease_cannot_have_an_end_date(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-twelve');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);
        $data['lease_term'] = Lease::TERM_OPEN_ENDED;

        try {
            app(CreateLease::class)->handle($organization, $data);
            $this->fail('An open-ended lease cannot have an end date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('end_date', $exception->errors());
        }
    }

    public function test_invalid_rent_amount_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-thirteen');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);
        $data['rent_amount'] = 0;

        try {
            app(CreateLease::class)->handle($organization, $data);
            $this->fail('Rent must be greater than zero.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rent_amount', $exception->errors());
        }
    }

    public function test_invalid_billing_frequency_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-fourteen');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = $this->validLeaseData($tenant, $unit);
        $data['billing_frequency'] = 'daily';

        try {
            app(CreateLease::class)->handle($organization, $data);
            $this->fail('Invalid billing frequency should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('billing_frequency', $exception->errors());
        }
    }

    public function test_maintenance_unit_cannot_receive_a_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-fifteen');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $unit->update(['status' => 'maintenance']);

        $data = $this->validLeaseData($tenant, $unit);

        $this->expectException(ModelNotFoundException::class);

        app(CreateLease::class)->handle($organization, $data);
    }

    public function test_renewal_must_use_the_same_tenant_and_unit(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-sixteen');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $original = app(CreateLease::class)->handle(
            $organization,
            $this->validLeaseData($tenant, $unit)
        );

        $original->status = Lease::STATUS_APPROVED;
        $original->save();

        $otherTenant = $this->createTenant($organization);
        $data = $this->validLeaseData($otherTenant, $unit);
        $data['renewed_from_lease_id'] = $original->id;

        try {
            app(CreateLease::class)->handle($organization, $data);
            $this->fail('A renewal must use the original tenant.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'renewed_from_lease_id',
                $exception->errors()
            );
        }
    }

    public function test_renewal_is_linked_to_previous_lease(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner, 'lease-test-seventeen');
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $original = app(CreateLease::class)->handle(
            $organization,
            $this->validLeaseData($tenant, $unit)
        );

        $original->status = Lease::STATUS_EXPIRED;
        $original->save();

        $data = $this->validLeaseData($tenant, $unit);
        $data['start_date'] = '2028-01-01';
        $data['end_date'] = '2028-12-31';
        $data['renewed_from_lease_id'] = $original->id;

        $renewal = app(CreateLease::class)->handle($organization, $data);

        $this->assertSame($original->id, $renewal->renewed_from_lease_id);
        $this->assertSame($original->id, $renewal->renewedFrom->id);

        $this->assertDatabaseHas('leases', [
            'id' => $renewal->id,
            'renewed_from_lease_id' => $original->id,
            'status' => Lease::STATUS_DRAFT,
        ]);
    }

    private function createLeaseForAnchorTest(array $overrides = []): Lease
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            str_replace('.', '-', uniqid('anchor-test-', true))
        );
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($this->createProperty($organization));

        $data = array_merge(
            $this->validLeaseData($tenant, $unit),
            $overrides
        );

        return app(CreateLease::class)->handle($organization, $data);
    }

    public function test_weekly_lease_uses_commencement_date_as_billing_anchor(): void
    {
        $lease = $this->createLeaseForAnchorTest([
            'start_date' => '2027-01-15',
            'billing_frequency' => Lease::BILLING_WEEKLY,
        ]);

        $this->assertSame('2027-01-15', $lease->first_recurring_due_date->toDateString());
    }

    public function test_monthly_lease_uses_next_due_date_when_due_day_precedes_commencement(): void
    {
        $lease = $this->createLeaseForAnchorTest([
            'start_date' => '2027-01-15',
            'rent_due_day' => 1,
        ]);

        $this->assertSame('2027-02-01', $lease->first_recurring_due_date->toDateString());
    }

    public function test_monthly_lease_uses_due_date_on_or_after_commencement(): void
    {
        $lease = $this->createLeaseForAnchorTest([
            'start_date' => '2027-01-10',
            'rent_due_day' => 15,
        ]);

        $this->assertSame('2027-01-15', $lease->first_recurring_due_date->toDateString());
    }

    public function test_month_end_anchor_handles_leap_year_february(): void
    {
        $lease = $this->createLeaseForAnchorTest([
            'start_date' => '2028-02-10',
            'end_date' => '2028-12-31',
            'due_at_month_end' => true,
        ]);

        $this->assertSame('2028-02-29', $lease->first_recurring_due_date->toDateString());
    }

    public function test_quarterly_semi_annual_and_annual_leases_use_first_applicable_due_date(): void
    {
        foreach ([
            Lease::BILLING_QUARTERLY,
            Lease::BILLING_SEMI_ANNUALLY,
            Lease::BILLING_ANNUALLY,
        ] as $frequency) {
            $lease = $this->createLeaseForAnchorTest([
                'start_date' => '2027-01-20',
                'rent_due_day' => 15,
                'billing_frequency' => $frequency,
            ]);

            $this->assertSame(
                '2027-02-15',
                $lease->first_recurring_due_date->toDateString(),
                "Incorrect initial anchor for billing frequency: {$frequency}"
            );
        }
    }

    public function test_client_cannot_override_first_recurring_due_date(): void
    {
        $lease = $this->createLeaseForAnchorTest([
            'start_date' => '2027-01-01',
            'first_recurring_due_date' => '2030-06-15',
        ]);

        $this->assertSame('2027-01-01', $lease->first_recurring_due_date->toDateString());
    }
}