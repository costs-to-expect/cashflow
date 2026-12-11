<?php

namespace Tests\Feature\Recurring;

use App\Jobs\PostDueRecurringExpenses;
use App\Models\RecurringExpense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\FakesTheApi;
use Tests\TestCase;

/**
 * A new template posts everything from its start date: created on 16 Nov
 * with a 5 Sep start (on the 5th), Sept, Oct and Nov are owed. "Today" is
 * 16 Nov 2026 here.
 */
class BackfillTest extends TestCase
{
    use FakesTheApi;
    use RefreshDatabase;

    private const URL = '/resource-types/rt-1/recurring';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApiPages();
        Carbon::setTestNow('2026-11-16 10:00:00');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Phone insurance',
            'description' => '',
            'currency_id' => 'gbp',
            'total' => '5.99',
            'category_id' => 'c-1',
            'subcategory_id' => 's-1',
            'day_of_month' => 5,
            'starts_on' => '2026-09-05',
            'ends_on' => null,
            'allocations' => [['resource_id' => 'r-1', 'percentage' => 100]],
        ];
    }

    private function created(): RecurringExpense
    {
        return RecurringExpense::query()->where('name', 'Phone insurance')->firstOrFail();
    }

    public function test_a_start_date_in_the_past_schedules_the_first_occurrence_since_it_and_says_how_many_are_due(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload())
            ->assertRedirect(route('recurring.index', $this->resourceType))
            ->assertSessionHas('status', 'Phone insurance will now repeat monthly. 3 months already due will be added shortly.');

        $this->assertSame('2026-09-05', $this->created()->next_run_date->toDateString());
        $this->assertSame(3, $this->created()->dueCount());
    }

    public function test_the_due_months_are_queued_straight_away_with_the_requests_own_token(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload());

        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
        Queue::assertPushed(PostDueRecurringExpenses::class, function (PostDueRecurringExpenses $job) {
            return $job->userId === 'u-1' && (fn () => $this->bearer)->call($job) === 'token';
        });
    }

    public function test_the_backfill_posts_each_missed_month_on_its_own_date_oldest_first(): void
    {
        $rt = 'api.test/v3/resource-types/rt-1/resources/r-1/items';

        // Ahead of the default fakes, whose items pattern would answer a POST with a list.
        $this->fakeApi([
            $rt => Http::response(['id' => 'item-1'], 201),
            "{$rt}/item-1/categories" => Http::response(['id' => 'ic-1'], 201),
            "{$rt}/item-1/categories/ic-1/subcategories" => Http::response(['id' => 'is-1'], 201),
        ]);

        $this->signedIn()->post(self::URL, $this->payload())->assertRedirect();

        $dates = collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/resources/r-1/items'))
            ->map(fn ($request) => $request['effective_date'])
            ->values()
            ->all();

        $this->assertSame(['2026-09-05', '2026-10-05', '2026-11-05'], $dates);
        $this->assertSame('2026-12-05', $this->created()->next_run_date->toDateString());
    }

    public function test_a_start_date_still_to_come_posts_nothing_and_says_nothing_about_it(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload(['starts_on' => '2026-12-20']))
            ->assertSessionHas('status', 'Phone insurance will now repeat monthly.');

        $this->assertSame('2027-01-05', $this->created()->next_run_date->toDateString());
        Queue::assertNothingPushed();
    }

    public function test_starting_today_on_the_day_posts_todays_occurrence(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload(['day_of_month' => 16, 'starts_on' => '2026-11-16']))
            ->assertSessionHas('status', fn (string $status) => str_contains($status, '1 month already due'));

        $this->assertSame('2026-11-16', $this->created()->next_run_date->toDateString());
        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
    }

    public function test_starting_after_this_months_day_waits_for_next_month(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload(['starts_on' => '2026-11-06']));

        $this->assertSame('2026-12-05', $this->created()->next_run_date->toDateString());
        Queue::assertNothingPushed();
    }

    public function test_an_end_date_inside_the_gap_limits_what_is_owed(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload(['ends_on' => '2026-10-20']))
            ->assertSessionHas('status', fn (string $status) => str_contains($status, '2 months already due'));

        $this->assertSame(2, $this->created()->dueCount());
    }

    public function test_the_end_of_a_short_month_is_used_for_a_day_that_does_not_exist(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload(['day_of_month' => 31, 'starts_on' => '2026-01-31']));

        $this->assertSame('2026-01-31', $this->created()->next_run_date->toDateString());
        // Jan 31 to Oct 31 is ten occurrences, Nov 30 hasn't arrived on the 16th.
        $this->assertSame(10, $this->created()->dueCount());
    }

    // ---- The 24 month limit

    public function test_a_start_date_exactly_24_months_ago_is_allowed(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload(['starts_on' => '2024-11-16']))->assertSessionHasNoErrors();

        $this->assertSame(1, RecurringExpense::count());
    }

    public function test_a_start_date_further_back_than_24_months_is_refused_and_creates_nothing(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload(['starts_on' => '2024-11-15']))
            ->assertSessionHasErrors(['starts_on' => 'The start date can be at most 24 months ago.']);

        $this->assertSame(0, RecurringExpense::count());
        Queue::assertNothingPushed();
    }

    public function test_a_typo_of_a_decade_ago_cannot_post_120_expenses(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::URL, $this->payload(['starts_on' => '2016-09-05']))->assertSessionHasErrors('starts_on');

        $this->assertSame(0, RecurringExpense::count());
    }

    public function test_the_limit_is_only_for_new_templates_an_old_one_can_still_be_edited(): void
    {
        $template = RecurringExpense::create([
            'resource_type_id' => $this->resourceType->id,
            'name' => 'Old subscription',
            'currency_id' => 'gbp',
            'total' => 10,
            'category_id' => 'c-1',
            'subcategory_id' => 's-1',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'starts_on' => '2020-01-05',
            'next_run_date' => '2026-12-05',
        ]);

        $this->signedIn()->post(self::URL."/{$template->id}/update", $this->payload(['name' => 'Renamed', 'starts_on' => '2020-01-05']))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('Renamed', $template->fresh()->name);
        // Nothing about the schedule changed, so the next run is left alone.
        $this->assertSame('2026-12-05', $template->fresh()->next_run_date->toDateString());
    }

    // ---- Editing doesn't backfill

    public function test_changing_the_day_counts_from_today_not_from_the_start_date(): void
    {
        Queue::fake();
        $template = RecurringExpense::create([
            'resource_type_id' => $this->resourceType->id,
            'name' => 'Old subscription',
            'currency_id' => 'gbp',
            'total' => 10,
            'category_id' => 'c-1',
            'subcategory_id' => 's-1',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'starts_on' => '2026-01-05',
            'next_run_date' => '2026-12-05',
        ]);

        $this->signedIn()->post(self::URL."/{$template->id}/update", $this->payload(['name' => 'Old subscription', 'day_of_month' => 20, 'starts_on' => '2026-01-05']));

        // Not 20 Jan: nothing in the past is posted by an edit.
        $this->assertSame('2026-11-20', $template->fresh()->next_run_date->toDateString());
        Queue::assertNothingPushed();
    }

    public function test_changing_the_start_date_to_the_past_does_not_backfill(): void
    {
        Queue::fake();
        $template = RecurringExpense::create([
            'resource_type_id' => $this->resourceType->id,
            'name' => 'Old subscription',
            'currency_id' => 'gbp',
            'total' => 10,
            'category_id' => 'c-1',
            'subcategory_id' => 's-1',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'starts_on' => '2026-11-01',
            'next_run_date' => '2026-12-05',
        ]);

        $this->signedIn()->post(self::URL."/{$template->id}/update", $this->payload(['name' => 'Old subscription', 'starts_on' => '2026-01-05']));

        $this->assertSame('2026-12-05', $template->fresh()->next_run_date->toDateString());
        Queue::assertNothingPushed();
    }
}
