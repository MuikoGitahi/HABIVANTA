<?php

use App\Models\Organization;
use App\Services\Portfolio\PortfolioOccupancyService;
use Illuminate\Http\Request;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new
#[Layout('layouts.app')]
#[Title('Dashboard')]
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
        return $this->organization
            ->properties()
            ->where('status', 'active')
            ->count();
    }

    /**
     * Return the shared portfolio occupancy calculation.
     *
     * Livewire caches this result for the current component request.
     */
    #[Computed]
    public function occupancy(): array
    {
        return app(PortfolioOccupancyService::class)
            ->calculate($this->organization);
    }

    public function getTotalUnitsCountProperty(): int
    {
        return $this->occupancy['total_units'];
    }

    public function getRentableUnitsCountProperty(): int
    {
        return $this->occupancy['rentable_units'];
    }

    public function getUnavailableUnitsCountProperty(): int
    {
        return $this->occupancy['unavailable_units'];
    }

    public function getOccupiedUnitsCountProperty(): int
    {
        return $this->occupancy['occupied_units'];
    }

    public function getReservedUnitsCountProperty(): int
    {
        return $this->occupancy['reserved_units'];
    }

    public function getVacantUnitsCountProperty(): int
    {
        return $this->occupancy['vacant_units'];
    }

    public function getOccupancyRateProperty(): float
    {
        return $this->occupancy['occupancy_rate'];
    }
};
?>

