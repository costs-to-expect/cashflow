<?php

namespace Tests\Feature\Recurring;

use App\Actions\Recurring\PostFailed;
use App\Actions\Recurring\PostFailure;
use App\Actions\Recurring\PostRecurringRun;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseRun;
use App\Service\Api\ApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\PostsRecurringExpenses;
use Tests\TestCase;

class PostRecurringRunTest extends TestCase
{
    use PostsRecurringExpenses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRecurringPosting();
    }

    private function postOccurrence(RecurringExpense $template): void
    {
        (new PostRecurringRun)($template, new ApiService('token', 'rt-1', 'item-subtype'));
    }

    private function runFor(RecurringExpense $template): RecurringExpenseRun
    {
        return RecurringExpenseRun::query()->where('recurring_expense_id', $template->id)->firstOrFail();
    }

    public function test_it_posts_one_item_per_allocation_dated_on_the_occurrence_and_advances_the_template(): void
    {
        $template = $this->template(allocations: [['r-1', 60], ['r-2', 40]]);

        $this->postOccurrence($template);

        $items = $this->posted('/items');
        $this->assertCount(2, $items);
        $this->assertStringContainsString('/resources/r-1/items', $items[0]->url());
        $this->assertStringContainsString('/resources/r-2/items', $items[1]->url());
        $this->assertSame('2026-10-05', $items[0]['effective_date']);
        $this->assertSame('5.99', $items[0]['total']);
        $this->assertSame(60, $items[0]['percentage']);
        $this->assertSame(40, $items[1]['percentage']);

        $run = $this->runFor($template);
        $this->assertTrue($run->isComplete());
        $this->assertSame(['item-1' => 'r-1', 'item-4' => 'r-2'], $run->items->pluck('resource_id', 'api_item_id')->all());
        $this->assertTrue($run->items->every(fn ($item) => $item->categorised_at !== null));

        $this->assertSame('2026-11-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_a_split_that_fails_on_the_second_allocation_resumes_with_only_the_missing_post(): void
    {
        $template = $this->template(allocations: [['r-1', 50], ['r-2', 50]]);
        $this->failNext('items', 500, 'r-2');

        try {
            $this->postOccurrence($template);
            $this->fail('The 500 should have stopped the run.');
        } catch (PostFailed $failure) {
            $this->assertSame(PostFailure::Unavailable, $failure->reason);
        }

        $this->assertSame(2, $this->posted('/items')->count());
        $this->assertFalse($this->runFor($template)->isComplete());
        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());

        $this->postOccurrence($template->fresh());

        // One more POST, for the allocation that hadn't gone through, nothing repeated.
        $items = $this->posted('/items');
        $this->assertCount(3, $items);
        $this->assertStringContainsString('/resources/r-2/items', $items[2]->url());
        $this->assertSame(1, RecurringExpenseRun::count());
        $this->assertCount(2, $this->runFor($template)->items);
        $this->assertSame('2026-11-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_a_category_failure_retries_only_the_category(): void
    {
        $template = $this->template();
        $this->failNext('categories', 500);

        try {
            $this->postOccurrence($template);
            $this->fail('The failed category should have failed the run.');
        } catch (PostFailed $failure) {
            $this->assertSame(PostFailure::Unavailable, $failure->reason);
        }

        $item = $this->runFor($template)->items->sole();
        $this->assertNotNull($item->api_item_id);
        $this->assertNull($item->categorised_at);
        $this->assertFalse($this->runFor($template)->isComplete());

        $this->postOccurrence($template->fresh());

        $this->assertCount(1, $this->posted('/items'));
        $this->assertCount(2, $this->posted('/categories'));
        $this->assertCount(1, $this->posted('/subcategories'));
        $this->assertTrue($this->runFor($template)->isComplete());
        $this->assertNotNull($item->fresh()->categorised_at);
    }

    public function test_a_subcategory_failure_does_not_assign_the_category_a_second_time(): void
    {
        $template = $this->template();
        $this->failNext('subcategories', 500);

        try {
            $this->postOccurrence($template);
            $this->fail('The failed subcategory should have failed the run.');
        } catch (PostFailed) {
        }

        $this->assertNotNull($this->runFor($template)->items->sole()->api_item_category_id);

        $this->postOccurrence($template->fresh());

        $this->assertCount(1, $this->posted('/categories'));
        $this->assertCount(2, $this->posted('/subcategories'));
        $this->assertTrue($this->runFor($template)->isComplete());
    }

    public function test_the_stored_category_is_assigned_while_categories_are_on(): void
    {
        $template = $this->template();

        $this->postOccurrence($template);

        $this->assertCount(1, $this->posted('/categories'));
        $this->assertSame('c-1', $this->posted('/categories')[0]['category_id']);
        $this->assertCount(1, $this->posted('/subcategories'));
        $this->assertSame('s-1', $this->posted('/subcategories')[0]['subcategory_id']);
    }

    public function test_no_category_is_assigned_while_categories_are_off_and_the_template_keeps_it(): void
    {
        $this->resourceType->setCategoriesEnabled(false);
        $template = $this->template();

        $this->postOccurrence($template);

        $this->assertCount(1, $this->posted('/items'));
        $this->assertCount(0, $this->posted('/categories'));
        $this->assertCount(0, $this->posted('/subcategories'));
        $this->assertTrue($this->runFor($template)->isComplete());

        $template->refresh();
        $this->assertSame('c-1', $template->category_id);
        $this->assertSame('s-1', $template->subcategory_id);
    }

    public function test_a_template_without_a_category_posts_without_one(): void
    {
        $template = $this->template(['category_id' => null, 'subcategory_id' => null]);

        $this->postOccurrence($template);

        $this->assertCount(1, $this->posted('/items'));
        $this->assertCount(0, $this->posted('/categories'));
        $this->assertTrue($this->runFor($template)->isComplete());
    }

    public function test_a_run_that_completed_but_never_advanced_the_template_posts_nothing_again(): void
    {
        $template = $this->template();
        $run = RecurringExpenseRun::create(['recurring_expense_id' => $template->id, 'run_date' => $template->next_run_date, 'completed_at' => now()]);

        $this->postOccurrence($template);

        $this->assertCount(0, $this->posted('/items'));
        $this->assertSame('2026-11-05', $template->fresh()->next_run_date->toDateString());
        $this->assertSame(1, RecurringExpenseRun::count());
        $this->assertTrue($run->fresh()->isComplete());
    }

    public function test_a_successful_run_clears_an_earlier_failure(): void
    {
        $template = $this->template(['last_error' => 'Something went wrong.', 'last_failed_at' => now()->subDay()]);

        $this->postOccurrence($template);

        $template->refresh();
        $this->assertNull($template->last_error);
        $this->assertNull($template->last_failed_at);
    }

    public function test_the_amount_is_sent_in_the_format_the_api_requires(): void
    {
        $template = $this->template(['total' => '20']);

        $this->postOccurrence($template);

        $this->assertSame('20.00', $this->posted('/items')[0]['total']);
    }

    /**
     * @return array<string, array{0: int|string, 1: PostFailure}>
     */
    public static function failures(): array
    {
        return [
            'unauthorised' => [401, PostFailure::TokenRejected],
            'forbidden' => [403, PostFailure::TokenRejected],
            'rate limited' => [429, PostFailure::RateLimited],
            'server error' => [500, PostFailure::Unavailable],
            'bad gateway' => [502, PostFailure::Unavailable],
            'no connection' => ['connection', PostFailure::Unavailable],
            'invalid' => [422, PostFailure::Data],
            'missing' => [404, PostFailure::Data],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failed_post_is_classified_and_leaves_the_template_where_it_was(int|string $outcome, PostFailure $expected): void
    {
        $template = $this->template();
        $this->failNext('items', $outcome);

        try {
            $this->postOccurrence($template);
            $this->fail('The failure should have stopped the run.');
        } catch (PostFailed $failure) {
            $this->assertSame($expected, $failure->reason);
        }

        $this->assertSame('2026-10-05', $template->fresh()->next_run_date->toDateString());
        $this->assertFalse($this->runFor($template)->isComplete());
    }

    public function test_a_validation_failure_says_what_the_api_rejected(): void
    {
        $template = $this->template();
        $this->failNext('items', 422);

        try {
            $this->postOccurrence($template);
            $this->fail('The 422 should have stopped the run.');
        } catch (PostFailed $failure) {
            $this->assertStringContainsString('total: The total must be a number.', $failure->getMessage());
        }
    }

    public function test_a_failure_never_carries_the_token(): void
    {
        $template = $this->template();
        $this->failNext('items', 'connection');

        try {
            (new PostRecurringRun)($template, new ApiService('secret-bearer-token', 'rt-1', 'item-subtype'));
            $this->fail('The lost connection should have stopped the run.');
        } catch (PostFailed $failure) {
            $this->assertNull($failure->getPrevious());
            $this->assertStringNotContainsString('secret-bearer-token', $failure->getMessage().$failure->getTraceAsString());
        }
    }
}
