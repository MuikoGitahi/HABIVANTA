<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentRefundRecoveryReconciliation extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_UNDER_REVIEW = 'under_review';

    public const STATUS_RECONCILED = 'reconciled';

    public const STATUS_CANCELLED = 'cancelled';

    public const METHOD_BANK_STATEMENT = 'bank_statement';

    public const METHOD_MPESA_STATEMENT = 'mpesa_statement';

    public const METHOD_CASH_RECEIPT = 'cash_receipt';

    public const METHOD_CHEQUE_CONFIRMATION = 'cheque_confirmation';

    public const METHOD_OTHER = 'other';

    protected $fillable = [
        'organization_id',
        'payment_refund_recovery_id',
        'created_by',
        'amount',
        'reconciliation_method',
        'reference',
        'evidence_notes',
        'status',
        'revision',
        'reconciled_at',
        'reconciled_by',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'payment_refund_recovery_id' => 'integer',
            'created_by' => 'integer',
            'amount' => 'decimal:2',
            'revision' => 'integer',
            'reconciled_at' => 'immutable_datetime',
            'reconciled_by' => 'integer',
            'cancelled_at' => 'immutable_datetime',
            'cancelled_by' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function paymentRefundRecovery(): BelongsTo
    {
        return $this->belongsTo(PaymentRefundRecovery::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reconciledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(PaymentRefundReconciliationReversal::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(PaymentRefundReconciliationAttachment::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(PaymentRefundReconciliationReview::class);
    }
}
