<?php

namespace Tests\Feature\Recurring;

use App\Models\RecurringExpense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\FakesTheApi;
use Tests\TestCase;

/**
 * Recurring expenses post allocated-expense items, so they only exist for
 * resource types that track expenses. These tests turn the fixture resource
 * type (rt-1) into a transaction one.
 */
class ExpenseOnlyTest extends TestCase
{
    use FakesTheApi;
    use RefreshDatabase;

    private const BASE = '/resource-types/rt-1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpApiPages();
    }

    private function makeTransactional(): void
    {
        $this->resourceType->update(['item_type' => 'allocated-transaction']);
    }

    private function template(): RecurringExpense
    {
        $template = RecurringExpense::create([
            'resource_type_id' => $this->resourceType->id,
            'name' => 'Swimming lessons',
            'currency_id' => 'gbp',
            'total' => 40,
            'category_id' => 'c-2',
            'subcategory_id' => 's-2',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'starts_on' => '2026-01-05',
            'next_run_date' => '2026-10-05',
        ]);

        $template->allocations()->create(['resource_id' => 'r-1', 'percentage' => 100, 'sort_order' => 0]);

        return $template;
    }

    public function test_only_allocated_expense_resource_types_track_expenses(): void
    {
        $this->assertTrue($this->resourceType->tracksExpenses());

        $this->makeTransactional();

        $this->assertFalse($this->resourceType->fresh()->tracksExpenses());
    }

    public function test_the_recurring_pages_work_for_an_expense_resource_type(): void
    {
        $this->signedIn()->get(self::BASE.'/recurring')->assertOk();
        $this->get(self::BASE.'/recurring/create')->assertOk();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function recurringRoutes(): array
    {
        return [
            'the list' => ['get', '/recurring'],
            'the create form' => ['get', '/recurring/create'],
            'creating one' => ['post', '/recurring'],
            'the edit form' => ['get', '/recurring/{id}/edit'],
            'updating one' => ['post', '/recurring/{id}/update'],
            'disabling one' => ['post', '/recurring/{id}/disable'],
            'restoring one' => ['post', '/recurring/{id}/restore'],
        ];
    }

    #[DataProvider('recurringRoutes')]
    public function test_every_recurring_route_is_a_404_for_a_transaction_resource_type(string $method, string $path): void
    {
        $template = $this->template();
        $template->delete();
        $this->makeTransactional();

        $this->signedIn()->$method(self::BASE.str_replace('{id}', (string) $template->id, $path))->assertNotFound();

        // Nothing was changed on the way.
        $this->assertSoftDeleted($template);
    }

    public function test_creating_one_for_a_transaction_resource_type_creates_nothing(): void
    {
        $this->makeTransactional();

        $this->signedIn()->post(self::BASE.'/recurring', [
            'name' => 'Rent', 'currency_id' => 'gbp', 'total' => '100', 'category_id' => 'c-1', 'subcategory_id' => 's-1',
            'day_of_month' => 1, 'starts_on' => '2026-09-30', 'allocations' => [['resource_id' => 'r-1', 'percentage' => 100]],
        ])->assertNotFound();

        $this->assertSame(0, RecurringExpense::count());
    }

    // ---- The links

    public function test_the_nav_dashboard_and_resource_page_link_to_recurring_for_an_expense_resource_type(): void
    {
        $link = route('recurring.index', $this->resourceType);

        $this->signedIn()->get(self::BASE.'/dashboard')->assertOk()->assertSee($link, false);
        $this->get(self::BASE.'/resources/r-1')->assertOk()->assertSee($link, false);
    }

    public function test_the_nav_dashboard_and_resource_page_do_not_link_to_recurring_for_a_transaction_resource_type(): void
    {
        $this->makeTransactional();
        $link = route('recurring.index', $this->resourceType);

        // The nav is in the layout, so it is on every page. Both the desktop and the mobile menu.
        $this->signedIn()->get(self::BASE.'/dashboard')->assertOk()->assertDontSee($link, false);
        $this->get(self::BASE.'/resources/r-1')->assertOk()->assertDontSee($link, false);
        $this->get(self::BASE.'/settings')->assertOk()->assertDontSee($link, false);
    }

    public function test_the_settings_page_still_has_its_own_links_for_a_transaction_resource_type(): void
    {
        $this->makeTransactional();

        $this->signedIn()->get(self::BASE.'/settings')->assertOk()->assertSee(route('settings.periods', $this->resourceType), false);
    }
}
