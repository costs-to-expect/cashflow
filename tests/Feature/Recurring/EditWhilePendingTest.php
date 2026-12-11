<?php

namespace Tests\Feature\Recurring;

use App\Actions\Recurring\PostFailed;
use App\Actions\Recurring\PostRecurringRun;
use App\Actions\Recurring\UpdateRecurringExpense;
use App\Jobs\PostRecurringExpense;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseRun;
use App\Service\Api\ApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Tests\Feature\Concerns\PostsRecurringExpenses;
use Tests\TestCase;

/**
 * Editing a template while an occurrence is part way through posting (one
 * resource in the split went through, another didn't). Whatever already
 * reached the API is left alone, an edit applies to what hasn't been posted,
 * and the occurrence is never posted a second time.
 *
 * "Today" is 11 Dec 2026 and the default template has Oct, Nov and Dec owed.
 */
class EditWhilePendingTest extends TestCase
{
    use PostsRecurringExpenses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRecurringPosting();
    }

    /**
     * Edits the way the form does, keeping everything the same unless said.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<int, array{resource_id: string, percentage: int}>|null  $allocations
     */
    private function edit(RecurringExpense $template, array $changes = [], ?array $allocations = null): void
    {
        $template = $template->fresh();

        app(UpdateRecurringExpense::class)($template, $changes + [
            'name' => $template->name,
            'description' => $template->description,
            'currency_id' => $template->currency_id,
            'total' => (string) $template->total,
            'category_id' => $template->category_id,
            'subcategory_id' => $template->subcategory_id,
            'day_of_month' => $template->day_of_month,
            'starts_on' => $template->starts_on->toDateString(),
            'ends_on' => $template->ends_on?->toDateString(),
        ], $allocations ?? $template->allocations->map(fn ($a) => ['resource_id' => $a->resource_id, 'percentage' => $a->percentage])->all());
    }

    /** One attempt at the next occurrence, the way the job does it, without the retry handling around it. */
    private function attempt(RecurringExpense $template): ?PostFailed
    {
        try {
            (new PostRecurringRun)($template->fresh(), new ApiService('token', 'rt-1', 'item-subtype'));
        } catch (PostFailed $failure) {
            return $failure;
        }

        return null;
    }

    private function job(RecurringExpense $template): PostRecurringExpense
    {
        return (new PostRecurringExpense($template->id, 'token'))->withFakeQueueInteractions();
    }

    /**
     * The item POSTs to one resource, in the order sent.
     *
     * @return Collection<int, Request>
     */
    private function itemsPostedTo(string $resourceId): Collection
    {
        return $this->posted('/items')->filter(fn (Request $request) => str_contains($request->url(), "/resources/{$resourceId}/items"))->values();
    }

    /** The first occurrence posted to r-1 only, with r-2 failing, so it is left half done. */
    private function halfPostedOctober(string $secondResource = 'r-2', int $secondPercentage = 50): RecurringExpense
    {
        $template = $this->template(allocations: [['r-1', 50], [$secondResource, $secondPercentage]]);
        $this->failNext('items', 500, $secondResource);

        $this->assertNotNull($this->attempt($template));
        $this->assertCount(1, $this->itemsPostedTo('r-1'));

        return $template;
    }

    // ---- Getting a blocked template going again

    public function test_taking_out_the_resource_that_failed_unblocks_the_template_without_reposting_the_rest(): void
    {
        // r-2 was deleted, so posting to it is a 404, which stays recorded against the template.
        $template = $this->template(allocations: [['r-1', 50], ['r-2', 50]]);
        $this->failNext('items', 404, 'r-2');

        app()->call([$this->job($template), 'handle']);

        $this->assertStringContainsString('no longer exists', $template->fresh()->last_error);
        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
        $this->assertCount(1, $this->itemsPostedTo('r-1'));

        $this->edit($template, allocations: [['resource_id' => 'r-1', 'percentage' => 100]]);
        app()->call([$this->job($template), 'handle']);

        // October's r-1 isn't posted again, and November and December catch up on the new split.
        $this->assertSame(['2026-10-05', '2026-11-05', '2026-12-05'], $this->itemsPostedTo('r-1')->map(fn ($r) => $r['effective_date'])->all());
        // (A 100% share isn't sent, the API assumes it.)
        $this->assertSame([50, 100, 100], $this->itemsPostedTo('r-1')->map(fn ($r) => $r['percentage'] ?? 100)->all());
        $this->assertCount(1, $this->itemsPostedTo('r-2'));
        $this->assertNull($template->fresh()->last_error);
        $this->assertNull($template->fresh()->last_failed_at);
        $this->assertSame('2027-01-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_replacing_the_failing_resource_posts_the_new_one_and_never_retries_the_old(): void
    {
        $template = $this->halfPostedOctober();

        $this->edit($template, allocations: [['resource_id' => 'r-1', 'percentage' => 50], ['resource_id' => 'r-3', 'percentage' => 50]]);
        $this->assertNull($this->attempt($template));

        $this->assertCount(1, $this->itemsPostedTo('r-1'));
        $this->assertCount(1, $this->itemsPostedTo('r-2'));
        $this->assertCount(1, $this->itemsPostedTo('r-3'));
        $this->assertSame('2026-10-05', $this->itemsPostedTo('r-3')[0]['effective_date']);
        $this->assertSame('2026-11-05', $template->fresh()->next_run_date->toDateString());
    }

    // ---- What an edit applies to

    public function test_a_new_amount_applies_to_the_part_not_yet_posted_and_leaves_what_was(): void
    {
        $template = $this->halfPostedOctober();

        $this->edit($template, ['total' => '12.00']);
        $this->assertNull($this->attempt($template));

        // r-1 went through at 5.99 and stays that way, it isn't a second time at 12.00.
        $this->assertCount(1, $this->itemsPostedTo('r-1'));
        $this->assertSame('5.99', $this->itemsPostedTo('r-1')[0]['total']);
        // r-2's failed attempt was at 5.99, the retry is at the new amount.
        $this->assertSame(['5.99', '12.00'], $this->itemsPostedTo('r-2')->map(fn ($r) => $r['total'])->all());
        $this->assertSame(1, RecurringExpenseRun::query()->whereDate('run_date', '2026-10-05')->count());
        $this->assertSame('2026-11-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_a_new_split_applies_to_the_part_not_yet_posted_and_leaves_what_was(): void
    {
        $template = $this->halfPostedOctober();

        $this->edit($template, allocations: [['resource_id' => 'r-1', 'percentage' => 70], ['resource_id' => 'r-2', 'percentage' => 30]]);
        $this->assertNull($this->attempt($template));

        $this->assertCount(1, $this->itemsPostedTo('r-1'));
        $this->assertSame(50, $this->itemsPostedTo('r-1')[0]['percentage']);
        $this->assertSame(30, $this->itemsPostedTo('r-2')->last()['percentage']);
    }

    public function test_the_months_after_it_use_the_edited_amount_and_split_throughout(): void
    {
        $template = $this->halfPostedOctober();

        $this->edit($template, ['total' => '12.00'], [['resource_id' => 'r-1', 'percentage' => 100]]);
        app()->call([$this->job($template), 'handle']);

        $this->assertSame(['5.99', '12.00', '12.00'], $this->itemsPostedTo('r-1')->map(fn ($r) => $r['total'])->all());
        $this->assertSame(['2026-10-05', '2026-11-05', '2026-12-05'], $this->itemsPostedTo('r-1')->map(fn ($r) => $r['effective_date'])->all());
    }

    public function test_an_edit_that_doesnt_touch_the_schedule_leaves_the_pending_occurrence_where_it_is(): void
    {
        $template = $this->halfPostedOctober();

        $this->edit($template, ['name' => 'Renamed', 'total' => '9.99']);

        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
        $this->assertFalse(RecurringExpenseRun::query()->whereDate('run_date', '2026-10-05')->firstOrFail()->isComplete());
    }

    // ---- Changing the schedule

    public function test_changing_the_day_keeps_what_was_owed_and_the_months_after_it_follow_the_new_day(): void
    {
        // Oct, Nov and Dec are owed on the 5th. They stay owed: the first keeps its date,
        // and the new day applies from the one after.
        $template = $this->template();

        $this->edit($template, ['day_of_month' => 10]);

        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());

        app()->call([$this->job($template), 'handle']);

        $this->assertSame(['2026-10-05', '2026-11-10', '2026-12-10'], $this->postedDates());
        $this->assertSame('2027-01-10', $template->fresh()->next_run_date->toDateString());
    }

    public function test_changing_the_day_still_finishes_a_half_posted_occurrence(): void
    {
        $template = $this->halfPostedOctober();

        $this->edit($template, ['day_of_month' => 10]);
        app()->call([$this->job($template), 'handle']);

        // October stays October 5th, so it is the same run that finishes: r-1 isn't posted again,
        // r-2 gets the post it missed, and only then does the new day apply.
        $this->assertSame(1, RecurringExpenseRun::query()->whereDate('run_date', '2026-10-05')->count());
        $this->assertTrue(RecurringExpenseRun::query()->whereDate('run_date', '2026-10-05')->firstOrFail()->isComplete());
        $this->assertSame(['2026-10-05', '2026-11-10', '2026-12-10'], $this->itemsPostedTo('r-1')->map(fn ($r) => $r['effective_date'])->all());
        $this->assertSame(['2026-10-05', '2026-10-05', '2026-11-10', '2026-12-10'], $this->itemsPostedTo('r-2')->map(fn ($r) => $r['effective_date'])->all());
        $this->assertSame('2027-01-10', $template->fresh()->next_run_date->toDateString());
    }

    public function test_changing_the_day_when_nothing_is_due_counts_from_today(): void
    {
        $template = $this->template(['next_run_date' => '2027-01-05']);

        $this->edit($template, ['day_of_month' => 20]);

        // Not Jan 20: the 20th of this month hasn't gone yet.
        $this->assertSame('2026-12-20', $template->fresh()->next_run_date->toDateString());
        $this->assertSame([], $this->postedDates());
    }

    public function test_moving_the_start_date_past_what_was_owed_posts_only_from_the_new_start(): void
    {
        $template = $this->template();

        $this->edit($template, ['starts_on' => '2026-11-20']);
        app()->call([$this->job($template), 'handle']);

        // Oct 5 and Nov 5 are before the new start, so only Dec 5 posts.
        $this->assertSame(['2026-12-05'], $this->postedDates());
        $this->assertSame('2027-01-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_moving_the_start_date_earlier_does_not_backfill(): void
    {
        $template = $this->template();

        $this->edit($template, ['starts_on' => '2025-01-05']);
        app()->call([$this->job($template), 'handle']);

        // Only creating a template backfills.
        $this->assertSame(['2026-10-05', '2026-11-05', '2026-12-05'], $this->postedDates());
    }
}
