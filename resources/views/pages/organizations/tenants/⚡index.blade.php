<?php

use App\Actions\Tenants\CreateTenant;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use Illuminate\Http\Request;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new
#[Layout('layouts.app')]
#[Title('Tenants')]
class extends Component
{
    use WithPagination;

    protected Organization $organization;

    protected OrganizationMembership $membership;

    #[Locked]
    public string $organizationSlug = '';

    public string $search = '';

    public bool $showCreateForm = false;

    public string $tenant_type = 'individual';

    public string $first_name = '';

    public string $last_name = '';

    public string $business_name = '';

    public string $contact_person = '';

    public string $email = '';

    public string $phone = '';

    public string $alternate_phone = '';

    public string $address = '';

    public string $notes = '';

    public function mount(
        Request $request,
        ?string $organizationSlug = null
    ): void {
        $organization = $request->attributes->get('current_organization');

        if ($organization instanceof Organization) {
            $this->organizationSlug = $organization->slug;

            return;
        }

        abort_unless(
            is_string($organizationSlug) && $organizationSlug !== '',
            404
        );

        $this->organizationSlug = $organizationSlug;
    }

    public function booted(): void
    {
        $user = auth()->user();

        abort_unless($user, 401);

        $organization = Organization::query()
            ->where('slug', $this->organizationSlug)
            ->where('status', 'active')
            ->firstOrFail();

        $membership = $organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', OrganizationMembership::STATUS_ACTIVE)
            ->first();

        abort_unless(
            $membership?->canViewTenants() === true,
            403,
            'You do not have permission to view tenants in this organization.'
        );

        $this->organization = $organization;
        $this->membership = $membership;
    }

    #[Computed]
    public function canManageTenants(): bool
    {
        return $this->membership->canManageTenants();
    }

    private function authorizeTenantManagement(): void
    {
        abort_unless(
            $this->membership->canManageTenants(),
            403,
            'You do not have permission to manage tenants in this organization.'
        );
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedTenantType(): void
    {
        $this->resetValidation();

        $this->reset([
            'first_name',
            'last_name',
            'business_name',
            'contact_person',
        ]);
    }

    #[Computed]
    public function tenants()
    {
        return $this->organization
            ->tenants()
            ->when(
                trim($this->search) !== '',
                function ($query) {
                    $search = trim($this->search);

                    $query->where(function ($builder) use ($search) {
                        $builder
                            ->where('first_name', 'ilike', "%{$search}%")
                            ->orWhere('last_name', 'ilike', "%{$search}%")
                            ->orWhere('business_name', 'ilike', "%{$search}%")
                            ->orWhere('contact_person', 'ilike', "%{$search}%")
                            ->orWhere('phone', 'ilike', "%{$search}%")
                            ->orWhere('alternate_phone', 'ilike', "%{$search}%")
                            ->orWhere('email', 'ilike', "%{$search}%");
                    });
                }
            )
            ->latest()
            ->paginate(10);
    }

    #[Computed]
    public function tenantCount(): int
    {
        return $this->organization->tenants()->count();
    }

    #[Computed]
    public function individualCount(): int
    {
        return $this->organization
            ->tenants()
            ->where('tenant_type', 'individual')
            ->count();
    }

    #[Computed]
    public function businessCount(): int
    {
        return $this->organization
            ->tenants()
            ->where('tenant_type', 'business')
            ->count();
    }

    #[Computed]
    public function activeCount(): int
    {
        return $this->organization
            ->tenants()
            ->where('status', 'active')
            ->count();
    }

    public function openCreateForm(): void
    {
        $this->authorizeTenantManagement();

        $this->resetValidation();
        $this->resetForm();

        $this->showCreateForm = true;
    }

    public function closeCreateForm(): void
    {
        $this->showCreateForm = false;

        $this->resetValidation();
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reset([
            'first_name',
            'last_name',
            'business_name',
            'contact_person',
            'email',
            'phone',
            'alternate_phone',
            'address',
            'notes',
        ]);

        $this->tenant_type = 'individual';
    }

    public function createTenant(CreateTenant $action): void
    {
        $this->authorizeTenantManagement();

        $this->resetValidation();

        $validated = $this->validate([
            'tenant_type' => [
                'required',
                'in:individual,business',
            ],

            'first_name' => [
                'required_if:tenant_type,individual',
                'nullable',
                'string',
                'max:255',
            ],

            'last_name' => [
                'required_if:tenant_type,individual',
                'nullable',
                'string',
                'max:255',
            ],

            'business_name' => [
                'required_if:tenant_type,business',
                'nullable',
                'string',
                'max:255',
            ],

            'contact_person' => [
                'nullable',
                'string',
                'max:255',
            ],

            'email' => [
                'nullable',
                'email',
                'max:255',
            ],

            'phone' => [
                'required',
                'string',
                'max:30',
            ],

            'alternate_phone' => [
                'nullable',
                'string',
                'max:30',
            ],

            'address' => [
                'nullable',
                'string',
            ],

            'notes' => [
                'nullable',
                'string',
            ],
        ]);

        $action->handle($this->organization, $validated);

        $this->showCreateForm = false;

        $this->resetForm();

        unset(
            $this->tenants,
            $this->tenantCount,
            $this->individualCount,
            $this->businessCount,
            $this->activeCount
        );

        session()->flash('success', 'Tenant registered successfully.');
    }
};
?>

<div class="flex flex-col gap-8">

