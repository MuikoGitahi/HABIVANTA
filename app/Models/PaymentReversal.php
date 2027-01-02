<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentReversal extends Model
{
    protected $fillable = [
        'organization_id',
        'payment_id',
        'amount',
        'unallocated_amount',
        'reason',
        'refund_reference',
        'reversed_by',
        'reversed_at',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_id' => 'integer',
            'amount' => 'decimal:2',
            'unallocated_amount' => 'decimal:2',
            'reversed_by' => 'integer',
            'reversed_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function allocationReversals(): HasMany
    {
        return $this->hasMany(PaymentAllocationReversal::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }
}
