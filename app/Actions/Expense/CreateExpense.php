<?php

declare(strict_types=1);

namespace App\Actions\Expense;

use App\Actions\ApiActionResult;
use App\Service\Api\ApiService;

/**
 * Creates an allocated-expense item for every allocation given. A plain
 * (non-split) expense is just a single allocation at 100%. A split expense
 * is one row per resource - each gets its own item on the API sharing the
 * same name/description/date/total, differing only in its percentage share.
 *
 * We verified against a real (throwaway) resource type on the local dev API
 * that the API's own partial-transfer endpoint does *not* make a shared
 * expense show up in the receiving resource's own item list or summary, so
 * it isn't used here - one item per resource is the only way every
 * resource's lists/totals actually reflect its share.
 */
class CreateExpense
{
    private readonly AssignItemCategory $assignItemCategory;

    public function __construct(private readonly ApiService $api)
    {
        $this->assignItemCategory = new AssignItemCategory($api);
    }

    /**
     * @param  array{name: string, description: ?string, effective_date: string, currency_id: string, total: string, publish_after?: ?string, category_id?: ?string, subcategory_id?: ?string}  $expense
     * @param  array<int, array{resource_id: string, percentage: int}>  $allocations
     */
    public function __invoke(array $expense, array $allocations): ApiActionResult
    {
        $created = [];

        foreach ($allocations as $allocation) {
            $response = $this->api->createItem($allocation['resource_id'], ExpenseItemPayload::make($expense, $allocation));

            if ($response['status'] !== 200 && $response['status'] !== 201) {
                if ($response['status'] === 422) {
                    return ApiActionResult::validationFailed($response['fields']);
                }

                return ApiActionResult::failed(
                    "Failed to create the expense for resource {$allocation['resource_id']}, ".
                    'created '.count($created).' of '.count($allocations).' so far.'
                );
            }

            $itemId = $response['content']['id'];
            $created[$allocation['resource_id']] = $itemId;

            if (! empty($expense['category_id'])) {
                $this->assignCategory($allocation['resource_id'], $itemId, $expense['category_id'], $expense['subcategory_id'] ?? null);
            }
        }

        return ApiActionResult::success(['items' => $created]);
    }

    /**
     * Category/subcategory assignment is supplementary - if it fails the
     * expense item itself has already been created successfully, so we log
     * rather than failing the whole action.
     */
    private function assignCategory(string $resourceId, string $itemId, string $categoryId, ?string $subcategoryId): void
    {
        $assignment = ($this->assignItemCategory)($resourceId, $itemId, $categoryId, $subcategoryId);

        if (! $assignment->ok()) {
            report(new \RuntimeException($assignment->message));
        }
    }
}
