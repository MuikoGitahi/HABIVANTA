<?php

namespace Tests\Feature\Billing;

use App\Actions\Billing\GenerateRentInvoice;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Billing\VoidInvoice;
use App\Actions\Leases\CreateLease;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VoidInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function createScenario(string $slug): array
    {
        $owner = User::factory()->create();

        $organization = Organization::create([
            'name' => 'Voiding Test Organization',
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
            'name' => 'Voiding Test Property',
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

    private function createIssuedInvoice(array $scenario): Invoice
    {
        $invoice = app(GenerateRentInvoice::class)->handle(
            $scenario['organization'],
            $scenario['lease'],
            $scenario['owner'],
            '2027-01-01'
        );

        return app(IssueInvoice::class)->handle(
            $scenario['organization'],
            $invoice,
            $scenario['owner']
        );
    }

    private function void(
        array $scenario,
        Invoice $invoice,
        string $reason,
        ?User $actor = null
    ): Invoice {
        return app(VoidInvoice::class)->handle(
            $scenario['organization'],
            $invoice,
            $actor ?? $scenario['owner'],
            $reason
        );
    }

    public function test_authorized_owner_can_void_an_issued_invoice(): void
    {
        Carbon::setTestNow('2026-12-22 14:30:00');

        try {
            $scenario = $this->createScenario('void-owner');
            $invoice = $this->createIssuedInvoice($scenario);

            $voidedInvoice = $this->void(
                $scenario,
                $invoice,
                'Invoice generated in error.'
            );

            $this->assertSame(
                Invoice::STATUS_VOIDED,
                $voidedInvoice->status
            );

            $this->assertSame(
                $scenario['owner']->id,
                $voidedInvoice->voided_by
            );

            $this->assertSame(
                '2026-12-22 14:30:00',
                $voidedInvoice->voided_at->toDateTimeString()
            );

            $this->assertSame(
                'Invoice generated in error.',
                $voidedInvoice->void_reason
            );

            $this->assertDatabaseHas('invoice_voidings', [
                'organization_id' => $scenario['organization']->id,
                'invoice_id' => $invoice->id,
                'voided_by' => $scenario['owner']->id,
                'reason' => 'Invoice generated in error.',
            ]);

            $this->assertSame(
                1,
                $voidedInvoice->voidings()->count()
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_active_administrator_can_void_an_issued_invoice(): void
    {
        $scenario = $this->createScenario('void-admin');
        $invoice = $this->createIssuedInvoice($scenario);

        $admin = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $admin->id,
            'role' => OrganizationMembership::ROLE_ADMIN,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $voidedInvoice = $this->void(
            $scenario,
            $invoice,
            'Duplicate billing record.',
            $admin
        );

        $this->assertSame(
            Invoice::STATUS_VOIDED,
            $voidedInvoice->status
        );

        $this->assertSame($admin->id, $voidedInvoice->voided_by);
    }

    public function test_active_manager_can_void_an_issued_invoice(): void
    {
        $scenario = $this->createScenario('void-manager');
        $invoice = $this->createIssuedInvoice($scenario);

        $manager = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $manager->id,
            'role' => OrganizationMembership::ROLE_MANAGER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $voidedInvoice = $this->void(
            $scenario,
            $invoice,
            'Incorrect billing details.',
            $manager
        );

        $this->assertSame(
            Invoice::STATUS_VOIDED,
            $voidedInvoice->status
        );

        $this->assertSame($manager->id, $voidedInvoice->voided_by);
    }

    public function test_ordinary_members_cannot_void_invoices(): void
    {
        $scenario = $this->createScenario('void-member');
        $invoice = $this->createIssuedInvoice($scenario);

        $member = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $member->id,
            'role' => OrganizationMembership::ROLE_MEMBER,
            'status' => OrganizationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->void(
            $scenario,
            $invoice,
            'Invalid invoice.',
            $member
        );
    }

    public function test_inactive_members_cannot_void_invoices(): void
    {
        $scenario = $this->createScenario('void-inactive');
        $invoice = $this->createIssuedInvoice($scenario);

        $manager = User::factory()->create();

        OrganizationMembership::create([
            'organization_id' => $scenario['organization']->id,
            'user_id' => $manager->id,
            'role' => OrganizationMembership::ROLE_MANAGER,
            'status' => OrganizationMembership::STATUS_INACTIVE,
            'joined_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);

        $this->void(
            $scenario,
            $invoice,
            'Invalid invoice.',
            $manager
        );
    }

    public function test_inactive_organizations_cannot_void_invoices(): void
    {
        $scenario = $this->createScenario('void-inactive-org');
        $invoice = $this->createIssuedInvoice($scenario);

        $scenario['organization']->status = 'inactive';
        $scenario['organization']->save();

        $this->expectException(AuthorizationException::class);

        $this->void(
            $scenario,
            $invoice,
            'Invalid invoice.'
        );
    }

    public function test_invoice_from_another_organization_cannot_be_voided(): void
    {
        $scenarioA = $this->createScenario('void-org-a');
        $scenarioB = $this->createScenario('void-org-b');

        $invoice = $this->createIssuedInvoice($scenarioA);

        $this->expectException(ModelNotFoundException::class);

        $this->void(
            $scenarioB,
            $invoice,
            'Invalid invoice.'
        );
    }

    public function test_draft_invoice_cannot_be_voided(): void
    {
        $scenario = $this->createScenario('void-draft');

        $invoice = app(GenerateRentInvoice::class)->handle(
            $scenario['organization'],
            $scenario['lease'],
            $scenario['owner'],
            '2027-01-01'
        );

        try {
            $this->void($scenario, $invoice, 'Invalid invoice.');

            $this->fail('A draft invoice must not be voided.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'invoice',
                $exception->errors()
            );
        }

        $this->assertSame(
            Invoice::STATUS_DRAFT,
            $invoice->fresh()->status
        );

        $this->assertDatabaseCount('invoice_voidings', 0);
    }

    public function test_already_voided_invoice_cannot_be_voided_again(): void
    {
        $scenario = $this->createScenario('void-repeat');
        $invoice = $this->createIssuedInvoice($scenario);

        $this->void(
            $scenario,
            $invoice,
            'First voiding.'
        );

        $originalVoidedAt = $invoice->fresh()
            ->voided_at
            ->toDateTimeString();

        try {
            $this->void(
                $scenario,
                $invoice,
                'Second voiding attempt.'
            );

            $this->fail('An already voided invoice must not be voided again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'invoice',
                $exception->errors()
            );
        }

        $invoice->refresh();

        $this->assertSame(
            Invoice::STATUS_VOIDED,
            $invoice->status
        );

        $this->assertSame(
            $originalVoidedAt,
            $invoice->voided_at->toDateTimeString()
        );

        $this->assertSame(
            'First voiding.',
            $invoice->void_reason
        );

        $this->assertDatabaseCount('invoice_voidings', 1);
    }

    public function test_missing_void_reason_is_rejected(): void
    {
        $scenario = $this->createScenario('void-missing-reason');
        $invoice = $this->createIssuedInvoice($scenario);

        try {
            $this->void($scenario, $invoice, '');

            $this->fail('A missing void reason must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'reason',
                $exception->errors()
            );
        }

        $this->assertSame(
            Invoice::STATUS_ISSUED,
            $invoice->fresh()->status
        );
    }

    public function test_whitespace_only_void_reason_is_rejected(): void
    {
        $scenario = $this->createScenario('void-whitespace');
        $invoice = $this->createIssuedInvoice($scenario);

        try {
            $this->void($scenario, $invoice, '     ');

            $this->fail('A whitespace-only reason must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'reason',
                $exception->errors()
            );
        }

        $this->assertSame(
            Invoice::STATUS_ISSUED,
            $invoice->fresh()->status
        );
    }

    public function test_void_reason_longer_than_5000_characters_is_rejected(): void
    {
        $scenario = $this->createScenario('void-long-reason');
        $invoice = $this->createIssuedInvoice($scenario);

        try {
            $this->void(
                $scenario,
                $invoice,
                str_repeat('A', 5001)
            );

            $this->fail('A reason longer than 5000 characters must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'reason',
                $exception->errors()
            );
        }

        $this->assertSame(
            Invoice::STATUS_ISSUED,
            $invoice->fresh()->status
        );
    }

    public function test_void_reason_is_trimmed_before_storage(): void
    {
        $scenario = $this->createScenario('void-trim-reason');
        $invoice = $this->createIssuedInvoice($scenario);

        $voidedInvoice = $this->void(
            $scenario,
            $invoice,
            '  Incorrect tenant details.  '
        );

        $this->assertSame(
            'Incorrect tenant details.',
            $voidedInvoice->void_reason
        );

        $this->assertDatabaseHas('invoice_voidings', [
            'invoice_id' => $invoice->id,
            'reason' => 'Incorrect tenant details.',
        ]);
    }

    public function test_voiding_preserves_invoice_details_and_line_items(): void
    {
        $scenario = $this->createScenario('void-preserve-data');
        $invoice = $this->createIssuedInvoice($scenario);

        $invoice->load('items');

        // Capture the original database values, bypassing Eloquent casts.
        $originalInvoice = [];

        foreach ([
            'invoice_number',
            'lease_id',
            'tenant_id',
            'issue_date',
            'due_date',
            'billing_period_start',
            'billing_period_end',
            'tenant_name',
            'subtotal',
            'tax_amount',
            'total',
        ] as $field) {
            $originalInvoice[$field] = $invoice->getRawOriginal($field);
        }

        $originalItems = $invoice->items->map(
            fn ($item) => $item->getAttributes()
        )->all();

        $this->void(
            $scenario,
            $invoice,
            'Invoice issued against the wrong account.'
        );

        $invoice->refresh()->load('items');

        // PostgreSQL stores DATE values as YYYY-MM-DD, while SQLite may
        // return YYYY-MM-DD 00:00:00. Compare date fields by calendar date.
        $dateFields = [
            'issue_date',
            'due_date',
            'billing_period_start',
            'billing_period_end',
        ];

        foreach ($originalInvoice as $field => $value) {
            $actual = $invoice->getRawOriginal($field);

            if (in_array($field, $dateFields, true)) {
                $this->assertSame(
                    Carbon::parse($value)->toDateString(),
                    Carbon::parse($actual)->toDateString(),
                    "Invoice field [{$field}] should remain unchanged after voiding."
                );

                continue;
            }

            $this->assertSame(
                $value,
                $actual,
                "Invoice field [{$field}] should remain unchanged after voiding."
            );
        }

        $this->assertSame(
            $originalItems,
            $invoice->items->map(
                fn ($item) => $item->getAttributes()
            )->all()
        );

        $this->assertSame(
            Invoice::STATUS_VOIDED,
            $invoice->status
        );
    }

    public function test_voiding_creates_exactly_one_audit_record(): void
    {
        $scenario = $this->createScenario('void-audit');
        $invoice = $this->createIssuedInvoice($scenario);

        $this->void(
            $scenario,
            $invoice,
            'Incorrect invoice.'
        );

        $audit = $invoice->fresh()
            ->voidings()
            ->firstOrFail();

        $this->assertSame(
            $scenario['organization']->id,
            $audit->organization_id
        );

        $this->assertSame(
            $invoice->id,
            $audit->invoice_id
        );

        $this->assertSame(
            $scenario['owner']->id,
            $audit->voided_by
        );

        $this->assertSame(
            'Incorrect invoice.',
            $audit->reason
        );

        $this->assertNotNull($audit->voided_at);

        $this->assertSame(
            1,
            $scenario['organization']->invoiceVoidings()->count()
        );
    }
}
