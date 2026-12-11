<?php

namespace Tests\Unit;

use App\Actions\Recurring\NextRunDate;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NextRunDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 09:30:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function fromDates(): array
    {
        return [
            'on the day itself' => [5, '2026-09-05', '2026-09-05'],
            'the day after it, so next month' => [5, '2026-09-06', '2026-10-05'],
            'earlier in the same month' => [20, '2026-09-05', '2026-09-20'],
            'rolling into the next year' => [5, '2026-12-20', '2027-01-05'],
            'the 31st in a 30 day month' => [31, '2026-04-01', '2026-04-30'],
            'the 31st in february' => [31, '2026-02-01', '2026-02-28'],
            'the 31st in february of a leap year' => [31, '2028-02-01', '2028-02-29'],
            'after a clamped month is back on the 31st' => [31, '2026-03-01', '2026-03-31'],
            'the 30th the day after it was clamped' => [30, '2026-03-01', '2026-03-30'],
            'late in a month for an early day' => [1, '2026-01-31', '2026-02-01'],
        ];
    }

    #[DataProvider('fromDates')]
    public function test_it_is_the_first_occurrence_on_or_after_the_date_given(int $day, string $from, string $expected): void
    {
        $this->assertSame($expected, (new NextRunDate)($day, Carbon::parse($from))->toDateString());
    }

    public function test_a_date_in_the_past_is_not_moved_to_today(): void
    {
        // Backfilling a new template depends on this: counting from the start date, not today.
        $this->assertSame('2026-09-05', (new NextRunDate)(5, Carbon::parse('2026-09-05'))->toDateString());
    }

    public function test_the_time_of_day_is_ignored(): void
    {
        $this->assertSame('2026-09-05', (new NextRunDate)(5, Carbon::parse('2026-09-05 18:45:00'))->toDateString());
        $this->assertSame('00:00:00', (new NextRunDate)(5, Carbon::parse('2026-09-05 18:45:00'))->toTimeString());
    }

    public function test_it_does_not_change_the_date_it_is_given(): void
    {
        $from = Carbon::parse('2026-09-06');

        (new NextRunDate)(5, $from);

        $this->assertSame('2026-09-06', $from->toDateString());
    }

    public function test_upcoming_counts_from_today_when_the_start_date_is_in_the_past(): void
    {
        // Today is 11 Dec: the 5th of Dec has gone, so the next is Jan.
        $this->assertSame('2027-01-05', (new NextRunDate)->upcoming(5, Carbon::parse('2026-01-05'))->toDateString());
        $this->assertSame('2026-12-20', (new NextRunDate)->upcoming(20, Carbon::parse('2026-01-05'))->toDateString());
    }

    public function test_upcoming_counts_from_the_start_date_when_it_is_still_to_come(): void
    {
        $this->assertSame('2027-03-05', (new NextRunDate)->upcoming(5, Carbon::parse('2027-03-01'))->toDateString());
        $this->assertSame('2027-04-05', (new NextRunDate)->upcoming(5, Carbon::parse('2027-03-06'))->toDateString());
    }

    public function test_upcoming_includes_today_when_it_is_the_day(): void
    {
        $this->assertSame('2026-12-11', (new NextRunDate)->upcoming(11, Carbon::parse('2026-01-01'))->toDateString());
    }

    // ---- edited(): where a template goes after its day or start date changes

    public function test_edited_keeps_a_date_that_is_already_due(): void
    {
        $this->assertSame('2026-10-05', (new NextRunDate)->edited(10, Carbon::parse('2026-01-05'), Carbon::parse('2026-10-05'))->toDateString());
    }

    public function test_edited_keeps_a_date_that_is_today(): void
    {
        $this->assertSame('2026-12-11', (new NextRunDate)->edited(20, Carbon::parse('2026-01-05'), Carbon::parse('2026-12-11'))->toDateString());
    }

    public function test_edited_ignores_the_time_of_day_of_the_date_it_keeps(): void
    {
        $kept = (new NextRunDate)->edited(10, Carbon::parse('2026-01-05'), Carbon::parse('2026-10-05 17:30:00'));

        $this->assertSame('2026-10-05 00:00:00', $kept->toDateTimeString());
    }

    public function test_edited_counts_from_today_when_nothing_is_due(): void
    {
        $this->assertSame('2026-12-20', (new NextRunDate)->edited(20, Carbon::parse('2026-01-05'), Carbon::parse('2027-01-05'))->toDateString());
        $this->assertSame('2027-01-05', (new NextRunDate)->edited(5, Carbon::parse('2026-01-05'), Carbon::parse('2027-01-05'))->toDateString());
    }

    public function test_edited_moves_a_due_date_forward_to_a_start_date_after_it(): void
    {
        // Oct 5 is owed, but the template now starts on the 20th of Nov: the first 5th from then is Dec 5.
        $this->assertSame('2026-12-05', (new NextRunDate)->edited(5, Carbon::parse('2026-11-20'), Carbon::parse('2026-10-05'))->toDateString());
    }

    public function test_edited_with_a_start_date_still_to_come_waits_for_it(): void
    {
        $this->assertSame('2027-01-20', (new NextRunDate)->edited(20, Carbon::parse('2026-12-25'), Carbon::parse('2026-10-05'))->toDateString());
    }

    public function test_edited_does_not_change_the_dates_it_is_given(): void
    {
        $startsOn = Carbon::parse('2026-11-20 08:00:00');
        $current = Carbon::parse('2026-10-05 17:30:00');

        (new NextRunDate)->edited(5, $startsOn, $current);

        $this->assertSame('2026-11-20 08:00:00', $startsOn->toDateTimeString());
        $this->assertSame('2026-10-05 17:30:00', $current->toDateTimeString());
    }
}
