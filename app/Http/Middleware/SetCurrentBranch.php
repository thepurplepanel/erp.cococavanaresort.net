<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class SetCurrentBranch
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $branchId = $user instanceof User ? $user->current_branch_id : null;

        if (
            $user instanceof User
            && $branchId !== null
            && ! $user->branches()
                ->whereKey($branchId)
                ->where('branches.is_active', true)
                ->exists()
        ) {
            throw new AuthorizationException('Your current branch is not assigned to your account.');
        }

        $permissionRegistrar = app(PermissionRegistrar::class);
        $previousBranchId = $permissionRegistrar->getPermissionsTeamId();
        $permissionRegistrar->setPermissionsTeamId($branchId);

        try {
            return $next($request);
        } finally {
            $permissionRegistrar->setPermissionsTeamId($previousBranchId);
        }
    }
}
