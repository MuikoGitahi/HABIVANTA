<?php

use App\Actions\Properties\CreateProperty;
use App\Models\Organization;
use Illuminate\Http\Request;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new
#[Layout('layouts.app')]
#[Title('Properties')]
class extends Component
{
    use WithPagination;

    protected Organization $organization;

    #[Locked]
    public string $organizationSlug = '';

    public string $search = '';

    public bool $showCreateForm = false;

    public string $name = '';

    public string $property_type = '';

    public string $description = '';

    public string $address_line = '';

    public string $town = '';

    public string $county = '';

    public string $country = 'Kenya';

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

        abort_unless($membership, 403, 'You do not have access to this organization.');

        $this->organization = $organization;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function properties()
    {
        return $this->organization
            ->properties()
            ->when(
                trim($this->search) !== '',
                function ($query) {
                    $search = trim($this->search);

                    $query->where(function ($builder) use ($search) {
                        $builder
                            ->where('name', 'ilike', "%{$search}%")
                            ->orWhere('town', 'ilike', "%{$search}%")
                            ->orWhere('county', 'ilike', "%{$search}%");
                    });
                }
            )
            ->latest()
            ->paginate(10);
    }

    #[Computed]
    public function propertyCount(): int
    {
        return $this->organization->properties()->count();
    }

    public function openCreateForm(): void
    {
        $this->resetValidation();

        $this->reset([
            'name',
            'property_type',
            'description',
            'address_line',
            'town',
            'county',
        ]);

        $this->country = 'Kenya';
        $this->showCreateForm = true;
    }

    public function closeCreateForm(): void
    {
        $this->showCreateForm = false;
        $this->resetValidation();
    }

    public function createProperty(CreateProperty $action): void
    {
        $this->resetValidation();

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'property_type' => [
                'required',
                'string',
                'in:residential,commercial,mixed_use',
            ],
            'description' => ['nullable', 'string'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'town' => ['nullable', 'string', 'max:255'],
            'county' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
        ]);

        $action->handle($this->organization, $validated);

        $this->showCreateForm = false;

        $this->reset([
            'name',
            'property_type',
            'description',
            'address_line',
            'town',
            'county',
        ]);

        $this->country = 'Kenya';

        unset($this->properties, $this->propertyCount);

        session()->flash('success', 'Property registered successfully.');
    }
};
?>

