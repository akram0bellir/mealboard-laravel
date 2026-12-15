<?php

namespace App\Http\Middleware;

use App\Services\Announcements;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While a person has an announcement they haven't agreed to, pages still open (with the popup on top)
 * but nothing can be changed: every form post is turned back, except "I agree", sign out and language.
 */
class RequireAgreement
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || $request->is('announcements/agree', 'logout', 'lang', 'control')) {
            return $next($request);
        }
        if (Announcements::pendingFor($request->user()) === []) {
            return $next($request);
        }
        return redirect('/week')->with('agreement_required', true);
    }
}
