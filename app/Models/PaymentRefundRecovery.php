<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentRefundRecovery extends Model
{
    protected $fillable = [
        'organization_id',
        'payment_refund_correction_id',
        'amount',
        'recovery_method',
        'recovery_reference',
        'recovered_at',
        'notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_refund_correction_id' => 'integer',
            'amount' => 'decimal:2',
            'recovered_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function paymentRefundCorrection(): BelongsTo
    {
        return $this->belongsTo(PaymentRefundCorrection::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(PaymentRefundRecoveryCorrection::class);
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(PaymentRefundRecoveryReconciliation::class);
    }
}
