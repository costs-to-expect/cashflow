<?php

declare(strict_types=1);

namespace App\Actions\Recurring;

use App\Actions\ApiActionResult;
use App\Models\RecurringExpense;

/**
 * Brings a disabled recurring expense back, scheduled for its next
 * occurrence from today. Nothing is back-posted for the time it was
 * disabled.
 */
class RestoreRecurringExpense
{
    public function __construct(private readonly NextRunDate $nextRunDate) {}

    public function __invoke(RecurringExpense $recurringExpense): ApiActionResult
    {
        // Whatever stopped it posting before is history now.
        $recurringExpense->forceFill([
            'next_run_date' => $this->nextRunDate->upcoming($recurringExpense->day_of_month, $recurringExpense->starts_on),
            'last_error' => null,
            'last_failed_at' => null,
        ]);

        // Saves what was changed above along with clearing deleted_at.
        $recurringExpense->restore();

        return ApiActionResult::success(['recurring_expense' => $recurringExpense]);
    }
}
