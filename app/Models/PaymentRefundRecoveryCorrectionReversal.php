<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefundRecoveryCorrectionReversal extends Model
{
    protected $fillable = [
        'organization_id',
        'payment_refund_recovery_correction_id',
        'amount',
        'reason',
        'reversed_at',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_refund_recovery_correction_id' => 'integer',
            'amount' => 'decimal:2',
            'reversed_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function paymentRefundRecoveryCorrection(): BelongsTo
    {
        return $this->belongsTo(PaymentRefundRecoveryCorrection::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}