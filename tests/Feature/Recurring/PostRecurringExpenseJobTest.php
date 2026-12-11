<?php

namespace Tests\Feature\Recurring;

use App\Actions\Recurring\PostRecurringRun;
use App\Jobs\PostDueRecurringExpenses;
use App\Jobs\PostRecurringExpense;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseRun;
use App\Models\RecurringExpenseRunItem;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\PostsRecurringExpenses;
use Tests\TestCase;

class PostRecurringExpenseJobTest extends TestCase
{
    use PostsRecurringExpenses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRecurringPosting();
    }

    private function job(RecurringExpense $template): PostRecurringExpense
    {
        return (new PostRecurringExpense($template->id, 'token'))->withFakeQueueInteractions();
    }

    private function handle(PostRecurringExpense $job): void
    {
        app()->call([$job, 'handle']);
    }

    public function test_a_two_month_gap_posts_the_missed_dates_oldest_first_and_leaves_the_next_run_in_the_future(): void
    {
        // Phone insurance on the 5th, last posted for September: Oct, Nov and today's Dec 5th are owed.
        $template = $this->template();

        $this->handle($this->job($template));

        $this->assertSame(['2026-10-05', '2026-11-05', '2026-12-05'], $this->postedDates());
        $this->assertSame('2027-01-05', $template->fresh()->next_run_date->toDateString());
        $this->assertSame(3, RecurringExpenseRun::query()->whereNotNull('completed_at')->count());
    }

    public function test_a_date_that_has_not_arrived_yet_is_not_posted(): void
    {
        // Today is the 11th, this one is on the 20th.
        $template = $this->template(['day_of_month' => 20, 'next_run_date' => '2026-12-20']);

        $this->handle($this->job($template));

        $this->assertSame([], $this->postedDates());
        $this->assertSame('2026-12-20', $template->fresh()->next_run_date->toDateString());
    }

    public function test_running_the_job_again_posts_nothing_new(): void
    {
        $template = $this->template();

        $this->handle($this->job($template));
        $this->handle($this->job($template));

        $this->assertCount(3, $this->posted('/items'));
        $this->assertSame(3, RecurringExpenseRun::count());
    }

    public function test_it_stops_at_the_end_date_even_when_that_falls_inside_the_gap(): void
    {
        $template = $this->template(['ends_on' => '2026-11-20']);

        $this->handle($this->job($template));

        $this->assertSame(['2026-10-05', '2026-11-05'], $this->postedDates());
        $this->assertTrue($template->fresh()->hasEnded());

        $this->handle($this->job($template));

        $this->assertCount(2, $this->posted('/items'));
    }

    public function test_one_run_of_the_job_posts_at_most_24_occurrences_and_the_next_carries_on(): void
    {
        // 36 months owed, 1 Jan 2024 to 1 Dec 2026.
        $template = $this->template(['day_of_month' => 1, 'starts_on' => '2024-01-01', 'next_run_date' => '2024-01-01']);

        $this->handle($this->job($template));

        $dates = $this->postedDates();
        $this->assertCount(PostRecurringExpense::MAX_OCCURRENCES, $dates);
        $this->assertSame('2024-01-01', $dates[0]);
        $this->assertSame('2025-12-01', $dates[23]);
        $this->assertSame('2026-01-01', $template->fresh()->next_run_date->toDateString());

        $this->handle($this->job($template));

        $this->assertCount(36, $this->postedDates());
        $this->assertSame('2026-12-01', $this->postedDates()[35]);
        $this->assertSame('2027-01-01', $template->fresh()->next_run_date->toDateString());
    }

    public function test_the_end_of_a_short_month_is_used_when_the_day_does_not_exist(): void
    {
        // Day 31: Jan 31, then Feb 28 (2026 isn't a leap year), then Mar 31.
        $template = $this->template(['day_of_month' => 31, 'starts_on' => '2026-01-31', 'next_run_date' => '2026-01-31']);

        $this->handle($this->job($template));

        $this->assertSame(
            ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31', '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30'],
            $this->postedDates(),
        );
    }

    public function test_a_rejected_token_cancels_the_batch_and_records_nothing_against_the_template(): void
    {
        $template = $this->template();
        $this->failNext('items', 401);

        [$job, $batch] = $this->job($template)->withFakeBatch();
        $this->handle($job);

        $this->assertTrue($batch->cancelled());
        $template->refresh();
        $this->assertNull($template->last_error);
        $this->assertNull($template->last_failed_at);
        $this->assertSame('2026-10-05', $template->next_run_date->toDateString());
        $job->assertNotReleased();
    }

    public function test_a_job_in_a_cancelled_batch_does_nothing(): void
    {
        $template = $this->template();

        [$job, $batch] = $this->job($template)->withFakeBatch();
        $batch->cancel();
        $this->handle($job);

        $this->assertSame([], $this->postedDates());
    }

    public function test_a_data_problem_is_recorded_on_the_template_and_stops_it(): void
    {
        $template = $this->template();
        $this->failNext('items', 422);

        $job = $this->job($template);
        $this->handle($job);

        $template->refresh();
        $this->assertStringContainsString('total: The total must be a number.', $template->last_error);
        $this->assertNotNull($template->last_failed_at);
        $this->assertSame('2026-10-05', $template->next_run_date->toDateString());
        // Nothing after the first failure is tried, occurrences always post in order.
        $this->assertCount(1, $this->posted('/items'));
        $job->assertNotReleased();
    }

    public function test_the_failure_is_cleared_when_a_later_run_posts(): void
    {
        $template = $this->template();
        $this->failNext('items', 404);

        $this->handle($this->job($template));
        $this->assertNotNull($template->fresh()->last_error);

        $this->handle($this->job($template));

        $template->refresh();
        $this->assertNull($template->last_error);
        $this->assertSame('2027-01-05', $template->next_run_date->toDateString());
    }

    /**
     * @return array<string, array{0: int|string}>
     */
    public static function temporaryFailures(): array
    {
        return [
            'rate limited' => [429],
            'server error' => [503],
            'no connection' => ['connection'],
        ];
    }

    #[DataProvider('temporaryFailures')]
    public function test_a_temporary_failure_releases_the_job_with_a_backoff_and_blames_nobody(int|string $outcome): void
    {
        $template = $this->template();
        $this->failNext('items', $outcome);

        $job = $this->job($template);
        $this->handle($job);

        $job->assertReleased(15);
        $template->refresh();
        $this->assertNull($template->last_error);
        $this->assertSame('2026-10-05', $template->next_run_date->toDateString());
    }

    public function test_a_released_job_carries_on_where_it_stopped_rather_than_repeating(): void
    {
        $template = $this->template(allocations: [['r-1', 50], ['r-2', 50]]);
        $this->failNext('items', 429, 'r-2');

        $this->handle($this->job($template));
        $this->handle($this->job($template));

        // r-1 once, r-2 twice (the 429 and the retry), for each of the three months, minus the one that was never repeated.
        $this->assertCount(7, $this->posted('/items'));
        $this->assertSame('2027-01-05', $template->fresh()->next_run_date->toDateString());
        $this->assertSame(6, RecurringExpenseRunItem::count());
    }

    public function test_a_template_disabled_since_the_job_was_queued_is_ignored(): void
    {
        $template = $this->template();
        $job = $this->job($template);
        $template->delete();

        $this->handle($job);

        $this->assertSame([], $this->postedDates());
    }

    public function test_the_job_is_encrypted_so_the_token_is_not_stored_in_the_clear(): void
    {
        $this->assertInstanceOf(ShouldBeEncrypted::class, new PostRecurringExpense(1, 'token'));
        $this->assertInstanceOf(ShouldBeEncrypted::class, new PostDueRecurringExpenses('u-1', 'token'));
    }

    public function test_two_jobs_for_one_template_do_not_overlap(): void
    {
        $middleware = (new PostRecurringExpense(7, 'token'))->middleware();

        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertStringContainsString('7', $middleware[0]->key);
    }

    public function test_the_timeout_is_shorter_than_the_queues_retry_after(): void
    {
        $this->assertLessThan(
            (int) config('queue.connections.database.retry_after'),
            (new PostRecurringExpense(1, 'token'))->timeout,
        );
    }

    public function test_the_coordinator_is_unique_per_user(): void
    {
        $job = new PostDueRecurringExpenses('u-1', 'token');

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('u-1', $job->uniqueId());
        $this->assertNotSame('u-2', $job->uniqueId());
    }

    public function test_the_action_is_resolvable_for_the_job(): void
    {
        $this->assertInstanceOf(PostRecurringRun::class, app(PostRecurringRun::class));
    }
}
