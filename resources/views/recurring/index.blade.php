<x-layouts.app title="Recurring expenses">
    <x-hero :back="route('dashboard', $currentResourceType)" back-label="Dashboard" title="Recurring expenses"
        description="Costs that are added automatically every month, split the same way each time.">
        <div class="mt-6">
            <x-button variant="hero" :href="route('recurring.create', $currentResourceType)">Add recurring expense</x-button>
        </div>
    </x-hero>

    @if ($recurringExpenses->isEmpty())
        <p class="mt-6 text-sm text-gray-600">No recurring expenses set up yet.</p>
    @else
        <ul class="mt-6 divide-y divide-gray-100 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-gray-200">
            @foreach ($recurringExpenses as $recurringExpense)
                <li class="px-4 py-4 sm:px-5">
                    <div @class(['flex flex-wrap items-start justify-between gap-x-4 gap-y-1', 'opacity-60' => $recurringExpense->hasEnded()])>
                        <div class="min-w-0">
                            <p class="font-medium text-gray-900">{{ $recurringExpense->name }}</p>
                            <p class="mt-0.5 text-xs text-gray-500">
                                {{ $recurringExpense->allocations->map(fn ($a) => ($resourcesById[$a->resource_id]['name'] ?? '?').' ('.$a->percentage.'%)')->implode(', ') }}
                            </p>
                            <p class="mt-1 text-xs text-gray-500">
                                @if ($recurringExpense->hasEnded())
                                    Ended {{ $recurringExpense->ends_on->format('j M Y') }}
                                @else
                                    Next run <span class="font-medium text-gray-700">{{ $recurringExpense->next_run_date->format('D j M Y') }}</span>
                                @endif
                            </p>
                        </div>

                        <p class="shrink-0 font-semibold tabular-nums text-gray-900">{{ $currenciesById[$recurringExpense->currency_id]['code'] ?? '' }} {{ number_format((float) $recurringExpense->total, 2) }}</p>
                    </div>

                    <div class="-mb-2 -ml-2 mt-2 flex items-center text-sm">
                        <a href="{{ route('recurring.edit', [$currentResourceType, $recurringExpense]) }}" class="rounded-md px-2 py-1.5 font-medium text-brand-700 hover:bg-gray-100 hover:underline">Edit</a>

                        <form method="POST" action="{{ route('recurring.disable', [$currentResourceType, $recurringExpense]) }}" class="inline" onsubmit="return confirm('Disable this recurring expense? You can restore it from the disabled list.');">
                            @csrf
                            <button type="submit" class="cursor-pointer rounded-md px-2 py-1.5 font-medium text-red-600 hover:bg-red-50 hover:underline">Disable</button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($disabledExpenses->isNotEmpty())
        <details class="mt-8 rounded-2xl bg-white shadow-sm ring-1 ring-gray-200">
            <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-gray-700 sm:px-5">Disabled ({{ $disabledExpenses->count() }})</summary>

            <ul class="divide-y divide-gray-100 border-t border-gray-100">
                @foreach ($disabledExpenses as $disabledExpense)
                    <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-3 sm:px-5">
                        <div class="min-w-0">
                            <p class="font-medium text-gray-700">{{ $disabledExpense->name }}</p>
                            <p class="mt-0.5 text-xs text-gray-500">Disabled {{ $disabledExpense->deleted_at->format('j M Y') }}</p>
                        </div>

                        <form method="POST" action="{{ route('recurring.restore', [$currentResourceType, $disabledExpense]) }}">
                            @csrf
                            <button type="submit" class="cursor-pointer rounded-md px-2 py-1.5 text-sm font-medium text-brand-700 hover:bg-gray-100 hover:underline">Restore</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</x-layouts.app>
