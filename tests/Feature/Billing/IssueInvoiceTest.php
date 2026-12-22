<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\GenerateRentInvoice;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Leases\CreateLease;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class IssueInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Issuance Test Organization',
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
            'name' => 'Issuance Test Property',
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

        $lease->status = Lease::STATUS_APPROVED;
        $lease->save();

        return compact(
            'owner',
            'organization',
            'tenant',
            'unit',
            'lease'
        );
    }

    private function createDraftInvoice(array $scenario): Invoice
    {
        return app(GenerateRentInvoice::class)->handle(
            $scenario['organization'],
            $scenario['lease'],
            $scenario['owner'],
            '2027-01-01'
        );
    }

    private function issue(
        array $scenario,
        Invoice $invoice,
        ?User $actor = null
    ): Invoice {
        return app(IssueInvoice::class)->handle(
            $scenario['organization'],
            $invoice,
            $actor ?? $scenario['owner']
        );
    }

    public function test_valid_draft_invoice_can_be_issued(): void
    {
        Carbon::setTestNow('2026-12-22 10:30:00');

        try {
            $scenario = $this->createScenario('issue-valid');
            $invoice = $this->createDraftInvoice($scenario);

            $issuedInvoice = $this->issue($scenario, $invoice);

            $this->assertSame(
                Invoice::STATUS_ISSUED,
                $issuedInvoice->status
            );

            $this->assertSame(
                '2026-12-22',
                $issuedInvoice->issue_date->toDateString()
            );

            $this->assertSame(
                $scenario['owner']->id,
                $issuedInvoice->issued_by
            );

            $this->assertNotNull($issuedInvoice->issued_at);

            $this->assertSame(
                '2026-12-22 10:30:00',
                $issuedInvoice->issued_at->toDateTimeString()
            );

            $this->assertSame(
                '15000.00',
                $issuedInvoice->total
            );

            $this->assertDatabaseHas('invoices', [
                'id' => $invoice->id,
                'status' => Invoice::STATUS_ISSUED,
                'issue_date' => '2026-12-22 00:00:00',
                'issued_by' => $scenario['owner']->id,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_only_authorized_members_can_issue_invoices(): void
    {
        $scenario = $this->createScenario('issue-unauthorized');
        $invoice = $this->createDraftInvoice($scenario);

        $member = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $member->id,
            'role' => OrganizationMembership::ROLE_MEMBER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->issue($scenario, $invoice, $member);
    }

    public function test_inactive_members_cannot_issue_invoices(): void
    {
        $scenario = $this->createScenario('issue-inactive');
        $invoice = $this->createDraftInvoice($scenario);

        $manager = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $manager->id,
            'role' => OrganizationMembership::ROLE_MANAGER,
            'status' => OrganizationMembership::STATUS_INACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->issue($scenario, $invoice, $manager);
    }

    public function test_invoice_from_another_organization_cannot_be_issued(): void
    {
        $scenarioA = $this->createScenario('issue-organization-a');
        $scenarioB = $this->createScenario('issue-organization-b');

        $invoice = $this->createDraftInvoice($scenarioA);

        $this->expectException(ModelNotFoundException::class);

        $this->issue($scenarioB, $invoice);
    }

    public function test_invoice_without_items_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-no-items');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->items()->delete();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('An invoice without line items must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }

        $this->assertSame(
            Invoice::STATUS_DRAFT,
            $invoice->fresh()->status
        );
    }

    public function test_invoice_with_inconsistent_financial_totals_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-invalid-totals');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->total = '14000.00';
        $invoice->save();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('An invoice with inconsistent totals must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('total', $exception->errors());
        }

        $this->assertSame(
            Invoice::STATUS_DRAFT,
            $invoice->fresh()->status
        );
    }

    public function test_already_issued_invoice_cannot_be_issued_again(): void
    {
        $scenario = $this->createScenario('issue-already-issued');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->status = Invoice::STATUS_ISSUED;
        $invoice->issue_date = '2026-12-20';
        $invoice->issued_by = $scenario['owner']->id;
        $invoice->issued_at = '2026-12-20 10:00:00';
        $invoice->save();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('An already-issued invoice must not be issued again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }

        $invoice->refresh();

        $this->assertSame('2026-12-20', $invoice->issue_date->toDateString());
        $this->assertSame(
            '2026-12-20 10:00:00',
            $invoice->issued_at->toDateTimeString()
        );
    }

    public function test_voided_invoice_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-voided');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->status = Invoice::STATUS_VOIDED;
        $invoice->voided_by = $scenario['owner']->id;
        $invoice->voided_at = now();
        $invoice->void_reason = 'Test void';
        $invoice->save();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('A voided invoice must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }
    }

    public function test_repeated_issuance_does_not_change_original_audit_information(): void
    {
        Carbon::setTestNow('2026-12-22 10:30:00');

        try {
            $scenario = $this->createScenario('issue-repeat');
            $invoice = $this->createDraftInvoice($scenario);

            $issuedInvoice = $this->issue($scenario, $invoice);

            $originalIssueDate = $issuedInvoice->issue_date->toDateString();
            $originalIssuedAt = $issuedInvoice->issued_at->toDateTimeString();
            $originalIssuer = $issuedInvoice->issued_by;

            Carbon::setTestNow('2026-12-23 12:00:00');

            try {
                $this->issue($scenario, $invoice);

                $this->fail('Repeated issuance must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('invoice', $exception->errors());
            }

            $invoice->refresh();

            $this->assertSame(
                $originalIssueDate,
                $invoice->issue_date->toDateString()
            );

            $this->assertSame(
                $originalIssuedAt,
                $invoice->issued_at->toDateTimeString()
            );

            $this->assertSame(
                $originalIssuer,
                $invoice->issued_by
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_invoice_with_negative_line_item_amount_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-negative-item');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->items()->first()->update([
            'amount' => '-100.00',
        ]);

        try {
            $this->issue($scenario, $invoice);

            $this->fail('A negative line item amount must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }

        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->fresh()->status);
    }

    public function test_invoice_with_negative_tax_amount_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-negative-tax');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->tax_amount = '-10.00';
        $invoice->total = '14990.00';
        $invoice->save();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('A negative tax amount must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tax_amount', $exception->errors());
        }

        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->fresh()->status);
    }

    public function test_invoice_with_subtotal_not_matching_line_items_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-invalid-subtotal');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->subtotal = '14000.00';
        $invoice->total = '14000.00';
        $invoice->save();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('An incorrect subtotal must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('subtotal', $exception->errors());
        }

        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->fresh()->status);
    }

    public function test_invoice_with_tenant_different_from_lease_tenant_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-tenant-mismatch');
        $invoice = $this->createDraftInvoice($scenario);

        $otherTenant = $scenario['organization']->tenants()->create([
            'tenant_type' => 'individual',
            'first_name' => 'Jane',
            'last_name' => 'Wanjiku',
            'phone' => '+254722345678',
            'email' => 'jane@example.com',
            'status' => 'active',
        ]);

        $invoice->tenant_id = $otherTenant->id;
        $invoice->save();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('An invoice tenant different from the lease tenant must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tenant', $exception->errors());
        }

        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->fresh()->status);
    }

    public function test_invoice_with_invalid_currency_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-invalid-currency');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->currency = 'KE';
        $invoice->save();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('An invoice with an invalid currency code must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('currency', $exception->errors());
        }

        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->fresh()->status);
    }

    public function test_invoice_with_reversed_billing_period_cannot_be_issued(): void
    {
        $scenario = $this->createScenario('issue-reversed-period');
        $invoice = $this->createDraftInvoice($scenario);

        $invoice->billing_period_start = '2027-01-31';
        $invoice->billing_period_end = '2027-01-01';
        $invoice->save();

        try {
            $this->issue($scenario, $invoice);

            $this->fail('An invoice with a reversed billing period must not be issued.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('billing_period', $exception->errors());
        }

        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->fresh()->status);
    }
}