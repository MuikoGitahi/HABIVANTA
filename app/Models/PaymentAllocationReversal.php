<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAllocationReversal extends Model
{
    protected $fillable = [
        'organization_id',
        'payment_reversal_id',
        'payment_allocation_id',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_reversal_id' => 'integer',
            'payment_allocation_id' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function paymentReversal(): BelongsTo
    {
        return $this->belongsTo(PaymentReversal::class);
    }

    public function paymentAllocation(): BelongsTo
    {
        return $this->belongsTo(PaymentAllocation::class);
    }
}