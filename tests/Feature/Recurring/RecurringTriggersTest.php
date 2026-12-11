<?php

namespace Tests\Feature\Recurring;

use App\Actions\Recurring\QueueDueRecurringExpenses;
use App\Jobs\PostDueRecurringExpenses;
use App\Models\RecurringExpense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Concerns\FakesTheApi;
use Tests\TestCase;

/**
 * What queues a user's due recurring expenses: signing in, and the first
 * authenticated request of each day. "Today" is 30 Sep 2026 (FakesTheApi).
 */
class RecurringTriggersTest extends TestCase
{
    use FakesTheApi;
    use RefreshDatabase;

    private const TODAY = '2026-09-30';

    /** Any signed-in page that renders on the default fakes. */
    private const PAGE = '/resource-types/rt-1/recurring';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApiPages();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function template(array $attributes = []): RecurringExpense
    {
        $template = RecurringExpense::create($attributes + [
            'resource_type_id' => $this->resourceType->id,
            'name' => 'Swimming lessons',
            'description' => null,
            'currency_id' => 'gbp',
            'total' => 40,
            'category_id' => 'c-2',
            'subcategory_id' => 's-2',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'starts_on' => '2026-08-05',
            'next_run_date' => '2026-09-05',
            'active' => true,
        ]);

        $template->allocations()->create(['resource_id' => 'r-1', 'percentage' => 100, 'sort_order' => 0]);

        return $template;
    }

    private function fakeSignIn(int $status = 201): void
    {
        $this->fakeApi([
            'api.test/v3/auth/login' => Http::response($status === 201 ? ['id' => 'u-1', 'token' => 'fresh-token'] : [], $status),
        ]);
    }

    private function signIn(): TestResponse
    {
        return $this->post('/sign-in', ['email' => 'dean@example.com', 'password' => 'secret']);
    }

    private function tokenOf(PostDueRecurringExpenses $job): string
    {
        return (fn () => $this->bearer)->call($job);
    }

    // ---- Signing in

    public function test_signing_in_queues_the_due_recurring_expenses_with_the_new_token(): void
    {
        Queue::fake();
        $this->template();
        $this->fakeSignIn();

        $this->signIn()->assertRedirect(route('resource-types.index'));

        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
        Queue::assertPushed(PostDueRecurringExpenses::class, function (PostDueRecurringExpenses $job) {
            return $job->userId === 'u-1' && $this->tokenOf($job) === 'fresh-token';
        });
    }

    public function test_signing_in_counts_as_todays_check_so_the_first_page_does_not_queue_again(): void
    {
        Queue::fake();
        $this->template();
        $this->fakeSignIn();

        $this->signIn()->assertSessionHas(QueueDueRecurringExpenses::SESSION_KEY, self::TODAY);
    }

    public function test_signing_in_with_nothing_due_queues_nothing(): void
    {
        Queue::fake();
        $this->template(['next_run_date' => '2026-10-05']);
        $this->fakeSignIn();

        $this->signIn()->assertRedirect();

        Queue::assertNothingPushed();
    }

    public function test_a_failed_sign_in_queues_nothing(): void
    {
        Queue::fake();
        $this->template();
        $this->fakeSignIn(422);

        $this->signIn()->assertSessionHasErrors();

        Queue::assertNothingPushed();
    }

