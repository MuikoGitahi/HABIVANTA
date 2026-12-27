<?php

use App\Actions\Leases\CreateLease;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Unit;
use Illuminate\Http\Request;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new
#[Layout('layouts.app')]
#[Title('Leases')]
class extends Component
{
    use WithPagination;

    protected Organization $organization;

    #[Locked]
    public string $organizationSlug = '';

    public string $search = '';

    public string $statusFilter = 'all';

    public string $typeFilter = 'all';

    public string $billingFilter = 'all';

    public bool $showCreateModal = false;

    public ?int $tenant_id = null;

    public ?int $property_id = null;

    public ?int $unit_id = null;

    public string $lease_type = Lease::TYPE_RESIDENTIAL;

    public string $lease_term = Lease::TERM_FIXED;

    public string $start_date = '';

    public ?string $end_date = null;

    public string $rent_amount = '';

    public string $currency = 'KES';

    public string $billing_frequency = Lease::BILLING_MONTHLY;

    public int $rent_due_day = 1;

    public bool $due_at_month_end = false;

    public string $deposit_required = '0';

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
            $membership,
            403,
            'You do not have access to this organization.'
        );

        $this->organization = $organization;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
    {
        $this->resetPage();
    }

    public function updatedBillingFilter(): void
    {
        $this->resetPage();
    }

    public function updatedPropertyId(): void
    {
        $this->unit_id = null;
        $this->rent_amount = '';
        $this->deposit_required = '';
    }

    public function updatedUnitId(): void
    {
        if (! $this->unit_id || ! $this->property_id) {
            $this->rent_amount = '';
            $this->deposit_required = '';

            return;
        }

        $unit = Unit::query()
            ->whereKey($this->unit_id)
            ->whereNotIn('status', ['maintenance', 'inactive'])
            ->whereHas('property', function ($query) {
                $query
                    ->whereKey($this->property_id)
                    ->where('organization_id', $this->organization->id)
                    ->where('status', 'active');
            })
            ->first();

        if (! $unit) {
            $this->unit_id = null;
            $this->rent_amount = '';
            $this->deposit_required = '';

            return;
        }

        $this->rent_amount = $unit->market_rent !== null
            ? (string) $unit->market_rent
            : '';

        $this->deposit_required = $unit->deposit_required !== null
            ? (string) $unit->deposit_required
            : '';
    }

    public function updatedLeaseTerm(): void
    {
        if ($this->lease_term === Lease::TERM_OPEN_ENDED) {
            $this->end_date = null;
        }
    }

    public function updatedBillingFrequency(): void
    {
        if ($this->billing_frequency === Lease::BILLING_WEEKLY) {
            $this->rent_due_day = 1;
            $this->due_at_month_end = false;
        }
    }

    public function clearFilters(): void
    {
        $this->reset([
            'search',
            'statusFilter',
            'typeFilter',
            'billingFilter',
        ]);

        $this->resetPage();
    }

    public function openCreateModal(): void
    {
        $this->authorizeLeaseManagement();

        $this->resetCreateForm();

        $this->showCreateModal = true;
    }

    public function closeCreateModal(): void
    {
        $this->showCreateModal = false;

        $this->resetValidation();
    }

    public function createLease(CreateLease $action): void
    {
        $this->authorizeLeaseManagement();

        $data = [
            'tenant_id' => $this->tenant_id,
            'unit_id' => $this->unit_id,
            'lease_type' => $this->lease_type,
            'lease_term' => $this->lease_term,
            'start_date' => $this->start_date,
            'end_date' => $this->lease_term === Lease::TERM_FIXED
                ? $this->end_date
                : null,
            'rent_amount' => $this->rent_amount,
            'currency' => $this->currency,
            'billing_frequency' => $this->billing_frequency,
            'rent_due_day' => $this->rent_due_day,
            'due_at_month_end' => $this->due_at_month_end,
            'deposit_required' => $this->deposit_required,
            'notes' => $this->notes,
        ];

        $lease = $action->handle(
            $this->organization,
            $data
        );

        $this->showCreateModal = false;

        $this->resetCreateForm();

        unset(
            $this->leases,
            $this->leaseCount,
            $this->activeCount,
            $this->pendingCount,
            $this->expiredCount
        );

        $this->dispatch(
            'lease-created',
            reference: $lease->lease_reference
        );

        session()->flash(
            'success',
            'Lease ' . $lease->lease_reference . ' was created successfully as a draft.'
        );
    }

    private function authorizeLeaseManagement(): void
    {
        $membership = $this->organization
            ->memberships()
            ->where('user_id', auth()->id())
            ->where('status', OrganizationMembership::STATUS_ACTIVE)
            ->first();

        abort_unless(
            $membership && $membership->canManageLeases(),
            403,
            'You do not have permission to create or manage leases.'
        );
    }

    private function resetCreateForm(): void
    {
        $this->resetValidation();

        $this->tenant_id = null;
        $this->property_id = null;
        $this->unit_id = null;

        $this->lease_type = Lease::TYPE_RESIDENTIAL;
        $this->lease_term = Lease::TERM_FIXED;

        $this->start_date = now()->toDateString();
        $this->end_date = now()->addYear()->toDateString();

        $this->rent_amount = '';
        $this->currency = 'KES';

        $this->billing_frequency = Lease::BILLING_MONTHLY;
        $this->rent_due_day = 1;
        $this->due_at_month_end = false;

        $this->deposit_required = '0';
        $this->notes = '';
    }

    #[Computed]
    public function tenants()
    {
        return $this->organization
            ->tenants()
            ->where('status', 'active')
            ->orderBy('first_name')
            ->orderBy('business_name')
            ->get();
    }

    #[Computed]
    public function properties()
    {
        return $this->organization
            ->properties()
            ->where('status', 'active')
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function units()
    {
        if (! $this->property_id) {
            return collect();
        }

        return Unit::query()
            ->where('status', '!=', 'maintenance')
            ->where('status', '!=', 'inactive')
            ->whereHas('property', function ($query) {
                $query
                    ->whereKey($this->property_id)
                    ->where('organization_id', $this->organization->id)
                    ->where('status', 'active');
            })
            ->orderBy('unit_number')
            ->get();
    }

    #[Computed]
    public function selectedUnit(): ?Unit
    {
        if (! $this->unit_id || ! $this->property_id) {
            return null;
        }

        return Unit::query()
            ->with('property')
            ->whereKey($this->unit_id)
            ->whereNotIn('status', ['maintenance', 'inactive'])
            ->whereHas('property', function ($query) {
                $query
                    ->whereKey($this->property_id)
                    ->where('organization_id', $this->organization->id)
                    ->where('status', 'active');
            })
            ->first();
    }

    #[Computed]
    public function leases()
    {
        return $this->organization
            ->leases()
            ->with([
                'tenant',
                'unit.property',
            ])
            ->when(
                trim($this->search) !== '',
                function ($query) {
                    $search = trim($this->search);

                    $query->where(function ($builder) use ($search) {
                        $builder
                            ->where('lease_reference', 'ilike', "%{$search}%")
                            ->orWhereHas('tenant', function ($tenantQuery) use ($search) {
                                $tenantQuery->where(function ($tenantBuilder) use ($search) {
                                    $tenantBuilder
                                        ->where('first_name', 'ilike', "%{$search}%")
                                        ->orWhere('last_name', 'ilike', "%{$search}%")
                                        ->orWhere('business_name', 'ilike', "%{$search}%")
                                        ->orWhere('contact_person', 'ilike', "%{$search}%")
                                        ->orWhere('phone', 'ilike', "%{$search}%");
                                });
                            })
                            ->orWhereHas('unit', function ($unitQuery) use ($search) {
                                $unitQuery
                                    ->where('unit_number', 'ilike', "%{$search}%")
                                    ->orWhereHas('property', function ($propertyQuery) use ($search) {
                                        $propertyQuery->where(
                                            'name',
                                            'ilike',
                                            "%{$search}%"
                                        );
                                    });
                            });
                    });
                }
            )
            ->when(
                $this->statusFilter !== 'all',
                fn ($query) => $query->where(
                    'status',
                    $this->statusFilter
                )
            )
            ->when(
                $this->typeFilter !== 'all',
                fn ($query) => $query->where(
                    'lease_type',
                    $this->typeFilter
                )
            )
            ->when(
                $this->billingFilter !== 'all',
                fn ($query) => $query->where(
                    'billing_frequency',
                    $this->billingFilter
                )
            )
            ->latest()
            ->paginate(10);
    }

    #[Computed]
    public function leaseCount(): int
    {
        return $this->organization->leases()->count();
    }

    #[Computed]
    public function activeCount(): int
    {
        return $this->organization
            ->leases()
            ->where('status', Lease::STATUS_ACTIVE)
            ->count();
    }

    #[Computed]
    public function pendingCount(): int
    {
        return $this->organization
            ->leases()
            ->where('status', Lease::STATUS_PENDING_APPROVAL)
            ->count();
    }

    #[Computed]
    public function expiredCount(): int
    {
        return $this->organization
            ->leases()
            ->where('status', Lease::STATUS_EXPIRED)
            ->count();
    }
};
?>

