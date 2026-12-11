<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class RecurringExpense extends Model
{
    use HasFactory;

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
        'active',
    ];

    protected $casts = [
        'next_run_date' => 'date',
        'starts_on' => 'date',
        'ends_on' => 'date',
        'last_failed_at' => 'datetime',
        'active' => 'boolean',
        'day_of_month' => 'integer',
    ];

    /**
     * Templates with an occurrence waiting to post: active, next_run_date
     * reached, and not past ends_on - an ended template's next_run_date
     * stays put beyond its end date, so without that last condition it
     * would look due forever.
     *
     * @param  Builder<RecurringExpense>  $query
     */
    public function scopeDue(Builder $query, ?CarbonInterface $today = null): void
    {
        $today ??= Carbon::today();

        $query->where('active', true)
            ->where('next_run_date', '<=', $today)
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereColumn('next_run_date', '<=', 'ends_on'));
    }

    /**
     * Whether the occurrence next_run_date points at is waiting to post.
     */
    public function isDue(?CarbonInterface $today = null): bool
    {
        $today ??= Carbon::today();

        return $this->active
            && $this->next_run_date->lte($today)
            && ! $this->hasEnded();
    }

    /**
     * Whether every occurrence up to ends_on has been scheduled, so there is
     * nothing left to post.
     */
    public function hasEnded(): bool
    {
        return $this->ends_on !== null && $this->next_run_date->gt($this->ends_on);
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
     * Advance next_run_date by one month, clamped to the last day of the
     * target month when day_of_month doesn't exist there (e.g. 31st in Feb).
     */
    public function advanceNextRunDate(): void
    {
        $next = $this->next_run_date->copy()->addMonthNoOverflow()->startOfMonth();
        $daysInMonth = $next->daysInMonth;

        $this->next_run_date = $next->day(min($this->day_of_month, $daysInMonth));
        $this->save();
    }
}
