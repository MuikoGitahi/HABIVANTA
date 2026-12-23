<?php

use App\Actions\Units\CreateUnit;
use App\Actions\Units\UpdateUnit;
use App\Models\Organization;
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
#[Title('Units')]
class extends Component
{
    use WithPagination;

    protected Organization $organization;

    #[Locked]
    public string $organizationSlug = '';

    #[Locked]
    public ?int $editingUnitId = null;

    public string $search = '';
    public string $propertyFilter = '';
    public string $typeFilter = '';
    public string $statusFilter = '';

    public bool $showCreateForm = false;

    public string $property_id = '';
    public string $editingPropertyName = '';
    public string $unit_number = '';
    public string $unit_type = '';
    public string $floor = '';
    public string $bedrooms = '';
    public string $bathrooms = '';
    public string $area_sqm = '';
    public string $market_rent = '';
    public string $deposit_required = '';
    public string $status = 'available';
    public string $description = '';

    public function mount(Request $request): void
    {
        $organization = $request->attributes->get('current_organization');

        abort_unless($organization instanceof Organization, 404);

        $this->organizationSlug = $organization->slug;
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
            ->where('status', 'active')
            ->exists();

        abort_unless(
            $membership,
            403,
            'You do not have access to this organization.'
        );

        $this->organization = $organization;
    }