    public function test_signing_in_posts_what_was_missed_straight_away_under_the_sync_queue(): void
    {
        $template = $this->template();
        $rt = 'api.test/v3/resource-types/rt-1/resources/r-1/items';

        // Ahead of the default fakes, whose items pattern would answer a POST with a list.
        $this->fakeApi([
            'api.test/v3/auth/login' => Http::response(['id' => 'u-1', 'token' => 'fresh-token'], 201),
            $rt => Http::response(['id' => 'item-1'], 201),
            "{$rt}/item-1/categories" => Http::response(['id' => 'ic-1'], 201),
            "{$rt}/item-1/categories/ic-1/subcategories" => Http::response(['id' => 'is-1'], 201),
        ]);

        $this->signIn()->assertRedirect();

        // 5 Sep was owed, 5 Oct is the next.
        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/resources/r-1/items')
            && $request['effective_date'] === '2026-09-05'
            && $request->hasHeader('Authorization', 'Bearer fresh-token'));
    }

    // ---- The first authenticated request of each day

    public function test_the_first_signed_in_request_of_the_day_queues_the_due_recurring_expenses(): void
    {
        Queue::fake();
        $this->template();

        $this->signedIn()->get(self::PAGE)->assertOk()->assertSessionHas(QueueDueRecurringExpenses::SESSION_KEY, self::TODAY);

        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
        Queue::assertPushed(PostDueRecurringExpenses::class, function (PostDueRecurringExpenses $job) {
            return $job->userId === 'u-1' && $this->tokenOf($job) === 'token';
        });
    }

    public function test_later_requests_the_same_day_queue_nothing(): void
    {
        Queue::fake();
        $this->template();

        $this->signedIn()
            ->withSession([QueueDueRecurringExpenses::SESSION_KEY => self::TODAY])
            ->get(self::PAGE)
            ->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_the_next_day_queues_again(): void
    {
        Queue::fake();
        $this->template();

        $this->signedIn()
            ->withSession([QueueDueRecurringExpenses::SESSION_KEY => '2026-09-29'])
            ->get(self::PAGE)
            ->assertOk();

        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
    }

    public function test_nothing_is_queued_when_nothing_is_due_but_the_day_is_still_marked_as_checked(): void
    {
        Queue::fake();
        $this->template(['next_run_date' => '2026-10-05']);
        $this->template(['next_run_date' => '2026-09-05', 'ends_on' => '2026-08-31']);

        $this->signedIn()->get(self::PAGE)->assertOk()->assertSessionHas(QueueDueRecurringExpenses::SESSION_KEY, self::TODAY);

        Queue::assertNothingPushed();
    }

    public function test_signing_out_does_not_queue_anything(): void
    {
        Queue::fake();
        $this->template();

        $this->signedIn()->get('/sign-out')->assertRedirect();

        Queue::assertNothingPushed();
    }

    public function test_a_guest_request_queues_nothing(): void
    {
        Queue::fake();
        $this->template();

        $this->get('/sign-in')->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_queueing_makes_no_api_requests_of_its_own_during_the_request(): void
    {
        Queue::fake();
        $this->template();

        $this->signedIn()->get(self::PAGE)->assertOk();

        // The Recurring page's own requests (see PooledFormPagesTest) and nothing more.
        $this->assertSame([null, 1, 1, 1], array_column(\App\Service\Api\Http::requests(), 'pool'));
        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
    }

    // ---- Never breaking the request

    public function test_a_failure_to_post_never_breaks_the_request_that_triggered_it(): void
    {
        Exceptions::fake();
        $this->template();
        $this->fakeApi(['api.test/v3/auth/user/permitted-resource-types' => fn () => throw new RuntimeException('boom')]);

        $queued = app(QueueDueRecurringExpenses::class)('u-1', 'token');

        $this->assertFalse($queued);
        Exceptions::assertReported(RuntimeException::class);
    }

    // ---- What the Recurring page says about an ended template

    public function test_an_ended_template_says_it_has_ended_rather_than_giving_a_next_run(): void
    {
        $this->template(['name' => 'Old subscription', 'starts_on' => '2026-01-05', 'ends_on' => '2026-08-31', 'next_run_date' => '2026-09-05']);

        $this->signedIn()->get('/resource-types/rt-1/recurring')
            ->assertOk()
            ->assertSee('Old subscription')
            ->assertSee('Ended 31 Aug 2026')
            ->assertDontSee('Next run');
    }
}
