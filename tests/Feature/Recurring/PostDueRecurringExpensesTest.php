<?php

namespace Tests\Feature\Recurring;

use App\Jobs\PostDueRecurringExpenses;
use App\Jobs\PostRecurringExpense;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\PostsRecurringExpenses;
use Tests\TestCase;

/**
 * The coordinator queued for a signed-in user. QUEUE_CONNECTION is sync under
 * test, so dispatching it runs the whole chain (coordinator, batch, one job
 * per template) inline.
 */
class PostDueRecurringExpensesTest extends TestCase
{
    use PostsRecurringExpenses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRecurringPosting();
    }

    public function test_it_posts_every_due_template_for_the_user_through_a_batch_of_jobs(): void
    {
        $phone = $this->template();
        $rent = $this->template(['name' => 'Rent', 'total' => '900.00', 'day_of_month' => 1, 'starts_on' => '2026-10-01', 'next_run_date' => '2026-12-01']);

        PostDueRecurringExpenses::dispatch('u-1', 'token');

        $this->assertCount(4, $this->posted('/items'));
        $this->assertSame('2027-01-05', $phone->fresh()->next_run_date->toDateString());
        $this->assertSame('2027-01-01', $rent->fresh()->next_run_date->toDateString());
    }

    public function test_it_queues_one_job_per_template_as_a_batch_that_allows_failures(): void
    {
        Bus::fake();
        $first = $this->template();
        $second = $this->template(['name' => 'Rent']);

        (new PostDueRecurringExpenses('u-1', 'token'))->handle();

        Bus::assertBatched(function (PendingBatch $batch) use ($first, $second) {
            return $batch->allowsFailures()
                && $batch->jobs->map(fn (PostRecurringExpense $job) => $job->recurringExpenseId)->all() === [$first->id, $second->id];
        });
    }

    public function test_it_queues_nothing_when_nothing_is_due(): void
    {
        Bus::fake();
        $this->template(['next_run_date' => '2026-12-20']);
        $this->template(['active' => false]);
        $this->template(['ends_on' => '2026-09-30']);

        (new PostDueRecurringExpenses('u-1', 'token'))->handle();

        Bus::assertNothingBatched();
    }

    public function test_it_skips_resource_types_the_user_is_not_permitted_to_write_to(): void
    {
        $this->fakePostingApi(permitted: ['rt-1']);
        $other = $this->resourceType('rt-2');
        $mine = $this->template();
        $theirs = $this->template(['name' => 'Their rent'], resourceType: $other);

        PostDueRecurringExpenses::dispatch('u-1', 'token');

        $this->assertSame('2027-01-05', $mine->fresh()->next_run_date->toDateString());
        $this->assertSame('2026-10-05', $theirs->fresh()->next_run_date->toDateString());
        $this->assertCount(3, $this->posted('/items'));
    }

    public function test_it_skips_resource_types_that_do_not_track_expenses_even_when_permitted(): void
    {
        $this->fakePostingApi(permitted: ['rt-1', 'rt-3']);
        $transactions = $this->resourceType('rt-3', 'allocated-transaction');
        $template = $this->template(resourceType: $transactions);

        PostDueRecurringExpenses::dispatch('u-1', 'token');

        $this->assertSame([], $this->postedDates());
        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_a_template_that_cannot_post_does_not_block_the_others(): void
    {
        $broken = $this->template(['name' => 'Broken']);
        $fine = $this->template(['name' => 'Fine']);
        $this->failNext('items', 422);

        PostDueRecurringExpenses::dispatch('u-1', 'token');

        $this->assertNotNull($broken->fresh()->last_error);
        $this->assertSame('2026-10-05', $broken->fresh()->next_run_date->toDateString());
        $this->assertNull($fine->fresh()->last_error);
        $this->assertSame('2027-01-05', $fine->fresh()->next_run_date->toDateString());
    }

    public function test_a_rejected_token_cancels_the_rest_of_the_batch(): void
    {
        $first = $this->template(['name' => 'First']);
        $second = $this->template(['name' => 'Second']);
        $this->failNext('items', 401);

        PostDueRecurringExpenses::dispatch('u-1', 'token');

        // Only the first POST was sent, the second template's job never started.
        $this->assertCount(1, $this->posted('/items'));
        $this->assertNull($first->fresh()->last_error);
        $this->assertSame('2026-10-05', $second->fresh()->next_run_date->toDateString());
    }

    public function test_a_rejected_token_when_listing_resource_types_posts_nothing(): void
    {
        $this->fakePostingApi(['api.test/v3/auth/user/permitted-resource-types' => Http::response([], 401)]);
        $template = $this->template();

        PostDueRecurringExpenses::dispatch('u-1', 'revoked');

        $this->assertSame([], $this->postedDates());
        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_an_unreachable_api_when_listing_resource_types_posts_nothing_and_does_not_throw(): void
    {
        $this->fakePostingApi(['api.test/v3/auth/user/permitted-resource-types' => fn () => throw new ConnectionException('refused')]);
        $template = $this->template();

        PostDueRecurringExpenses::dispatch('u-1', 'token');

        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_two_users_on_a_shared_resource_type_both_post_with_their_own_token(): void
    {
        $template = $this->template();

        PostDueRecurringExpenses::dispatch('u-1', 'first-users-token');

        $this->assertTrue(collect(Http::recorded())->every(fn (array $pair) => $pair[0]->hasHeader('Authorization', 'Bearer first-users-token')));
        $this->assertSame('2027-01-05', $template->fresh()->next_run_date->toDateString());

        // The other user's trigger finds nothing left to post.
        $before = $this->posted('/items')->count();
        PostDueRecurringExpenses::dispatch('u-2', 'second-users-token');

        $this->assertSame($before, $this->posted('/items')->count());
    }
}
