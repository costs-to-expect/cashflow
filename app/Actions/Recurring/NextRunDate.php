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
 * backfills every occurrence since; an edited or restored one counts from
 * today (see upcoming()), so nothing already in the past is posted.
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
     * The first occurrence from today, or from the start date if that is
     * still to come. Never in the past, so nothing is back-posted.
     */
    public function upcoming(int $dayOfMonth, CarbonInterface $startsOn): Carbon
    {
        $today = Carbon::today();

        return ($this)($dayOfMonth, $startsOn->gt($today) ? $startsOn : $today);
    }
}
