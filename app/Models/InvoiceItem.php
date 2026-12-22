<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    public const TYPE_RENT = 'rent';

    public const TYPE_UTILITY = 'utility';

    public const TYPE_SERVICE_CHARGE = 'service_charge';

    public const TYPE_OTHER = 'other';

    public const CALCULATION_FULL_PERIOD = 'full_period';

    public const CALCULATION_PRORATED = 'prorated';

    public const CALCULATION_MANUAL_OVERRIDE = 'manual_override';

    protected $fillable = [
        'item_type',
        'description',
        'quantity',
        'unit_price',
        'amount',
        'calculation_method',
        'full_period_rent',
        'full_period_days',
        'chargeable_days',
        'chargeable_start_date',
        'chargeable_end_date',
        'calculated_amount',
        'override_reason',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
            'full_period_rent' => 'decimal:2',
            'full_period_days' => 'integer',
            'chargeable_days' => 'integer',
            'chargeable_start_date' => 'date',
            'chargeable_end_date' => 'date',
            'calculated_amount' => 'decimal:2',
            'overridden_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function overriddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'overridden_by');
    }
}
