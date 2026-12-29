<?php

namespace App\Http\Middleware;

use App\Support\SchemaUpgrade;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Creates the tables added after the first release (see SchemaUpgrade) before the rest of the request runs. */
class EnsureSchema
{
    public function handle(Request $request, Closure $next): Response
    {
        SchemaUpgrade::ensure();

        return $next($request);
    }
}
