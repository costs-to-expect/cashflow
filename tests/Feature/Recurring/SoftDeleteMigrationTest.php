<?php

namespace Tests\Feature\Recurring;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pause/Resume (the active flag) becomes disable/restore (soft delete). A
 * paused row becomes disabled, but one the old scheduler switched off
 * because it had gone past its end date has ended, it wasn't disabled.
 */
class SoftDeleteMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_11_110000_soft_delete_recurring_expenses.php';

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * The rows the old code could have left behind, as they were with the
     * active flag. Returns their ids by name.
     *
     * @return array<string, int>
     */
    private function rowsBeforeTheMigration(): array
    {
        $this->migration()->down();

        $insert = fn (string $name, bool $active, ?string $endsOn, string $nextRunDate) => DB::table('recurring_expenses')->insertGetId([
            'name' => $name,
            'currency_id' => 'gbp',
            'total' => '10.00',
            'day_of_month' => 5,
            'next_run_date' => $nextRunDate,
            'ends_on' => $endsOn,
            'active' => $active,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-08-20 12:00:00',
        ]);

        return [
            'running' => $insert('running', true, null, '2026-10-05'),
            'paused' => $insert('paused', false, null, '2026-10-05'),
            // Paused while it still had occurrences left before its end date.
            'paused with an end date to come' => $insert('paused with an end date to come', false, '2026-12-31', '2026-10-05'),
            // Switched off by the scheduler: its next date went past the end date.
            'ended' => $insert('ended', false, '2026-08-31', '2026-09-05'),
            // Still running, and past its end date, but not yet found by the scheduler.
            'ended but still active' => $insert('ended but still active', true, '2026-08-31', '2026-09-05'),
        ];
    }

    public function test_paused_rows_become_disabled_and_running_ones_stay_running(): void
    {
        $ids = $this->rowsBeforeTheMigration();

        $this->migration()->up();

        $deleted = DB::table('recurring_expenses')->pluck('deleted_at', 'name');
        $this->assertNull($deleted['running']);
        $this->assertNotNull($deleted['paused']);
        $this->assertNotNull($deleted['paused with an end date to come']);
        // When it was disabled isn't known, the last time it was touched is the best there is.
        $this->assertSame('2026-08-20 12:00:00', $deleted['paused']);
        $this->assertSame(5, DB::table('recurring_expenses')->count());
        $this->assertSame(array_values($ids), DB::table('recurring_expenses')->orderBy('id')->pluck('id')->all());
    }

    public function test_a_template_the_scheduler_switched_off_for_ending_stays_in_the_active_list(): void
    {
        $this->rowsBeforeTheMigration();

        $this->migration()->up();

        $deleted = DB::table('recurring_expenses')->pluck('deleted_at', 'name');
        $this->assertNull($deleted['ended']);
        $this->assertNull($deleted['ended but still active']);
    }

    public function test_the_active_flag_is_gone(): void
    {
        $this->rowsBeforeTheMigration();

        $this->migration()->up();

        $this->assertFalse(Schema::hasColumn('recurring_expenses', 'active'));
        $this->assertTrue(Schema::hasColumn('recurring_expenses', 'deleted_at'));
    }

    public function test_rolling_back_makes_disabled_and_ended_rows_inactive_again(): void
    {
        $this->rowsBeforeTheMigration();
        $this->migration()->up();

        $this->migration()->down();

        $active = DB::table('recurring_expenses')->pluck('active', 'name');
        $this->assertEquals(1, $active['running']);
        $this->assertEquals(0, $active['paused']);
        $this->assertEquals(0, $active['paused with an end date to come']);
        $this->assertEquals(0, $active['ended']);
        $this->assertEquals(0, $active['ended but still active']);
        $this->assertFalse(Schema::hasColumn('recurring_expenses', 'deleted_at'));
    }
}
