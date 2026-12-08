<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Everything that concerns the whole shop, not one branch. */
class EnsureCentralAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()->isCentral(), 403, 'Hanya admin pusat yang bisa melakukan ini.');

        return $next($request);
    }
}
