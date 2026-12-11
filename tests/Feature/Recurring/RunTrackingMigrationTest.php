<?php

namespace Tests\Feature\Recurring;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Runs used to be written once, after everything had posted, with the items
 * created kept as JSON. The migration turns each into a completed run with a
 * row per item, and can turn it back.
 */
class RunTrackingMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_11_100000_add_run_tracking_to_recurring_expenses.php';

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    private function runBeforeTheMigration(): int
    {
        $this->migration()->down();

        $templateId = DB::table('recurring_expenses')->insertGetId([
            'name' => 'Rent',
            'currency_id' => 'gbp',
            'total' => '900.00',
            'day_of_month' => 1,
            'next_run_date' => '2026-12-01',
            'created_at' => '2026-10-01 06:00:00',
            'updated_at' => '2026-10-01 06:00:00',
        ]);

        return DB::table('recurring_expense_runs')->insertGetId([
            'recurring_expense_id' => $templateId,
            'run_date' => '2026-11-01',
            'created_item_ids' => json_encode(['r-1' => 'item-1', 'r-2' => 'item-2']),
            'created_at' => '2026-11-01 06:00:00',
            'updated_at' => '2026-11-01 06:00:00',
        ]);
    }

    public function test_an_existing_run_becomes_a_completed_run_with_an_item_per_allocation(): void
    {
        $runId = $this->runBeforeTheMigration();

        $this->migration()->up();

        $run = DB::table('recurring_expense_runs')->find($runId);
        $this->assertSame('2026-11-01 06:00:00', $run->completed_at);

        $items = DB::table('recurring_expense_run_items')->where('recurring_expense_run_id', $runId)->orderBy('resource_id')->get();
        $this->assertSame(['r-1', 'r-2'], $items->pluck('resource_id')->all());
        $this->assertSame(['item-1', 'item-2'], $items->pluck('api_item_id')->all());
        // They were categorised when they were posted, nothing is left to redo.
        $this->assertSame(['2026-11-01 06:00:00', '2026-11-01 06:00:00'], $items->pluck('categorised_at')->all());

        $this->assertFalse(Schema::hasColumn('recurring_expense_runs', 'created_item_ids'));
    }

    public function test_rolling_back_restores_the_item_ids_and_drops_the_new_columns(): void
    {
        $runId = $this->runBeforeTheMigration();
        $this->migration()->up();

        $this->migration()->down();

        $run = DB::table('recurring_expense_runs')->find($runId);
        $this->assertSame(['r-1' => 'item-1', 'r-2' => 'item-2'], json_decode($run->created_item_ids, true));
        $this->assertFalse(Schema::hasColumn('recurring_expense_runs', 'completed_at'));
        $this->assertFalse(Schema::hasColumn('recurring_expenses', 'last_error'));
        $this->assertFalse(Schema::hasTable('recurring_expense_run_items'));
    }

    public function test_the_unique_run_per_template_and_date_still_holds(): void
    {
        $runId = $this->runBeforeTheMigration();
        $this->migration()->up();

        $run = (array) DB::table('recurring_expense_runs')->find($runId);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('recurring_expense_runs')->insert(['recurring_expense_id' => $run['recurring_expense_id'], 'run_date' => $run['run_date']]);
    }
}
