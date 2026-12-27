<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationMembership extends Model
{
    use HasFactory;

    public const ROLE_OWNER = 'owner';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_MANAGER = 'manager';
    public const ROLE_MEMBER = 'member';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'organization_id',
        'user_id',
        'role',
        'status',
        'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function hasRole(string|array $roles): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        return in_array(
            $this->role,
            (array) $roles,
            true
        );
    }

    public function isOwner(): bool
    {
        return $this->hasRole(self::ROLE_OWNER);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(self::ROLE_ADMIN);
    }

    public function isManager(): bool
    {
        return $this->hasRole(self::ROLE_MANAGER);
    }

    public function canManageLeases(): bool
    {
        return $this->hasRole([
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_MANAGER,
        ]);
    }

    public function canApproveLeases(): bool
    {
        return $this->canManageLeases();
    }

    public function canViewTenants(): bool
    {
        return $this->hasRole([
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_MANAGER,
            self::ROLE_MEMBER,
        ]);
    }

    public function canManageTenants(): bool
    {
        return $this->hasRole([
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_MANAGER,
        ]);
    }

    public function canChangeTenantStatus(): bool
    {
        return $this->canManageTenants();
    }

    public function canManageOrganization(): bool
    {
        return $this->hasRole([
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
        ]);
    }

    public function canManageMemberships(): bool
    {
        return $this->canManageOrganization();
    }
}
