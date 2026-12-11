<?php

declare(strict_types=1);

namespace App\Actions\Recurring;

use App\Actions\ApiActionResult;
use App\Models\RecurringExpense;

/**
 * Disabling is a soft delete: nothing posts for it any more (a job already
 * queued for it finds nothing to do), and it can be restored from the
 * Disabled list. Its allocations and the history of what it posted are kept.
 */
class DisableRecurringExpense
{
    public function __invoke(RecurringExpense $recurringExpense): ApiActionResult
    {
        $recurringExpense->delete();

        return ApiActionResult::success();
    }
}
