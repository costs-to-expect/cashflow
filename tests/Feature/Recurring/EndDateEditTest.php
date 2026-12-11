<?php

namespace Tests\Feature\Recurring;

use App\Actions\Recurring\QueueDueRecurringExpenses;
use App\Jobs\PostDueRecurringExpenses;
use App\Models\RecurringExpense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesTheApi;
use Tests\TestCase;

/**
 * Clearing or moving out the end date of a template that has ended carries
 * it on from today, the months that fell in between aren't posted (as when a
 * disabled one is restored). "Today" is 30 Sep 2026 (FakesTheApi).
 *
 * The template used here ended on 30 Jun, so its next run date is 5 Jul,
 * which is past that.
 */
class EndDateEditTest extends TestCase
{
    use FakesTheApi;
    use RefreshDatabase;

    private const BASE = '/resource-types/rt-1/recurring';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApiPages();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ended(array $attributes = []): RecurringExpense
    {
        $template = RecurringExpense::create($attributes + [
            'resource_type_id' => $this->resourceType->id,
            'name' => 'Phone insurance',
            'currency_id' => 'gbp',
            'total' => '5.99',
            'category_id' => 'c-1',
            'subcategory_id' => 's-1',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'starts_on' => '2026-01-05',
            'ends_on' => '2026-06-30',
            'next_run_date' => '2026-07-05',
        ]);

        $template->allocations()->create(['resource_id' => 'r-1', 'percentage' => 100, 'sort_order' => 0]);

        return $template;
    }

    /**
     * The form saved with these changes, everything else as the template has it.
     *
     * @param  array<string, mixed>  $changes
     */
    private function save(RecurringExpense $template, array $changes = []): TestResponse
    {
        return $this->signedIn()
            // As for anyone who has loaded a page today, so only the edit itself can queue anything.
            ->withSession([QueueDueRecurringExpenses::SESSION_KEY => Carbon::today()->toDateString()])
            ->post(self::BASE."/{$template->id}/update", $changes + [
                'name' => 'Phone insurance',
                'description' => '',
                'currency_id' => 'gbp',
                'total' => '5.99',
                'category_id' => 'c-1',
                'subcategory_id' => 's-1',
                'day_of_month' => $template->day_of_month,
                'starts_on' => $template->starts_on->toDateString(),
                'ends_on' => $template->ends_on?->toDateString(),
                'allocations' => [['resource_id' => 'r-1', 'percentage' => 100]],
            ]);
    }

    /** @return list<string> the dates of the items posted so far */
    private function postedDates(): array
    {
        return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
            ->filter(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/items'))
            ->map(fn ($request) => $request['effective_date'])
            ->values()
            ->all();
    }

    public function test_clearing_the_end_date_carries_on_from_today(): void
    {
        Queue::fake();
        $template = $this->ended();

        $this->save($template, ['ends_on' => null])
            ->assertSessionHas('status', 'Phone insurance has been updated.');

        $template->refresh();
        $this->assertNull($template->ends_on);
        // The 5th of this month has gone, so the next is October's, not July's.
        $this->assertSame('2026-10-05', $template->next_run_date->toDateString());
        $this->assertFalse($template->hasEnded());
        $this->assertFalse($template->isDue());
        Queue::assertNothingPushed();
    }

    public function test_extending_the_end_date_to_the_future_carries_on_from_today(): void
    {
        Queue::fake();
        $template = $this->ended();

        $this->save($template, ['ends_on' => '2026-12-31'])->assertSessionHas('status', 'Phone insurance has been updated.');

        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
        $this->assertFalse($template->fresh()->hasEnded());
        Queue::assertNothingPushed();
    }

    public function test_the_months_in_between_are_not_posted(): void
    {
        // Not faked: under the sync queue anything due would post inside the request.
        $template = $this->ended();

        $this->save($template, ['ends_on' => null])->assertRedirect();

        $this->assertSame([], $this->postedDates());
        $this->assertSame(0, $template->runs()->count());
    }

    public function test_moving_the_end_date_out_to_a_date_already_past_does_not_post_the_months_between(): void
    {
        Queue::fake();
        $template = $this->ended();

        // Jul 5 and Aug 5 are now before the end date, but they are in the past, so they are skipped too.
        $this->save($template, ['ends_on' => '2026-08-20'])->assertSessionHas('status', 'Phone insurance has been updated.');

        $template->refresh();
        $this->assertSame('2026-10-05', $template->next_run_date->toDateString());
        $this->assertTrue($template->hasEnded());
        Queue::assertNothingPushed();
    }

    public function test_an_end_date_moved_to_exactly_the_missed_occurrence_does_not_post_it_either(): void
    {
        Queue::fake();
        $template = $this->ended();

        $this->save($template, ['ends_on' => '2026-07-05'])->assertSessionHas('status', 'Phone insurance has been updated.');

        // The same rule at the edge: Jul 5 is within the new end date, and still long gone.
        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
        $this->assertTrue($template->fresh()->hasEnded());
        Queue::assertNothingPushed();
    }

    public function test_an_end_date_still_before_the_next_run_leaves_it_ended_and_where_it_was(): void
    {
        Queue::fake();
        $template = $this->ended();

        $this->save($template, ['ends_on' => '2026-07-02']);

        $this->assertSame('2026-07-05', $template->fresh()->next_run_date->toDateString());
        $this->assertTrue($template->fresh()->hasEnded());
        Queue::assertNothingPushed();
    }

    public function test_an_edit_that_leaves_the_end_date_alone_leaves_an_ended_template_alone(): void
    {
        Queue::fake();
        $template = $this->ended();

        $this->save($template, ['name' => 'Renamed', 'total' => '9.99']);

        $this->assertSame('2026-07-05', $template->fresh()->next_run_date->toDateString());
        $this->assertTrue($template->fresh()->hasEnded());
        Queue::assertNothingPushed();
    }

    public function test_resuming_counts_from_the_new_day(): void
    {
        Queue::fake();
        $template = $this->ended();

        $this->save($template, ['ends_on' => null, 'day_of_month' => 10]);

        $this->assertSame('2026-10-10', $template->fresh()->next_run_date->toDateString());
        $this->assertSame(10, $template->fresh()->day_of_month);
    }

    public function test_resuming_waits_for_a_start_date_still_to_come(): void
    {
        Queue::fake();
        $template = $this->ended();

        $this->save($template, ['ends_on' => null, 'starts_on' => '2026-11-20']);

        $this->assertSame('2026-12-05', $template->fresh()->next_run_date->toDateString());
        Queue::assertNothingPushed();
    }

    // ---- A template that hasn't ended is left alone

    public function test_clearing_the_end_date_of_one_that_has_not_ended_keeps_what_is_owed(): void
    {
        Queue::fake();
        // Sept 5 is owed and the end date is still ahead of it, so this hasn't ended.
        $template = $this->ended(['ends_on' => '2026-09-10', 'next_run_date' => '2026-09-05']);
        $this->assertFalse($template->hasEnded());

        $this->save($template, ['ends_on' => null])
            ->assertSessionHas('status', 'Phone insurance has been updated. 1 month already due will be added shortly.');

        $this->assertSame('2026-09-05', $template->fresh()->next_run_date->toDateString());
        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
    }

    public function test_extending_the_end_date_of_one_that_has_not_ended_changes_nothing_else(): void
    {
        Queue::fake();
        $template = $this->ended(['ends_on' => '2026-10-10', 'next_run_date' => '2026-10-05']);

        $this->save($template, ['ends_on' => '2026-12-31']);

        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
        Queue::assertNothingPushed();
    }
}
