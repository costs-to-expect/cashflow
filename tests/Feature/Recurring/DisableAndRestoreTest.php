<?php

namespace Tests\Feature\Recurring;

use App\Actions\Recurring\QueueDueRecurringExpenses;
use App\Jobs\PostDueRecurringExpenses;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseRun;
use App\Models\ResourceType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\FakesTheApi;
use Tests\TestCase;

/**
 * Disabling is a soft delete, restoring brings it back from its next date.
 * "Today" is 30 Sep 2026 (FakesTheApi), a template on the 5th has Oct 5 next.
 */
class DisableAndRestoreTest extends TestCase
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
    private function template(array $attributes = [], ?ResourceType $resourceType = null): RecurringExpense
    {
        $template = RecurringExpense::create($attributes + [
            'resource_type_id' => ($resourceType ?? $this->resourceType)->id,
            'name' => 'Swimming lessons',
            'description' => null,
            'currency_id' => 'gbp',
            'total' => 40,
            'category_id' => 'c-2',
            'subcategory_id' => 's-2',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'starts_on' => '2026-01-05',
            'next_run_date' => '2026-10-05',
        ]);

        $template->allocations()->create(['resource_id' => 'r-1', 'percentage' => 100, 'sort_order' => 0]);

        return $template;
    }

    private function otherResourceType(): ResourceType
    {
        return ResourceType::create([
            'user_id' => 'u-1',
            'name' => 'Pets',
            'description' => 'Pets',
            'item_type' => 'allocated-expense',
            'api_resource_type_id' => 'rt-2',
            'api_item_type_id' => 'item-type',
            'item_subtype_id' => 'item-subtype',
        ]);
    }

    // ---- Disabling

    public function test_disabling_soft_deletes_the_template_and_keeps_its_allocations_and_history(): void
    {
        $template = $this->template();
        RecurringExpenseRun::create(['recurring_expense_id' => $template->id, 'run_date' => '2026-09-05', 'completed_at' => now()]);

        $this->signedIn()->post(self::BASE."/{$template->id}/disable")
            ->assertRedirect(route('recurring.index', $this->resourceType))
            ->assertSessionHas('status');

        $this->assertSoftDeleted($template);
        $this->assertCount(1, RecurringExpense::withTrashed()->find($template->id)->allocations);
        $this->assertCount(1, RecurringExpense::withTrashed()->find($template->id)->runs);
    }

    public function test_a_disabled_template_leaves_the_list_and_appears_under_disabled_with_a_restore_button(): void
    {
        $template = $this->template(['name' => 'Swimming lessons']);
        $this->template(['name' => 'Piano lessons']);
        $template->delete();

        $html = $this->signedIn()->get(self::BASE)->assertOk()->getContent();

        $this->assertStringContainsString('Disabled (1)', $html);
        $this->assertStringContainsString(route('recurring.restore', [$this->resourceType, $template->id]), $html);
        // Piano lessons is still active, so it has the Disable button, Swimming lessons has Restore.
        $this->assertStringContainsString(route('recurring.disable', [$this->resourceType, RecurringExpense::where('name', 'Piano lessons')->first()]), $html);
        $this->assertStringNotContainsString(route('recurring.disable', [$this->resourceType, $template->id]), $html);
        $this->assertStringNotContainsString(route('recurring.edit', [$this->resourceType, $template->id]), $html);
    }

    public function test_there_is_no_disabled_list_when_nothing_is_disabled(): void
    {
        $this->template();

        $this->signedIn()->get(self::BASE)->assertOk()->assertDontSee('Disabled (');
    }

    public function test_a_disabled_template_cannot_be_edited_updated_or_disabled_again(): void
    {
        $template = $this->template();
        $template->delete();

        $this->signedIn()->get(self::BASE."/{$template->id}/edit")->assertNotFound();
        $this->post(self::BASE."/{$template->id}/update", ['name' => 'Changed'])->assertNotFound();
        $this->post(self::BASE."/{$template->id}/disable")->assertNotFound();
    }

    public function test_another_resource_types_template_cannot_be_disabled_through_this_one(): void
    {
        $theirs = $this->template(resourceType: $this->otherResourceType());

        $this->signedIn()->post(self::BASE."/{$theirs->id}/disable")->assertNotFound();

        $this->assertNotSoftDeleted($theirs);
    }

    public function test_pause_resume_and_delete_are_gone(): void
    {
        $template = $this->template();

        $this->signedIn()->post(self::BASE."/{$template->id}/toggle")->assertNotFound();
        $this->post(self::BASE."/{$template->id}/delete")->assertNotFound();

        $this->assertNotSoftDeleted($template);
        $this->assertSame(1, RecurringExpense::count());
    }

    public function test_the_page_has_no_pause_or_resume_button(): void
    {
        $this->template();

        $this->signedIn()->get(self::BASE)->assertOk()->assertDontSee('Pause')->assertDontSee('Resume')->assertSee('Disable');
    }

    // ---- Restoring

    public function test_restoring_skips_the_months_it_was_disabled_and_posts_nothing_for_them(): void
    {
        Queue::fake();
        // Disabled in early August, when the next run was the 5th. Today is 30 Sep: Aug 5 and Sep 5 are long gone.
        $template = $this->template(['next_run_date' => '2026-08-05', 'last_error' => 'Something went wrong.', 'last_failed_at' => now()]);
        $template->delete();

        $this->signedIn()->post(self::BASE."/{$template->id}/restore")
            ->assertRedirect(route('recurring.index', $this->resourceType))
            ->assertSessionHas('status');

        $template->refresh();
        $this->assertFalse($template->trashed());
        $this->assertSame('2026-10-05', $template->next_run_date->toDateString());
        $this->assertNull($template->last_error);
        $this->assertNull($template->last_failed_at);
        $this->assertFalse($template->isDue());
        $this->assertSame(0, RecurringExpenseRun::count());
        Queue::assertNothingPushed();
    }

    public function test_a_restored_template_is_back_in_the_active_list(): void
    {
        $template = $this->template();
        $template->delete();

        $this->signedIn()->post(self::BASE."/{$template->id}/restore");

        $this->signedIn()->get(self::BASE)->assertOk()->assertSee('Next run')->assertDontSee('Disabled (');
    }

    public function test_restoring_on_the_day_itself_posts_that_days_occurrence(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-10-05');
        $template = $this->template(['next_run_date' => '2026-08-05']);
        $template->delete();

        $this->signedIn()->post(self::BASE."/{$template->id}/restore")
            ->assertSessionHas('status', fn (string $status) => str_contains($status, '1 month already due will be added shortly.'));

        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
        Queue::assertPushed(PostDueRecurringExpenses::class, 1);
        Queue::assertPushed(PostDueRecurringExpenses::class, fn (PostDueRecurringExpenses $job) => $job->userId === 'u-1');
    }

    public function test_restoring_counts_from_a_start_date_still_to_come(): void
    {
        $template = $this->template(['starts_on' => '2026-11-20', 'next_run_date' => '2026-12-05']);
        $template->delete();

        $this->signedIn()->post(self::BASE."/{$template->id}/restore");

        $this->assertSame('2026-12-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_restoring_one_that_has_since_ended_leaves_it_ended(): void
    {
        $template = $this->template(['ends_on' => '2026-09-15', 'next_run_date' => '2026-08-05']);
        $template->delete();

        $this->signedIn()->post(self::BASE."/{$template->id}/restore");

        $this->assertTrue($template->fresh()->hasEnded());
        $this->signedIn()->get(self::BASE)->assertSee('Ended 15 Sep 2026');
    }

    public function test_restoring_one_that_is_not_disabled_is_a_404(): void
    {
        $template = $this->template();

        $this->signedIn()->post(self::BASE."/{$template->id}/restore")->assertNotFound();
    }

    public function test_another_resource_types_disabled_template_cannot_be_restored_through_this_one(): void
    {
        $theirs = $this->template(resourceType: $this->otherResourceType());
        $theirs->delete();

        $this->signedIn()->post(self::BASE."/{$theirs->id}/restore")->assertNotFound();

        $this->assertSoftDeleted($theirs);
    }

    // ---- Nothing posts for a disabled one

    public function test_what_is_due_does_not_include_a_disabled_template(): void
    {
        Carbon::setTestNow('2026-10-20');
        $template = $this->template();
        $this->assertTrue(RecurringExpense::due()->whereKey($template->id)->exists());

        $template->delete();

        $this->assertFalse(RecurringExpense::due()->whereKey($template->id)->exists());
    }

    public function test_the_daily_check_queues_nothing_when_the_only_due_template_is_disabled(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-10-20');
        $this->template()->delete();

        $this->signedIn()->get(self::BASE)->assertOk()->assertSessionHas(QueueDueRecurringExpenses::SESSION_KEY);

        Queue::assertNothingPushed();
    }
}
