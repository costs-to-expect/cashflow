<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ResourceType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Recurring expenses post allocated-expense items, so a resource type that
 * tracks transactions has no use for them (the API would refuse every post:
 * transactions need a transaction_type). A 404 rather than a redirect, the
 * pages simply don't exist there. Must run after ResolveResourceType, which
 * substitutes the model.
 */
class EnsureExpenseResourceType
{
    public function handle(Request $request, Closure $next): Response
    {
        $resourceType = $request->route('resourceType');

        abort_unless($resourceType instanceof ResourceType && $resourceType->tracksExpenses(), 404);

        return $next($request);
    }
}
