<?php

namespace App\Services\Billing;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class InvoiceNumberGenerator
{
    /**
     * Generate the next organization-specific invoice number.
     *
     * The sequence is protected by a database transaction and row lock.
     * This method can also be called from within an existing transaction.
     */
    public function generate(
        Organization $organization,
        CarbonInterface|string|null $date = null
    ): string {
        $invoiceDate = $date instanceof CarbonInterface
            ? CarbonImmutable::instance($date)
            : CarbonImmutable::parse($date ?? now());

        $year = (int) $invoiceDate->format('Y');

        return DB::transaction(function () use ($organization, $year): string {
            $now = now();

            DB::table('invoice_sequences')->insertOrIgnore([
                'organization_id' => $organization->id,
                'year' => $year,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $sequence = DB::table('invoice_sequences')
                ->where('organization_id', $organization->id)
                ->where('year', $year)
                ->lockForUpdate()
                ->first();

            if (! $sequence) {
                throw new RuntimeException(
                    'Unable to retrieve the invoice numbering sequence.'
                );
            }

            $nextNumber = (int) $sequence->last_number + 1;

            if ($nextNumber > 999999) {
                throw new RuntimeException(
                    "The invoice numbering limit for {$year} has been reached."
                );
            }

            DB::table('invoice_sequences')
                ->where('id', $sequence->id)
                ->update([
                    'last_number' => $nextNumber,
                    'updated_at' => $now,
                ]);

            return sprintf('INV-%04d-%06d', $year, $nextNumber);
        }, 5);
    }
}