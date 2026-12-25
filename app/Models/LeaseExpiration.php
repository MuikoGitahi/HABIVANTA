<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaseExpiration extends Model
{
    protected $fillable = [
        'lease_id',
        'expired_at',
        'contractual_end_date',
    ];

    protected function casts(): array
    {
        return [
            'expired_at' => 'datetime',
            'contractual_end_date' => 'date',
        ];
    }

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }
}
