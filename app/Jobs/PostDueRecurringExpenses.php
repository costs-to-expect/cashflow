<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\RecurringExpense;
use App\Models\ResourceType;
use App\Service\Api\ApiService;
use App\Service\Api\Http;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Bus;

/**
 * Queued for a signed-in user: finds the recurring templates that have
 * something due and that this user's token can write to, and queues a
 * PostRecurringExpense for each in one batch.
 *
 * A batch so that a token the API turns down can cancel the rest, and with
 * failures allowed so one template that can't post doesn't hold up the others.
 *
 * Carries the user's bearer token like the jobs it dispatches do, see
 * PostRecurringExpense.
 */
class PostDueRecurringExpenses implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Two tabs, or two triggers close together, queue this once. */
    public int $uniqueFor = 300;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly string $userId,
        private readonly string $bearer,
    ) {}

    public function uniqueId(): string
    {
        return $this->userId;
    }

    public function handle(): void
    {
        if (! $this->job instanceof SyncJob) {
            Http::reset();
        }

        $templateIds = $this->dueTemplateIds();

        if ($templateIds === []) {
            return;
        }

        Bus::batch(array_map(
            fn (int $id) => new PostRecurringExpense($id, $this->bearer),
            $templateIds,
        ))->name('recurring-expenses')->allowFailures()->dispatch();
    }

    /**
     * Only expense resource types the signed-in user is permitted to, per the
     * API, because that is all their token can write to.
     *
     * @return list<int>
     */
    private function dueTemplateIds(): array
    {
        try {
            $permitted = (new ApiService($this->bearer))->permittedResourceTypes();
        } catch (ConnectionException) {
            // The next trigger tries again.
            return [];
        }

        if ($permitted['status'] !== 200) {
            return [];
        }

        $permittedIds = array_column((array) $permitted['content'], 'id');

        return RecurringExpense::query()
            ->due()
            ->whereHas('resourceType', fn (Builder $query) => $query
                ->where('item_type', ResourceType::EXPENSE_ITEM_TYPE)
                ->whereIn('api_resource_type_id', $permittedIds))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
