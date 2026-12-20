<?php

namespace Tests\Feature\Tenants;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TenantsLivewireTest extends TestCase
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

    private function tenantComponent(
        User $owner,
        Organization $organization
    ) {
        $this->actingAs($owner);

        return Livewire::test(
            'pages::organizations.tenants.index',
            ['organizationSlug' => $organization->slug]
        );
    }

    public function test_individual_tenant_can_be_registered_through_livewire(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'livewire-individual'
        );

        $this->tenantComponent($owner, $organization)
            ->call('openCreateForm')
            ->set('tenant_type', 'individual')
            ->set('first_name', 'John')
            ->set('last_name', 'Kamau')
            ->set('phone', '+254712345678')
            ->set('email', 'john@example.com')
            ->call('createTenant')
            ->assertHasNoErrors()
            ->assertSet('showCreateForm', false)
            ->assertSee('Tenant registered successfully.')
            ->assertSee('John Kamau');

        $this->assertDatabaseHas('tenants', [
            'organization_id' => $organization->id,
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'email' => 'john@example.com',
            'status' => 'active',
        ]);
    }

    public function test_business_tenant_can_be_registered_through_livewire(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'livewire-business'
        );

        $this->tenantComponent($owner, $organization)
            ->call('openCreateForm')
            ->set('tenant_type', 'business')
            ->set('business_name', 'Acme Enterprises Ltd')
            ->set('contact_person', 'Jane Wanjiku')
            ->set('phone', '+254722345678')
            ->set('email', 'accounts@acme.com')
            ->call('createTenant')
            ->assertHasNoErrors()
            ->assertSet('showCreateForm', false)
            ->assertSee('Tenant registered successfully.')
            ->assertSee('Acme Enterprises Ltd');

        $this->assertDatabaseHas('tenants', [
            'organization_id' => $organization->id,
            'tenant_type' => 'business',
            'business_name' => 'Acme Enterprises Ltd',
            'contact_person' => 'Jane Wanjiku',
            'phone' => '+254722345678',
            'email' => 'accounts@acme.com',
            'status' => 'active',
        ]);
    }

    public function test_incomplete_individual_registration_is_rejected(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'livewire-validation'
        );

        $this->tenantComponent($owner, $organization)
            ->call('openCreateForm')
            ->set('tenant_type', 'individual')
            ->set('phone', '+254733345678')
            ->call('createTenant')
            ->assertHasErrors([
                'first_name',
                'last_name',
            ]);

        $this->assertDatabaseCount('tenants', 0);
    }

    public function test_tenant_created_through_livewire_belongs_only_to_current_organization(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'livewire-owner'
        );

        $otherOrganization = $this->createOrganization(
            $owner,
            'livewire-other'
        );

        $this->tenantComponent($owner, $organization)
            ->call('openCreateForm')
            ->set('tenant_type', 'individual')
            ->set('first_name', 'Mary')
            ->set('last_name', 'Njeri')
            ->set('phone', '+254744345678')
            ->call('createTenant')
            ->assertHasNoErrors();

        $tenant = Tenant::where('phone', '+254744345678')->firstOrFail();

        $this->assertSame(
            $organization->id,
            $tenant->organization_id
        );

        $this->assertFalse(
            $otherOrganization->tenants()
                ->whereKey($tenant->id)
                ->exists()
        );
    }
}