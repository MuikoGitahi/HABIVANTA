<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\GenerateRentInvoice;
use App\Actions\Leases\CreateLease;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GenerateRentInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(
        User $owner,
        string $slug = 'invoice-test'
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

    private function createTenant(Organization $organization): Tenant
    {
        return $organization->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'email' => 'john@example.com',
            'address' => 'Nakuru, Kenya',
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
        User $owner,
        Tenant $tenant,
        Unit $unit,
        array $overrides = []
    ): Lease {
        $data = array_merge([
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
        ], $overrides);

        $lease = app(CreateLease::class)->handle(
            $organization,
            $data
        );

        $lease->status = Lease::STATUS_APPROVED;
        $lease->save();

        return $lease->fresh();
    }

    private function generate(
        Organization $organization,
        Lease $lease,
        User $actor,
        string $periodStart,
        bool $manual = true
    ): Invoice {
        return app(GenerateRentInvoice::class)->handle(
            $organization,
            $lease,
            $actor,
            $periodStart,
            $manual
        );
    }

    public function test_rent_invoice_is_created_as_a_draft(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $invoice = $this->generate(
            $organization,
            $lease,
            $owner,
            '2027-01-01'
        );

        $this->assertInstanceOf(Invoice::class, $invoice);

        $this->assertSame(
            Invoice::STATUS_DRAFT,
            $invoice->status
        );

        $this->assertSame(Invoice::TYPE_RENT, $invoice->invoice_type);
        $this->assertSame('KES', $invoice->currency);
        $this->assertSame('INV-', substr($invoice->invoice_number, 0, 4));

        $this->assertNull($invoice->issue_date);
        $this->assertNull($invoice->issued_at);
        $this->assertNull($invoice->issued_by);

        $this->assertSame($owner->id, $invoice->created_by);
        $this->assertSame($tenant->id, $invoice->tenant_id);
        $this->assertSame($lease->id, $invoice->lease_id);

        $this->assertSame('2027-01-01', $invoice->due_date->toDateString());
        $this->assertSame(
            '2027-01-01',
            $invoice->billing_period_start->toDateString()
        );
        $this->assertSame(
            '2027-01-31',
            $invoice->billing_period_end->toDateString()
        );

        $this->assertSame('John Kamau', $invoice->tenant_name);
        $this->assertSame('john@example.com', $invoice->tenant_email);
        $this->assertSame('+254712345678', $invoice->tenant_phone);

        $this->assertSame('15000.00', $invoice->subtotal);
        $this->assertSame('0.00', $invoice->tax_amount);
        $this->assertSame('15000.00', $invoice->total);

        $this->assertCount(1, $invoice->items);

        $item = $invoice->items->first();

        $this->assertSame(InvoiceItem::TYPE_RENT, $item->item_type);
        $this->assertSame(
            InvoiceItem::CALCULATION_FULL_PERIOD,
            $item->calculation_method
        );
        $this->assertSame('15000.00', $item->amount);
        $this->assertSame('15000.00', $item->full_period_rent);
        $this->assertSame(31, $item->full_period_days);
        $this->assertSame(31, $item->chargeable_days);

        $this->assertDatabaseHas('invoices', [
            'id' => $invoice->id,
            'organization_id' => $organization->id,
            'status' => Invoice::STATUS_DRAFT,
            'created_by' => $owner->id,
        ]);

        $this->assertDatabaseCount('invoice_items', 1);
    }

    public function test_first_partial_period_is_prorated_using_natural_billing_period(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit,
            [
                'start_date' => '2027-01-20',
                'end_date' => '2027-12-31',
                'rent_due_day' => 15,
            ]
        );

        $invoice = $this->generate(
            $organization,
            $lease,
            $owner,
            '2027-01-20'
        );

        $this->assertSame(
            '2027-01-20',
            $invoice->billing_period_start->toDateString()
        );

        $this->assertSame(
            '2027-02-14',
            $invoice->billing_period_end->toDateString()
        );

        $item = $invoice->items->first();

        // Natural cycle: 15 January to 14 February = 31 days.
        // Chargeable period: 20 January to 14 February = 26 days.
        $this->assertSame(31, $item->full_period_days);
        $this->assertSame(26, $item->chargeable_days);

        $this->assertSame(
            InvoiceItem::CALCULATION_PRORATED,
            $item->calculation_method
        );

        $this->assertSame('12580.65', $item->amount);
        $this->assertSame('12580.65', $invoice->total);
    }

    public function test_repeated_generation_returns_existing_invoice(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $firstInvoice = $this->generate(
            $organization,
            $lease,
            $owner,
            '2027-01-01'
        );

        $secondInvoice = $this->generate(
            $organization,
            $lease,
            $owner,
            '2027-01-01'
        );

        $this->assertSame($firstInvoice->id, $secondInvoice->id);

        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_items', 1);
    }

    public function test_only_authorized_members_can_generate_invoices(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $member = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $member->id,
            'role' => OrganizationMembership::ROLE_MEMBER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->generate(
            $organization,
            $lease,
            $member,
            '2027-01-01'
        );
    }

    public function test_inactive_members_cannot_generate_invoices(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $inactiveManager = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $inactiveManager->id,
            'role' => OrganizationMembership::ROLE_MANAGER,
            'status' => OrganizationMembership::STATUS_INACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->generate(
            $organization,
            $lease,
            $inactiveManager,
            '2027-01-01'
        );
    }

    public function test_draft_lease_cannot_generate_rent_invoice(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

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

        $this->expectException(ValidationException::class);

        $this->generate(
            $organization,
            $lease,
            $owner,
            '2027-01-01'
        );
    }

    public function test_invalid_billing_period_start_is_rejected(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $this->expectException(ValidationException::class);

        $this->generate(
            $organization,
            $lease,
            $owner,
            '2027-01-05'
        );
    }

    public function test_manual_generation_can_be_done_more_than_seven_days_early(): void
    {
        CarbonImmutable::setTestNow('2026-12-22');

        try {
            $owner = User::factory()->create();
            $organization = $this->createOrganization($owner);
            $tenant = $this->createTenant($organization);
            $unit = $this->createUnit($organization);

            $lease = $this->createApprovedLease(
                $organization,
                $owner,
                $tenant,
                $unit
            );

            $invoice = $this->generate(
                $organization,
                $lease,
                $owner,
                '2027-01-01',
                true
            );

            $this->assertInstanceOf(Invoice::class, $invoice);
            $this->assertSame(Invoice::STATUS_DRAFT, $invoice->status);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_automated_generation_rejects_periods_more_than_seven_days_away(): void
    {
        CarbonImmutable::setTestNow('2026-12-22');

        try {
            $owner = User::factory()->create();
            $organization = $this->createOrganization($owner);
            $tenant = $this->createTenant($organization);
            $unit = $this->createUnit($organization);

            $lease = $this->createApprovedLease(
                $organization,
                $owner,
                $tenant,
                $unit
            );

            $this->expectException(ValidationException::class);

            $this->generate(
                $organization,
                $lease,
                $owner,
                '2027-01-01',
                false
            );
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_automated_generation_allows_periods_within_seven_days(): void
    {
        CarbonImmutable::setTestNow('2026-12-25');

        try {
            $owner = User::factory()->create();
            $organization = $this->createOrganization($owner);
            $tenant = $this->createTenant($organization);
            $unit = $this->createUnit($organization);

            $lease = $this->createApprovedLease(
                $organization,
                $owner,
                $tenant,
                $unit
            );

            $invoice = $this->generate(
                $organization,
                $lease,
                $owner,
                '2027-01-01',
                false
            );

            $this->assertSame(Invoice::STATUS_DRAFT, $invoice->status);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_invoice_generation_does_not_modify_lease_or_issue_invoice(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $tenant = $this->createTenant($organization);
        $unit = $this->createUnit($organization);

        $lease = $this->createApprovedLease(
            $organization,
            $owner,
            $tenant,
            $unit
        );

        $originalRent = $lease->rent_amount;
        $originalStatus = $lease->status;

        $invoice = $this->generate(
            $organization,
            $lease,
            $owner,
            '2027-01-01'
        );

        $lease->refresh();

        $this->assertSame($originalRent, $lease->rent_amount);
        $this->assertSame($originalStatus, $lease->status);

        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->status);
        $this->assertNull($invoice->issue_date);
        $this->assertNull($invoice->issued_at);
        $this->assertNull($invoice->issued_by);
    }
}