<div class="flex flex-col gap-8">

    {{-- Page heading --}}
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="text-sm font-medium text-green-700 dark:text-green-400">
                LEASE MANAGEMENT
            </p>

            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                Leases
            </h1>

            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                Manage tenancy agreements and monitor lease activity across your portfolio.
            </p>
        </div>

        @if (auth()->check() && $this->organization->memberships()
            ->where('user_id', auth()->id())
            ->where('status', 'active')
            ->first()?->canManageLeases())

            <button
                type="button"
                wire:click="openCreateModal"
                class="inline-flex items-center justify-center gap-2 rounded-lg bg-green-700 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-green-800 focus:outline-none focus:ring-2 focus:ring-green-600 focus:ring-offset-2 dark:bg-green-600 dark:hover:bg-green-500"
            >
                <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                </svg>
                Create lease
            </button>
        @endif
    </div>

    {{-- Success message --}}
    @if (session()->has('success'))
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-900/20 dark:text-green-300">
            {{ session('success') }}
        </div>
    @endif

    {{-- Summary cards --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Total leases</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">{{ number_format($this->leaseCount) }}</p>
            <p class="mt-2 text-xs text-zinc-500">All recorded tenancy agreements</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Active leases</p>
            <p class="mt-3 text-3xl font-semibold text-green-700 dark:text-green-400">{{ number_format($this->activeCount) }}</p>
            <p class="mt-2 text-xs text-zinc-500">Currently active agreements</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Pending approval</p>
            <p class="mt-3 text-3xl font-semibold text-amber-600 dark:text-amber-400">{{ number_format($this->pendingCount) }}</p>
            <p class="mt-2 text-xs text-zinc-500">Awaiting an approval decision</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Expired leases</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-600 dark:text-zinc-300">{{ number_format($this->expiredCount) }}</p>
            <p class="mt-2 text-xs text-zinc-500">Agreements past their contractual end date</p>
        </div>

    </div>

    {{-- Lease listing --}}
    <div class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">

        <div class="border-b border-zinc-200 p-5 dark:border-zinc-700">
            <div class="flex flex-col gap-4">
                <div>
                    <h2 class="font-semibold text-zinc-900 dark:text-white">All leases</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        View current and historical tenancy agreements.
                    </p>
                </div>

                <div class="w-full">
                    <input
                        type="search"
                        wire:model.live.debounce.300ms="search"
                        placeholder="Search by tenant, property, unit or lease reference..."
                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                    />
                </div>

                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <select wire:model.live="statusFilter" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-700 outline-none focus:border-green-600 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                        <option value="all">All statuses</option>
                        <option value="draft">Draft</option>
                        <option value="pending_approval">Pending approval</option>
                        <option value="rejected">Rejected</option>
                        <option value="approved">Approved</option>
                        <option value="active">Active</option>
                        <option value="expired">Expired</option>
                        <option value="terminated">Terminated</option>
                        <option value="cancelled">Cancelled</option>
                    </select>

                    <select wire:model.live="typeFilter" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-700 outline-none focus:border-green-600 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                        <option value="all">All lease types</option>
                        <option value="residential">Residential</option>
                        <option value="commercial">Commercial</option>
                        <option value="other">Other</option>
                    </select>

                    <select wire:model.live="billingFilter" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-700 outline-none focus:border-green-600 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                        <option value="all">All billing frequencies</option>
                        <option value="weekly">Weekly</option>
                        <option value="monthly">Monthly</option>
                        <option value="quarterly">Quarterly</option>
                        <option value="semi_annually">Semi-annually</option>
                        <option value="annually">Annually</option>
                    </select>

                    <button
                        type="button"
                        wire:click="clearFilters"
                        class="rounded-lg border border-zinc-300 px-3 py-2.5 text-sm font-medium text-zinc-600 transition hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-300 dark:hover:bg-zinc-800"
                    >
                        Clear filters
                    </button>
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full min-w-[1050px] text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/70 dark:text-zinc-400">
                    <tr>
                        <th class="px-5 py-4 font-medium">Tenant / Reference</th>
                        <th class="px-5 py-4 font-medium">Property / Unit</th>
                        <th class="px-5 py-4 font-medium">Rent</th>
                        <th class="px-5 py-4 font-medium">Billing</th>
                        <th class="px-5 py-4 font-medium">Lease period</th>
                        <th class="px-5 py-4 font-medium">Status</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($this->leases as $lease)
                        <tr wire:key="lease-{{ $lease->id }}" class="transition hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                            <td class="px-5 py-4">
                                <p class="font-medium text-zinc-900 dark:text-white">
                                    {{ $lease->tenant?->display_name ?? 'Tenant unavailable' }}
                                </p>

                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $lease->lease_reference ?? 'Reference unavailable' }}
                                </p>

                                <a
                                    href="{{ route('organizations.leases.show', [
                                        'organization' => $organizationSlug,
                                        'lease' => $lease->id,
                                    ]) }}"
                                    class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-green-700 transition hover:text-green-800 dark:text-green-400 dark:hover:text-green-300"
                                >
                                    View details
                                    <svg xmlns="http://www.w3.org/2000/svg" class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 17 17 7M7 7h10v10" />
                                    </svg>
                                </a>
                            </td>

                            <td class="px-5 py-4">
                                <p class="font-medium text-zinc-800 dark:text-zinc-200">
                                    {{ $lease->unit?->property?->name ?? 'Property unavailable' }}
                                </p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    Unit {{ $lease->unit?->unit_number ?? 'N/A' }}
                                </p>
                            </td>

                            <td class="px-5 py-4">
                                <p class="font-medium text-zinc-900 dark:text-white">
                                    {{ $lease->currency }} {{ number_format((float) $lease->rent_amount, 2) }}
                                </p>
                            </td>

                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ ucfirst(str_replace('_', '-', $lease->billing_frequency)) }}
                            </td>

                            <td class="px-5 py-4">
                                <p class="text-zinc-700 dark:text-zinc-300">
                                    {{ $lease->start_date?->format('d M Y') }}
                                </p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    @if ($lease->actual_end_date)
                                        Ended {{ $lease->actual_end_date->format('d M Y') }}
                                    @elseif ($lease->end_date)
                                        Until {{ $lease->end_date->format('d M Y') }}
                                    @else
                                        Open-ended
                                    @endif
                                </p>
                            </td>

                            <td class="px-5 py-4">
                                @php
                                    $statusStyles = [
                                        'draft' => 'bg-zinc-100 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300',
                                        'pending_approval' => 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
                                        'rejected' => 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
                                        'approved' => 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
                                        'active' => 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
                                        'expired' => 'bg-zinc-200 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300',
                                        'terminated' => 'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-300',
                                        'cancelled' => 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
                                    ];

                                    $statusClass = $statusStyles[$lease->status] ?? 'bg-zinc-100 text-zinc-700';
                                @endphp

                                <span class="inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-medium {{ $statusClass }}">
                                    {{ ucfirst(str_replace('_', ' ', $lease->status)) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-5 py-16 text-center">
                                <div class="mx-auto max-w-sm">
                                    <div class="mx-auto flex size-12 items-center justify-center rounded-full bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="size-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M8 7h8M8 11h8M8 15h5M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" />
                                        </svg>
                                    </div>

                                    <h3 class="mt-4 font-medium text-zinc-900 dark:text-white">
                                        {{ $search !== '' || $statusFilter !== 'all' || $typeFilter !== 'all' || $billingFilter !== 'all' ? 'No matching leases found' : 'No leases recorded yet' }}
                                    </h3>

                                    <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                                        {{ $search !== '' || $statusFilter !== 'all' || $typeFilter !== 'all' || $billingFilter !== 'all' ? 'Try adjusting your search or filters.' : 'Once you create your first lease, it will appear here.' }}
                                    </p>

                                    @if ($search !== '' || $statusFilter !== 'all' || $typeFilter !== 'all' || $billingFilter !== 'all')
                                        <button type="button" wire:click="clearFilters" class="mt-4 text-sm font-medium text-green-700 hover:text-green-800 dark:text-green-400">
                                            Clear all filters
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="border-t border-zinc-200 px-5 py-4 dark:border-zinc-700">
            {{ $this->leases->links() }}
        </div>
    </div>

    {{-- Create lease modal --}}
    @if ($showCreateModal)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-black/50 p-4"
            wire:keydown.escape.window="closeCreateModal"
        >
            <div
                class="my-8 w-full max-w-3xl rounded-2xl border border-zinc-200 bg-white shadow-xl dark:border-zinc-700 dark:bg-zinc-900"
                wire:click.stop
            >
                <div class="flex items-start justify-between border-b border-zinc-200 px-6 py-5 dark:border-zinc-700">
                    <div>
                        <h2 class="text-lg font-semibold text-zinc-900 dark:text-white">
                            Create lease
                        </h2>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            Enter the tenancy details. The new lease will be saved as a draft.
                        </p>
                    </div>

                    <button
                        type="button"
                        wire:click="closeCreateModal"
                        class="rounded-lg p-2 text-zinc-400 hover:bg-zinc-100 hover:text-zinc-700 dark:hover:bg-zinc-800 dark:hover:text-white"
                        aria-label="Close"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m6 6 12 12M18 6 6 18" />
                        </svg>
                    </button>
                </div>

                <form wire:submit="createLease" class="max-h-[75vh] overflow-y-auto">
                    <div class="space-y-7 px-6 py-6">

                        {{-- Tenant and unit --}}
                        <section>
                            <h3 class="mb-4 text-sm font-semibold text-zinc-900 dark:text-white">
                                Tenant and property
                            </h3>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="sm:col-span-2">
                                    <label for="tenant_id" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Tenant <span class="text-red-500">*</span>
                                    </label>

                                    <select id="tenant_id" wire:model="tenant_id" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                        <option value="">Select a tenant</option>
                                        @foreach ($this->tenants as $tenant)
                                            <option value="{{ $tenant->id }}">
                                                {{ $tenant->display_name }} — {{ ucfirst($tenant->tenant_type) }}
                                            </option>
                                        @endforeach
                                    </select>

                                    @error('tenant_id')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror

                                    @if ($this->tenants->isEmpty())
                                        <p class="mt-1 text-xs text-amber-600 dark:text-amber-400">
                                            No active tenants found. Create a tenant before creating a lease.
                                        </p>
                                    @endif
                                </div>

                                <div>
                                    <label for="property_id" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Property <span class="text-red-500">*</span>
                                    </label>

                                    <select id="property_id" wire:model.live="property_id" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                        <option value="">Select a property</option>
                                        @foreach ($this->properties as $property)
                                            <option value="{{ $property->id }}">{{ $property->name }}</option>
                                        @endforeach
                                    </select>

                                    @error('property_id')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <label for="unit_id" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Unit <span class="text-red-500">*</span>
                                    </label>

                                    <select
                                        id="unit_id"
                                        wire:model.live="unit_id"
                                        @disabled(! $property_id)
                                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm disabled:cursor-not-allowed disabled:bg-zinc-100 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white dark:disabled:bg-zinc-900"
                                    >
                                        <option value="">Select a unit</option>
                                        @foreach ($this->units as $unit)
                                            <option value="{{ $unit->id }}">
                                                {{ $unit->unit_number }} — {{ ucfirst($unit->status) }}
                                            </option>
                                        @endforeach
                                    </select>

                                    @error('unit_id')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror

                                    @if ($property_id && $this->units->isEmpty())
                                        <p class="mt-1 text-xs text-amber-600 dark:text-amber-400">
                                            No eligible units are available for this property.
                                        </p>
                                    @endif
                                </div>
                            </div>

                            {{-- Selected unit summary --}}
                            @if ($this->selectedUnit)
                                <div class="mt-5 rounded-xl border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-800/60">
                                    <div class="flex flex-wrap items-start justify-between gap-3">
                                        <div>
                                            <p class="text-xs font-medium uppercase tracking-wide text-zinc-500 dark:text-zinc-400">
                                                Selected unit
                                            </p>

                                            <h4 class="mt-1 text-base font-semibold text-zinc-900 dark:text-white">
                                                Unit {{ $this->selectedUnit->unit_number }}
                                            </h4>

                                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                                                {{ $this->selectedUnit->property?->name }}
                                            </p>
                                        </div>

                                        @php
                                            $unitStatusStyles = [
                                                'available' => 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
                                                'occupied' => 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
                                            ];

                                            $unitStatusClass = $unitStatusStyles[$this->selectedUnit->status]
                                                ?? 'bg-zinc-100 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300';
                                        @endphp

                                        <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium {{ $unitStatusClass }}">
                                            {{ ucfirst(str_replace('_', ' ', $this->selectedUnit->status)) }}
                                        </span>
                                    </div>

                                    <div class="mt-4 grid grid-cols-2 gap-x-4 gap-y-4 border-t border-zinc-200 pt-4 dark:border-zinc-700 sm:grid-cols-3">

                                        @if ($this->selectedUnit->unit_type)
                                            <div>
                                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Unit type</p>
                                                <p class="mt-1 text-sm font-medium text-zinc-800 dark:text-zinc-200">
                                                    {{ ucfirst(str_replace('_', ' ', $this->selectedUnit->unit_type)) }}
                                                </p>
                                            </div>
                                        @endif

                                        @if ($this->selectedUnit->floor !== null && $this->selectedUnit->floor !== '')
                                            <div>
                                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Floor</p>
                                                <p class="mt-1 text-sm font-medium text-zinc-800 dark:text-zinc-200">
                                                    {{ $this->selectedUnit->floor }}
                                                </p>
                                            </div>
                                        @endif

                                        @if ($this->selectedUnit->bedrooms !== null)
                                            <div>
                                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Bedrooms</p>
                                                <p class="mt-1 text-sm font-medium text-zinc-800 dark:text-zinc-200">
                                                    {{ $this->selectedUnit->bedrooms }}
                                                </p>
                                            </div>
                                        @endif

                                        @if ($this->selectedUnit->bathrooms !== null)
                                            <div>
                                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Bathrooms</p>
                                                <p class="mt-1 text-sm font-medium text-zinc-800 dark:text-zinc-200">
                                                    {{ $this->selectedUnit->bathrooms }}
                                                </p>
                                            </div>
                                        @endif

                                        @if ($this->selectedUnit->area_sqm !== null)
                                            <div>
                                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Floor area</p>
                                                <p class="mt-1 text-sm font-medium text-zinc-800 dark:text-zinc-200">
                                                    {{ number_format((float) $this->selectedUnit->area_sqm, 2) }} m²
                                                </p>
                                            </div>
                                        @endif

                                        @if ($this->selectedUnit->market_rent !== null)
                                            <div>
                                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Market rent</p>
                                                <p class="mt-1 text-sm font-medium text-zinc-800 dark:text-zinc-200">
                                                    {{ number_format((float) $this->selectedUnit->market_rent, 2) }}
                                                </p>
                                            </div>
                                        @endif

                                        @if ($this->selectedUnit->deposit_required !== null)
                                            <div>
                                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Suggested deposit</p>
                                                <p class="mt-1 text-sm font-medium text-zinc-800 dark:text-zinc-200">
                                                    {{ number_format((float) $this->selectedUnit->deposit_required, 2) }}
                                                </p>
                                            </div>
                                        @endif

                                    </div>
                                </div>
                            @endif
                        </section>

                        <div class="border-t border-zinc-200 dark:border-zinc-700"></div>

                        {{-- Lease details --}}
                        <section>
                            <h3 class="mb-4 text-sm font-semibold text-zinc-900 dark:text-white">
                                Lease details
                            </h3>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <div>
                                    <label for="lease_type" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Lease type <span class="text-red-500">*</span>
                                    </label>

                                    <select id="lease_type" wire:model="lease_type" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                        <option value="residential">Residential</option>
                                        <option value="commercial">Commercial</option>
                                        <option value="other">Other</option>
                                    </select>

                                    @error('lease_type')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <label for="lease_term" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Lease term <span class="text-red-500">*</span>
                                    </label>

                                    <select id="lease_term" wire:model.live="lease_term" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                        <option value="fixed">Fixed term</option>
                                        <option value="open_ended">Open-ended</option>
                                    </select>

                                    @error('lease_term')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <label for="start_date" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Commencement date <span class="text-red-500">*</span>
                                    </label>

                                    <input id="start_date" type="date" wire:model="start_date" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />

                                    @error('start_date')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                @if ($lease_term === 'fixed')
                                    <div>
                                        <label for="end_date" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                            Contractual end date <span class="text-red-500">*</span>
                                        </label>

                                        <input id="end_date" type="date" wire:model="end_date" min="{{ $start_date }}" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />

                                        @error('end_date')
                                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @else
                                    <div class="flex items-center rounded-lg bg-zinc-50 px-4 py-3 text-sm text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">
                                        This lease has no scheduled contractual end date.
                                    </div>
                                @endif
                            </div>
                        </section>

                        <div class="border-t border-zinc-200 dark:border-zinc-700"></div>

                        {{-- Financial details --}}
                        <section>
                            <h3 class="mb-4 text-sm font-semibold text-zinc-900 dark:text-white">
                                Rent and billing
                            </h3>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <div>
                                    <label for="rent_amount" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Rent amount <span class="text-red-500">*</span>
                                    </label>

                                    <input
                                        id="rent_amount"
                                        type="number"
                                        min="0.01"
                                        step="0.01"
                                        wire:model="rent_amount"
                                        placeholder="Enter agreed rent amount"
                                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                    />

                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                        Prefilled from the unit's market rent. You can adjust it to the agreed amount.
                                    </p>

                                    @error('rent_amount')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <label for="currency" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Currency <span class="text-red-500">*</span>
                                    </label>

                                    <select id="currency" wire:model="currency" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                        <option value="KES">KES — Kenyan Shilling</option>
                                        <option value="USD">USD — US Dollar</option>
                                        <option value="EUR">EUR — Euro</option>
                                        <option value="GBP">GBP — British Pound</option>
                                        <option value="TZS">TZS — Tanzanian Shilling</option>
                                        <option value="UGX">UGX — Ugandan Shilling</option>
                                    </select>

                                    @error('currency')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <label for="billing_frequency" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Billing frequency <span class="text-red-500">*</span>
                                    </label>

                                    <select id="billing_frequency" wire:model.live="billing_frequency" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="quarterly">Quarterly</option>
                                        <option value="semi_annually">Semi-annually</option>
                                        <option value="annually">Annually</option>
                                    </select>

                                    @error('billing_frequency')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    <label for="deposit_required" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                        Security deposit
                                    </label>

                                    <input
                                        id="deposit_required"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        wire:model="deposit_required"
                                        placeholder="Enter agreed deposit"
                                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                                    />

                                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                        Prefilled from the unit's suggested deposit. You can adjust it.
                                    </p>

                                    @error('deposit_required')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>

                                @if ($billing_frequency !== 'weekly')
                                    <div>
                                        <label for="rent_due_day" class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                            Rent due day
                                        </label>

                                        <select id="rent_due_day" wire:model="rent_due_day" @disabled($due_at_month_end) class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm disabled:opacity-50 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                            @for ($day = 1; $day <= 31; $day++)
                                                <option value="{{ $day }}">{{ $day }}{{ $day === 1 ? 'st' : ($day === 2 ? 'nd' : ($day === 3 ? 'rd' : 'th')) }} of the month</option>
                                            @endfor
                                        </select>

                                        @error('rent_due_day')
                                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                        @enderror
                                    </div>

                                    <div class="flex items-center gap-3 sm:pt-7">
                                        <input id="due_at_month_end" type="checkbox" wire:model.live="due_at_month_end" class="size-4 rounded border-zinc-300 text-green-700 focus:ring-green-600 dark:border-zinc-600 dark:bg-zinc-800" />

                                        <label for="due_at_month_end" class="text-sm text-zinc-700 dark:text-zinc-300">
                                            Rent is due on the last day of each billing month
                                        </label>
                                    </div>
                                @else
                                    <div class="flex items-center rounded-lg bg-zinc-50 px-4 py-3 text-sm text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">
                                        Weekly billing begins on the lease commencement date.
                                    </div>
                                @endif
                            </div>
                        </section>

                        <div class="border-t border-zinc-200 dark:border-zinc-700"></div>

                        {{-- Notes --}}
                        <section>
                            <label for="notes" class="mb-1.5 block text-sm font-semibold text-zinc-900 dark:text-white">
                                Additional notes
                            </label>

                            <textarea
                                id="notes"
                                wire:model="notes"
                                rows="3"
                                placeholder="Optional lease notes or special conditions..."
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            ></textarea>

                            @error('notes')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </section>

                        <div class="rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800 dark:border-blue-900 dark:bg-blue-900/20 dark:text-blue-300">
                            <strong>Draft lease:</strong> Saving this form will create a draft only. It will not activate the tenancy or generate invoices. You can review it and submit it for approval separately.
                        </div>
                    </div>

                    <div class="flex flex-col-reverse gap-3 border-t border-zinc-200 px-6 py-4 sm:flex-row sm:justify-end dark:border-zinc-700">
                        <button
                            type="button"
                            wire:click="closeCreateModal"
                            class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-300 dark:hover:bg-zinc-800"
                        >
                            Cancel
                        </button>

                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="createLease"
                            @disabled($this->tenants->isEmpty() || $this->properties->isEmpty())
                            class="rounded-lg bg-green-700 px-5 py-2.5 text-sm font-medium text-white transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-green-600 dark:hover:bg-green-500"
                        >
                            <span wire:loading.remove wire:target="createLease">Save as draft</span>
                            <span wire:loading wire:target="createLease">Saving lease...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

</div>
