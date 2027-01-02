<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentRefund extends Model
{
    protected $fillable = [
        'organization_id',
        'payment_reversal_id',
        'amount',
        'refund_method',
        'refund_reference',
        'refunded_at',
        'notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_reversal_id' => 'integer',
            'amount' => 'decimal:2',
            'refunded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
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

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(PaymentRefundCorrection::class);
    }
}