    private function authorizeUnitEditor(): void
    {
        $user = auth()->user();

        abort_unless($user, 401);

        $membership = $this->organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        abort_unless(
            $membership && $membership->hasRole([
                'owner',
                'admin',
                'manager',
            ]),
            403,
            'You are not authorized to edit units in this organization.'
        );
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPropertyFilter(): void
    {
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function canEditUnits(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $membership = $this->organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        return $membership !== null && $membership->hasRole([
            'owner',
            'admin',
            'manager',
        ]);
    }

    #[Computed]
    public function properties()
    {
        return $this->organization
            ->properties()
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function units()
    {
        return Unit::query()
            ->with('property')
            ->whereHas('property', function ($query) {
                $query->where(
                    'organization_id',
                    $this->organization->id
                );
            })
            ->when(
                $this->propertyFilter !== '',
                fn ($query) => $query->where(
                    'property_id',
                    $this->propertyFilter
                )
            )
            ->when(
                $this->typeFilter !== '',
                fn ($query) => $query->where(
                    'unit_type',
                    $this->typeFilter
                )
            )
            ->when(
                $this->statusFilter !== '',
                fn ($query) => $query->where(
                    'status',
                    $this->statusFilter
                )
            )
            ->when(
                trim($this->search) !== '',
                function ($query) {
                    $search = trim($this->search);

                    $query->where(function ($builder) use ($search) {
                        $builder
                            ->where('unit_number', 'ilike', "%{$search}%")
                            ->orWhereHas('property', function ($propertyQuery) use ($search) {
                                $propertyQuery
                                    ->where('name', 'ilike', "%{$search}%")
                                    ->orWhere('town', 'ilike', "%{$search}%")
                                    ->orWhere('county', 'ilike', "%{$search}%");
                            });
                    });
                }
            )
            ->latest()
            ->paginate(10);
    }

    #[Computed]
    public function totalUnits(): int
    {
        return Unit::query()
            ->whereHas('property', function ($query) {
                $query->where(
                    'organization_id',
                    $this->organization->id
                );
            })
            ->count();
    }

    #[Computed]
    public function occupiedUnits(): int
    {
        return $this->countUnitsByStatus('occupied');
    }

    #[Computed]
    public function availableUnits(): int
    {
        return $this->countUnitsByStatus('available');
    }

    #[Computed]
    public function maintenanceUnits(): int
    {
        return $this->countUnitsByStatus('maintenance');
    }

    private function countUnitsByStatus(string $status): int
    {
        return Unit::query()
            ->whereHas('property', function ($query) {
                $query->where(
                    'organization_id',
                    $this->organization->id
                );
            })
            ->where('status', $status)
            ->count();
    }

    private function resetUnitForm(): void
    {
        $this->reset([
            'editingUnitId',
            'property_id',
            'editingPropertyName',
            'unit_number',
            'unit_type',
            'floor',
            'bedrooms',
            'bathrooms',
            'area_sqm',
            'market_rent',
            'deposit_required',
            'description',
        ]);

        $this->status = 'available';
    }

    public function openCreateForm(): void
    {
        $this->resetValidation();
        $this->resetUnitForm();

        $this->showCreateForm = true;
    }

    public function openEditForm(int $unitId): void
    {
        $this->authorizeUnitEditor();

        $this->resetValidation();

        $unit = Unit::query()
            ->with('property')
            ->whereHas('property', function ($query) {
                $query->where(
                    'organization_id',
                    $this->organization->id
                );
            })
            ->findOrFail($unitId);

        $this->resetUnitForm();

        $this->editingUnitId = $unit->id;
        $this->property_id = (string) $unit->property_id;
        $this->editingPropertyName = $unit->property->name;
        $this->unit_number = $unit->unit_number;
        $this->unit_type = $unit->unit_type;
        $this->floor = $unit->floor ?? '';
        $this->bedrooms = $unit->bedrooms !== null
            ? (string) $unit->bedrooms
            : '';
        $this->bathrooms = $unit->bathrooms !== null
            ? (string) $unit->bathrooms
            : '';
        $this->area_sqm = $unit->area_sqm !== null
            ? (string) $unit->area_sqm
            : '';
        $this->market_rent = $unit->market_rent !== null
            ? (string) $unit->market_rent
            : '';
        $this->deposit_required = $unit->deposit_required !== null
            ? (string) $unit->deposit_required
            : '';
        $this->status = $unit->status;
        $this->description = $unit->description ?? '';

        $this->showCreateForm = true;
    }

    public function closeCreateForm(): void
    {
        $this->showCreateForm = false;
        $this->resetValidation();
        $this->resetUnitForm();
    }

    public function createUnit(CreateUnit $action): void
    {
        $this->resetValidation();

        $validated = $this->validate([
            'property_id' => ['required', 'integer'],
            'unit_number' => ['required', 'string', 'max:100'],
            'unit_type' => [
                'required',
                'string',
                'in:studio,bedsitter,one_bedroom,two_bedroom,three_bedroom,four_plus_bedroom,house,office,shop,warehouse,other',
            ],
            'floor' => ['nullable', 'string', 'max:100'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:255'],
            'bathrooms' => ['nullable', 'integer', 'min:0', 'max:255'],
            'area_sqm' => ['nullable', 'numeric', 'gt:0', 'max:99999999.99'],
            'market_rent' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'deposit_required' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'status' => ['required', 'in:available,maintenance,inactive'],
            'description' => ['nullable', 'string'],
        ]);

        $property = $this->organization
            ->properties()
            ->findOrFail($validated['property_id']);

        unset($validated['property_id']);

        $action->handle($property, $validated);

        $this->closeCreateForm();
        $this->resetPage();

        unset(
            $this->units,
            $this->totalUnits,
            $this->occupiedUnits,
            $this->availableUnits,
            $this->maintenanceUnits
        );

        session()->flash('success', 'Unit registered successfully.');
    }

    public function updateUnit(UpdateUnit $action): void
    {
        $this->authorizeUnitEditor();

        abort_unless($this->editingUnitId !== null, 404);

        $this->resetValidation();

        $unit = Unit::query()
            ->whereHas('property', function ($query) {
                $query->where(
                    'organization_id',
                    $this->organization->id
                );
            })
            ->findOrFail($this->editingUnitId);

        $validated = $this->validate([
            'unit_number' => ['required', 'string', 'max:100'],
            'unit_type' => [
                'required',
                'string',
                'in:studio,bedsitter,one_bedroom,two_bedroom,three_bedroom,four_plus_bedroom,house,office,shop,warehouse,other',
            ],
            'floor' => ['nullable', 'string', 'max:100'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:255'],
            'bathrooms' => ['nullable', 'integer', 'min:0', 'max:255'],
            'area_sqm' => ['nullable', 'numeric', 'gt:0', 'max:99999999.99'],
            'market_rent' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'deposit_required' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'status' => ['required', 'in:available,maintenance,inactive,occupied'],
            'description' => ['nullable', 'string'],
        ]);

        if ($unit->status === 'occupied') {
            $validated['status'] = 'occupied';
        }

        $action->handle(
            $this->organization,
            $unit,
            $validated
        );

        $this->closeCreateForm();

        unset(
            $this->units,
            $this->totalUnits,
            $this->occupiedUnits,
            $this->availableUnits,
            $this->maintenanceUnits
        );

        session()->flash('success', 'Unit updated successfully.');
    }
};
?>

<div class="flex flex-col gap-8">

    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="text-sm font-medium text-green-700 dark:text-green-400">
                PROPERTY MANAGEMENT
            </p>
            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                Units
            </h1>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                Manage individual rental units across your properties.
            </p>
        </div>

        <button
            type="button"
            wire:click="openCreateForm"
            @disabled($this->properties->isEmpty())
            class="inline-flex items-center gap-2 rounded-lg bg-green-700 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-50"
        >
            <span class="text-lg leading-none">+</span>
            Add unit
        </button>
    </div>

    @if (session()->has('success'))
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-800 dark:bg-green-900/20 dark:text-green-300">
            {{ session('success') }}
        </div>
    @endif

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ([
            ['label' => 'Total units', 'value' => $this->totalUnits, 'note' => 'Across your portfolio'],
            ['label' => 'Occupied', 'value' => $this->occupiedUnits, 'note' => 'Currently occupied'],
            ['label' => 'Available', 'value' => $this->availableUnits, 'note' => 'Ready for occupation'],
            ['label' => 'Maintenance', 'value' => $this->maintenanceUnits, 'note' => 'Under maintenance'],
        ] as $card)
            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                <p class="text-sm text-zinc-500 dark:text-zinc-400">
                    {{ $card['label'] }}
                </p>
                <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">
                    {{ $card['value'] }}
                </p>
                <p class="mt-2 text-xs text-zinc-500">
                    {{ $card['note'] }}
                </p>
            </div>
        @endforeach
    </div>

    <div class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">

        <div class="border-b border-zinc-200 p-5 dark:border-zinc-700">
            <div class="flex flex-col gap-4">
                <div>
                    <h2 class="font-semibold text-zinc-900 dark:text-white">
                        Unit register
                    </h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        Search and filter units across your properties.
                    </p>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <input
                        type="search"
                        wire:model.live.debounce.300ms="search"
                        placeholder="Search units or properties..."
                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 outline-none focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                    />

                    <select wire:model.live="propertyFilter" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                        <option value="">All properties</option>
                        @foreach ($this->properties as $property)
                            <option value="{{ $property->id }}">{{ $property->name }}</option>
                        @endforeach
                    </select>

                    <select wire:model.live="typeFilter" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                        <option value="">All unit types</option>
                        @foreach (['studio', 'bedsitter', 'one_bedroom', 'two_bedroom', 'three_bedroom', 'four_plus_bedroom', 'house', 'office', 'shop', 'warehouse', 'other'] as $type)
                            <option value="{{ $type }}">{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                        @endforeach
                    </select>

                    <select wire:model.live="statusFilter" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                        <option value="">All statuses</option>
                        @foreach (['available', 'occupied', 'maintenance', 'inactive'] as $status)
                            <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/70 dark:text-zinc-400">
                    <tr>
                        <th class="px-5 py-4 font-medium">Unit</th>
                        <th class="px-5 py-4 font-medium">Property</th>
                        <th class="px-5 py-4 font-medium">Type</th>
                        <th class="px-5 py-4 font-medium">Floor</th>
                        <th class="px-5 py-4 font-medium">Monthly rent</th>
                        <th class="px-5 py-4 font-medium">Status</th>
                        @if ($this->canEditUnits)
                            <th class="px-5 py-4 text-right font-medium">Actions</th>
                        @endif
                    </tr>
                </thead>

                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($this->units as $unit)
                        <tr wire:key="unit-{{ $unit->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                            <td class="px-5 py-4 font-medium text-zinc-900 dark:text-white">
                                {{ $unit->unit_number }}
                            </td>
                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ $unit->property->name }}
                            </td>
                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ ucwords(str_replace('_', ' ', $unit->unit_type)) }}
                            </td>
                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ $unit->floor ?: '—' }}
                            </td>
                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ $unit->market_rent !== null ? 'KES ' . number_format((float) $unit->market_rent, 2) : 'Not set' }}
                            </td>
                            <td class="px-5 py-4">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium {{ $unit->status === 'available' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : ($unit->status === 'occupied' ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300' : ($unit->status === 'maintenance' ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-700 dark:text-zinc-300')) }}">
                                    {{ ucfirst($unit->status) }}
                                </span>
                            </td>
                            @if ($this->canEditUnits)
                                <td class="px-5 py-4 text-right">
                                    <button
                                        type="button"
                                        wire:click="openEditForm({{ $unit->id }})"
                                        class="rounded-lg border border-zinc-300 px-3 py-1.5 text-xs font-medium text-zinc-700 transition hover:border-green-600 hover:text-green-700 dark:border-zinc-600 dark:text-zinc-300 dark:hover:text-green-400"
                                    >
                                        Edit
                                    </button>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $this->canEditUnits ? 7 : 6 }}" class="px-5 py-14 text-center">
                                <h3 class="font-medium text-zinc-900 dark:text-white">
                                    No units found
                                </h3>
                                <p class="mx-auto mt-2 max-w-sm text-sm text-zinc-500 dark:text-zinc-400">
                                    @if ($this->properties->isEmpty())
                                        Register a property before adding its units.
                                    @else
                                        Try changing your search or filters, or register your first unit.
                                    @endif
                                </p>
                                @if ($this->properties->isNotEmpty() && $search === '' && $propertyFilter === '' && $typeFilter === '' && $statusFilter === '')
                                    <button type="button" wire:click="openCreateForm" class="mt-4 rounded-lg bg-green-700 px-4 py-2 text-sm font-medium text-white hover:bg-green-800">
                                        Add your first unit
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="flex flex-col gap-3 border-t border-zinc-200 px-5 py-4 dark:border-zinc-700 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-xs text-zinc-500">
                Showing {{ $this->units->firstItem() ?? 0 }}–{{ $this->units->lastItem() ?? 0 }}
                of {{ $this->units->total() }} units
            </p>

            <div>
                {{ $this->units->links() }}
            </div>
        </div>
    </div>

    @if ($showCreateForm)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-black/50 p-4"
            wire:click.self="closeCreateForm"
            x-on:keydown.escape.window="$wire.closeCreateForm()"
        >
            <div class="my-auto w-full max-w-3xl rounded-xl bg-white shadow-xl dark:bg-zinc-900">
                <div class="flex items-center justify-between border-b border-zinc-200 px-6 py-5 dark:border-zinc-700">
                    <div>
                        <h2 class="text-lg font-semibold text-zinc-900 dark:text-white">
                            {{ $editingUnitId !== null ? 'Edit unit' : 'Register a unit' }}
                        </h2>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            {{ $editingUnitId !== null ? 'Update the details of this rental unit.' : 'Add a rental unit to one of your properties.' }}
                        </p>
                    </div>
                    <button type="button" wire:click="closeCreateForm" class="text-xl text-zinc-400 hover:text-zinc-700 dark:hover:text-white" aria-label="Close">
                        &times;
                    </button>
                </div>

                <form wire:submit="{{ $editingUnitId !== null ? 'updateUnit' : 'createUnit' }}" class="space-y-5 p-6">

                    @if ($editingUnitId !== null)
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Property
                            </label>
                            <div class="rounded-lg border border-zinc-200 bg-zinc-50 px-3 py-2.5 text-sm text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                                {{ $editingPropertyName }}
                            </div>
                            <p class="mt-1 text-xs text-zinc-500">
                                A unit cannot be reassigned to another property.
                            </p>
                        </div>
                    @else
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Property *
                            </label>
                            <select wire:model="property_id" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                <option value="">Select property</option>
                                @foreach ($this->properties as $property)
                                    <option value="{{ $property->id }}">{{ $property->name }}</option>
                                @endforeach
                            </select>
                            @error('property_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Unit number *</label>
                            <input type="text" wire:model="unit_number" placeholder="e.g. A101" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />
                            @error('unit_number') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Unit type *</label>
                            <select wire:model="unit_type" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                <option value="">Select unit type</option>
                                @foreach (['studio', 'bedsitter', 'one_bedroom', 'two_bedroom', 'three_bedroom', 'four_plus_bedroom', 'house', 'office', 'shop', 'warehouse', 'other'] as $type)
                                    <option value="{{ $type }}">{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                                @endforeach
                            </select>
                            @error('unit_type') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Floor</label>
                            <input type="text" wire:model="floor" placeholder="e.g. Ground floor" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />
                            @error('floor') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Area (m²)</label>
                            <input type="number" step="0.01" min="0.01" wire:model="area_sqm" placeholder="e.g. 65" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />
                            @error('area_sqm') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Bedrooms</label>
                            <input type="number" min="0" max="255" wire:model="bedrooms" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />
                            @error('bedrooms') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Bathrooms</label>
                            <input type="number" min="0" max="255" wire:model="bathrooms" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />
                            @error('bathrooms') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Market rent (KES / month)</label>
                            <input type="number" min="0" step="0.01" wire:model="market_rent" placeholder="e.g. 15000" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />
                            @error('market_rent') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Required deposit (KES)</label>
                            <input type="number" min="0" step="0.01" wire:model="deposit_required" placeholder="e.g. 15000" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white" />
                            @error('deposit_required') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Status</label>

                        @if ($editingUnitId !== null && $status === 'occupied')
                            <div class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2.5 text-sm font-medium text-blue-700 dark:border-blue-800 dark:bg-blue-900/20 dark:text-blue-300">
                                Occupied
                            </div>
                            <p class="mt-1 text-xs text-zinc-500">
                                Occupancy is managed through lease records. This status cannot be changed manually.
                            </p>
                        @else
                            <select wire:model="status" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white">
                                <option value="available">Available</option>
                                <option value="maintenance">Maintenance</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        @endif

                        @error('status') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">Description</label>
                        <textarea wire:model="description" rows="3" placeholder="Additional details about this unit..." class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"></textarea>
                        @error('description') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-5 dark:border-zinc-700">
                        <button type="button" wire:click="closeCreateForm" class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-300 dark:hover:bg-zinc-800">
                            Cancel
                        </button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="createUnit,updateUnit" class="rounded-lg bg-green-700 px-5 py-2.5 text-sm font-medium text-white hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60">
                            <span wire:loading.remove wire:target="createUnit,updateUnit">
                                {{ $editingUnitId !== null ? 'Save changes' : 'Save unit' }}
                            </span>
                            <span wire:loading wire:target="createUnit,updateUnit">
                                Saving...
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>