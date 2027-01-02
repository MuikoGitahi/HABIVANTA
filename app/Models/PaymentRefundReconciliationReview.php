<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefundReconciliationReview extends Model
{
    public const UPDATED_AT = null;

    public const RESULT_ACCEPTED = 'accepted';

    public const RESULT_CHANGES_REQUESTED = 'changes_requested';

    protected $fillable = [
        'organization_id',
        'payment_refund_recovery_reconciliation_id',
        'reconciliation_revision',
        'review_result',
        'review_notes',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_refund_recovery_reconciliation_id' => 'integer',
            'reconciliation_revision' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'immutable_datetime',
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

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
