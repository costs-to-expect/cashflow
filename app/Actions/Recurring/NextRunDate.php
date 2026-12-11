<?php

declare(strict_types=1);

namespace App\Actions\Recurring;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Works out the occurrence a recurring expense should be scheduled for next.
 *
 * Which date to count from is the caller's decision, because it differs:
 * a new template counts from its start date, so a start date in the past
 * backfills every occurrence since; a restored one counts from today (see
 * upcoming()), so nothing it missed is posted; an edited one keeps whatever
 * is already owed (see edited()).
 */
class NextRunDate
{
    /**
     * The first occurrence of day_of_month on or after $from, clamped to the
     * last day of a shorter month (e.g. day 31 in February).
     */
    public function __invoke(int $dayOfMonth, CarbonInterface $from): Carbon
    {
        $reference = Carbon::instance($from)->startOfDay();

        $candidate = $reference->copy()->startOfMonth();
        $candidate = $candidate->day(min($dayOfMonth, $candidate->daysInMonth));

        if ($candidate->lt($reference)) {
            $nextMonth = $reference->copy()->addMonthNoOverflow()->startOfMonth();
            $candidate = $nextMonth->day(min($dayOfMonth, $nextMonth->daysInMonth));
        }

        return $candidate;
    }

    /**
     * Where a template goes next after its day of the month or start date was
     * edited.
     *
     * Months that are already due stay due: the next run date is left where it
     * was, so what is owed still posts (a half posted month finishes under the
     * same date, rather than starting again under a new one) and the months
     * after it follow the new day. The exception is a start date moved to
     * after it, which can't post anything from before the start. With nothing
     * due it counts from today, as upcoming() does, so editing never
     * back-posts.
     */
    public function edited(int $dayOfMonth, CarbonInterface $startsOn, CarbonInterface $current): Carbon
    {
        $current = Carbon::instance($current)->startOfDay();

        if ($current->gt(Carbon::today())) {
            return $this->upcoming($dayOfMonth, $startsOn);
        }

        $firstOnOrAfterStart = ($this)($dayOfMonth, $startsOn);

        return $current->gt($firstOnOrAfterStart) ? $current : $firstOnOrAfterStart;
    }

    /**
     * The first occurrence from today, or from the start date if that is
     * still to come. Never in the past, so nothing is back-posted.
     */
    public function upcoming(int $dayOfMonth, CarbonInterface $startsOn): Carbon
    {
        $today = Carbon::today();

        return ($this)($dayOfMonth, $startsOn->gt($today) ? $startsOn : $today);
    }
}
