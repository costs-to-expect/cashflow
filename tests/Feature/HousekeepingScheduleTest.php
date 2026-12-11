<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The scheduler's only job: pruning what the queue leaves behind. Posting
 * doesn't depend on it, it is queued when someone signs in.
 */
class HousekeepingScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 12:00:00');
    }

    /**
     * What the app schedules, as the commands to run (without the "php artisan").
     *
     * @return array<int, array{command: string, expression: string, timezone: string}>
     */
    private function scheduled(): array
    {
        Artisan::call('schedule:list', ['--json' => true]);

        return collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))
            ->map(fn (array $event) => [
                'command' => trim(str_replace('php artisan', '', $event['command'])),
                'expression' => $event['expression'],
                'timezone' => $event['timezone'],
            ])->all();
    }

    private function scheduledCommand(string $name): string
    {
        $matches = array_values(array_filter($this->scheduled(), fn (array $event) => str_starts_with($event['command'], $name)));

        $this->assertCount(1, $matches, "{$name} should be scheduled once");

        return $matches[0]['command'];
    }

    public function test_the_queues_tables_are_pruned_once_a_day(): void
    {
        $events = collect($this->scheduled())->filter(fn (array $event) => str_starts_with($event['command'], 'queue:prune'));

        $this->assertEqualsCanonicalizing(
            [$this->scheduledCommand('queue:prune-batches'), $this->scheduledCommand('queue:prune-failed')],
            $events->pluck('command')->all(),
        );
        $this->assertSame(['0 0 * * *'], $events->pluck('expression')->unique()->values()->all());
        $this->assertSame(['UTC'], $events->pluck('timezone')->unique()->values()->all());
    }

    public function test_nothing_that_posts_is_scheduled(): void
    {
        $commands = collect($this->scheduled())->pluck('command');

        $this->assertSame([], $commands->filter(fn (string $command) => str_contains($command, 'recurring') || str_contains($command, 'expense:'))->all());
    }

    public function test_the_scheduled_prune_of_failed_jobs_keeps_a_week_and_drops_older(): void
    {
        $failed = fn (string $uuid, string $when) => DB::table('failed_jobs')->insert([
            'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'boom', 'failed_at' => $when,
        ]);
        $failed('older-than-a-week', Carbon::now()->subDays(8));
        $failed('within-a-week', Carbon::now()->subDays(6));

        Artisan::call($this->scheduledCommand('queue:prune-failed'));

        $this->assertSame(['within-a-week'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    public function test_the_scheduled_prune_of_batches_drops_old_finished_unfinished_and_cancelled_ones(): void
    {
        $batch = fn (string $id, ?int $created, ?int $finished = null, ?int $cancelled = null) => DB::table('job_batches')->insert([
            'id' => $id, 'name' => 'x', 'total_jobs' => 1, 'pending_jobs' => $finished === null ? 1 : 0, 'failed_jobs' => 0,
            'failed_job_ids' => '[]', 'options' => null, 'cancelled_at' => $cancelled, 'created_at' => $created, 'finished_at' => $finished,
        ]);
        $ago = fn (int $hours) => Carbon::now()->subHours($hours)->getTimestamp();

        $batch('finished-3-days-ago', $ago(80), finished: $ago(72));
        $batch('finished-1-day-ago', $ago(30), finished: $ago(24));
        $batch('unfinished-4-days-ago', $ago(96));
        $batch('unfinished-1-day-ago', $ago(24));
        $batch('cancelled-4-days-ago', $ago(96), cancelled: $ago(96));
        $batch('cancelled-1-day-ago', $ago(24), cancelled: $ago(24));

        Artisan::call($this->scheduledCommand('queue:prune-batches'));

        $this->assertEqualsCanonicalizing(
            ['finished-1-day-ago', 'unfinished-1-day-ago', 'cancelled-1-day-ago'],
            DB::table('job_batches')->pluck('id')->all(),
        );
    }
}
