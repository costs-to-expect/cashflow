<?php

namespace Tests\Unit;

use App\Actions\Expense\ExpenseItemPayload;
use PHPUnit\Framework\TestCase;

class ExpenseItemPayloadTest extends TestCase
{
    private function expense(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Phone insurance',
            'description' => null,
            'effective_date' => '2026-10-05',
            'currency_id' => 'gbp',
            'total' => '5.99',
        ];
    }

    public function test_the_total_is_formatted_the_way_the_api_requires(): void
    {
        $this->assertSame('20.00', ExpenseItemPayload::make($this->expense(['total' => '20']), ['resource_id' => 'r-1', 'percentage' => 100])['total']);
        $this->assertSame('5.99', ExpenseItemPayload::make($this->expense(), ['resource_id' => 'r-1', 'percentage' => 100])['total']);
    }

    public function test_a_full_share_leaves_the_percentage_out_because_the_api_defaults_it(): void
    {
        $this->assertArrayNotHasKey('percentage', ExpenseItemPayload::make($this->expense(), ['resource_id' => 'r-1', 'percentage' => 100]));
        $this->assertSame(40, ExpenseItemPayload::make($this->expense(), ['resource_id' => 'r-2', 'percentage' => 40])['percentage']);
    }

    public function test_publish_after_is_only_sent_when_there_is_one(): void
    {
        $allocation = ['resource_id' => 'r-1', 'percentage' => 100];

        $this->assertArrayNotHasKey('publish_after', ExpenseItemPayload::make($this->expense(), $allocation));
        $this->assertArrayNotHasKey('publish_after', ExpenseItemPayload::make($this->expense(['publish_after' => '']), $allocation));
        $this->assertSame('2026-11-01', ExpenseItemPayload::make($this->expense(['publish_after' => '2026-11-01']), $allocation)['publish_after']);
    }

    public function test_the_item_carries_what_the_expense_says(): void
    {
        $payload = ExpenseItemPayload::make($this->expense(), ['resource_id' => 'r-1', 'percentage' => 100]);

        $this->assertSame('Phone insurance', $payload['name']);
        $this->assertSame('2026-10-05', $payload['effective_date']);
        $this->assertSame('gbp', $payload['currency_id']);
    }
}
