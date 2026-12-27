<?php

use App\Actions\Tenants\ChangeTenantStatus;
use App\Actions\Tenants\UpdateTenant;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new
#[Layout('layouts.app')]
#[Title('Tenant details')]
class extends Component
{
    protected Organization $organization;

    protected OrganizationMembership $membership;

    #[Locked]
    public string $organizationSlug = '';

    #[Locked]
    public int $tenantId = 0;

    public bool $showEditForm = false;

    public bool $showStatusForm = false;

    public string $statusReason = '';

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
        string|int|null $tenant = null,
        ?string $organizationSlug = null
    ): void {
        $organization = $request->attributes->get('current_organization');

        if ($organization instanceof Organization) {
            $this->organizationSlug = $organization->slug;
        } else {
            abort_unless(
                is_string($organizationSlug) && $organizationSlug !== '',
                404
            );

            $this->organizationSlug = $organizationSlug;
        }

        abort_unless(
            $tenant !== null && ctype_digit((string) $tenant),
            404
        );

        $this->tenantId = (int) $tenant;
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

    #[Computed]
    public function tenant(): Tenant
    {
        return $this->organization
            ->tenants()
            ->with([
                'leases.unit.property',
                'leases.renewedFrom',
                'leases.renewals',
                'statusHistories.changedBy',
            ])
            ->whereKey($this->tenantId)
            ->firstOrFail();
    }

    #[Computed]
    public function leaseHistory()
    {
        return $this->tenant->leases
            ->sortByDesc(fn (Lease $lease) => $lease->start_date?->timestamp ?? 0)
            ->values();
    }

    #[Computed]
    public function activeLeaseCount(): int
    {
        return $this->tenant->leases
            ->where('status', Lease::STATUS_ACTIVE)
            ->count();
    }

    #[Computed]
    public function totalLeaseCount(): int
    {
        return $this->tenant->leases->count();
    }

    public function openEditForm(): void
    {
        $this->authorizeTenantManagement();

        $tenant = $this->tenant;

        $this->first_name = $tenant->first_name ?? '';
        $this->last_name = $tenant->last_name ?? '';
        $this->business_name = $tenant->business_name ?? '';
        $this->contact_person = $tenant->contact_person ?? '';
        $this->email = $tenant->email ?? '';
        $this->phone = $tenant->phone ?? '';
        $this->alternate_phone = $tenant->alternate_phone ?? '';
        $this->address = $tenant->address ?? '';
        $this->notes = $tenant->notes ?? '';

        $this->resetValidation();

        $this->showEditForm = true;
    }

    public function closeEditForm(): void
    {
        $this->showEditForm = false;
        $this->resetValidation();
    }

    public function updateTenant(UpdateTenant $action): void
    {
        $this->authorizeTenantManagement();

        $tenant = $this->tenant;

        $action->handle(
            $this->organization,
            $tenant,
            [
                'first_name' => $this->first_name,
                'last_name' => $this->last_name,
                'business_name' => $this->business_name,
                'contact_person' => $this->contact_person,
                'email' => $this->email,
                'phone' => $this->phone,
                'alternate_phone' => $this->alternate_phone,
                'address' => $this->address,
                'notes' => $this->notes,
            ]
        );

        unset($this->tenant);
        unset($this->leaseHistory);
        unset($this->activeLeaseCount);
        unset($this->totalLeaseCount);

        $this->showEditForm = false;

        session()->flash('tenant_success', 'Tenant details updated successfully.');
    }

    public function openStatusForm(): void
    {
        $this->authorizeTenantManagement();

        abort_unless(
            $this->tenant->status === 'active',
            422,
            'Only active tenants can be deactivated.'
        );

        $this->statusReason = '';
        $this->resetValidation();

        $this->showStatusForm = true;
    }

    public function closeStatusForm(): void
    {
        $this->showStatusForm = false;
        $this->statusReason = '';

        $this->resetValidation();
    }

    public function changeTenantStatus(ChangeTenantStatus $action): void
    {
        $this->authorizeTenantManagement();

        $tenant = $this->tenant;

        $newStatus = $tenant->status === 'active'
            ? 'inactive'
            : 'active';

        $action->handle(
            $this->organization,
            $tenant,
            auth()->user(),
            $newStatus,
            $newStatus === 'inactive'
                ? $this->statusReason
                : null
        );

        unset($this->tenant);
        unset($this->leaseHistory);
        unset($this->activeLeaseCount);
        unset($this->totalLeaseCount);

        $this->showStatusForm = false;
        $this->statusReason = '';

        $message = $newStatus === 'inactive'
            ? 'Tenant deactivated successfully.'
            : 'Tenant reactivated successfully.';

        session()->flash('tenant_success', $message);
    }

    public function leaseStatusClass(string $status): string
    {
        return match ($status) {
            Lease::STATUS_DRAFT =>
                'bg-zinc-100 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300',

            Lease::STATUS_PENDING_APPROVAL =>
                'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',

            Lease::STATUS_REJECTED,
            Lease::STATUS_CANCELLED =>
                'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',

            Lease::STATUS_APPROVED =>
                'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',

            Lease::STATUS_ACTIVE =>
                'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',

            Lease::STATUS_TERMINATED =>
                'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-300',

            Lease::STATUS_EXPIRED =>
                'bg-zinc-200 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300',

            default =>
                'bg-zinc-100 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300',
        };
    }
};
?>

