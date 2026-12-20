<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaseTermination extends Model
{
    protected $fillable = [
        'termination_date',
        'reason',
        'terminated_at',
    ];

    protected function casts(): array
    {
        return [
            'termination_date' => 'date',
            'terminated_at' => 'datetime',
        ];
    }

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    public function terminator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'terminated_by');
    }
}