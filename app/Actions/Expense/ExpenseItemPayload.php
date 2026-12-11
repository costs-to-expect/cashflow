<?php

declare(strict_types=1);

namespace App\Actions\Expense;

/**
 * The body of the POST that creates one allocated-expense item, shared by
 * every path that posts expenses (a manual expense, a copy, a recurring
 * occurrence) so they can't drift apart.
 */
final class ExpenseItemPayload
{
    /**
     * @param  array{name: string, description: ?string, effective_date: string, currency_id: string, total: string, publish_after?: ?string}  $expense
     * @param  array{resource_id: string, percentage: int}  $allocation
     * @return array<string, mixed>
     */
    public static function make(array $expense, array $allocation): array
    {
        $payload = [
            'name' => $expense['name'],
            'description' => $expense['description'],
            'effective_date' => $expense['effective_date'],
            'currency_id' => $expense['currency_id'],
            // The API requires "0.00" formatting - a decimal column round-tripped
            // through SQLite (no fixed-point storage) can come back as "20".
            'total' => number_format((float) $expense['total'], 2, '.', ''),
        ];

        // The API defaults percentage to 100 when it's not sent.
        if ((int) $allocation['percentage'] !== 100) {
            $payload['percentage'] = $allocation['percentage'];
        }

        // Optional: left out, the expense counts straight away. Every item of a
        // split shares the one date.
        if (! empty($expense['publish_after'])) {
            $payload['publish_after'] = $expense['publish_after'];
        }

        return $payload;
    }
}
