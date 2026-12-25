<?php

namespace Tests\Feature\Leases;

use App\Actions\Leases\ApproveLease;
use App\Actions\Leases\CreateLease;
use App\Actions\Leases\SubmitLeaseForApproval;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ExpireLeasesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function createOrganization(
        User $owner,
        string $slug
    ): Organization {
        $organization = Organization::create([
            'name' => 'Test Organization',
            'slug' => $slug,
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

    private function createUnit(Organization $organization): Unit
    {
        $property = $organization->properties()->create([
            'name' => 'Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);

        return $property->units()->create([
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'market_rent' => 15000,
            'deposit_required' => 15000,
            'status' => 'available',
        ]);
    }

    private function createApprovedLease(
        Organization $organization,
        User $actor,
        Tenant $tenant,
        Unit $unit,
        string $endDate
    ): Lease {
        $today = CarbonImmutable::now(
            $organization->timezone
        )->toDateString();

        $validEndDate = CarbonImmutable::parse(
            $today,
            $organization->timezone
        )->addMonth()->toDateString();

        $lease = app(CreateLease::class)->handle($organization, [
            'tenant_id' => $tenant->id,
            'unit_id' => $unit->id,
            'lease_type' => Lease::TYPE_RESIDENTIAL,
            'lease_term' => Lease::TERM_FIXED,
            'start_date' => $today,
            'end_date' => $validEndDate,
            'rent_amount' => 15000,
            'currency' => 'KES',
            'billing_frequency' => Lease::BILLING_MONTHLY,
            'rent_due_day' => 1,
            'due_at_month_end' => false,
            'deposit_required' => 15000,
        ]);

        $pending = app(SubmitLeaseForApproval::class)->handle(
            $organization,
            $lease,
            $actor
        );

        $approved = app(ApproveLease::class)->handle(
            $organization,
            $pending,
            $actor
        );

        $approved->end_date = $endDate;
        $approved->save();

        return $approved;
    }

    private function createActiveLease(
        Organization $organization,
        User $actor,
        string $endDate
    ): Lease {
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $actor,
            $tenant,
            $unit,
            $endDate
        );

        $lease->status = Lease::STATUS_ACTIVE;
        $lease->save();

        return $lease;
    }

    private function runExpiryCommand(): int
    {
        return Artisan::call('leases:expire');
    }

    public function test_lease_expires_after_its_contractual_end_date(): void
    {
        $today = CarbonImmutable::parse(
            '2026-12-24',
            'Africa/Nairobi'
        );

        CarbonImmutable::setTestNow($today);

        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'expire-past-end-date'
        );

        $yesterday = $today->subDay()->toDateString();

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $yesterday
        );

        $this->assertSame(0, $this->runExpiryCommand());

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_EXPIRED,
            'end_date' => $yesterday,
        ]);

        $this->assertDatabaseHas('lease_expirations', [
            'lease_id' => $lease->id,
            'contractual_end_date' => $yesterday,
        ]);

        $this->assertDatabaseCount('lease_expirations', 1);
    }

    public function test_lease_does_not_expire_on_its_contractual_end_date(): void
    {
        $today = CarbonImmutable::parse(
            '2026-12-24',
            'Africa/Nairobi'
        );

        CarbonImmutable::setTestNow($today);

        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'expire-on-end-date'
        );

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $today->toDateString()
        );

        $this->assertSame(0, $this->runExpiryCommand());

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_ACTIVE,
        ]);

        $this->assertDatabaseMissing('lease_expirations', [
            'lease_id' => $lease->id,
        ]);
    }

    public function test_open_ended_lease_never_expires_automatically(): void
    {
        $today = CarbonImmutable::parse(
            '2026-12-24',
            'Africa/Nairobi'
        );

        CarbonImmutable::setTestNow($today);

        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'expire-open-ended'
        );

        $yesterday = $today->subDay()->toDateString();

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $yesterday
        );

        $lease->lease_term = Lease::TERM_OPEN_ENDED;
        $lease->end_date = null;
        $lease->save();

        $this->assertSame(0, $this->runExpiryCommand());

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_ACTIVE,
            'end_date' => null,
        ]);

        $this->assertDatabaseMissing('lease_expirations', [
            'lease_id' => $lease->id,
        ]);
    }

    public function test_terminated_and_cancelled_leases_are_not_expired(): void
    {
        $today = CarbonImmutable::parse(
            '2026-12-24',
            'Africa/Nairobi'
        );

        CarbonImmutable::setTestNow($today);

        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'expire-terminal-statuses'
        );

        $yesterday = $today->subDay()->toDateString();

        $terminatedLease = $this->createActiveLease(
            $organization,
            $owner,
            $yesterday
        );

        $terminatedLease->status = Lease::STATUS_TERMINATED;
        $terminatedLease->save();

        $cancelledLease = $this->createActiveLease(
            $organization,
            $owner,
            $yesterday
        );

        $cancelledLease->status = Lease::STATUS_CANCELLED;
        $cancelledLease->save();

        $this->assertSame(0, $this->runExpiryCommand());

        $this->assertDatabaseHas('leases', [
            'id' => $terminatedLease->id,
            'status' => Lease::STATUS_TERMINATED,
        ]);

        $this->assertDatabaseHas('leases', [
            'id' => $cancelledLease->id,
            'status' => Lease::STATUS_CANCELLED,
        ]);

        $this->assertDatabaseCount('lease_expirations', 0);
    }

    public function test_running_expiry_command_twice_does_not_duplicate_history(): void
    {
        $today = CarbonImmutable::parse(
            '2026-12-24',
            'Africa/Nairobi'
        );

        CarbonImmutable::setTestNow($today);

        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'expire-idempotency'
        );

        $yesterday = $today->subDay()->toDateString();

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $yesterday
        );

        $this->assertSame(0, $this->runExpiryCommand());
        $this->assertSame(0, $this->runExpiryCommand());

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_EXPIRED,
        ]);

        $this->assertDatabaseCount('lease_expirations', 1);
    }

    public function test_inactive_organization_leases_still_expire(): void
    {
        $today = CarbonImmutable::parse(
            '2026-12-24',
            'Africa/Nairobi'
        );

        CarbonImmutable::setTestNow($today);

        $owner = User::factory()->create();
        $organization = $this->createOrganization(
            $owner,
            'expire-inactive-organization'
        );

        $yesterday = $today->subDay()->toDateString();

        $lease = $this->createActiveLease(
            $organization,
            $owner,
            $yesterday
        );

        // Deactivate only after the lease has been validly approved.
        $organization->update([
            'status' => 'inactive',
        ]);

        $this->assertSame(0, $this->runExpiryCommand());

        $this->assertDatabaseHas('leases', [
            'id' => $lease->id,
            'status' => Lease::STATUS_EXPIRED,
        ]);

        $this->assertDatabaseHas('lease_expirations', [
            'lease_id' => $lease->id,
            'contractual_end_date' => $yesterday,
        ]);
    }
}
