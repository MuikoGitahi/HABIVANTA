<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Collection;

class PaymentBalanceCalculator
{
    private const SCALE = 2;

    /**
     * Calculate the amount of a payment that remains available.
     *
     * Available balance =
     * payment amount - payment reversals - net allocations.
     */
    public function paymentAvailableBalance(Payment $payment): string
    {
        $totalReversed = $this->sumAmounts(
            $payment->reversals()->get(['amount'])
        );

        $netAllocated = '0.00';

        $allocations = $payment->allocations()
            ->with('reversals:id,payment_allocation_id,amount')
            ->get();

        foreach ($allocations as $allocation) {
            $allocationReversed = $this->sumAmounts(
                $allocation->reversals
            );

            $netAllocated = bcadd(
                $netAllocated,
                bcsub(
                    (string) $allocation->amount,
                    $allocationReversed,
                    self::SCALE
                ),
                self::SCALE
            );
        }

        return bcsub(
            bcsub(
                (string) $payment->amount,
                $totalReversed,
                self::SCALE
            ),
            $netAllocated,
            self::SCALE
        );
    }

    /**
     * Calculate the outstanding balance of an issued invoice.
     *
     * Draft and voided invoices have no collectible balance.
     */
    public function invoiceOutstandingBalance(Invoice $invoice): string
    {
        if (! $invoice->isIssued()) {
            return '0.00';
        }

        $netAllocated = '0.00';

        $allocations = $invoice->paymentAllocations()
            ->with('reversals:id,payment_allocation_id,amount')
            ->get();

        foreach ($allocations as $allocation) {
            $allocationReversed = $this->sumAmounts(
                $allocation->reversals
            );

            $netAllocated = bcadd(
                $netAllocated,
                bcsub(
                    (string) $allocation->amount,
                    $allocationReversed,
                    self::SCALE
                ),
                self::SCALE
            );
        }

        return bcsub(
            (string) $invoice->total,
            $netAllocated,
            self::SCALE
        );
    }

    /**
     * Calculate a tenant's available credit grouped by currency.
     *
     * Payments in different currencies are never combined.
     *
     * @return array<string, string>
     */
    public function tenantCredit(Tenant $tenant): array
    {
        $credit = [];

        $payments = $tenant->payments()->get([
            'id',
            'amount',
            'currency',
        ]);

        foreach ($payments as $payment) {
            $currency = $payment->currency;

            $credit[$currency] ??= '0.00';

            $available = $this->paymentAvailableBalance($payment);

            $credit[$currency] = bcadd(
                $credit[$currency],
                $available,
                self::SCALE
            );
        }

        ksort($credit);

        return $credit;
    }

    /**
     * Sum monetary amounts using BCMath.
     */
    private function sumAmounts(iterable $records): string
    {
        $total = '0.00';

        foreach ($records as $record) {
            $total = bcadd(
                $total,
                (string) $record->amount,
                self::SCALE
            );
        }

        return $total;
    }
}