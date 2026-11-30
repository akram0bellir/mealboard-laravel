<?php

namespace App\Http\Middleware;

use App\Support\Roles;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Which admin pages each role may open. Settings and system have additional super-admin checks. */
class AdminPage
{
    /** Pages a manager may not open, though the rest of the admin side is open to them. */
    private const NOT_FOR_MANAGER = ['diners'];

    public function handle(Request $request, Closure $next): Response
    {
        if (!self::canOpen($request->user()?->User_Type, $request->path())) {
            return response()->view('admin.not-for-role', [], 403);
        }
        return $next($request);
    }

    public static function canOpen(?string $userType, string $href): bool
    {
        if (!Roles::opensAdminSide($userType)) {
            return false;
        }
        $first = explode('/', trim($href, '/'))[0];
        return !(Roles::normalize($userType) === 'manager' && in_array($first, self::NOT_FOR_MANAGER, true));
    }
}
