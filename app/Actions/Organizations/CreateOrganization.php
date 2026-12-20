<?php

namespace App\Actions\Organizations;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CreateOrganization
{
    public function handle(User $user, string $name): Organization
    {
        $name = trim($name);

        if ($name === '') {
            throw new InvalidArgumentException(
                'Organization name cannot be empty.'
            );
        }

        return DB::transaction(function () use ($user, $name) {
            $baseSlug = Str::slug($name);

            if ($baseSlug === '') {
                $baseSlug = 'organization';
            }

            $slug = $baseSlug;
            $counter = 2;

            while (Organization::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $counter;
                $counter++;
            }

            $organization = Organization::create([
                'name' => $name,
                'slug' => $slug,
                'created_by' => $user->id,
                'status' => 'active',
            ]);

            OrganizationMembership::create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'status' => 'active',
                'joined_at' => now(),
            ]);

            return $organization;
        });
    }
}
