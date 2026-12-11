<?php

declare(strict_types=1);

namespace App\Actions\Expense;

use App\Service\Api\ApiService;

/**
 * Assigns a category, and optionally a subcategory, to an item that has
 * just been created. Reports what happened rather than deciding what a
 * failure means: a manual expense logs it and carries on (the expense itself
 * exists), a recurring one fails the run so the retry can finish the job.
 */
class AssignItemCategory
{
    public function __construct(private readonly ApiService $api) {}

    /**
     * @param  ?string  $itemCategoryId  the API's id for a category assignment an earlier attempt already made, in which case that step is skipped
     */
    public function __invoke(string $resourceId, string $itemId, string $categoryId, ?string $subcategoryId, ?string $itemCategoryId = null): CategoryAssignment
    {
        if ($itemCategoryId === null) {
            $assigned = $this->api->assignItemCategory($resourceId, $itemId, $categoryId);

            if (! in_array($assigned['status'], [200, 201], true)) {
                return new CategoryAssignment(
                    itemCategoryId: null,
                    failedStatus: $assigned['status'],
                    message: "Failed to assign category {$categoryId} to item {$itemId}: status {$assigned['status']}",
                );
            }

            // Only a subcategory needs the id, it's the join row the subcategory hangs off.
            $itemCategoryId = isset($assigned['content']['id']) ? (string) $assigned['content']['id'] : null;
        }

        if ($subcategoryId !== null) {
            if ($itemCategoryId === null) {
                return new CategoryAssignment(
                    itemCategoryId: null,
                    failedStatus: 0,
                    message: "Failed to assign subcategory {$subcategoryId} to item {$itemId}: the category assignment returned no id",
                );
            }

            $assignedSub = $this->api->assignItemSubcategory($resourceId, $itemId, $itemCategoryId, $subcategoryId);

            if (! in_array($assignedSub['status'], [200, 201], true)) {
                return new CategoryAssignment(
                    itemCategoryId: $itemCategoryId,
                    failedStatus: $assignedSub['status'],
                    message: "Failed to assign subcategory {$subcategoryId} to item {$itemId}: status {$assignedSub['status']}",
                );
            }
        }

        return new CategoryAssignment($itemCategoryId);
    }
}
