<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureValidImpersonation
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Impersonation::impersonatorId() === null) {
            return $next($request);
        }

        $admin = Impersonation::impersonator();

        if (! $admin instanceof User || ! $admin->isActive() || ! $admin->isAdmin()) {
            Impersonation::forceEnd();

            return redirect()->guest(route('filament.admin.auth.login'));
        }

        return $next($request);
    }
}
