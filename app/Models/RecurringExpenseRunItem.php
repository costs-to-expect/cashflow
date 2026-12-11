<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One allocation's share of a recurring run: the item posted to the API for
 * it, and how far its categorisation got. Both are saved the moment they
 * happen, which is what lets a retry carry on instead of starting again.
 */
class RecurringExpenseRunItem extends Model
{
    protected $fillable = [
        'recurring_expense_run_id',
        'resource_id',
        'api_item_id',
        'api_item_category_id',
        'categorised_at',
    ];

    protected $casts = [
        'categorised_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(RecurringExpenseRun::class, 'recurring_expense_run_id');
    }
}
