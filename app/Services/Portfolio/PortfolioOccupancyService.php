<?php

namespace App\Services\Portfolio;

use App\Models\Lease;
use App\Models\Organization;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

class PortfolioOccupancyService
{
    /**
     * Calculate portfolio occupancy for an organization.
     *
     * Occupancy is derived from lease status and activation history,
     * never from contractual start dates or unit status alone.
     */
    public function calculate(Organization $organization): array
    {
        $timezone = $organization->timezone ?: config('app.timezone');

        $today = CarbonImmutable::now($timezone)->toDateString();

        // Only units belonging to active properties are included.
        $units = Unit::query()
            ->whereHas('property', function ($query) use ($organization) {
                $query->where('organization_id', $organization->id)
                    ->where('status', 'active');
            })
            ->get(['id', 'status']);

        $totalUnits = $units->count();

        if ($totalUnits === 0) {
            return $this->buildResult(
                $today,
                $timezone,
                0,
                0,
                0,
                0,
                0,
                0,
                0
            );
        }

        $maintenanceUnitIds = $units
            ->where('status', 'maintenance')
            ->pluck('id');

        $inactiveUnitIds = $units
            ->where('status', 'inactive')
            ->pluck('id');

        $unavailableCount = $maintenanceUnitIds->count()
            + $inactiveUnitIds->count();

        $rentableUnits = $units->reject(
            fn (Unit $unit) => in_array(
                $unit->status,
                ['maintenance', 'inactive'],
                true
            )
        );

        $rentableUnitIds = $rentableUnits->pluck('id');

        $leases = Lease::query()
            ->where('organization_id', $organization->id)
            ->whereIn('unit_id', $rentableUnitIds)
            ->whereIn('status', [
                Lease::STATUS_APPROVED,
                Lease::STATUS_ACTIVE,
                Lease::STATUS_TERMINATED,
            ])
            ->with([
                'activations:id,lease_id,possession_date',
            ])
            ->get([
                'id',
                'unit_id',
                'status',
                'actual_end_date',
            ]);

        $occupiedUnitIds = collect();
        $reservedUnitIds = collect();

        foreach ($leases as $lease) {
            // An approved lease reserves its unit until formally resolved.
            // Contractual dates do not automatically release the reservation.
            if ($lease->status === Lease::STATUS_APPROVED) {
                $reservedUnitIds->push($lease->unit_id);

                continue;
            }

            // Use the earliest recorded possession date as the beginning
            // of the lease's occupancy history.
            $activation = $lease->activations
                ->sortBy('possession_date')
                ->first();

            $possessionDate = $activation?->possession_date?->toDateString();

            if ($lease->status === Lease::STATUS_ACTIVE) {
                if ($possessionDate === null) {
                    Log::warning(
                        'Active lease has no activation record.',
                        [
                            'lease_id' => $lease->id,
                            'organization_id' => $organization->id,
                        ]
                    );

                    continue;
                }

                if ($possessionDate <= $today) {
                    $occupiedUnitIds->push($lease->unit_id);
                } else {
                    // An active lease with future possession is reserved
                    // until the recorded possession date.
                    $reservedUnitIds->push($lease->unit_id);
                }

                continue;
            }

            if ($lease->status === Lease::STATUS_TERMINATED) {
                $actualEndDate = $lease->actual_end_date?->toDateString();

                // A terminated lease only represents occupancy if possession
                // actually occurred and the termination date has not passed.
                if (
                    $possessionDate !== null &&
                    $actualEndDate !== null &&
                    $possessionDate <= $today &&
                    $actualEndDate >= $today
                ) {
                    $occupiedUnitIds->push($lease->unit_id);
                }
            }
        }

        // Each unit can only be counted once.
        $occupiedUnitIds = $occupiedUnitIds->unique();

        // Occupancy takes priority if a unit has multiple qualifying leases.
        $reservedUnitIds = $reservedUnitIds
            ->unique()
            ->diff($occupiedUnitIds);

        $occupiedCount = $occupiedUnitIds->count();
        $reservedCount = $reservedUnitIds->count();

        $rentableCount = $rentableUnits->count();

        $vacantCount = $rentableCount
            - $occupiedCount
            - $reservedCount;

        return $this->buildResult(
            $today,
            $timezone,
            $totalUnits,
            $rentableCount,
            $occupiedCount,
            $reservedCount,
            $vacantCount,
            $maintenanceUnitIds->count(),
            $inactiveUnitIds->count(),
            $unavailableCount
        );
    }

    /**
     * Build a consistent occupancy result.
     */
    private function buildResult(
        string $date,
        string $timezone,
        int $totalUnits,
        int $rentableUnits,
        int $occupiedUnits,
        int $reservedUnits,
        int $vacantUnits,
        int $maintenanceUnits = 0,
        int $inactiveUnits = 0,
        ?int $unavailableUnits = null
    ): array {
        $unavailableUnits ??= $maintenanceUnits + $inactiveUnits;

        return [
            'date' => $date,
            'timezone' => $timezone,
            'total_units' => $totalUnits,
            'rentable_units' => $rentableUnits,
            'occupied_units' => $occupiedUnits,
            'reserved_units' => $reservedUnits,
            'vacant_units' => $vacantUnits,
            'maintenance_units' => $maintenanceUnits,
            'inactive_units' => $inactiveUnits,
            'unavailable_units' => $unavailableUnits,
            'occupancy_rate' => $rentableUnits > 0
                ? round(($occupiedUnits / $rentableUnits) * 100, 2)
                : 0.0,
        ];
    }
}
