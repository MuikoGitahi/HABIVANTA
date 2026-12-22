<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\GenerateRentInvoice;
use App\Actions\Leases\CreateLease;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GenerateRentInvoiceEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Eligibility Test Organization',
            'slug' => $slug,
            'created_by' => $owner->id,
            'status' => 'active',
        ]);

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $owner->id,
            'role' => OrganizationMembership::ROLE_OWNER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $tenant = $organization->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'email' => 'john@example.com',
            'address' => 'Nakuru, Kenya',
            'status' => 'active',
        ]);

        $property = $organization->properties()->create([
            'name' => 'Eligibility Test Property',
            'property_type' => 'residential',
            'country' => 'Kenya',
            'status' => 'active',
        ]);

        $unit = $property->units()->create([
            'unit_number' => 'A01',
            'unit_type' => 'one_bedroom',
            'market_rent' => 15000,
            'deposit_required' => 15000,
            'status' => 'available',
        ]);

        $lease = app(CreateLease::class)->handle(
            $organization,
            [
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
            ]
        );

        return compact(
            'owner',
            'organization',
            'tenant',
            'unit',
            'lease'
        );
    }

    private function generate(array $scenario, string $periodStart): Invoice
    {
        return app(GenerateRentInvoice::class)->handle(
            $scenario['organization'],
            $scenario['lease'],
            $scenario['owner'],
            $periodStart
        );
    }

    public function test_all_eligible_lease_statuses_can_generate_rent_invoices(): void
    {
        $statuses = [
            Lease::STATUS_APPROVED,
            Lease::STATUS_ACTIVE,
            Lease::STATUS_EXPIRED,
            Lease::STATUS_TERMINATED,
        ];

        foreach ($statuses as $index => $status) {
            $scenario = $this->createScenario(
                'eligible-status-' . $index
            );

            $lease = $scenario['lease'];
            $lease->status = $status;

            if ($status === Lease::STATUS_TERMINATED) {
                $lease->actual_end_date = '2027-12-31';
            }

            $lease->save();

            $invoice = $this->generate($scenario, '2027-01-01');

            $this->assertSame(
                Invoice::STATUS_DRAFT,
                $invoice->status,
                "Failed for eligible lease status: {$status}"
            );
        }

        $this->assertDatabaseCount('invoices', 4);
    }

    public function test_ineligible_lease_statuses_cannot_generate_rent_invoices(): void
    {
        $statuses = [
            Lease::STATUS_DRAFT,
            Lease::STATUS_PENDING_APPROVAL,
            Lease::STATUS_REJECTED,
            Lease::STATUS_CANCELLED,
        ];

        foreach ($statuses as $index => $status) {
            $scenario = $this->createScenario(
                'ineligible-status-' . $index
            );

            $lease = $scenario['lease'];
            $lease->status = $status;
            $lease->save();

            try {
                $this->generate($scenario, '2027-01-01');

                $this->fail(
                    "Invoice generation should have been rejected for status: {$status}"
                );
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'lease',
                    $exception->errors(),
                    "Expected a lease validation error for status: {$status}"
                );
            }
        }

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_terminated_lease_without_actual_end_date_cannot_generate_invoice(): void
    {
        $scenario = $this->createScenario(
            'terminated-without-actual-end'
        );

        $lease = $scenario['lease'];
        $lease->status = Lease::STATUS_TERMINATED;
        $lease->actual_end_date = null;
        $lease->save();

        $this->expectException(ValidationException::class);

        $this->generate($scenario, '2027-01-01');
    }

    public function test_terminated_lease_can_only_be_invoiced_through_its_actual_end_date(): void
    {
        $scenario = $this->createScenario(
            'terminated-date-boundary'
        );

        $lease = $scenario['lease'];
        $lease->status = Lease::STATUS_TERMINATED;
        $lease->actual_end_date = '2027-01-15';
        $lease->save();

        $invoice = $this->generate($scenario, '2027-01-01');

        $this->assertSame(
            '2027-01-01',
            $invoice->billing_period_start->toDateString()
        );

        $this->assertSame(
            '2027-01-15',
            $invoice->billing_period_end->toDateString()
        );

        try {
            $this->generate($scenario, '2027-02-01');

            $this->fail(
                'An invoice must not be generated beyond the actual termination date.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'period_start',
                $exception->errors()
            );
        }

        $this->assertDatabaseCount('invoices', 1);
    }
}