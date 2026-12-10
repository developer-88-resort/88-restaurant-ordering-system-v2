{{-- Sales by Cuisine: Filipino food, Korean food and Others out of the
     restaurant's sales (ReportController::buildCuisineSales). Same basis as
     Sales by Area, so the total is Net Collected. --}}
@php
    $cuisineTone = [
        'filipino' => ['bar' => 'bg-[#8A3330]', 'chip' => 'bg-[#F8EAE6] text-[#8A3330]'],
        'korean' => ['bar' => 'bg-sky-600', 'chip' => 'bg-sky-50 text-sky-700'],
        'other' => ['bar' => 'bg-slate-400', 'chip' => 'bg-slate-100 text-slate-600'],
    ];
@endphp
<div data-report-section="cuisine-sales" class="animate-fade-slide-up mb-6 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm [animation-delay:330ms]">
    <div class="flex items-center gap-2.5 border-b border-slate-100 px-5 py-4">
        <span class="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-slate-50 text-slate-700">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="h-5 w-5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 6a7.5 7.5 0 107.5 7.5h-7.5V6z" />
                <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 10.5H21A7.5 7.5 0 0013.5 3v7.5z" />
            </svg>
        </span>
        <div>
            <h3 class="flex items-center gap-1.5 text-sm font-bold text-slate-900"><span>{{ __('Sales by Cuisine') }}</span><x-report-refresh /></h3>
            <p class="text-xs text-slate-500">{{ __('Filipino food, Korean food and Others (drinks, desserts and the like) out of the restaurant sales. Each dish counts by its menu category\'s cuisine; together they make Net Collected.') }}</p>
        </div>
    </div>

    @if ($cuisineSales['net'] == 0 && $cuisineSales['item_sales'] == 0)
        <p class="px-6 py-8 text-center text-sm text-slate-500">{{ __('No sales for this period.') }}</p>
    @else
        <div class="grid grid-cols-1 gap-3 p-5 sm:grid-cols-3">
            @foreach ($cuisineSales['rows'] as $row)
                <div class="rounded-xl border border-slate-200 p-4">
                    <div class="flex items-center justify-between gap-2">
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-bold {{ $cuisineTone[$row['key']]['chip'] }}">{{ $row['label'] }}</span>
                        <span class="text-sm font-bold text-slate-500">{{ number_format($row['percent'], 1) }}%</span>
                    </div>
                    <p class="mt-3 text-2xl font-bold tabular-nums text-slate-900">₱{{ number_format($row['net'], 2) }}</p>
                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100">
                        <div class="h-full rounded-full {{ $cuisineTone[$row['key']]['bar'] }}" style="width: {{ min(100, $row['percent']) }}%"></div>
                    </div>
                    <p class="mt-2 text-xs text-slate-500">{{ __('Item sales') }} ₱{{ number_format($row['item_sales'], 2) }}</p>
                </div>
            @endforeach
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3">
            <span class="text-sm font-semibold uppercase tracking-[0.08em] text-slate-900">{{ __('Total Restaurant Sales') }}</span>
            <span class="text-base font-semibold tabular-nums text-slate-700">₱{{ number_format($cuisineSales['net'], 2) }}</span>
        </div>

        {{-- Dish by dish, most sold first: what makes up each cuisine, and
             what to keep in stock. --}}
        <div class="grid grid-cols-1 gap-4 border-t border-slate-100 p-5 lg:grid-cols-3">
            @foreach ($cuisineSales['rows'] as $row)
                <div data-cuisine-dishes="{{ $row['key'] }}" class="overflow-hidden rounded-xl border border-slate-200">
                    <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-bold {{ $cuisineTone[$row['key']]['chip'] }}">{{ $row['label'] }}</span>
                        <span class="text-xs text-slate-500">{{ trans_choice(':count dish|:count dishes', count($row['dishes']), ['count' => count($row['dishes'])]) }}</span>
                    </div>
                    @if (empty($row['dishes']))
                        <p class="px-4 py-6 text-center text-sm text-slate-500">{{ __('No sales for this period.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table data-paginate="10" class="tabular-nums min-w-full divide-y divide-slate-100">
                                <thead class="bg-slate-50">
                                    <tr>
                                        <th scope="col" class="px-4 py-2 text-left text-xs font-medium text-slate-500">{{ __('Dish') }}</th>
                                        <th scope="col" class="px-3 py-2 text-center text-xs font-medium text-slate-500">{{ __('Qty') }}</th>
                                        <th scope="col" class="px-3 py-2 text-right text-xs font-medium text-slate-500">{{ __('Item sales') }}</th>
                                        <th scope="col" class="px-3 py-2 text-right text-xs font-medium text-slate-500">%</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach ($row['dishes'] as $dish)
                                        <tr class="transition hover:bg-slate-50">
                                            <td class="px-4 py-2.5 text-sm font-bold text-slate-900">{{ $dish['name'] }}</td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-center text-sm text-slate-600">
                                                @if ($dish['weighed'])
                                                    {{ number_format($dish['kg'], 3) }} {{ __('kg') }}
                                                @else
                                                    {{ $dish['qty'] }} {{ __('pc') }}
                                                @endif
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-right text-sm font-bold text-slate-900">₱{{ number_format($dish['item_sales'], 2) }}</td>
                                            <td class="px-3 py-2.5 text-right text-xs font-bold text-slate-500">{{ number_format($dish['percent'], 1) }}%</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        @if (count($cuisineSales['daily']) > 1)
            <div class="overflow-x-auto border-t border-slate-100">
                <table data-paginate="10" class="tabular-nums min-w-full divide-y divide-slate-100">
                    <thead class="bg-slate-50">
                        <tr>
                            <th scope="col" class="px-5 py-2.5 text-left text-xs font-medium text-slate-500">{{ __('Date') }}</th>
                            @foreach ($cuisineSales['rows'] as $row)
                                <th scope="col" class="px-5 py-2.5 text-center text-xs font-medium text-slate-500">{{ $row['label'] }}</th>
                            @endforeach
                            <th scope="col" class="px-5 py-2.5 text-center text-xs font-medium text-slate-500">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($cuisineSales['daily'] as $day)
                            <tr class="transition hover:bg-slate-50">
                                <td class="whitespace-nowrap px-5 py-3 text-sm font-bold text-slate-900">{{ \Illuminate\Support\Carbon::parse($day['date'])->format('M d, D') }}</td>
                                @foreach ($cuisineSales['rows'] as $row)
                                    <td class="px-5 py-3 text-center text-sm text-slate-600">₱{{ number_format($day[$row['key']], 2) }}</td>
                                @endforeach
                                <td class="px-5 py-3 text-center text-sm font-bold text-slate-900">₱{{ number_format($day['total'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