<div class="flex flex-col gap-8">

    {{-- Page heading --}}
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="text-sm font-medium text-green-700 dark:text-green-400">
                PROPERTY MANAGEMENT
            </p>

            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                Properties
            </h1>

            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                Manage the buildings and properties in your portfolio.
            </p>
        </div>

        <button
            type="button"
            wire:click="openCreateForm"
            class="inline-flex items-center gap-2 rounded-lg bg-green-700 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-green-800"
        >
            <span class="text-lg leading-none">+</span>
            Add property
        </button>
    </div>

    {{-- Success message --}}
    @if (session()->has('success'))
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-800 dark:bg-green-900/20 dark:text-green-300">
            {{ session('success') }}
        </div>
    @endif

    {{-- Summary --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">
                Total properties
            </p>

            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">
                {{ $this->propertyCount }}
            </p>

            <p class="mt-2 text-xs text-zinc-500">
                Across this organization
            </p>
        </div>
    </div>

    {{-- Property listing --}}
    <div class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">

        <div class="flex flex-col gap-4 border-b border-zinc-200 p-5 dark:border-zinc-700 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="font-semibold text-zinc-900 dark:text-white">
                    Your properties
                </h2>

                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    View and manage registered properties.
                </p>
            </div>

            <div class="w-full sm:max-w-xs">
                <input
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Search properties..."
                    class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 outline-none focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                />
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/70 dark:text-zinc-400">
                    <tr>
                        <th class="px-5 py-4 font-medium">Property</th>
                        <th class="px-5 py-4 font-medium">Type</th>
                        <th class="px-5 py-4 font-medium">Location</th>
                        <th class="px-5 py-4 font-medium">Status</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($this->properties as $property)
                        <tr wire:key="property-{{ $property->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                            <td class="px-5 py-4">
                                <p class="font-medium text-zinc-900 dark:text-white">
                                    {{ $property->name }}
                                </p>

                                @if ($property->address_line)
                                    <p class="mt-1 text-xs text-zinc-500">
                                        {{ $property->address_line }}
                                    </p>
                                @endif
                            </td>

                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ ucwords(str_replace('_', ' ', $property->property_type)) }}
                            </td>

                            <td class="px-5 py-4 text-zinc-600 dark:text-zinc-300">
                                {{ collect([$property->town, $property->county])->filter()->implode(', ') ?: 'Not specified' }}
                            </td>

                            <td class="px-5 py-4">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium {{ $property->status === 'active' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-700 dark:text-zinc-300' }}">
                                    {{ ucfirst(str_replace('_', ' ', $property->status)) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-5 py-14 text-center">
                                <h3 class="font-medium text-zinc-900 dark:text-white">
                                    {{ $search !== '' ? 'No matching properties found' : 'No properties registered yet' }}
                                </h3>

                                <p class="mx-auto mt-2 max-w-sm text-sm text-zinc-500 dark:text-zinc-400">
                                    {{ $search !== '' ? 'Try another search term.' : 'Add your first property to begin building your portfolio.' }}
                                </p>

                                @if ($search === '')
                                    <button
                                        type="button"
                                        wire:click="openCreateForm"
                                        class="mt-4 rounded-lg bg-green-700 px-4 py-2 text-sm font-medium text-white hover:bg-green-800"
                                    >
                                        Add your first property
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="border-t border-zinc-200 px-5 py-4 dark:border-zinc-700">
            {{ $this->properties->links() }}
        </div>
    </div>

    {{-- Create property modal --}}
    @if ($showCreateForm)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-black/50 p-4"
            wire:click.self="closeCreateForm"
            x-on:keydown.escape.window="$wire.closeCreateForm()"
        >
            <div class="my-auto w-full max-w-2xl rounded-xl bg-white shadow-xl dark:bg-zinc-900">

                <div class="flex items-center justify-between border-b border-zinc-200 px-6 py-5 dark:border-zinc-700">
                    <div>
                        <h2 class="text-lg font-semibold text-zinc-900 dark:text-white">
                            Register a property
                        </h2>

                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            Enter the basic details of the property.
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

                <form wire:submit="createProperty" class="space-y-5 p-6">

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Property name *
                        </label>

                        <input
                            type="text"
                            wire:model="name"
                            placeholder="e.g. TerryMartin Suites"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        />

                        @error('name')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Property type *
                        </label>

                        <select
                            wire:model="property_type"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        >
                            <option value="" disabled>Select property type</option>
                            <option value="residential">Residential</option>
                            <option value="commercial">Commercial</option>
                            <option value="mixed_use">Mixed use</option>
                        </select>

                        @error('property_type')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Description
                        </label>

                        <textarea
                            wire:model="description"
                            rows="3"
                            placeholder="Brief description of the property..."
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        ></textarea>

                        @error('description')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Address
                        </label>

                        <input
                            type="text"
                            wire:model="address_line"
                            placeholder="Street, road or building address"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        />

                        @error('address_line')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                Town / City
                            </label>

                            <input
                                type="text"
                                wire:model="town"
                                placeholder="e.g. Nakuru"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            />

                            @error('town')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                                County
                            </label>

                            <input
                                type="text"
                                wire:model="county"
                                placeholder="e.g. Nakuru"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                            />

                            @error('county')
                                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300">
                            Country
                        </label>

                        <input
                            type="text"
                            wire:model="country"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 focus:border-green-600 focus:outline-none focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white"
                        />

                        @error('country')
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
                            wire:target="createProperty"
                            class="rounded-lg bg-green-700 px-5 py-2.5 text-sm font-medium text-white hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <span wire:loading.remove wire:target="createProperty">
                                Save property
                            </span>

                            <span wire:loading wire:target="createProperty">
                                Saving...
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
