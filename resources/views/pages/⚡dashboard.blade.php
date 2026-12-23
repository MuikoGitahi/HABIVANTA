<?php

use App\Actions\Organizations\CreateOrganization;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new
#[Layout('layouts.app')]
#[Title('Dashboard')]
class extends Component
{
    public string $organizationName = '';

    public function mount(): void
    {
        $memberships = Auth::user()
            ->memberships()
            ->where('status', 'active')
            ->whereHas('organization', function ($query) {
                $query->where('status', 'active');
            })
            ->with('organization')
            ->get();

        if ($memberships->count() === 1) {
            $this->redirect(
                route(
                    'organizations.dashboard',
                    $memberships->first()->organization->slug
                ),
                navigate: true
            );
        }
    }

    public function getOrganizationsProperty()
    {
        return Auth::user()
            ->memberships()
            ->where('status', 'active')
            ->whereHas('organization', function ($query) {
                $query->where('status', 'active');
            })
            ->with('organization')
            ->get();
    }

    public function createOrganization(CreateOrganization $action): void
    {
        $validated = $this->validate([
            'organizationName' => ['required', 'string', 'min:2', 'max:255'],
        ], [
            'organizationName.required' => 'Please enter an organization name.',
            'organizationName.min' => 'The organization name must contain at least 2 characters.',
        ]);

        $organization = $action->handle(
            Auth::user(),
            $validated['organizationName']
        );

        $this->redirect(
            route('organizations.dashboard', $organization->slug),
            navigate: true
        );
    }
};
?>

<div class="mx-auto flex w-full max-w-5xl flex-col gap-8">
    <div>
        <p class="text-sm font-medium uppercase tracking-wider text-green-700 dark:text-green-400">
            Habivanta
        </p>

        <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
            Your workspace
        </h1>

        <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
            Select an organization to manage your properties, tenants and rental operations.
        </p>
    </div>

    @if ($this->organizations->isNotEmpty())
        <section>
            <h2 class="mb-4 text-base font-semibold text-zinc-900 dark:text-white">
                Your organizations
            </h2>

            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($this->organizations as $membership)
                    <a
                        href="{{ route('organizations.dashboard', $membership->organization->slug) }}"
                        wire:navigate
                        class="group rounded-xl border border-zinc-200 bg-white p-5 transition hover:border-green-600 hover:shadow-sm dark:border-zinc-800 dark:bg-zinc-900 dark:hover:border-green-500"
                    >
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <h3 class="font-semibold text-zinc-900 dark:text-white">
                                    {{ $membership->organization->name }}
                                </h3>

                                <p class="mt-2 text-sm capitalize text-zinc-500 dark:text-zinc-400">
                                    {{ $membership->role }}
                                </p>
                            </div>

                            <span class="text-lg text-zinc-400 transition group-hover:translate-x-1 group-hover:text-green-700 dark:group-hover:text-green-400">
                                &rarr;
                            </span>
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
    @else
        <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <h2 class="text-lg font-semibold text-zinc-900 dark:text-white">
                Create your organization
            </h2>

            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                Get started by creating an organization for your property management operations.
            </p>

            <form wire:submit="createOrganization" class="mt-6 max-w-lg space-y-4">
                <div>
                    <label
                        for="organizationName"
                        class="mb-2 block text-sm font-medium text-zinc-700 dark:text-zinc-300"
                    >
                        Organization name
                    </label>

                    <input
                        id="organizationName"
                        type="text"
                        wire:model="organizationName"
                        placeholder="e.g. TerryMartin Property Management"
                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-700 dark:bg-zinc-950 dark:text-white"
                    >

                    @error('organizationName')
                        <p class="mt-2 text-sm text-red-600 dark:text-red-400">
                            {{ $message }}
                        </p>
                    @enderror
                </div>

                <button
                    type="submit"
                    wire:loading.attr="disabled"
                    class="inline-flex items-center justify-center rounded-lg bg-green-700 px-5 py-2.5 text-sm font-medium text-white transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-green-600 dark:hover:bg-green-500"
                >
                    <span wire:loading.remove wire:target="createOrganization">
                        Create organization
                    </span>

                    <span wire:loading wire:target="createOrganization">
                        Creating...
                    </span>
                </button>
            </form>
        </section>
    @endif
</div>