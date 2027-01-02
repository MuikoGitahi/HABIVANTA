<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentRefundCorrection extends Model
{
    protected $fillable = [
        'organization_id',
        'payment_refund_id',
        'amount',
        'reason',
        'corrected_at',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_refund_id' => 'integer',
            'amount' => 'decimal:2',
            'corrected_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function paymentRefund(): BelongsTo
    {
        return $this->belongsTo(PaymentRefund::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(PaymentRefundCorrectionReversal::class);
    }

    public function recoveries(): HasMany
    {
        return $this->hasMany(PaymentRefundRecovery::class);
    }
}