<div class="flex flex-col gap-8">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <p class="text-sm font-medium uppercase tracking-wider text-green-700 dark:text-green-400">
                Portfolio overview
            </p>

            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                Dashboard
            </h1>

            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                Welcome to {{ $this->organization->name }}. Here's an overview of your portfolio.
            </p>
        </div>

        <span class="rounded-full bg-green-50 px-3 py-1.5 text-xs font-medium text-green-700 dark:bg-green-900/30 dark:text-green-300">
            {{ ucfirst($this->organization->status) }}
        </span>
    </div>

    <section>
        <div class="mb-4">
            <h2 class="text-base font-semibold text-zinc-900 dark:text-white">
                Portfolio snapshot
            </h2>

            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                Key indicators across your organization.
            </p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Properties</p>
                <p class="mt-3 text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ number_format($this->propertiesCount) }}
                </p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Active properties</p>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Total units</p>
                <p class="mt-3 text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ number_format($this->totalUnitsCount) }}
                </p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Units in active properties</p>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Occupied units</p>
                <p class="mt-3 text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ number_format($this->occupiedUnitsCount) }}
                </p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Units with current leases</p>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Vacant units</p>
                <p class="mt-3 text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ number_format($this->vacantUnitsCount) }}
                </p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Available for occupancy</p>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Reserved units</p>
                <p class="mt-3 text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ number_format($this->reservedUnitsCount) }}
                </p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Approved future leases</p>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Unavailable units</p>
                <p class="mt-3 text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ number_format($this->unavailableUnitsCount) }}
                </p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Maintenance or inactive</p>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Occupancy rate</p>
                <p class="mt-3 text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ number_format($this->occupancyRate, 1) }}%
                </p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Occupied / rentable units</p>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <p class="text-sm font-medium text-zinc-500 dark:text-zinc-400">Outstanding rent</p>
                <p class="mt-3 text-3xl font-semibold tracking-tight text-zinc-400 dark:text-zinc-500">
                    —
                </p>
                <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">Billing analytics pending</p>
            </div>
        </div>
    </section>

    <section class="grid gap-4 xl:grid-cols-2">
        <div class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <div>
                <h2 class="font-semibold text-zinc-900 dark:text-white">
                    Rental performance
                </h2>

                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    Rent billed, rent collected and outstanding balances.
                </p>
            </div>

            <div class="mt-6 flex min-h-52 flex-col items-center justify-center rounded-lg border border-dashed border-zinc-200 dark:border-zinc-700">
                <p class="text-sm font-medium text-zinc-700 dark:text-zinc-300">
                    Rental analytics will appear here
                </p>

                <p class="mt-2 max-w-sm text-center text-xs text-zinc-500 dark:text-zinc-400">
                    This section will display verified billing and payment data from your organization.
                </p>
            </div>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <div>
                <h2 class="font-semibold text-zinc-900 dark:text-white">
                    Portfolio occupancy
                </h2>

                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    Distribution of occupied, vacant, reserved and unavailable units.
                </p>
            </div>

            <div class="mt-4 grid items-center gap-4 sm:grid-cols-2">
                <div class="relative mx-auto w-full max-w-[280px]">
                    <x-charts.apex
                        id="portfolio-occupancy-chart"
                        type="donut"
                        :height="280"
                        :series="[
                            $this->occupiedUnitsCount,
                            $this->vacantUnitsCount,
                            $this->reservedUnitsCount,
                            $this->unavailableUnitsCount,
                        ]"
                        :options="[
                            'labels' => ['Occupied', 'Vacant', 'Reserved', 'Unavailable'],
                            'colors' => ['#16a34a', '#a1a1aa', '#3b82f6', '#f59e0b'],
                            'legend' => ['show' => false],
                            'dataLabels' => ['enabled' => false],
                            'stroke' => [
                                'show' => true,
                                'width' => 3,
                                'colors' => ['#ffffff'],
                            ],
                            'plotOptions' => [
                                'pie' => [
                                    'donut' => [
                                        'size' => '76%',
                                    ],
                                ],
                            ],
                            'states' => [
                                'hover' => [
                                    'filter' => [
                                        'type' => 'lighten',
                                        'value' => 0.08,
                                    ],
                                ],
                            ],
                        ]"
                    />

                    <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-3xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                            {{ number_format($this->occupancyRate, 1) }}%
                        </span>

                        <span class="mt-1 text-xs font-medium text-zinc-500 dark:text-zinc-400">
                            Occupancy
                        </span>
                    </div>
                </div>

                <div class="space-y-4">
                    <div class="flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <span class="size-2.5 rounded-full bg-green-600"></span>
                            <span class="text-sm text-zinc-600 dark:text-zinc-300">Occupied</span>
                        </div>
                        <span class="text-sm font-semibold text-zinc-900 dark:text-white">
                            {{ number_format($this->occupiedUnitsCount) }}
                        </span>
                    </div>

                    <div class="flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <span class="size-2.5 rounded-full bg-zinc-400"></span>
                            <span class="text-sm text-zinc-600 dark:text-zinc-300">Vacant</span>
                        </div>
                        <span class="text-sm font-semibold text-zinc-900 dark:text-white">
                            {{ number_format($this->vacantUnitsCount) }}
                        </span>
                    </div>

                    <div class="flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <span class="size-2.5 rounded-full bg-blue-500"></span>
                            <span class="text-sm text-zinc-600 dark:text-zinc-300">Reserved</span>
                        </div>
                        <span class="text-sm font-semibold text-zinc-900 dark:text-white">
                            {{ number_format($this->reservedUnitsCount) }}
                        </span>
                    </div>

                    <div class="flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <span class="size-2.5 rounded-full bg-amber-500"></span>
                            <span class="text-sm text-zinc-600 dark:text-zinc-300">Unavailable</span>
                        </div>
                        <span class="text-sm font-semibold text-zinc-900 dark:text-white">
                            {{ number_format($this->unavailableUnitsCount) }}
                        </span>
                    </div>

                    <p class="border-t border-zinc-100 pt-3 text-xs leading-relaxed text-zinc-500 dark:border-zinc-800 dark:text-zinc-400">
                        Occupancy is calculated using rentable units. Unavailable units are shown separately in the chart and are excluded from the occupancy rate.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <div>
            <h2 class="font-semibold text-zinc-900 dark:text-white">
                Recent activity
            </h2>

            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                Important updates and transactions across your organization.
            </p>
        </div>

        <div class="mt-6 flex min-h-32 items-center justify-center rounded-lg border border-dashed border-zinc-200 dark:border-zinc-700">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">
                No activity to display yet.
            </p>
        </div>
    </section>
</div>
