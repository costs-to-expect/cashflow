<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Recurring\PostFailed;
use App\Actions\Recurring\PostFailure;
use App\Actions\Recurring\PostRecurringRun;
use App\Models\RecurringExpense;
use App\Service\Api\ApiService;
use App\Service\Api\Http;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Posts every occurrence of one recurring template that has fallen due,
 * oldest first, using the signed-in user's own bearer token.
 *
 * The token only ever lives in this job's payload, which is encrypted
 * (ShouldBeEncrypted) in the jobs and failed_jobs tables. It is handed to
 * nothing but the ApiService constructor - never a model, the cache, the
 * session or a log, and never an argument further down the stack where a
 * stack trace could print it.
 *
 * Safe to run again at any point: PostRecurringRun resumes rather than
 * repeats, so a release, a timeout or a crash costs nothing.
 */
class PostRecurringExpense implements ShouldBeEncrypted, ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** The most occurrences one run of the job posts, the rest wait for the next trigger. */
    public const MAX_OCCURRENCES = 24;

    /** Counts every release for a rate limit or an unwell API, after which it waits for the next trigger. */
    public int $tries = 5;

    /** Under the database queue's retry_after (90s, config/queue.php), so a slow job isn't picked up again while it's still running. */
    public int $timeout = 60;

    public function __construct(
        public readonly int $recurringExpenseId,
        private readonly string $bearer,
    ) {}

    /**
     * A second job for a template that's already being posted is dropped, not
     * queued behind: the one running keeps going until it has caught up.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("recurring-expense-{$this->recurringExpenseId}"))
                ->dontRelease()
                ->expireAfter(120),
        ];
    }

    public function handle(PostRecurringRun $postRecurringRun): void
    {
        $this->forgetRequestLog();

        if ($this->batch()?->cancelled()) {
            return;
        }

        $template = RecurringExpense::query()->with(['allocations', 'resourceType'])->find($this->recurringExpenseId);

        // Deleted since the job was queued.
        if ($template === null || $template->resourceType === null) {
            return;
        }

        $api = new ApiService($this->bearer, $template->resourceType->api_resource_type_id, $template->resourceType->item_subtype_id);
        $today = Carbon::today();

        for ($posted = 0; $posted < self::MAX_OCCURRENCES && $template->isDue($today); $posted++) {
            try {
                $postRecurringRun($template, $api);
            } catch (PostFailed $failure) {
                $this->handleFailure($template, $failure);

                // Always stop at the first failure so occurrences post in order.
                return;
            }
        }
    }

    private function handleFailure(RecurringExpense $template, PostFailed $failure): void
    {
        match ($failure->reason) {
            // The token is no longer valid: no template's fault, so nothing is recorded
            // against it, and there is no point trying the rest. The next trigger retries.
            PostFailure::TokenRejected => $this->batch()?->cancel(),
            PostFailure::RateLimited, PostFailure::Unavailable => $this->retryLater(),
            // Something about this template (a deleted resource or category, a bad
            // amount): shown on the Recurring page until a later run succeeds.
            PostFailure::Data => $template->update([
                'last_error' => Str::limit($failure->getMessage(), 497),
                'last_failed_at' => now(),
            ]),
        };
    }

    /**
     * Back off and go again, a few times, then give up quietly until the next
     * trigger rather than clutter failed_jobs with an outage.
     *
     * Not called backOff(): the queue treats a backoff() method as the job's
     * own retry schedule and calls it, case insensitively.
     */
    private function retryLater(): void
    {
        if ($this->attempts() >= $this->tries) {
            return;
        }

        $this->release(min(300, 15 * 2 ** ($this->attempts() - 1)));
    }

    /**
     * The API client keeps a log of its requests for the page it's serving,
     * which in a worker (one process, many jobs) would only ever grow. Not
     * under the sync queue, where the "job" is part of a page's request and
     * the log is that page's.
     */
    private function forgetRequestLog(): void
    {
        if (! $this->job instanceof SyncJob) {
            Http::reset();
        }
    }
}
