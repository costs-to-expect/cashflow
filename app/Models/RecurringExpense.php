<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * "Disabled" is a soft delete: a disabled template is out of every default
 * query (so nothing posts for it, and it can't be edited) and can be
 * restored. Its allocations and run history are kept.
 */
class RecurringExpense extends Model
{
    use HasFactory;
    use SoftDeletes;

    /** How far back a new template's start date may be, each month back being an expense it posts. */
    public const BACKFILL_MONTHS = 24;

    protected $fillable = [
        'resource_type_id',
        'name',
        'description',
        'currency_id',
        'total',
        'category_id',
        'subcategory_id',
        'frequency',
        'day_of_month',
        'starts_on',
        'ends_on',
        'next_run_date',
        'last_error',
        'last_failed_at',
    ];

    protected $casts = [
        'next_run_date' => 'date',
        'starts_on' => 'date',
        'ends_on' => 'date',
        'last_failed_at' => 'datetime',
        'day_of_month' => 'integer',
        // Not a column: the date of the latest completed run, when the list loads it
        // (withMax), so the Recurring page can say when each one last posted.
        'last_posted_on' => 'date',
    ];

    /**
     * Templates with an occurrence waiting to post: not disabled (the default
     * soft-delete scope), next_run_date reached, and not past ends_on - an
     * ended template's next_run_date stays put beyond its end date, so
     * without that last condition it would look due forever.
     *
     * @param  Builder<RecurringExpense>  $query
     */
    public function scopeDue(Builder $query, ?CarbonInterface $today = null): void
    {
        $today ??= Carbon::today();

        $query->where('next_run_date', '<=', $today)
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereColumn('next_run_date', '<=', 'ends_on'));
    }

    /**
     * Whether the occurrence next_run_date points at is waiting to post.
     */
    public function isDue(?CarbonInterface $today = null): bool
    {
        $today ??= Carbon::today();

        return $this->next_run_date->lte($today) && ! $this->hasEnded();
    }

    /**
     * Whether every occurrence up to ends_on has been scheduled, so there is
     * nothing left to post.
     */
    public function hasEnded(): bool
    {
        return $this->ends_on !== null && $this->next_run_date->gt($this->ends_on);
    }

    /**
     * What to tell the user about it. Ended wins, there is nothing left to
     * post whatever happened before; then a failure, which is the more useful
     * thing to say about something that is also due.
     */
    public function status(?CarbonInterface $today = null): RecurringExpenseStatus
    {
        return match (true) {
            $this->hasEnded() => RecurringExpenseStatus::Ended,
            $this->last_error !== null => RecurringExpenseStatus::Failed,
            $this->isDue($today) => RecurringExpenseStatus::Due,
            default => RecurringExpenseStatus::Scheduled,
        };
    }

    public function resourceType(): BelongsTo
    {
        return $this->belongsTo(ResourceType::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(RecurringExpenseAllocation::class)->orderBy('sort_order');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(RecurringExpenseRun::class);
    }

    /**
     * How many occurrences are waiting to post: from next_run_date up to
     * today, or ends_on if that comes first.
     */
    public function dueCount(?CarbonInterface $today = null): int
    {
        $today ??= Carbon::today();
        $limit = $this->ends_on !== null && $this->ends_on->lt($today) ? $this->ends_on : $today;

        $count = 0;

        for ($date = $this->next_run_date; $date->lte($limit); $date = $this->occurrenceAfter($date)) {
            $count++;
        }

        return $count;
    }

    /**
     * Advance next_run_date by one month, clamped to the last day of the
     * target month when day_of_month doesn't exist there (e.g. 31st in Feb).
     */
    public function advanceNextRunDate(): void
    {
        $this->next_run_date = $this->occurrenceAfter($this->next_run_date);
        $this->save();
    }

    /**
     * The occurrence a month after the given one. Always worked out from
     * day_of_month, not the date it is given, so a 31st that was clamped to
     * 28 Feb is back on the 31st in March.
     */
    private function occurrenceAfter(CarbonInterface $date): Carbon
    {
        $next = Carbon::instance($date)->addMonthNoOverflow()->startOfMonth();

        return $next->day(min($this->day_of_month, $next->daysInMonth));
    }
}
