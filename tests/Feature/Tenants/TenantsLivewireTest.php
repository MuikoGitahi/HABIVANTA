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

    private function addMembership(
        User $user,
        Organization $organization,
        string $role,
        string $status = 'active'
    ): void {
        OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => $status,
            'joined_at' => now(),
        ]);
    }

    private function createTenant(
        Organization $organization,
        array $attributes = []
    ): Tenant {
        return $organization->tenants()->create(array_merge([
            'tenant_type' => 'individual',
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
            'email' => 'john@example.com',
            'status' => 'active',
        ], $attributes));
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

    private function tenantProfileComponent(
        User $user,
        Organization $organization,
        Tenant $tenant
    ) {
        $this->actingAs($user);

        return Livewire::test(
            'pages::organizations.tenants.show',
            [
                'organizationSlug' => $organization->slug,
                'tenant' => $tenant->id,
            ]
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

    public function test_member_can_view_tenants_but_cannot_open_registration_form(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'member-view-tenants'
        );

        $member = User::factory()->create();

        $this->addMembership(
            $member,
            $organization,
            OrganizationMembership::ROLE_MEMBER
        );

        $this->tenantComponent($member, $organization)
            ->assertOk()
            ->assertDontSee('Add tenant')
            ->call('openCreateForm')
            ->assertForbidden();
    }

    public function test_member_cannot_register_tenant_by_calling_create_action_directly(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'member-direct-create'
        );

        $member = User::factory()->create();

        $this->addMembership(
            $member,
            $organization,
            OrganizationMembership::ROLE_MEMBER
        );

        $this->tenantComponent($member, $organization)
            ->set('tenant_type', 'individual')
            ->set('first_name', 'Unauthorized')
            ->set('last_name', 'Tenant')
            ->set('phone', '+254700000001')
            ->call('createTenant')
            ->assertForbidden();

        $this->assertDatabaseMissing('tenants', [
            'organization_id' => $organization->id,
            'phone' => '+254700000001',
        ]);
    }

    public function test_admin_and_manager_can_register_tenants(): void
    {
        foreach ([
            OrganizationMembership::ROLE_ADMIN,
            OrganizationMembership::ROLE_MANAGER,
        ] as $role) {
            $owner = User::factory()->create();

            $organization = $this->createOrganization(
                $owner,
                'tenant-create-' . $role
            );

            $user = User::factory()->create();

            $this->addMembership(
                $user,
                $organization,
                $role
            );

            $phone = $role === OrganizationMembership::ROLE_ADMIN
                ? '+254700000002'
                : '+254700000003';

            $this->tenantComponent($user, $organization)
                ->call('openCreateForm')
                ->assertSet('showCreateForm', true)
                ->set('tenant_type', 'individual')
                ->set('first_name', ucfirst($role))
                ->set('last_name', 'Tenant')
                ->set('phone', $phone)
                ->call('createTenant')
                ->assertHasNoErrors()
                ->assertSee('Tenant registered successfully.');

            $this->assertDatabaseHas('tenants', [
                'organization_id' => $organization->id,
                'phone' => $phone,
                'status' => 'active',
            ]);
        }
    }

    public function test_owner_admin_and_manager_can_edit_tenant_details(): void
    {
        foreach ([
            OrganizationMembership::ROLE_OWNER,
            OrganizationMembership::ROLE_ADMIN,
            OrganizationMembership::ROLE_MANAGER,
        ] as $role) {
            $owner = User::factory()->create();

            $organization = $this->createOrganization(
                $owner,
                'tenant-edit-' . $role
            );

            if ($role === OrganizationMembership::ROLE_OWNER) {
                $user = $owner;
            } else {
                $user = User::factory()->create();

                $this->addMembership(
                    $user,
                    $organization,
                    $role
                );
            }

            $tenant = $this->createTenant($organization);

            $this->tenantProfileComponent($user, $organization, $tenant)
                ->assertOk()
                ->assertSee('Edit tenant')
                ->call('openEditForm')
                ->assertSet('showEditForm', true)
                ->set('first_name', ucfirst($role))
                ->set('last_name', 'Updated')
                ->set('phone', '+254700000010')
                ->set('email', '  UPDATED@EXAMPLE.COM  ')
                ->call('updateTenant')
                ->assertHasNoErrors()
                ->assertSet('showEditForm', false)
                ->assertSee('Tenant details updated successfully.')
                ->assertSee(ucfirst($role) . ' Updated');

            $this->assertDatabaseHas('tenants', [
                'id' => $tenant->id,
                'organization_id' => $organization->id,
                'first_name' => ucfirst($role),
                'last_name' => 'Updated',
                'phone' => '+254700000010',
                'email' => 'updated@example.com',
            ]);
        }
    }

    public function test_business_tenant_details_can_be_updated(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-edit-business'
        );

        $tenant = $this->createTenant($organization, [
            'tenant_type' => 'business',
            'first_name' => null,
            'last_name' => null,
            'business_name' => 'Old Business Ltd',
            'contact_person' => 'Old Contact',
        ]);

        $this->tenantProfileComponent($owner, $organization, $tenant)
            ->call('openEditForm')
            ->set('business_name', 'New Business Ltd')
            ->set('contact_person', 'New Contact')
            ->set('phone', '+254700000011')
            ->call('updateTenant')
            ->assertHasNoErrors()
            ->assertSet('showEditForm', false)
            ->assertSee('New Business Ltd');

        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'tenant_type' => 'business',
            'business_name' => 'New Business Ltd',
            'contact_person' => 'New Contact',
            'first_name' => null,
            'last_name' => null,
            'phone' => '+254700000011',
        ]);
    }

    public function test_member_can_view_tenant_profile_but_cannot_edit_it(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'member-view-tenant-profile'
        );

        $tenant = $this->createTenant($organization);

        $member = User::factory()->create();

        $this->addMembership(
            $member,
            $organization,
            OrganizationMembership::ROLE_MEMBER
        );

        $this->tenantProfileComponent($member, $organization, $tenant)
            ->assertOk()
            ->assertDontSee('Edit tenant')
            ->call('openEditForm')
            ->assertForbidden();
    }

    public function test_member_cannot_update_tenant_by_calling_action_directly(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'member-direct-edit-tenant'
        );

        $tenant = $this->createTenant($organization);

        $member = User::factory()->create();

        $this->addMembership(
            $member,
            $organization,
            OrganizationMembership::ROLE_MEMBER
        );

        $this->tenantProfileComponent($member, $organization, $tenant)
            ->set('first_name', 'Unauthorized')
            ->set('last_name', 'Update')
            ->set('phone', '+254700000012')
            ->call('updateTenant')
            ->assertForbidden();

        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
        ]);
    }

    public function test_invalid_individual_tenant_updates_are_rejected(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-edit-validation'
        );

        $tenant = $this->createTenant($organization);

        $this->tenantProfileComponent($owner, $organization, $tenant)
            ->call('openEditForm')
            ->set('first_name', '')
            ->set('last_name', '')
            ->set('phone', '')
            ->set('email', 'not-an-email')
            ->call('updateTenant')
            ->assertHasErrors([
                'first_name',
                'last_name',
                'phone',
                'email',
            ]);

        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'first_name' => 'John',
            'last_name' => 'Kamau',
            'phone' => '+254712345678',
        ]);
    }

    public function test_invalid_business_tenant_updates_are_rejected(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-edit-business-validation'
        );

        $tenant = $this->createTenant($organization, [
            'tenant_type' => 'business',
            'first_name' => null,
            'last_name' => null,
            'business_name' => 'Acme Ltd',
            'contact_person' => null,
        ]);

        $this->tenantProfileComponent($owner, $organization, $tenant)
            ->call('openEditForm')
            ->set('business_name', '')
            ->set('phone', '')
            ->call('updateTenant')
            ->assertHasErrors([
                'business_name',
                'phone',
            ]);

        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'business_name' => 'Acme Ltd',
            'phone' => '+254712345678',
        ]);
    }

    public function test_tenant_type_and_status_are_preserved_when_profile_is_updated(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-edit-protected-fields'
        );

        $tenant = $this->createTenant($organization, [
            'status' => 'inactive',
        ]);

        $this->tenantProfileComponent($owner, $organization, $tenant)
            ->call('openEditForm')
            ->set('first_name', 'Updated')
            ->set('last_name', 'Tenant')
            ->set('phone', '+254700000013')
            ->call('updateTenant')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'tenant_type' => 'individual',
            'status' => 'inactive',
            'first_name' => 'Updated',
            'last_name' => 'Tenant',
        ]);
    }

    public function test_tenant_profile_cannot_be_accessed_from_another_organization(): void
    {
        $owner = User::factory()->create();

        $organization = $this->createOrganization(
            $owner,
            'tenant-profile-original-org'
        );

        $otherOrganization = $this->createOrganization(
            $owner,
            'tenant-profile-other-org'
        );

        $tenant = $this->createTenant($organization);

        $this->tenantProfileComponent(
            $owner,
            $otherOrganization,
            $tenant
        )->assertStatus(404);

        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'organization_id' => $organization->id,
        ]);
    }
}
