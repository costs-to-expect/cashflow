<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\Recurring\QueueDueRecurringExpenses;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Queues the signed-in user's due recurring expenses on the first
 * authenticated request of each day (tracked in the session, so every other
 * request costs nothing). Signing in does it too, but the remember-me cookie
 * lasts 30 days, so someone may not sign in afresh for weeks.
 *
 * Must run after "auth", it needs the signed-in user.
 */
class QueueRecurringExpensesDaily
{
    public function __construct(private readonly QueueDueRecurringExpenses $queueDueRecurringExpenses) {}

    public function handle(Request $request, Closure $next): Response
    {
        // No point posting for someone on their way out.
        if (! $request->routeIs('auth.sign-out.action') && ! $this->queueDueRecurringExpenses->alreadyCheckedToday()) {
            $bearer = $request->cookie(config('app.api.cookie_bearer'));
            $userId = Auth::guard('web')->id();

            if (is_string($bearer) && $bearer !== '' && $userId !== null) {
                ($this->queueDueRecurringExpenses)((string) $userId, $bearer);
            }
        }

        return $next($request);
    }
}
