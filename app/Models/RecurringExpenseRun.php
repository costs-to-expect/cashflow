<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One occurrence of a recurring expense (its template and the date it fell
 * due on, unique together). The row is claimed before anything is posted, so
 * it exists part-way through; completed_at is set once every allocation has
 * its item, and its category where one is needed.
 */
class RecurringExpenseRun extends Model
{
    protected $fillable = [
        'recurring_expense_id',
        'run_date',
        'completed_at',
    ];

    protected $casts = [
        'run_date' => 'date',
        'completed_at' => 'datetime',
    ];

    public function recurringExpense(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RecurringExpenseRunItem::class);
    }

    public function isComplete(): bool
    {
        return $this->completed_at !== null;
    }
}
