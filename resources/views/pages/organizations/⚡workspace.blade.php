<?php

use App\Models\Organization;
use Illuminate\Http\Request;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new
#[Layout('layouts.app')]
#[Title('Workspace')]
class extends Component
{
    protected Organization $organization;

    public function boot(Request $request): void
    {
        $organization = $request->attributes->get('current_organization');

        abort_unless($organization instanceof Organization, 404);

        $this->organization = $organization;
    }

    public function getPropertiesCountProperty(): int
    {
        return $this->organization->properties()->count();
    }
};
?>

<div class="flex flex-col gap-8">
    <div>
        <p class="text-sm font-medium text-green-700 dark:text-green-400">
            HABIVANTA WORKSPACE
        </p>

        <div class="mt-2 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ $this->organization->name }}
                </h1>

                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    Manage your properties, tenants and rental operations.
                </p>
            </div>

            <span class="rounded-full bg-green-50 px-3 py-1 text-xs font-medium text-green-700 dark:bg-green-900/30 dark:text-green-300">
                {{ ucfirst($this->organization->status) }}
            </span>
        </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Properties</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">
                {{ $this->propertiesCount }}
            </p>
            <p class="mt-2 text-xs text-zinc-500">Registered properties</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Units</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">—</p>
            <p class="mt-2 text-xs text-zinc-500">Coming with the Units module</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Tenants</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">—</p>
            <p class="mt-2 text-xs text-zinc-500">Coming with the Tenants module</p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Outstanding Rent</p>
            <p class="mt-3 text-3xl font-semibold text-zinc-900 dark:text-white">—</p>
            <p class="mt-2 text-xs text-zinc-500">Coming with the Billing module</p>
        </div>
    </div>

    <div class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold text-zinc-900 dark:text-white">
                    Property management
                </h2>

                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    Start by registering the properties managed by this organization.
                </p>
            </div>

            <a
                href="#"
                class="inline-flex items-center rounded-lg bg-green-700 px-4 py-2 text-sm font-medium text-white opacity-60"
                aria-disabled="true"
            >
                Properties module in progress
            </a>
        </div>

        <div class="mt-6 rounded-lg border border-dashed border-zinc-300 p-8 text-center dark:border-zinc-700">
            <h3 class="font-medium text-zinc-900 dark:text-white">
                Your property portfolio starts here
            </h3>

            <p class="mx-auto mt-2 max-w-md text-sm text-zinc-500 dark:text-zinc-400">
                Once the Properties module is connected, your registered properties and portfolio information will appear here.
            </p>
        </div>
    </div>
</div>
