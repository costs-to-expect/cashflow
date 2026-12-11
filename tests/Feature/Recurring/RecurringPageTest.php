<?php

namespace Tests\Feature\Recurring;

use App\Models\RecurringExpense;
use App\Models\RecurringExpenseRun;
use App\Models\RecurringExpenseStatus;
use App\Models\ResourceType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\FakesTheApi;
use Tests\TestCase;

/**
 * What the Recurring page tells you about each template: when it runs next,
 * that it's due, that it couldn't post and why, that it has ended, and when
 * it last posted. "Today" is 30 Sep 2026 (FakesTheApi).
 */
class RecurringPageTest extends TestCase
{
    use FakesTheApi;
    use RefreshDatabase;

    private const URL = '/resource-types/rt-1/recurring';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApiPages();

        // The first request of the day queues whatever is due. Under the sync queue that would post it
        // (or fail to) before the page is built, changing the state each test sets up. RecurringTriggersTest
        // covers the dispatch, these tests are about what the page says.
        Queue::fake();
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

    private function recordRun(RecurringExpense $template, string $runDate, bool $completed = true): void
    {
        RecurringExpenseRun::create([
            'recurring_expense_id' => $template->id,
            'run_date' => $runDate,
            'completed_at' => $completed ? Carbon::parse($runDate)->addHours(8) : null,
        ]);
    }

    // ---- The status, worked out on the model

    public function test_a_template_with_its_next_date_to_come_is_scheduled(): void
    {
        $this->assertSame(RecurringExpenseStatus::Scheduled, $this->template()->status());
    }

    public function test_a_template_whose_date_has_arrived_is_due_including_today(): void
    {
        $this->assertSame(RecurringExpenseStatus::Due, $this->template(['next_run_date' => '2026-09-30'])->status());
        $this->assertSame(RecurringExpenseStatus::Due, $this->template(['next_run_date' => '2026-08-05'])->status());
    }

    public function test_a_template_that_could_not_post_is_failed_even_though_it_is_also_due(): void
    {
        $template = $this->template(['next_run_date' => '2026-09-05', 'last_error' => 'Rejected.', 'last_failed_at' => now()]);

        $this->assertTrue($template->isDue());
        $this->assertSame(RecurringExpenseStatus::Failed, $template->status());
    }

    public function test_a_template_past_its_end_date_is_ended_whatever_happened_before(): void
    {
        $template = $this->template(['ends_on' => '2026-08-31', 'next_run_date' => '2026-09-05', 'last_error' => 'Rejected.']);

        $this->assertSame(RecurringExpenseStatus::Ended, $template->status());
    }

    // ---- The page

    public function test_a_scheduled_template_shows_its_next_run(): void
    {
        $this->template();

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('Next run')
            ->assertSee('Mon 5 Oct 2026')
            ->assertDontSee('Due, posting shortly')
            ->assertDontSee("Couldn't post", false);
    }

    public function test_a_due_template_says_it_is_posting_shortly(): void
    {
        $this->template(['next_run_date' => '2026-09-05']);

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('Due, posting shortly')
            ->assertDontSee('Next run');
    }

    public function test_a_template_that_could_not_post_says_why_and_that_it_will_try_again(): void
    {
        $this->template([
            'next_run_date' => '2026-09-05',
            'last_error' => 'Adding the expense to a resource in the split was rejected: total: The total must be a number.',
            'last_failed_at' => now(),
        ]);

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee("Couldn't post: Adding the expense to a resource in the split was rejected: total: The total must be a number.", false)
            ->assertSee('Waiting to post 5 Sep 2026')
            ->assertSee("It will try again next time you're signed in", false)
            ->assertDontSee('Due, posting shortly');
    }

    public function test_the_failure_text_is_escaped(): void
    {
        $this->template(['last_error' => '<script>alert("x")</script>', 'last_failed_at' => now()]);

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertDontSee('<script>alert("x")</script>', false)
            ->assertSee('&lt;script&gt;', false);
    }

    public function test_an_ended_template_says_so_and_is_not_reported_as_due_or_failed(): void
    {
        $this->template(['ends_on' => '2026-08-31', 'next_run_date' => '2026-09-05', 'last_error' => 'Rejected.']);

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('Ended 31 Aug 2026')
            ->assertDontSee('Due, posting shortly')
            ->assertDontSee("Couldn't post", false)
            ->assertDontSee('Next run');
    }

    // ---- When it last posted

    public function test_it_shows_the_date_of_the_latest_completed_run(): void
    {
        $template = $this->template();
        $this->recordRun($template, '2026-07-05');
        $this->recordRun($template, '2026-09-05');
        $this->recordRun($template, '2026-08-05');

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('Last posted '.Carbon::parse('2026-09-05')->format('D j M Y'))
            ->assertDontSee('Not posted yet');
    }

    public function test_a_run_that_has_not_finished_does_not_count_as_posted(): void
    {
        $template = $this->template(['next_run_date' => '2026-09-05']);
        $this->recordRun($template, '2026-08-05');
        // Claimed and part way through when it failed.
        $this->recordRun($template, '2026-09-05', completed: false);

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('Last posted '.Carbon::parse('2026-08-05')->format('D j M Y'))
            ->assertDontSee(Carbon::parse('2026-09-05')->format('D j M Y').'</p>', false);
    }

