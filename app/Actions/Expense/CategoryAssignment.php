<?php

declare(strict_types=1);

namespace App\Actions\Expense;

/**
 * How far assigning a category (and subcategory) to an item got.
 *
 * Both are separate POSTs, so it can stop half way: itemCategoryId is the
 * API's id for the category assignment whenever that step went through, even
 * when the subcategory step after it didn't. Handing it back in on a retry
 * (see AssignItemCategory) is what stops the category being assigned twice.
 */
final class CategoryAssignment
{
    public function __construct(
        public readonly ?string $itemCategoryId,
        public readonly ?int $failedStatus = null,
        public readonly string $message = '',
    ) {}

    public function ok(): bool
    {
        return $this->failedStatus === null;
    }
}