    {{-- Page heading --}}
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="text-sm font-medium text-green-700 dark:text-green-400">
                TENANT MANAGEMENT
            </p>

            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                Tenants
            </h1>

            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                Manage individual and business tenant records across your portfolio.
            </p>
        </div>

        @if ($this->canManageTenants)
            <button
                type="button"
                wire:click="openCreateForm"
                class="inline-flex items-center gap-2 rounded-lg bg-green-700 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-green-800"
            >
                <span class="text-lg leading-none">+</span>
                Add tenant
            </button>
        @endif
    </div>

    {{-- Success message --}}
    @if (session()->has('success'))
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-800 dark:bg-green-900/20 dark:text-green-300">
            {{ session('success') }}
        </div>
    @endif

    {{-- Summary cards --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Total tenants</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">
                {{ $this->tenantCount }}
            </p>
            <p class="mt-2 text-xs text-zinc-500">Registered tenant records</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Individuals</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">
                {{ $this->individualCount }}
            </p>
            <p class="mt-2 text-xs text-zinc-500">Individual tenants</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Businesses</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">
                {{ $this->businessCount }}
            </p>
            <p class="mt-2 text-xs text-zinc-500">Business tenants</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Active tenants</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">
                {{ $this->activeCount }}
            </p>
            <p class="mt-2 text-xs text-zinc-500">Currently active records</p>
        </div>

    </div>

    {{-- Tenant listing --}}
    <div class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">

        <div class="flex flex-col gap-4 border-b border-zinc-200 p-5 dark:border-zinc-700 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="font-semibold text-zinc-900 dark:text-white">
                    Your tenants
                </h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    View and manage registered tenant records.
                </p>
            </div>

            <div class="w-full sm:max-w-xs">
                <input
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Search tenants..."
                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 outline-none focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                />
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/70 dark:text-zinc-400">
                    <tr>
                        <th class="px-5 py-4 font-medium">Tenant</th>
                        <th class="px-5 py-4 font-medium">Type</th>
                        <th class="px-5 py-4 font-medium">Contact</th>
                        <th class="px-5 py-4 font-medium">Email</th>
                        <th class="px-5 py-4 font-medium">Status</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($this->tenants as $tenant)
                        <tr wire:key="tenant-{{ $tenant->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">

                            <td class="px-5 py-4">
                                <a
                                    href="{{ route('organizations.tenants.show', [
                                        'organization' => $this->organizationSlug,
                                        'tenant' => $tenant->id,
                                    ]) }}"
                                    class="font-medium text-green-700 transition hover:text-green-800 hover:underline dark:text-green-400 dark:hover:text-green-300"
                                >
                                    {{ $tenant->display_name }}
                                </a>

                                @if ($tenant->tenant_type === 'business' && $tenant->contact_person)
                                    <p class="mt-1 text-xs text-zinc-500">
                                        Contact: {{ $tenant->contact_person }}
                                    </p>
                                @endif
                            </td>

                            <td class="px-5 py-4">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium {{ $tenant->tenant_type === 'business' ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300' : 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300' }}">
                                    {{ ucfirst($tenant->tenant_type) }}
                                </span>
                            </td>

                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ $tenant->phone }}

                                @if ($tenant->alternate_phone)
                                    <p class="mt-1 text-xs text-zinc-500">
                                        {{ $tenant->alternate_phone }}
                                    </p>
                                @endif
                            </td>

                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ $tenant->email ?: 'Not provided' }}
                            </td>

                            <td class="px-5 py-4">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium {{ $tenant->status === 'active' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-700 dark:text-zinc-300' }}">
                                    {{ ucfirst(str_replace('_', ' ', $tenant->status)) }}
                                </span>
                            </td>

                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-14 text-center">
                                <h3 class="font-medium text-zinc-900 dark:text-white">
                                    {{ $search !== '' ? 'No matching tenants found' : 'No tenants registered yet' }}
                                </h3>

                                <p class="mx-auto mt-2 max-w-sm text-sm text-zinc-500 dark:text-zinc-400">
                                    {{ $search !== '' ? 'Try another search term.' : 'Register your first tenant to begin managing your tenant records.' }}
                                </p>

                                @if ($search === '' && $this->canManageTenants)
                                    <button
                                        type="button"
                                        wire:click="openCreateForm"
                                        class="mt-4 rounded-lg bg-green-700 px-4 py-2 text-sm font-medium text-white hover:bg-green-800"
                                    >
                                        Add your first tenant
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="border-t border-zinc-200 px-5 py-4 dark:border-zinc-700">
            {{ $this->tenants->links() }}
        </div>
    </div>

    {{-- Create tenant modal --}}
    @if ($showCreateForm && $this->canManageTenants)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-black/50 p-4"
            wire:click.self="closeCreateForm"
            x-on:keydown.escape.window="$wire.closeCreateForm()"
        >
            <div class="my-auto w-full max-w-2xl rounded-xl bg-white shadow-xl dark:bg-zinc-900">

                <div class="flex items-center justify-between border-b border-zinc-200 px-6 py-5 dark:border-zinc-700">
                    <div>
                        <h2 class="text-lg font-semibold text-zinc-900 dark:text-white">
                            Register a tenant
                        </h2>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            Enter the tenant's contact and identification details.
                        </p>
                    </div>

                    <button
                        type="button"
                        wire:click="closeCreateForm"
                        class="text-xl text-zinc-400 hover:text-zinc-700 dark:hover:text-white"
                        aria-label="Close"
                    >
                        &times;
                    </button>
                </div>

                <form wire:submit="createTenant" class="space-y-5 p-6">

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Tenant type *
                        </label>

                        <select
                            wire:model.live="tenant_type"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        >
                            <option value="individual">Individual</option>
                            <option value="business">Business</option>
                        </select>

                        @error('tenant_type')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    @if ($tenant_type === 'individual')
                        <div class="grid gap-5 sm:grid-cols-2">
                            <div>
                                <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    First name *
                                </label>

                                <input
                                    type="text"
                                    wire:model="first_name"
                                    placeholder="e.g. John"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                />

                                @error('first_name')
                                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    Last name *
                                </label>

                                <input
                                    type="text"
                                    wire:model="last_name"
                                    placeholder="e.g. Kamau"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                />

                                @error('last_name')
                                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    @endif

                    @if ($tenant_type === 'business')
                        <div class="space-y-5">
                            <div>
                                <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    Business name *
                                </label>

                                <input
                                    type="text"
                                    wire:model="business_name"
                                    placeholder="e.g. Acme Enterprises Ltd"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                />

                                @error('business_name')
                                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    Contact person
                                </label>

                                <input
                                    type="text"
                                    wire:model="contact_person"
                                    placeholder="Name of the business representative"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                />

                                @error('contact_person')
                                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    @endif

                    <div class="border-t border-zinc-200 pt-5 dark:border-zinc-700">
                        <h3 class="font-medium text-zinc-900 dark:text-white">
                            Contact information
                        </h3>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            Provide at least one primary phone number.
                        </p>
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Phone number *
                        </label>

                        <input
                            type="tel"
                            wire:model="phone"
                            placeholder="e.g. +254712345678"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        />

                        @error('phone')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Alternate phone
                            </label>

                            <input
                                type="tel"
                                wire:model="alternate_phone"
                                placeholder="Optional"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            />

                            @error('alternate_phone')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Email address
                            </label>

                            <input
                                type="email"
                                wire:model="email"
                                placeholder="name@example.com"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            />

                            @error('email')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Address
                        </label>

                        <textarea
                            wire:model="address"
                            rows="2"
                            placeholder="Tenant's postal or physical address..."
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        ></textarea>

                        @error('address')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Internal notes
                        </label>

                        <textarea
                            wire:model="notes"
                            rows="3"
                            placeholder="Private notes for property management staff..."
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        ></textarea>

                        @error('notes')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-5 dark:border-zinc-700">
                        <button
                            type="button"
                            wire:click="closeCreateForm"
                            class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-300 dark:hover:bg-zinc-800"
                        >
                            Cancel
                        </button>

                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="createTenant"
                            class="rounded-lg bg-green-700 px-5 py-2.5 text-sm font-medium text-white hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <span wire:loading.remove wire:target="createTenant">
                                Save tenant
                            </span>

                            <span wire:loading wire:target="createTenant">
                                Saving...
                            </span>
                        </button>
                    </div>

                </form>
            </div>
        </div>
    @endif
</div>
