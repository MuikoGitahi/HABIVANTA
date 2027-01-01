<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentAllocation extends Model
{
    protected $fillable = [
        'organization_id',
        'payment_id',
        'invoice_id',
        'amount',
        'allocated_by',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_id' => 'integer',
            'invoice_id' => 'integer',
            'amount' => 'decimal:2',
            'allocated_by' => 'integer',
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

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function allocatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(PaymentAllocationReversal::class);
    }
}