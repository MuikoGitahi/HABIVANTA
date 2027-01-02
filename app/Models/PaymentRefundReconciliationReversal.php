<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefundReconciliationReversal extends Model
{
    protected $fillable = [
        'organization_id',
        'payment_refund_recovery_reconciliation_id',
        'amount',
        'reason',
        'reversed_at',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_refund_recovery_reconciliation_id' => 'integer',
            'amount' => 'decimal:2',
            'reversed_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(
            PaymentRefundRecoveryReconciliation::class,
            'payment_refund_recovery_reconciliation_id'
        );
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
