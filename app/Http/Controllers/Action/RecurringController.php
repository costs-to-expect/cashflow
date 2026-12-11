<?php

declare(strict_types=1);

namespace App\Http\Controllers\Action;

use App\Actions\Recurring\CreateRecurringExpense;
use App\Actions\Recurring\DisableRecurringExpense;
use App\Actions\Recurring\QueueDueRecurringExpenses;
use App\Actions\Recurring\RestoreRecurringExpense;
use App\Actions\Recurring\UpdateRecurringExpense;
use App\Http\Controllers\Controller;
use App\Models\RecurringExpense;
use App\Models\ResourceType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class RecurringController extends Controller
{
    public function __construct(private readonly QueueDueRecurringExpenses $queueDueRecurringExpenses) {}

    public function store(Request $request, ResourceType $resourceType, CreateRecurringExpense $createRecurringExpense): RedirectResponse
    {
        $validated = $this->validated($request, $resourceType, creating: true);

        $result = $createRecurringExpense(
            $resourceType,
            [
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'currency_id' => $validated['currency_id'],
                'total' => $validated['total'],
                'category_id' => $validated['category_id'] ?? null,
                'subcategory_id' => $validated['subcategory_id'] ?? null,
                'day_of_month' => $validated['day_of_month'],
                'starts_on' => $validated['starts_on'],
                'ends_on' => $validated['ends_on'] ?? null,
            ],
            $validated['allocations'],
        );

        $message = "{$validated['name']} will now repeat monthly.";

        if ($result->ok) {
            $message .= $this->postDueNow($request, $result->data['recurring_expense']);
        }

        return $this->redirectForApiResult($result, 'recurring.index', ['resourceType' => $resourceType], $message);
    }

    public function update(Request $request, ResourceType $resourceType, RecurringExpense $recurringExpense, UpdateRecurringExpense $updateRecurringExpense): RedirectResponse
    {
        abort_unless($recurringExpense->resource_type_id === $resourceType->id, 404);

        $validated = $this->validated($request, $resourceType);

        // With categories turned off the category keys aren't in $validated,
        // and are deliberately not defaulted here: UpdateRecurringExpense
        // reads their absence as "keep the template's stored categorisation".
        $result = $updateRecurringExpense(
            $recurringExpense,
            [
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'currency_id' => $validated['currency_id'],
                'total' => $validated['total'],
                ...Arr::only($validated, ['category_id', 'subcategory_id']),
                'day_of_month' => $validated['day_of_month'],
                'starts_on' => $validated['starts_on'],
                'ends_on' => $validated['ends_on'] ?? null,
            ],
            $validated['allocations'],
        );

        $message = "{$validated['name']} has been updated.";

        // An edit can leave something due (a template that was stuck on a
        // failure and has just been fixed, or a day that is today), and it
        // shouldn't wait for tomorrow's check to try again.
        if ($result->ok) {
            $message .= $this->postDueNow($request, $recurringExpense);
        }

        return $this->redirectForApiResult($result, 'recurring.index', ['resourceType' => $resourceType], $message);
    }

    public function disable(ResourceType $resourceType, RecurringExpense $recurringExpense, DisableRecurringExpense $disableRecurringExpense): RedirectResponse
    {
        abort_unless($recurringExpense->resource_type_id === $resourceType->id, 404);

        $disableRecurringExpense($recurringExpense);

        return redirect()->route('recurring.index', $resourceType)->with('status', "{$recurringExpense->name} has been disabled, you can restore it from the disabled list.");
    }

    /**
     * A disabled template is a soft-deleted one, which the route is told to
     * look for (->withTrashed()): an enabled one has nothing to restore.
     */
    public function restore(Request $request, ResourceType $resourceType, RecurringExpense $recurringExpense, RestoreRecurringExpense $restoreRecurringExpense): RedirectResponse
    {
        abort_unless($recurringExpense->resource_type_id === $resourceType->id && $recurringExpense->trashed(), 404);

        $restoreRecurringExpense($recurringExpense);

        $message = "{$recurringExpense->name} has been restored, it picks up from its next date.".$this->postDueNow($request, $recurringExpense);

        return redirect()->route('recurring.index', $resourceType)->with('status', $message);
    }

    /**
     * When a template is created, restored or edited with something already
     * due (a start date in the past, today being its day, or a failure that
     * has just been fixed) there's no reason to wait for the next sign-in:
     * queue it now, with this request's own token. Returns what to add to the
     * flash message about it.
     */
    private function postDueNow(Request $request, RecurringExpense $recurringExpense): string
    {
        if (! $recurringExpense->isDue()) {
            return '';
        }

        ($this->queueDueRecurringExpenses)((string) Auth::guard('web')->id(), (string) $request->cookie(config('app.api.cookie_bearer')));

        $due = $recurringExpense->dueCount();

        return " {$due} ".Str::plural('month', $due).' already due will be added shortly.';
    }

    private function validated(Request $request, ResourceType $resourceType, bool $creating = false): array
    {
        // A new template posts everything from its start date, so a typo
        // (2016 for 2026) must not be able to post a decade of expenses. An
        // existing one keeps whatever start date it already has.
        $earliest = Carbon::today()->subMonths(RecurringExpense::BACKFILL_MONTHS)->toDateString();

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'currency_id' => ['required', 'string'],
            'total' => ['required', 'regex:/^\d+(\.\d{1,2})?$/'],
            ...$this->categoryRules($resourceType),
            'day_of_month' => ['required', 'integer', 'min:1', 'max:31'],
            'starts_on' => ['required', 'date', ...($creating ? ["after_or_equal:{$earliest}"] : [])],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.resource_id' => ['required', 'string'],
            'allocations.*.percentage' => ['required', 'integer', 'min:1', 'max:100'],
        ], [
            'starts_on.after_or_equal' => 'The start date can be at most '.RecurringExpense::BACKFILL_MONTHS.' months ago.',
        ]);
    }
}
