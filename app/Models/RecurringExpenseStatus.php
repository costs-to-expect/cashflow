<?php

declare(strict_types=1);

namespace App\Models;

/**
 * What the Recurring page says about an active template, see
 * RecurringExpense::status().
 */
enum RecurringExpenseStatus
{
    /** Every occurrence up to its end date has been scheduled, nothing is left to post. */
    case Ended;

    /** The last attempt to post it failed, and it stays that way until an attempt succeeds. */
    case Failed;

    /** An occurrence has fallen due and is waiting for the background job to post it. */
    case Due;

    /** Nothing owed, the next occurrence is in the future. */
    case Scheduled;
}
