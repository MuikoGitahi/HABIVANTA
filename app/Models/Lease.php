<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lease extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING_APPROVAL = 'pending_approval';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_TERMINATED = 'terminated';
    public const STATUS_CANCELLED = 'cancelled';

    public const TERM_FIXED = 'fixed';
    public const TERM_OPEN_ENDED = 'open_ended';

    public const TYPE_RESIDENTIAL = 'residential';
    public const TYPE_COMMERCIAL = 'commercial';
    public const TYPE_OTHER = 'other';

    public const BILLING_WEEKLY = 'weekly';
    public const BILLING_MONTHLY = 'monthly';
    public const BILLING_QUARTERLY = 'quarterly';
    public const BILLING_SEMI_ANNUALLY = 'semi_annually';
    public const BILLING_ANNUALLY = 'annually';

    protected $fillable = [
        'tenant_id',
        'unit_id',
        'lease_type',
        'lease_term',
        'start_date',
        'end_date',
        'actual_end_date',
        'signed_at',
        'rent_amount',
        'currency',
        'billing_frequency',
        'rent_due_day',
        'due_at_month_end',
        'deposit_required',
        'renewed_from_lease_id',
        'notes',
        'first_recurring_due_date',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'actual_end_date' => 'date',
            'signed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'terminated_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'rent_amount' => 'decimal:2',
            'deposit_required' => 'decimal:2',
            'rent_due_day' => 'integer',
            'due_at_month_end' => 'boolean',
            'first_recurring_due_date' => 'date',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function terminator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'terminated_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function rejections(): HasMany
    {
        return $this->hasMany(LeaseRejection::class);
    }

    public function cancellations(): HasMany
    {
        return $this->hasMany(LeaseCancellation::class);
    }

    public function terminations(): HasMany
    {
        return $this->hasMany(LeaseTermination::class);
    }

    public function activations(): HasMany
    {
        return $this->hasMany(LeaseActivation::class);
    }

    public function expirations(): HasMany
    {
        return $this->hasMany(LeaseExpiration::class);
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(LeaseSubmission::class);
    }

    public function renewedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewed_from_lease_id');
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(self::class, 'renewed_from_lease_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
