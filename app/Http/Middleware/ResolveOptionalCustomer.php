<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ResolveOptionalCustomer
{
    /**
     * Mirrors what Illuminate\Auth\Middleware\Authenticate does internally
     * (Auth::shouldUse($guard) once a guard passes, so $request->user()
     * resolves without an explicit guard name downstream) but never aborts —
     * these catalog routes must stay browsable by guests. A Bearer token
     * belonging to a Customer just changes which price tier is shown.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('sanctum')->check()) {
            Auth::shouldUse('sanctum');
        }

        return $next($request);
    }
}
