<?php

declare(strict_types=1);

namespace App\Actions\Recurring;

use App\Actions\Expense\AssignItemCategory;
use App\Actions\Expense\ExpenseItemPayload;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseRun;
use App\Service\Api\ApiService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;

/**
 * Posts the one occurrence a template's next_run_date points at, exactly
 * once however many times it is called.
 *
 * Posting a split isn't atomic (one POST per allocation, then the category),
 * so a retry after a failure part way must never repeat what already went
 * through. Everything is therefore claimed or saved *before* it can be
 * repeated:
 *
 *  1. the run row (template + date, unique) is claimed before any POST;
 *  2. each allocation's item id is saved the moment its POST returns;
 *  3. the category assignment is saved the moment it goes through;
 *  4. only when every allocation has its item (and category, where one
 *     applies) is the run completed and next_run_date advanced.
 *
 * A failure throws PostFailed with all of that kept, so calling this again
 * carries on from where it stopped.
 */
class PostRecurringRun
{
    /**
     * @throws PostFailed
     */
    public function __invoke(RecurringExpense $template, ApiService $api): void
    {
        $template->loadMissing(['allocations', 'resourceType']);

        $run = $this->claim($template);

        if (! $run->isComplete()) {
            $this->post($template, $run, $api);
        }

        // One transaction, so a template is never left with a finished run
        // that still looks due (or the reverse).
        DB::transaction(function () use ($template, $run) {
            if (! $run->isComplete()) {
                $run->update(['completed_at' => now()]);
            }

            // Whatever went wrong last time has now been put right.
            $template->forceFill(['last_error' => null, 'last_failed_at' => null]);
            $template->advanceNextRunDate();
        });
    }

    private function claim(RecurringExpense $template): RecurringExpenseRun
    {
        $key = ['recurring_expense_id' => $template->id, 'run_date' => $template->next_run_date];

        try {
            return RecurringExpenseRun::query()->firstOrCreate($key);
        } catch (UniqueConstraintViolationException) {
            // Another worker claimed it between the lookup and the insert.
            return RecurringExpenseRun::query()->where($key)->firstOrFail();
        }
    }

    /**
     * @throws PostFailed
     */
    private function post(RecurringExpense $template, RecurringExpenseRun $run, ApiService $api): void
    {
        // A resource type with categories turned off posts uncategorised
        // expenses; the template keeps its stored categorisation, so turning
        // categories back on resumes using it.
        $categorise = $template->category_id !== null && $template->resourceType->categoriesEnabled();

        $expense = [
            'name' => $template->name,
            'description' => $template->description,
            'effective_date' => $run->run_date->toDateString(),
            'currency_id' => $template->currency_id,
            'total' => (string) $template->total,
        ];

        $assignItemCategory = new AssignItemCategory($api);

        foreach ($template->allocations as $allocation) {
            $item = $run->items()->firstOrCreate(['resource_id' => $allocation->resource_id]);

            if ($item->api_item_id === null) {
                $response = $this->send(fn () => $api->createItem(
                    $allocation->resource_id,
                    ExpenseItemPayload::make($expense, ['resource_id' => $allocation->resource_id, 'percentage' => $allocation->percentage]),
                ));

                if (! in_array($response['status'], [200, 201], true)) {
                    throw PostFailed::fromResponse('Adding the expense to a resource in the split', $response['status'], $response['fields']);
                }

                $item->update(['api_item_id' => (string) $response['content']['id']]);
            }

            if ($categorise && $item->categorised_at === null) {
                // Unlike a manual expense, nobody is watching this one, so a
                // category that didn't go on fails the run (the retry then
                // redoes just the category).
                $assignment = $this->send(fn () => $assignItemCategory(
                    $allocation->resource_id,
                    $item->api_item_id,
                    $template->category_id,
                    $template->subcategory_id,
                    $item->api_item_category_id,
                ));

                if ($assignment->itemCategoryId !== null && $item->api_item_category_id === null) {
                    $item->update(['api_item_category_id' => $assignment->itemCategoryId]);
                }

                if (! $assignment->ok()) {
                    throw PostFailed::fromResponse('Assigning the category to the expense', $assignment->failedStatus);
                }

                $item->update(['categorised_at' => now()]);
            }
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $request
     * @return T
     *
     * @throws PostFailed
     */
    private function send(Closure $request): mixed
    {
        try {
            return $request();
        } catch (ConnectionException) {
            // Deliberately not chained: nothing from the failed request, which
            // carried the user's token, goes any further.
            throw PostFailed::unreachable();
        }
    }
}
