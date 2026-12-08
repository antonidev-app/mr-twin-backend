<?php

namespace App\Http\Middleware;

use App\Models\LocalOrder;
use App\Models\OrderReturn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Branch staff may only touch their own branch's orders and returns. Listing
 * endpoints filter by branch themselves.
 */
class EnsureOwnBranch
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user->isCentral()) {
            foreach ($request->route()->parameters() as $model) {
                $order = match (true) {
                    $model instanceof LocalOrder => $model,
                    $model instanceof OrderReturn => $model->order,
                    default => null,
                };

                // 404, not 403: another branch's order is none of their business.
                abort_unless($order && $order->branch_id === $user->branch_id, 404);
            }
        }

        return $next($request);
    }
}