    public function test_a_template_that_has_never_posted_says_so(): void
    {
        $template = $this->template(['name' => 'New one']);
        $this->recordRun($template, '2026-09-05', completed: false);

        $this->signedIn()->get(self::URL)->assertOk()->assertSee('Not posted yet')->assertDontSee('Last posted');
    }

    public function test_each_template_shows_its_own_last_posted_date_not_another_ones(): void
    {
        $swimming = $this->template(['name' => 'Swimming']);
        $piano = $this->template(['name' => 'Piano']);
        $this->recordRun($swimming, '2026-09-05');
        $this->recordRun($piano, '2026-06-05');

        $html = $this->signedIn()->get(self::URL)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/Piano.*?Last posted\s+'.preg_quote(Carbon::parse('2026-06-05')->format('D j M Y'), '/').'.*?Swimming.*?Last posted\s+'.preg_quote(Carbon::parse('2026-09-05')->format('D j M Y'), '/').'/s', $html);
    }

    public function test_another_templates_history_in_another_resource_type_is_not_mixed_in(): void
    {
        $other = ResourceType::create([
            'user_id' => 'u-1', 'name' => 'Pets', 'description' => 'Pets', 'item_type' => 'allocated-expense',
            'api_resource_type_id' => 'rt-2', 'api_item_type_id' => 'item-type', 'item_subtype_id' => 'item-subtype',
        ]);
        $theirs = $this->template(['name' => 'Vet insurance'], $other);
        $this->recordRun($theirs, '2026-09-05');
        $this->template(['name' => 'Swimming']);

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('Swimming')
            ->assertDontSee('Vet insurance')
            ->assertSee('Not posted yet');
    }

    public function test_loading_the_last_posted_dates_does_not_add_a_query_per_template(): void
    {
        $this->recordRun($this->template(['name' => 'One']), '2026-09-05');
        $this->signedIn();

        // The first request of a session also does the daily check, so measure the second.
        $this->get(self::URL)->assertOk();
        DB::enableQueryLog();
        $this->get(self::URL)->assertOk();
        $withOne = count(DB::getQueryLog());

        foreach (['Two', 'Three', 'Four', 'Five'] as $name) {
            $this->recordRun($this->template(['name' => $name]), '2026-09-05');
        }

        DB::flushQueryLog();
        $this->get(self::URL)->assertOk()->assertSee('Five');

        $this->assertSame($withOne, count(DB::getQueryLog()));
    }

    // ---- The copy

    public function test_the_page_says_they_are_added_automatically_when_you_sign_in(): void
    {
        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('added automatically every month when you sign in');
    }

    public function test_the_empty_state_explains_how_it_works(): void
    {
        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('No recurring expenses set up yet.')
            ->assertSee('posted automatically when you sign in')
            ->assertSee('any months you miss while you are away');
    }

    public function test_the_empty_state_is_not_shown_once_there_is_one(): void
    {
        $this->template();

        $this->signedIn()->get(self::URL)->assertOk()->assertDontSee('No recurring expenses set up yet.');
    }

    // ---- Disabled

    public function test_disabled_templates_are_listed_below_with_their_amount_and_a_restore_button(): void
    {
        $active = $this->template(['name' => 'Piano lessons']);
        $disabled = $this->template(['name' => 'Swimming lessons', 'total' => 40]);
        $disabled->delete();

        $html = $this->signedIn()->get(self::URL)->assertOk()->getContent();

        $this->assertStringContainsString('<details', $html);
        $this->assertStringContainsString('Disabled (1)', $html);
        $this->assertStringContainsString('GBP 40.00', $html);
        $this->assertStringContainsString('Disabled '.now()->format('j M Y'), $html);
        $this->assertStringContainsString(route('recurring.restore', [$this->resourceType, $disabled->id]), $html);
        // Below the active list, which only has the one still running.
        $this->assertGreaterThan(strpos($html, 'Piano lessons'), strpos($html, 'Disabled (1)'));
        $this->assertStringNotContainsString(route('recurring.disable', [$this->resourceType, $disabled->id]), $html);
        $this->assertStringContainsString(route('recurring.disable', [$this->resourceType, $active->id]), $html);
    }

    public function test_a_disabled_template_is_not_reported_as_due_or_scheduled(): void
    {
        $this->template(['next_run_date' => '2026-09-05'])->delete();

        $this->signedIn()->get(self::URL)->assertOk()
            ->assertSee('No recurring expenses set up yet.')
            ->assertDontSee('Due, posting shortly')
            ->assertDontSee('Next run');
    }

    public function test_the_disabled_list_only_has_this_resource_types_templates(): void
    {
        $other = ResourceType::create([
            'user_id' => 'u-1', 'name' => 'Pets', 'description' => 'Pets', 'item_type' => 'allocated-expense',
            'api_resource_type_id' => 'rt-2', 'api_item_type_id' => 'item-type', 'item_subtype_id' => 'item-subtype',
        ]);
        $this->template(['name' => 'Vet insurance'], $other)->delete();

        $this->signedIn()->get(self::URL)->assertOk()->assertDontSee('Disabled (')->assertDontSee('Vet insurance');
    }
}