@php
    $tenant = $this->tenant;

    $billingLabels = [
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'quarterly' => 'Quarterly',
        'semi_annually' => 'Semi-annually',
        'annually' => 'Annually',
    ];

    $typeLabels = [
        'residential' => 'Residential',
        'commercial' => 'Commercial',
        'other' => 'Other',
    ];
@endphp

<div class="flex flex-col gap-8">

    {{-- Header --}}
    <div>
        <a
            href="{{ route('organizations.tenants.index', ['organization' => $organizationSlug]) }}"
            class="inline-flex items-center gap-2 text-sm font-medium text-zinc-500 transition hover:text-green-700 dark:text-zinc-400 dark:hover:text-green-400"
        >
            <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" />
            </svg>
            Back to tenants
        </a>

        <div class="mt-5 flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
            <div>
                <p class="text-sm font-medium text-green-700 dark:text-green-400">
                    TENANT MANAGEMENT
                </p>

                <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ $tenant->display_name }}
                </h1>

                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ ucfirst($tenant->tenant_type) }} tenant
                    <span class="mx-1">&middot;</span>
                    Registered {{ $tenant->created_at?->format('d M Y') }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <span class="inline-flex w-fit items-center rounded-full px-3 py-1.5 text-sm font-medium
                    {{ $tenant->status === 'active'
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                        : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300' }}">
                    {{ ucfirst($tenant->status) }}
                </span>

                @if ($this->canManageTenants)
                    <button
                        type="button"
                        wire:click="openEditForm"
                        class="inline-flex items-center gap-2 rounded-lg bg-green-700 px-4 py-2 text-sm font-medium text-white transition hover:bg-green-800 focus:outline-none focus:ring-2 focus:ring-green-600 focus:ring-offset-2 dark:focus:ring-offset-zinc-900"
                    >
                        Edit tenant
                    </button>

                    @if ($tenant->status === 'active')
                        <button
                            type="button"
                            wire:click="openStatusForm"
                            class="inline-flex items-center gap-2 rounded-lg border border-red-200 bg-white px-4 py-2 text-sm font-medium text-red-700 transition hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-500 dark:border-red-900 dark:bg-zinc-900 dark:text-red-400 dark:hover:bg-red-950/30"
                        >
                            Deactivate tenant
                        </button>
                    @else
                        <button
                            type="button"
                            wire:click="changeTenantStatus"
                            wire:confirm="Are you sure you want to reactivate this tenant? They will be eligible for new leases again."
                            wire:loading.attr="disabled"
                            wire:target="changeTenantStatus"
                            class="inline-flex items-center gap-2 rounded-lg bg-green-700 px-4 py-2 text-sm font-medium text-white transition hover:bg-green-800 disabled:opacity-60"
                        >
                            Reactivate tenant
                        </button>
                    @endif
                @endif
            </div>
        </div>
    </div>

    @if (session()->has('tenant_success'))
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-900/20 dark:text-green-300">
            {{ session('tenant_success') }}
        </div>
    @endif

    {{-- Deactivation confirmation modal --}}
    @if ($showStatusForm)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-black/50 p-4"
            wire:keydown.escape.window="closeStatusForm"
        >
            <div class="my-8 w-full max-w-lg rounded-2xl border border-zinc-200 bg-white shadow-xl dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-6 py-5 dark:border-zinc-700">
                    <h2 class="text-lg font-semibold text-zinc-900 dark:text-white">
                        Deactivate tenant
                    </h2>

                    <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                        This tenant will no longer be eligible for new leases. Existing leases, invoices, payments and historical records will remain unchanged.
                    </p>
                </div>

                <form wire:submit="changeTenantStatus">
                    <div class="space-y-4 px-6 py-5">
                        <div>
                            <label for="statusReason" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Reason for deactivation <span class="text-red-500">*</span>
                            </label>

                            <textarea
                                id="statusReason"
                                wire:model="statusReason"
                                rows="4"
                                maxlength="5000"
                                required
                                placeholder="Explain why this tenant is being deactivated..."
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            ></textarea>

                            @error('reason')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror

                            @error('statusReason')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="flex flex-col-reverse gap-3 border-t border-zinc-200 px-6 py-4 sm:flex-row sm:justify-end dark:border-zinc-700">
                        <button
                            type="button"
                            wire:click="closeStatusForm"
                            class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-medium text-zinc-700 transition hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-300 dark:hover:bg-zinc-800"
                        >
                            Cancel
                        </button>

                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="changeTenantStatus"
                            class="rounded-lg bg-red-600 px-5 py-2.5 text-sm font-medium text-white transition hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <span wire:loading.remove wire:target="changeTenantStatus">
                                Confirm deactivation
                            </span>
                            <span wire:loading wire:target="changeTenantStatus">
                                Deactivating...
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- Edit tenant modal --}}
    @if ($showEditForm)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-black/50 p-4"
            wire:keydown.escape.window="closeEditForm"
        >
            <div class="my-8 w-full max-w-2xl rounded-2xl border border-zinc-200 bg-white shadow-xl dark:border-zinc-700 dark:bg-zinc-900">
                <div class="flex items-start justify-between border-b border-zinc-200 px-6 py-5 dark:border-zinc-700">
                    <div>
                        <h2 class="text-lg font-semibold text-zinc-900 dark:text-white">
                            Edit tenant details
                        </h2>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            Update the registered contact and profile information.
                        </p>
                    </div>

                    <button
                        type="button"
                        wire:click="closeEditForm"
                        class="rounded-lg p-2 text-zinc-400 transition hover:bg-zinc-100 hover:text-zinc-700 dark:hover:bg-zinc-800 dark:hover:text-zinc-200"
                        aria-label="Close"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m6 6 12 12M18 6 6 18" />
                        </svg>
                    </button>
                </div>

                <form wire:submit="updateTenant">
                    <div class="max-h-[65vh] space-y-5 overflow-y-auto px-6 py-5">

                        <div class="rounded-lg bg-zinc-50 px-4 py-3 dark:bg-zinc-800/60">
                            <p class="text-xs font-medium uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                                Tenant type
                            </p>
                            <p class="mt-1 text-sm font-semibold text-zinc-900 dark:text-white">
                                {{ ucfirst($tenant->tenant_type) }}
                            </p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                Tenant type cannot be changed after registration.
                            </p>
                        </div>

                        @if ($tenant->tenant_type === 'individual')
                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="first_name" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        First name <span class="text-red-500">*</span>
                                    </label>
                                    <input
                                        id="first_name"
                                        type="text"
                                        wire:model="first_name"
                                        autocomplete="given-name"
                                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                    />
                                    @error('first_name')
                                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <label for="last_name" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Last name <span class="text-red-500">*</span>
                                    </label>
                                    <input
                                        id="last_name"
                                        type="text"
                                        wire:model="last_name"
                                        autocomplete="family-name"
                                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                    />
                                    @error('last_name')
                                        <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                        @else
                            <div>
                                <label for="business_name" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    Business name <span class="text-red-500">*</span>
                                </label>
                                <input
                                    id="business_name"
                                    type="text"
                                    wire:model="business_name"
                                    autocomplete="organization"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                />
                                @error('business_name')
                                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="contact_person" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    Contact person
                                </label>
                                <input
                                    id="contact_person"
                                    type="text"
                                    wire:model="contact_person"
                                    autocomplete="name"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                />
                                @error('contact_person')
                                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif

                        <div class="grid gap-5 sm:grid-cols-2">
                            <div>
                                <label for="phone" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    Primary phone <span class="text-red-500">*</span>
                                </label>
                                <input
                                    id="phone"
                                    type="tel"
                                    wire:model="phone"
                                    autocomplete="tel"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                />
                                @error('phone')
                                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="alternate_phone" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                    Alternative phone
                                </label>
                                <input
                                    id="alternate_phone"
                                    type="tel"
                                    wire:model="alternate_phone"
                                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                />
                                @error('alternate_phone')
                                    <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <div>
                            <label for="email" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Email address
                            </label>
                            <input
                                id="email"
                                type="email"
                                wire:model="email"
                                autocomplete="email"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            />
                            @error('email')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="address" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Address
                            </label>
                            <textarea
                                id="address"
                                wire:model="address"
                                rows="2"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            ></textarea>
                            @error('address')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="notes" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Internal notes
                            </label>
                            <textarea
                                id="notes"
                                wire:model="notes"
                                rows="3"
                                placeholder="Add any relevant internal notes about this tenant..."
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            ></textarea>
                            @error('notes')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                    </div>

                    <div class="flex flex-col-reverse gap-3 border-t border-zinc-200 px-6 py-4 sm:flex-row sm:justify-end dark:border-zinc-700">
                        <button
                            type="button"
                            wire:click="closeEditForm"
                            class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-medium text-zinc-700 transition hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-300 dark:hover:bg-zinc-800"
                        >
                            Cancel
                        </button>

                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="updateTenant"
                            class="rounded-lg bg-green-700 px-5 py-2.5 text-sm font-medium text-white transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <span wire:loading.remove wire:target="updateTenant">Save changes</span>
                            <span wire:loading wire:target="updateTenant">Saving...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- Summary --}}
    <div class="grid gap-4 sm:grid-cols-3">

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Total leases</p>
            <p class="mt-3 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                {{ $this->totalLeaseCount }}
            </p>
            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                Recorded lease agreements
            </p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Active leases</p>
            <p class="mt-3 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                {{ $this->activeLeaseCount }}
            </p>
            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                Currently active agreements
            </p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Tenant since</p>
            <p class="mt-3 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                {{ $tenant->created_at?->format('d M Y') ?? '—' }}
            </p>
            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                Registration date
            </p>
        </div>

    </div>

    <div class="grid gap-6 xl:grid-cols-3">

        {{-- Main content --}}
        <div class="flex flex-col gap-6 xl:col-span-2">

            {{-- Contact information --}}
            <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <h2 class="font-semibold text-zinc-900 dark:text-white">
                        Contact information
                    </h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        Registered tenant details and communication information.
                    </p>
                </div>

                <div class="grid gap-5 p-5 sm:grid-cols-2">

                    @if ($tenant->tenant_type === 'individual')
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">First name</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $tenant->first_name ?: 'Not provided' }}
                            </p>
                        </div>

                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Last name</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $tenant->last_name ?: 'Not provided' }}
                            </p>
                        </div>
                    @else
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Business name</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $tenant->business_name ?: 'Not provided' }}
                            </p>
                        </div>

                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Contact person</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $tenant->contact_person ?: 'Not provided' }}
                            </p>
                        </div>
                    @endif

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Primary phone</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $tenant->phone ?: 'Not provided' }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Alternative phone</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $tenant->alternate_phone ?: 'Not provided' }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Email address</p>
                        <p class="mt-1 break-all font-medium text-zinc-900 dark:text-white">
                            {{ $tenant->email ?: 'Not provided' }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Address</p>
                        <p class="mt-1 whitespace-pre-line font-medium text-zinc-900 dark:text-white">
                            {{ $tenant->address ?: 'Not provided' }}
                        </p>
                    </div>

                </div>
            </section>

            {{-- Lease history --}}
            <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <h2 class="font-semibold text-zinc-900 dark:text-white">
                        Lease history
                    </h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        Lease agreements associated with this tenant, ordered by commencement date.
                    </p>
                </div>

                @if ($this->leaseHistory->isEmpty())
                    <div class="p-8 text-center">
                        <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-zinc-100 dark:bg-zinc-800">
                            <svg xmlns="http://www.w3.org/2000/svg" class="size-6 text-zinc-500 dark:text-zinc-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3M4 11h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z" />
                            </svg>
                        </div>

                        <h3 class="mt-3 text-sm font-semibold text-zinc-900 dark:text-white">
                            No leases recorded
                        </h3>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            Lease agreements created for this tenant will appear here.
                        </p>
                    </div>
                @else
                    <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach ($this->leaseHistory as $lease)
                            @php
                                $unit = $lease->unit;
                                $property = $unit?->property;
                            @endphp

                            <div wire:key="tenant-lease-{{ $lease->id }}" class="p-5">
                                <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                                    <div>
                                        <a
                                            href="{{ route('organizations.leases.show', [
                                                'organization' => $organizationSlug,
                                                'lease' => $lease->id,
                                            ]) }}"
                                            class="font-semibold text-zinc-900 transition hover:text-green-700 dark:text-white dark:hover:text-green-400"
                                        >
                                            {{ $lease->lease_reference }}
                                        </a>

                                        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                                            {{ $property?->name ?? 'Property unavailable' }}
                                            <span class="mx-1">&middot;</span>
                                            Unit {{ $unit?->unit_number ?? 'N/A' }}
                                        </p>
                                    </div>

                                    <span class="inline-flex w-fit items-center rounded-full px-3 py-1 text-xs font-medium {{ $this->leaseStatusClass($lease->status) }}">
                                        {{ ucfirst(str_replace('_', ' ', $lease->status)) }}
                                    </span>
                                </div>

                                <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">

                                    <div>
                                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Lease type</p>
                                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                                            {{ $typeLabels[$lease->lease_type] ?? ucfirst($lease->lease_type) }}
                                        </p>
                                    </div>

                                    <div>
                                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Rent</p>
                                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                                            {{ $lease->currency }} {{ number_format((float) $lease->rent_amount, 2) }}
                                        </p>
                                        <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
                                            {{ $billingLabels[$lease->billing_frequency] ?? ucfirst($lease->billing_frequency) }}
                                        </p>
                                    </div>

                                    <div>
                                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Security deposit</p>
                                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                                            {{ $lease->currency }} {{ number_format((float) $lease->deposit_required, 2) }}
                                        </p>
                                    </div>

                                    <div>
                                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Commencement</p>
                                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                                            {{ $lease->start_date?->format('d M Y') ?? '—' }}
                                        </p>
                                    </div>

                                    <div>
                                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Contractual end</p>
                                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                                            {{ $lease->end_date?->format('d M Y') ?? 'Open-ended' }}
                                        </p>
                                    </div>

                                    @if ($lease->actual_end_date)
                                        <div>
                                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Actual end date</p>
                                            <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                                                {{ $lease->actual_end_date->format('d M Y') }}
                                            </p>
                                        </div>
                                    @endif

                                </div>

                                {{-- Renewal relationships --}}
                                @if ($lease->renewedFrom || $lease->renewals->isNotEmpty())
                                    <div class="mt-4 rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/60">
                                        <p class="text-xs font-semibold text-zinc-600 dark:text-zinc-300">
                                            Renewal history
                                        </p>

                                        @if ($lease->renewedFrom)
                                            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                                                Renewed from:
                                                <a
                                                    href="{{ route('organizations.leases.show', [
                                                        'organization' => $organizationSlug,
                                                        'lease' => $lease->renewedFrom->id,
                                                    ]) }}"
                                                    class="font-medium text-green-700 hover:underline dark:text-green-400"
                                                >
                                                    {{ $lease->renewedFrom->lease_reference }}
                                                </a>
                                            </p>
                                        @endif

                                        @foreach ($lease->renewals as $renewal)
                                            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                                                Renewed as:
                                                <a
                                                    href="{{ route('organizations.leases.show', [
                                                        'organization' => $organizationSlug,
                                                        'lease' => $renewal->id,
                                                    ]) }}"
                                                    class="font-medium text-green-700 hover:underline dark:text-green-400"
                                                >
                                                    {{ $renewal->lease_reference }}
                                                </a>
                                            </p>
                                        @endforeach
                                    </div>
                                @endif

                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            {{-- Tenant status history --}}
            <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <h2 class="font-semibold text-zinc-900 dark:text-white">
                        Status history
                    </h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        A record of tenant activation and deactivation events.
                    </p>
                </div>

                @if ($tenant->statusHistories->isEmpty())
                    <div class="p-6 text-sm text-zinc-500 dark:text-zinc-400">
                        No status changes have been recorded.
                    </div>
                @else
                    <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach ($tenant->statusHistories as $history)
                            <div
                                wire:key="tenant-status-history-{{ $history->id }}"
                                class="flex gap-4 p-5"
                            >
                                <div class="mt-1 flex size-9 shrink-0 items-center justify-center rounded-full
                                    {{ $history->new_status === 'inactive'
                                        ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'
                                        : 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' }}"
                                >
                                    @if ($history->new_status === 'inactive')
                                        <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                                        </svg>
                                    @else
                                        <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" />
                                        </svg>
                                    @endif
                                </div>

                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-semibold text-zinc-900 dark:text-white">
                                        {{ ucfirst($history->previous_status) }}
                                        <span class="mx-1 text-zinc-400">&rarr;</span>
                                        {{ ucfirst($history->new_status) }}
                                    </p>

                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                        Changed by {{ $history->changedBy?->name ?? 'Unknown user' }}
                                        <span class="mx-1">&middot;</span>
                                        {{ $history->created_at?->format('d M Y, H:i') }}
                                    </p>

                                    @if ($history->reason)
                                        <p class="mt-3 whitespace-pre-line text-sm leading-6 text-zinc-600 dark:text-zinc-300">
                                            {{ $history->reason }}
                                        </p>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            {{-- Internal notes --}}
            @if ($tenant->notes)
                <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                        <h2 class="font-semibold text-zinc-900 dark:text-white">
                            Internal notes
                        </h2>
                    </div>

                    <div class="whitespace-pre-line p-5 text-sm leading-6 text-zinc-700 dark:text-zinc-300">{{ $tenant->notes }}</div>
                </section>
            @endif

        </div>

        {{-- Sidebar --}}
        <aside class="flex flex-col gap-6">

            <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <h2 class="font-semibold text-zinc-900 dark:text-white">
                        Record information
                    </h2>
                </div>

                <div class="space-y-4 p-5">
                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Tenant ID</p>
                        <p class="mt-1 break-all text-sm font-medium text-zinc-900 dark:text-white">
                            {{ $tenant->id }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Tenant type</p>
                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                            {{ ucfirst($tenant->tenant_type) }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Registered</p>
                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                            {{ $tenant->created_at?->format('d M Y, H:i') }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Last updated</p>
                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                            {{ $tenant->updated_at?->format('d M Y, H:i') }}
                        </p>
                    </div>
                </div>
            </section>

        </aside>

    </div>

</div>
