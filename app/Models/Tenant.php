<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_type',
        'first_name',
        'last_name',
        'business_name',
        'contact_person',
        'email',
        'phone',
        'alternate_phone',
        'address',
        'notes',
        'status',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function leases(): HasMany
    {
        return $this->hasMany(Lease::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(TenantStatusHistory::class)
            ->latest();
    }

    public function getDisplayNameAttribute(): string
    {
        if ($this->tenant_type === 'business') {
            return $this->business_name ?? 'Unnamed Business';
        }

        return trim(($this->first_name ?? '') . ' ' . ($this->last_name ?? ''));
    }
}
