<?php

namespace Tests\Feature\Recurring;

use App\Jobs\PostRecurringExpense;
use App\Models\RecurringExpense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\PostsRecurringExpenses;
use Tests\TestCase;

/**
 * The calendar edges of posting: months without the day, leap years, an end
 * date that is itself an occurrence, and where "today" starts.
 */
class ScheduleEdgeCasesTest extends TestCase
{
    use PostsRecurringExpenses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRecurringPosting();
    }

    private function postDue(RecurringExpense $template): void
    {
        app()->call([(new PostRecurringExpense($template->id, 'token'))->withFakeQueueInteractions(), 'handle']);
    }

    // ---- Months without the day

    public function test_the_31st_goes_through_a_leap_february_and_is_back_on_the_31st_in_march(): void
    {
        $this->travelTo(Carbon::parse('2028-05-01 09:00:00'));
        $template = $this->template(['day_of_month' => 31, 'starts_on' => '2027-12-31', 'next_run_date' => '2027-12-31']);

        $this->postDue($template);

        // 2028 is a leap year: the 29th, not the 28th, and the 31st again straight after.
        $this->assertSame(['2027-12-31', '2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30'], $this->postedDates());
        $this->assertSame('2028-05-31', $template->fresh()->next_run_date->toDateString());
    }

    public function test_the_29th_is_the_28th_in_a_common_february_and_the_29th_in_a_leap_one(): void
    {
        $this->travelTo(Carbon::parse('2028-03-30 09:00:00'));
        $template = $this->template(['day_of_month' => 29, 'starts_on' => '2027-01-29', 'next_run_date' => '2027-01-29']);

        $this->postDue($template);

        $dates = $this->postedDates();
        $this->assertCount(15, $dates);
        $this->assertContains('2027-02-28', $dates);
        $this->assertContains('2028-02-29', $dates);
        // Neither February drags the months after it off the 29th.
        $this->assertContains('2027-03-29', $dates);
        $this->assertContains('2028-03-29', $dates);
        $this->assertNotContains('2027-02-29', $dates);
        $this->assertSame('2028-04-29', $template->fresh()->next_run_date->toDateString());
    }

    public function test_the_30th_in_february_is_the_last_day_of_february(): void
    {
        $this->travelTo(Carbon::parse('2028-03-15 09:00:00'));
        $template = $this->template(['day_of_month' => 30, 'starts_on' => '2028-01-30', 'next_run_date' => '2028-01-30']);

        $this->postDue($template);

        $this->assertSame(['2028-01-30', '2028-02-29'], $this->postedDates());
        $this->assertSame('2028-03-30', $template->fresh()->next_run_date->toDateString());
    }

    // ---- End dates

    public function test_an_end_date_that_is_itself_an_occurrence_still_posts_that_occurrence(): void
    {
        $template = $this->template(['ends_on' => '2026-11-05']);

        $this->postDue($template);

        $this->assertSame(['2026-10-05', '2026-11-05'], $this->postedDates());
        $this->assertTrue($template->fresh()->hasEnded());
        $this->assertFalse($template->fresh()->isDue());
        $this->assertSame('2026-12-05', $template->fresh()->next_run_date->toDateString());
    }

    public function test_an_end_date_the_day_before_an_occurrence_does_not_post_it(): void
    {
        $template = $this->template(['ends_on' => '2026-11-04']);

        $this->postDue($template);

        $this->assertSame(['2026-10-05'], $this->postedDates());
        $this->assertTrue($template->fresh()->hasEnded());
    }

    // ---- Today starts at midnight UTC

    public function test_the_app_works_in_utc(): void
    {
        // Every "today" in the recurring code is Carbon::today(), which is whatever the app's zone is.
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('UTC', date_default_timezone_get());
    }

    public function test_an_occurrence_is_not_due_until_midnight_utc_and_is_due_from_the_first_second(): void
    {
        $template = $this->template(['day_of_month' => 12, 'starts_on' => '2026-08-12', 'next_run_date' => '2026-12-12']);

        $this->travelTo(Carbon::parse('2026-12-11 23:59:59', 'UTC'));
        $this->assertFalse($template->fresh()->isDue());
        $this->assertFalse(RecurringExpense::due()->whereKey($template->id)->exists());
        $this->postDue($template);
        $this->assertSame([], $this->postedDates());

        $this->travelTo(Carbon::parse('2026-12-12 00:00:00', 'UTC'));
        $this->assertTrue($template->fresh()->isDue());
        $this->assertTrue(RecurringExpense::due()->whereKey($template->id)->exists());
        $this->postDue($template);
        $this->assertSame(['2026-12-12'], $this->postedDates());
    }

    public function test_the_number_of_months_owed_follows_the_utc_date(): void
    {
        $template = $this->template(['day_of_month' => 5, 'next_run_date' => '2026-12-05']);

        $this->travelTo(Carbon::parse('2026-12-05 00:00:01', 'UTC'));
        $this->assertSame(1, $template->fresh()->dueCount());

        $this->travelTo(Carbon::parse('2026-12-04 23:59:59', 'UTC'));
        $this->assertSame(0, $template->fresh()->dueCount());
    }
}
