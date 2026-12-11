<?php

declare(strict_types=1);

namespace App\Actions\Recurring;

use App\Jobs\PostDueRecurringExpenses;
use App\Models\RecurringExpense;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The one place recurring expenses get queued from: sign-in, the first
 * authenticated request of each day, and (later) creating or restoring a
 * template. Does a cheap local check for anything due first, so it never
 * queues an empty job.
 *
 * Whether it worked is none of the caller's business - nothing about posting
 * recurring expenses may break a sign-in or a page - so a failure to queue
 * (under the sync queue, a failure of the job itself) is reported and left
 * for the next trigger.
 */
class QueueDueRecurringExpenses
{
    /** Session key holding the date recurring expenses were last checked for. */
    public const SESSION_KEY = 'recurring_checked_on';

    public function alreadyCheckedToday(): bool
    {
        return session()->get(self::SESSION_KEY) === Carbon::today()->toDateString();
    }

    /**
     * @return bool whether a job was queued
     */
    public function __invoke(string $userId, string $bearer): bool
    {
        // Marked even when nothing is due, so a normal request costs no queries after the first.
        session()->put(self::SESSION_KEY, Carbon::today()->toDateString());

        if (! RecurringExpense::query()->due()->exists()) {
            return false;
        }

        try {
            PostDueRecurringExpenses::dispatch($userId, $bearer);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return true;
    }
}
