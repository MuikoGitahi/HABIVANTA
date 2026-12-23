<?php

namespace App\Services\Portfolio;

use App\Models\Lease;
use App\Models\Organization;
use App\Models\Unit;
use Carbon\CarbonImmutable;

class PortfolioOccupancyService
{
    /**
     * Calculate portfolio occupancy for an organization.
     *
     * Occupancy is derived from lease records, never from unit status.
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
            ->get([
                'unit_id',
                'status',
                'start_date',
                'end_date',
                'actual_end_date',
            ]);

        $occupiedUnitIds = collect();
        $reservedUnitIds = collect();

        foreach ($leases as $lease) {
            $startDate = $lease->start_date->toDateString();

            if (in_array($lease->status, [
                Lease::STATUS_APPROVED,
                Lease::STATUS_ACTIVE,
            ], true)) {
                $endDate = $lease->end_date?->toDateString();

                if (
                    $startDate <= $today &&
                    ($endDate === null || $endDate >= $today)
                ) {
                    $occupiedUnitIds->push($lease->unit_id);
                }

                if (
                    $lease->status === Lease::STATUS_APPROVED &&
                    $startDate > $today &&
                    ($endDate === null || $endDate >= $startDate)
                ) {
                    $reservedUnitIds->push($lease->unit_id);
                }
            }

            if ($lease->status === Lease::STATUS_TERMINATED) {
                $actualEndDate = $lease->actual_end_date?->toDateString();

                if (
                    $actualEndDate !== null &&
                    $startDate <= $today &&
                    $actualEndDate >= $today
                ) {
                    $occupiedUnitIds->push($lease->unit_id);
                }
            }
        }

        // A currently occupied unit cannot also be classified as reserved.
        $occupiedUnitIds = $occupiedUnitIds->unique();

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