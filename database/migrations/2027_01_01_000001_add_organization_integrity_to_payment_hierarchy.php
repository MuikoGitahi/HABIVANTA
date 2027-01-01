
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->foreignId('organization_id')->nullable();
        });

        Schema::table('payment_reversals', function (Blueprint $table) {
            $table->foreignId('organization_id')->nullable();
        });

        Schema::table('payment_allocation_reversals', function (Blueprint $table) {
            $table->foreignId('organization_id')->nullable();
        });

        // Backfill payment allocations from their payments.
        DB::table('payment_allocations')
            ->select(['id', 'payment_id', 'invoice_id'])
            ->orderBy('id')
            ->chunkById(500, function ($allocations) {
                foreach ($allocations as $allocation) {
                    $paymentOrganizationId = DB::table('payments')
                        ->where('id', $allocation->payment_id)
                        ->value('organization_id');

                    $invoiceOrganizationId = DB::table('invoices')
                        ->where('id', $allocation->invoice_id)
                        ->value('organization_id');

                    if (
                        $paymentOrganizationId === null ||
                        $invoiceOrganizationId === null
                    ) {
                        throw new \RuntimeException(
                            "Cannot backfill organization ownership for payment allocation {$allocation->id}."
                        );
                    }

                    if ((int) $paymentOrganizationId !== (int) $invoiceOrganizationId) {
                        throw new \RuntimeException(
                            "Payment allocation {$allocation->id} references records from different organizations."
                        );
                    }

                    DB::table('payment_allocations')
                        ->where('id', $allocation->id)
                        ->update([
                            'organization_id' => $paymentOrganizationId,
                        ]);
                }
            });

        // Backfill payment reversals from their payments.
        DB::table('payment_reversals')
            ->select(['id', 'payment_id'])
            ->orderBy('id')
            ->chunkById(500, function ($reversals) {
                foreach ($reversals as $reversal) {
                    $organizationId = DB::table('payments')
                        ->where('id', $reversal->payment_id)
                        ->value('organization_id');

                    if ($organizationId === null) {
                        throw new \RuntimeException(
                            "Cannot backfill organization ownership for payment reversal {$reversal->id}."
                        );
                    }

                    DB::table('payment_reversals')
                        ->where('id', $reversal->id)
                        ->update([
                            'organization_id' => $organizationId,
                        ]);
                }
            });

        // Backfill allocation reversals from their parent records.
        DB::table('payment_allocation_reversals')
            ->select([
                'id',
                'payment_reversal_id',
                'payment_allocation_id',
            ])
            ->orderBy('id')
            ->chunkById(500, function ($reversals) {
                foreach ($reversals as $reversal) {
                    $reversalOrganizationId = DB::table('payment_reversals')
                        ->where('id', $reversal->payment_reversal_id)
                        ->value('organization_id');

                    $allocationOrganizationId = DB::table('payment_allocations')
                        ->where('id', $reversal->payment_allocation_id)
                        ->value('organization_id');

                    if (
                        $reversalOrganizationId === null ||
                        $allocationOrganizationId === null
                    ) {
                        throw new \RuntimeException(
                            "Cannot backfill organization ownership for allocation reversal {$reversal->id}."
                        );
                    }

                    if ((int) $reversalOrganizationId !== (int) $allocationOrganizationId) {
                        throw new \RuntimeException(
                            "Allocation reversal {$reversal->id} references records from different organizations."
                        );
                    }

                    DB::table('payment_allocation_reversals')
                        ->where('id', $reversal->id)
                        ->update([
                            'organization_id' => $reversalOrganizationId,
                        ]);
                }
            });

        // Make organization ownership mandatory.
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->nullable(false)->change();
        });

        Schema::table('payment_reversals', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->nullable(false)->change();
        });

        Schema::table('payment_allocation_reversals', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->nullable(false)->change();
        });

        // PostgreSQL replaces the original single-column foreign keys.
        // SQLite retains them because it cannot drop foreign keys by name.
        if ($driver === 'pgsql') {
            Schema::table('payment_allocations', function (Blueprint $table) {
                $table->dropForeign('payment_allocations_payment_id_foreign');
                $table->dropForeign('payment_allocations_invoice_id_foreign');
            });

            Schema::table('payment_reversals', function (Blueprint $table) {
                $table->dropForeign('payment_reversals_payment_id_foreign');
            });

            Schema::table('payment_allocation_reversals', function (Blueprint $table) {
                $table->dropForeign('payment_allocation_reversals_payment_reversal_id_foreign');
                $table->dropForeign('payment_allocation_reversals_payment_allocation_id_foreign');
            });
        }

        // Add composite unique keys required by composite foreign keys.
        Schema::table('payments', function (Blueprint $table) {
            $table->unique(
                ['id', 'organization_id'],
                'payments_id_org_unique'
            );
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->unique(
                ['id', 'organization_id'],
                'invoices_id_org_unique'
            );
        });

        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->unique(
                ['id', 'organization_id'],
                'payment_allocations_id_org_unique'
            );
        });

        Schema::table('payment_reversals', function (Blueprint $table) {
            $table->unique(
                ['id', 'organization_id'],
                'payment_reversals_id_org_unique'
            );
        });

        // Enforce organization ownership on allocations.
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->foreign('organization_id', 'payment_allocations_org_fk')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete();

            $table->foreign(
                ['payment_id', 'organization_id'],
                'payment_allocations_payment_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('payments')->restrictOnDelete();

            $table->foreign(
                ['invoice_id', 'organization_id'],
                'payment_allocations_invoice_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('invoices')->restrictOnDelete();
        });

        // Enforce organization ownership on payment reversals.
        Schema::table('payment_reversals', function (Blueprint $table) {
            $table->foreign('organization_id', 'payment_reversals_org_fk')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete();

            $table->foreign(
                ['payment_id', 'organization_id'],
                'payment_reversals_payment_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('payments')->restrictOnDelete();
        });

        // Enforce organization ownership throughout allocation reversal history.
        Schema::table('payment_allocation_reversals', function (Blueprint $table) {
            $table->foreign('organization_id', 'payment_allocation_reversals_org_fk')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete();

            $table->foreign(
                ['payment_reversal_id', 'organization_id'],
                'payment_allocation_reversals_reversal_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('payment_reversals')->restrictOnDelete();

            $table->foreign(
                ['payment_allocation_id', 'organization_id'],
                'payment_allocation_reversals_allocation_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('payment_allocations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        // Remove composite foreign keys.
        if ($driver === 'pgsql') {
            Schema::table('payment_allocation_reversals', function (Blueprint $table) {
                $table->dropForeign('payment_allocation_reversals_reversal_org_fk');
                $table->dropForeign('payment_allocation_reversals_allocation_org_fk');
                $table->dropForeign('payment_allocation_reversals_org_fk');
            });

            Schema::table('payment_reversals', function (Blueprint $table) {
                $table->dropForeign('payment_reversals_payment_org_fk');
                $table->dropForeign('payment_reversals_org_fk');
            });

            Schema::table('payment_allocations', function (Blueprint $table) {
                $table->dropForeign('payment_allocations_payment_org_fk');
                $table->dropForeign('payment_allocations_invoice_org_fk');
                $table->dropForeign('payment_allocations_org_fk');
            });
        } else {
            // SQLite requires column-based foreign-key removal.
            Schema::table('payment_allocation_reversals', function (Blueprint $table) {
                $table->dropForeign(['payment_reversal_id', 'organization_id']);
                $table->dropForeign(['payment_allocation_id', 'organization_id']);
                $table->dropForeign(['organization_id']);
            });

            Schema::table('payment_reversals', function (Blueprint $table) {
                $table->dropForeign(['payment_id', 'organization_id']);
                $table->dropForeign(['organization_id']);
            });

            Schema::table('payment_allocations', function (Blueprint $table) {
                $table->dropForeign(['payment_id', 'organization_id']);
                $table->dropForeign(['invoice_id', 'organization_id']);
                $table->dropForeign(['organization_id']);
            });
        }

        // PostgreSQL needs its original single-column foreign keys restored.
        // SQLite retained those foreign keys throughout the migration.
        if ($driver === 'pgsql') {
            Schema::table('payment_allocations', function (Blueprint $table) {
                $table->foreign('payment_id')
                    ->references('id')
                    ->on('payments')
                    ->restrictOnDelete();

                $table->foreign('invoice_id')
                    ->references('id')
                    ->on('invoices')
                    ->restrictOnDelete();
            });

            Schema::table('payment_reversals', function (Blueprint $table) {
                $table->foreign('payment_id')
                    ->references('id')
                    ->on('payments')
                    ->restrictOnDelete();
            });

            Schema::table('payment_allocation_reversals', function (Blueprint $table) {
                $table->foreign('payment_reversal_id')
                    ->references('id')
                    ->on('payment_reversals')
                    ->restrictOnDelete();

                $table->foreign('payment_allocation_id')
                    ->references('id')
                    ->on('payment_allocations')
                    ->restrictOnDelete();
            });
        }

        // Remove organization ownership columns and composite unique keys.
        Schema::table('payment_allocation_reversals', function (Blueprint $table) {
            $table->dropColumn('organization_id');
        });

        Schema::table('payment_reversals', function (Blueprint $table) {
            $table->dropUnique('payment_reversals_id_org_unique');
            $table->dropColumn('organization_id');
        });

        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->dropUnique('payment_allocations_id_org_unique');
            $table->dropColumn('organization_id');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique('invoices_id_org_unique');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_id_org_unique');
        });
    }
};
