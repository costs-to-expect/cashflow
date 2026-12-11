<?php

namespace Tests\Feature\Concerns;

use App\Models\RecurringExpense;
use App\Models\ResourceType;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

/**
 * Scaffolding for the tests of posting recurring expenses: a resource type
 * (rt-1, with categories on), templates to post, and a fake of the endpoints
 * posting uses - the permitted resource types, creating an item, and
 * assigning its category and subcategory - that can be told to fail a call.
 *
 * "Today" is 11 Dec 2026, so a template on the 5th that was last posted for
 * 5 Oct has the 5th of Oct, Nov and Dec waiting.
 */
trait PostsRecurringExpenses
{
    protected ResourceType $resourceType;

    /**
     * Calls to fail, by "kind" (items, categories, subcategories) or
     * "kind:resource-id" (items only), each used up by one call and tried
     * before the success. A status, or 'connection' for no connection.
     *
     * @var array<string, list<int|string>>
     */
    private array $failures = [];

    /** Ids handed out by the fake API, so every item and assignment is distinct. */
    private int $apiIds = 0;

    protected function setUpRecurringPosting(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        config([
            'app.api.base_url' => 'http://api.test',
            'app.api.allowed_emails' => ['dean@example.com'],
        ]);

        $this->resourceType = $this->resourceType('rt-1');

        $this->fakePostingApi();
    }

    protected function resourceType(string $apiId, string $itemType = 'allocated-expense'): ResourceType
    {
        return ResourceType::create([
            'user_id' => 'u-1',
            'name' => "Type {$apiId}",
            'description' => 'Test',
            'item_type' => $itemType,
            'api_resource_type_id' => $apiId,
            'api_item_type_id' => 'item-type',
            'item_subtype_id' => 'item-subtype',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{0: string, 1: int}>  $allocations  resource id and percentage
     */
    protected function template(array $attributes = [], array $allocations = [['r-1', 100]], ?ResourceType $resourceType = null): RecurringExpense
    {
        $template = RecurringExpense::create($attributes + [
            'resource_type_id' => ($resourceType ?? $this->resourceType)->id,
            'name' => 'Phone insurance',
            'description' => null,
            'currency_id' => 'gbp',
            'total' => '5.99',
            'category_id' => 'c-1',
            'subcategory_id' => 's-1',
            'frequency' => 'monthly',
            'day_of_month' => 5,
            'starts_on' => '2026-08-05',
            'ends_on' => null,
            'next_run_date' => '2026-10-05',
            'active' => true,
        ]);

        foreach ($allocations as $index => [$resourceId, $percentage]) {
            $template->allocations()->create(['resource_id' => $resourceId, 'percentage' => $percentage, 'sort_order' => $index]);
        }

        return $template;
    }

    /**
     * Starts from a fresh fake each time (faking is additive and the first
     * match wins, so a second call would otherwise be ignored).
     *
     * @param  array<string, mixed>  $overrides  extra fakes, tried before the defaults
     * @param  list<string>  $permitted  the resource types the user may write to
     */
    protected function fakePostingApi(array $overrides = [], array $permitted = ['rt-1']): void
    {
        Http::swap(new Factory);

        Http::fake($overrides + [
            'api.test/v3/auth/user/permitted-resource-types' => Http::response(array_map(fn (string $id) => ['id' => $id], $permitted), 200),
            'api.test/*/subcategories' => fn (Request $request) => $this->respond('subcategories', $request, 'is-'.++$this->apiIds),
            'api.test/*/categories' => fn (Request $request) => $this->respond('categories', $request, 'ic-'.++$this->apiIds),
            'api.test/*/items' => fn (Request $request) => $this->respond('items', $request, 'item-'.++$this->apiIds),
        ]);
    }

    /**
     * @param  int|string  $outcome  a status, or 'connection'
     */
    protected function failNext(string $kind, int|string $outcome, ?string $resourceId = null): void
    {
        $this->failures[$resourceId === null ? $kind : "{$kind}:{$resourceId}"][] = $outcome;
    }

    private function respond(string $kind, Request $request, string $id): mixed
    {
        preg_match('#/resources/([^/]+)/items#', $request->url(), $matches);

        foreach (["{$kind}:".($matches[1] ?? ''), $kind] as $key) {
            if (! empty($this->failures[$key])) {
                $outcome = array_shift($this->failures[$key]);

                if ($outcome === 'connection') {
                    throw new ConnectionException('Connection refused');
                }

                return Http::response(
                    $outcome === 422 ? ['fields' => ['total' => ['errors' => ['The total must be a number.']]]] : [],
                    $outcome,
                );
            }
        }

        return Http::response(['id' => $id], 201);
    }

    /**
     * The requests POSTed to a URL ending in the suffix, in the order sent.
     *
     * @return Collection<int, Request>
     */
    protected function posted(string $suffix): Collection
    {
        return collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), $suffix))
            ->values();
    }

    /**
     * The effective dates the items were posted with, in the order sent.
     *
     * @return list<string>
     */
    protected function postedDates(): array
    {
        return $this->posted('/items')->map(fn (Request $request) => $request['effective_date'])->all();
    }
}
