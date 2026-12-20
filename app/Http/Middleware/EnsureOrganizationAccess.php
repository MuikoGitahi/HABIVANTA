<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOrganizationAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        $slug = $request->route('organization');

        $organization = Organization::where('slug', $slug)
            ->where('status', 'active')
            ->firstOrFail();

        $membership = $organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        if (! $membership) {
            abort(403, 'You do not have access to this organization.');
        }

        $request->attributes->set('current_organization', $organization);
        $request->attributes->set('current_membership', $membership);

        return $next($request);
    }
}
