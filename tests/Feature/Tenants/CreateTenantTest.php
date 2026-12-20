<?php

namespace Tests\Feature\Tenants;

use App\Actions\Tenants\CreateTenant;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreateTenantTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(
        User $owner,
        string $slug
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

    public function test_individual_tenant_is_created_successfully(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-one'
        );

        $tenant = app(CreateTenant::class)->handle($organization, [
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'email' => 'john@example.com',
            'address' => 'Nakuru, Kenya',
        ]);

        $this->assertInstanceOf(Tenant::class, $tenant);

        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'organization_id' => $organization->id,
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'email' => 'john@example.com',
            'status' => 'active',
        ]);

        $this->assertSame('John Kamau', $tenant->display_name);
    }

    public function test_business_tenant_is_created_successfully(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-two'
        );

        $tenant = app(CreateTenant::class)->handle($organization, [
            'tenant_type' => 'business',
            'business_name' => 'Acme Enterprises Ltd',
            'contact_person' => 'Jane Wanjiku',
            'phone' => '+254722345678',
            'email' => 'accounts@acme.example',
        ]);

        $this->assertInstanceOf(Tenant::class, $tenant);

        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'organization_id' => $organization->id,
            'tenant_type' => 'business',
            'business_name' => 'Acme Enterprises Ltd',
            'contact_person' => 'Jane Wanjiku',
            'status' => 'active',
        ]);

        $this->assertSame(
            'Acme Enterprises Ltd',
            $tenant->display_name
        );
    }

    public function test_tenant_is_automatically_assigned_to_the_correct_organization(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-three'
        );

        $otherOrganization = $this->createOrganization(
            $owner,
            'tenant-test-four'
        );

        $tenant = app(CreateTenant::class)->handle($organization, [
            'tenant_type' => 'individual',
            'first_name' => 'Mary',
            'last_name' => 'Njeri',
            'phone' => '+254733345678',
            'organization_id' => $otherOrganization->id,
        ]);

        $this->assertSame(
            $organization->id,
            $tenant->organization_id
        );

        $this->assertNotSame(
            $otherOrganization->id,
            $tenant->organization_id
        );
    }

    public function test_irrelevant_fields_are_cleared_for_individual_tenants(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-five'
        );

        $tenant = app(CreateTenant::class)->handle($organization, [
            'tenant_type' => 'individual',
            'first_name' => 'Peter',
            'last_name' => 'Otieno',
            'business_name' => 'Should Be Removed Ltd',
            'contact_person' => 'Should Be Removed',
            'phone' => '+254744345678',
        ]);

        $this->assertNull($tenant->business_name);
        $this->assertNull($tenant->contact_person);
    }

    public function test_irrelevant_fields_are_cleared_for_business_tenants(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-six'
        );

        $tenant = app(CreateTenant::class)->handle($organization, [
            'tenant_type' => 'business',
            'business_name' => 'Bright Solutions Ltd',
            'first_name' => 'Should',
            'last_name' => 'Be Removed',
            'phone' => '+254755345678',
        ]);

        $this->assertNull($tenant->first_name);
        $this->assertNull($tenant->last_name);
    }

    public function test_tenant_status_cannot_be_set_by_submitted_data(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-seven'
        );

        $tenant = app(CreateTenant::class)->handle($organization, [
            'tenant_type' => 'individual',
            'first_name' => 'Grace',
            'last_name' => 'Achieng',
            'phone' => '+254766345678',
            'status' => 'inactive',
        ]);

        $this->assertSame('active', $tenant->status);
    }

    public function test_invalid_tenant_type_is_rejected(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-eight'
        );

        try {
            app(CreateTenant::class)->handle($organization, [
                'tenant_type' => 'government',
                'phone' => '+254777345678',
            ]);

            $this->fail('An invalid tenant type should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'tenant_type',
                $exception->errors()
            );
        }
    }

    public function test_individual_tenant_requires_first_and_last_names(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-nine'
        );

        try {
            app(CreateTenant::class)->handle($organization, [
                'tenant_type' => 'individual',
                'phone' => '+254788345678',
            ]);

            $this->fail('Individual tenants must have first and last names.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('first_name', $exception->errors());
            $this->assertArrayHasKey('last_name', $exception->errors());
        }
    }

    public function test_business_tenant_requires_business_name(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-ten'
        );

        try {
            app(CreateTenant::class)->handle($organization, [
                'tenant_type' => 'business',
                'phone' => '+254799345678',
            ]);

            $this->fail('Business tenants must have a business name.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'business_name',
                $exception->errors()
            );
        }
    }

    public function test_phone_number_is_required(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-eleven'
        );

        try {
            app(CreateTenant::class)->handle($organization, [
                'tenant_type' => 'individual',
                'first_name' => 'David',
                'last_name' => 'Mwangi',
            ]);

            $this->fail('A tenant must have a phone number.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('phone', $exception->errors());
        }
    }

    public function test_invalid_email_address_is_rejected(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-twelve'
        );

        try {
            app(CreateTenant::class)->handle($organization, [
                'tenant_type' => 'individual',
                'first_name' => 'Alice',
                'last_name' => 'Wambui',
                'phone' => '+254700000001',
                'email' => 'not-an-email',
            ]);

            $this->fail('An invalid email address should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }
    }

    public function test_input_whitespace_is_trimmed_and_optional_empty_values_become_null(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-test-thirteen'
        );

        $tenant = app(CreateTenant::class)->handle($organization, [
            'tenant_type' => 'individual',
            'first_name' => '  Alice  ',
            'last_name' => '  Wambui  ',
            'phone' => '  +254700000002  ',
            'email' => '  ALICE@EXAMPLE.COM  ',
            'alternate_phone' => '   ',
            'address' => '   ',
        ]);

        $this->assertSame('Alice', $tenant->first_name);
        $this->assertSame('Wambui', $tenant->last_name);
        $this->assertSame('+254700000002', $tenant->phone);
        $this->assertSame('alice@example.com', $tenant->email);
        $this->assertNull($tenant->alternate_phone);
        $this->assertNull($tenant->address);
    }
}