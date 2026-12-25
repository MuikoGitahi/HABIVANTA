<?php

namespace App\Console\Commands;

use App\Models\Lease;
use App\Models\Organization;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireLeases extends Command
{
    protected $signature = 'leases:expire';

    protected $description = 'Expire fixed-term leases after their contractual end dates';

    public function handle(): int
    {
        $organizationsProcessed = 0;
        $leasesExpired = 0;

        Organization::query()
            ->select(['id', 'timezone'])
            ->orderBy('id')
            ->chunkById(100, function ($organizations) use (
                &$organizationsProcessed,
                &$leasesExpired
            ) {
                foreach ($organizations as $organization) {
                    $organizationsProcessed++;

                    $timezone = $organization->timezone ?: config('app.timezone');

                    $now = CarbonImmutable::now($timezone);
                    $localToday = $now->toDateString();

                    $leaseIds = $organization->leases()
                        ->where('status', Lease::STATUS_ACTIVE)
                        ->where('lease_term', Lease::TERM_FIXED)
                        ->whereNotNull('end_date')
                        ->whereDate('end_date', '<', $localToday)
                        ->orderBy('id')
                        ->pluck('id');

                    foreach ($leaseIds as $leaseId) {
                        $expired = DB::transaction(function () use (
                            $organization,
                            $leaseId,
                            $localToday,
                            $now
                        ) {
                            // Resolve organization ownership before accessing
                            // and locking the associated unit.
                            $candidate = $organization->leases()
                                ->whereKey($leaseId)
                                ->first();

                            if (! $candidate) {
                                return false;
                            }

                            // Always lock the unit before locking the lease.
                            $unit = Unit::query()
                                ->whereKey($candidate->unit_id)
                                ->whereHas('property', function ($query) use ($organization) {
                                    $query->where(
                                        'organization_id',
                                        $organization->id
                                    );
                                })
                                ->lockForUpdate()
                                ->first();

                            if (! $unit) {
                                return false;
                            }

                            // Re-resolve and lock the lease after the unit.
                            $lease = $organization->leases()
                                ->whereKey($leaseId)
                                ->lockForUpdate()
                                ->first();

                            if (! $lease || $lease->unit_id !== $unit->id) {
                                return false;
                            }

                            // Recheck eligibility inside the transaction.
                            if (
                                $lease->status !== Lease::STATUS_ACTIVE
                                || $lease->lease_term !== Lease::TERM_FIXED
                                || $lease->end_date === null
                                || $lease->end_date->toDateString() >= $localToday
                            ) {
                                return false;
                            }

                            // Repair an existing history/status inconsistency
                            // without creating a duplicate expiry record.
                            if ($lease->expirations()->exists()) {
                                $lease->status = Lease::STATUS_EXPIRED;
                                $lease->save();

                                return true;
                            }

                            $lease->expirations()->create([
                                'expired_at' => $now,
                                'contractual_end_date' => $lease->end_date,
                            ]);

                            $lease->status = Lease::STATUS_EXPIRED;
                            $lease->save();

                            return true;
                        });

                        if ($expired) {
                            $leasesExpired++;
                        }
                    }
                }
            });

        $this->info("Organizations processed: {$organizationsProcessed}");
        $this->info("Leases expired: {$leasesExpired}");

        return self::SUCCESS;
    }
}
