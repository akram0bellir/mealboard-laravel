<?php

namespace App\Http\Middleware;

use App\Support\Roles;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Which admin pages each role may open. Settings and system have additional super-admin checks. */
class AdminPage
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public static function canOpen(?string $userType, string $href): bool
    {
        return Roles::opensAdminSide($userType);
    }
}
