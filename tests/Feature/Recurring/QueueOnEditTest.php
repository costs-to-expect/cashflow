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
 * Saving an edit queues whatever is due straight away, as creating and
 * restoring do, so a template that was stuck on a failure and has just been
 * fixed tries again now, not at tomorrow's first page load. "Today" is
 * 30 Sep 2026 (FakesTheApi), so a template on the 5th has Sept 5 owed.
 */
class QueueOnEditTest extends TestCase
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
     * @param  list<array{string, int}>  $allocations
     */
    private function template(array $attributes = [], array $allocations = [['r-1', 100]]): RecurringExpense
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
            'next_run_date' => '2026-09-05',
        ]);

        foreach ($allocations as $index => [$resourceId, $percentage]) {
            $template->allocations()->create(['resource_id' => $resourceId, 'percentage' => $percentage, 'sort_order' => $index]);
        }

        return $template;
    }

    /**
     * The form as submitted with nothing changed, plus the changes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function payload(array $changes = []): array
    {
        return $changes + [
            'name' => 'Phone insurance',
            'description' => '',
            'currency_id' => 'gbp',
            'total' => '5.99',
            'category_id' => 'c-1',
            'subcategory_id' => 's-1',
            'day_of_month' => 5,
            'starts_on' => '2026-01-05',
            'ends_on' => null,
            'allocations' => [['resource_id' => 'r-1', 'percentage' => 100]],
        ];
    }

    /**
     * Saves the form. The day is marked as already checked, as it is for
     * anyone who has loaded a page today: otherwise the first request of the
     * day queues what is due before the edit is even looked at, and the
     * queue's uniqueness lock would hide whether the edit queued it as well.
     *
     * @param  array<string, mixed>  $changes
     */
    private function update(RecurringExpense $template, array $changes = []): TestResponse
    {
        return $this->signedIn()
            ->withSession([QueueDueRecurringExpenses::SESSION_KEY => Carbon::today()->toDateString()])
            ->post(self::BASE."/{$template->id}/update", $this->payload($changes));
    }

    public function test_saving_an_edit_with_something_due_queues_it_and_says_so(): void
    {
        Queue::fake();
        $template = $this->template();

        $this->update($template, ['name' => 'Phone insurance (new)'])
            ->assertRedirect(route('recurring.index', $this->resourceType))
            ->assertSessionHas('status', 'Phone insurance (new) has been updated. 1 month already due will be added shortly.');

        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
    }

    public function test_it_is_queued_with_the_requests_own_token_for_the_signed_in_user(): void
    {
        Queue::fake();
        $template = $this->template();

        $this->update($template);

        Queue::assertPushed(PostDueRecurringExpenses::class, function (PostDueRecurringExpenses $job) {
            return $job->userId === 'u-1' && (fn () => $this->bearer)->call($job) === 'token';
        });
    }

    public function test_an_edit_with_nothing_due_queues_nothing_and_says_nothing_about_it(): void
    {
        Queue::fake();
        $template = $this->template(['next_run_date' => '2026-10-05']);

        $this->update($template, ['name' => 'Renamed'])
            ->assertSessionHas('status', 'Renamed has been updated.');

        Queue::assertNothingPushed();
    }

    public function test_the_months_kept_by_a_day_change_are_counted_and_queued(): void
    {
        Queue::fake();
        // Jul, Aug and Sept 5th are owed. Moving the day keeps them: Jul 5, then Aug 10 and Sep 10.
        $template = $this->template(['next_run_date' => '2026-07-05']);

        $this->update($template, ['day_of_month' => 10])
            ->assertSessionHas('status', fn (string $status) => str_contains($status, '3 months already due will be added shortly.'));

        $this->assertSame('2026-07-05', $template->fresh()->next_run_date->toDateString());
        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
    }

    public function test_an_ended_template_queues_nothing(): void
    {
        Queue::fake();
        $template = $this->template(['ends_on' => '2026-08-31']);

        $this->update($template, ['name' => 'Renamed', 'ends_on' => '2026-08-31'])
            ->assertSessionHas('status', 'Renamed has been updated.');

        Queue::assertNothingPushed();
    }

    public function test_an_edit_that_is_refused_queues_nothing_and_changes_nothing(): void
    {
        Queue::fake();
        $template = $this->template();

        $this->update($template, ['name' => ''])->assertSessionHasErrors('name');

        Queue::assertNothingPushed();
        $this->assertSame('Phone insurance', $template->fresh()->name);
    }

    public function test_a_disabled_template_cannot_be_edited_so_nothing_is_queued(): void
    {
        Queue::fake();
        $template = $this->template();
        $template->delete();

        $this->update($template)->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_fixing_a_blocked_template_posts_it_straight_away(): void
    {
        $rt = 'api.test/v3/resource-types/rt-1/resources/r-1/items';
        // Stubs ahead of the defaults, whose items pattern would answer a POST with a list.
        $this->fakeApi([
            $rt => Http::response(['id' => 'item-1'], 201),
            "{$rt}/item-1/categories" => Http::response(['id' => 'ic-1'], 201),
            "{$rt}/item-1/categories/ic-1/subcategories" => Http::response(['id' => 'is-1'], 201),
        ]);

        // Stuck since its split included a resource that has since been deleted.
        $template = $this->template(
            ['last_error' => 'Adding the expense to a resource in the split failed, something it refers to no longer exists.', 'last_failed_at' => now()],
            [['r-1', 50], ['r-gone', 50]],
        );

        $this->update($template)->assertRedirect();

        // The same split, minus the resource that is gone: it posts now, under the sync queue.
        $template->refresh();
        $this->assertNull($template->last_error);
        $this->assertNull($template->last_failed_at);
        $this->assertSame('2026-10-05', $template->next_run_date->toDateString());

        $items = collect(Http::recorded())->map(fn (array $pair) => $pair[0])
            ->filter(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/resources/r-1/items'));
        $this->assertCount(1, $items);
        $this->assertSame('2026-09-05', $items->first()['effective_date']);
    }
}
