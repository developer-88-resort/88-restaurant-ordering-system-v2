{{--
    Split bill (App\Services\SplitBill), under Direct Print on the order page:
    - not split yet: "Split bill" opens a dialog to put each line (or part of
      its quantity) on Bill 1–5; each bill is then checked out on its own,
      with its own discounts, payments and receipt;
    - split: the bills, their totals and whether each is paid, with "Undo
      split" while none has been paid.

    Expects: $order (items.adjustments, items.addOnLines loaded).
--}}
@php
    $order->loadMissing(['items.adjustments', 'items.addOnLines']);
    $canSplit = \App\Services\SplitBill::canSplit($order);
    $splitLines = $order->items
        ->whereNull('parent_order_item_id')
        ->reject(fn ($item) => $item->isFullyCancelled())
        ->map(fn ($item) => [
            'id' => $item->id,
            'name' => $item->item_name.($item->addOnLines->isNotEmpty() ? ' + '.$item->addOnLines->pluck('item_name')->implode(', ') : ''),
            'qty' => $item->isWeighed() ? 1 : $item->activeQuantity(),
            'unit' => $item->activeQuantity() > 0 ? round(((float) $item->lineTotalNet() + (float) $item->addOnLines->sum(fn ($a) => (float) $a->lineTotalNet())) / max(1, $item->isWeighed() ? 1 : $item->activeQuantity()), 2) : 0,
            'whole' => \App\Services\SplitBill::movesWhole($item),
        ])
        ->values();
@endphp

@if ($order->isSplit())
    @php $bills = $order->allBills(); @endphp
    <div class="mt-3 rounded-xl border border-[#E6DCCF] bg-[#FCF8F1] p-3">
        <p class="text-[11px] font-bold uppercase tracking-wider text-[#8A3330]">{{ __('Split bill') }} · {{ $order->billLabel() }}</p>
        <ul class="mt-2 space-y-1.5">
            @foreach ($bills as $bill)
                <li class="flex items-center justify-between gap-2 text-sm">
                    <a href="{{ route('orders.show', $bill) }}" class="min-w-0 truncate {{ $bill->is($order) ? 'font-bold text-gray-900' : 'text-[#8A3330] hover:underline' }}">
                        {{ __('Bill :n', ['n' => $bill->bill_number]) }} · {{ $bill->orderNumber() }}
                    </a>
                    <span class="shrink-0 tabular-nums text-gray-700">&#8369;{{ number_format((float) $bill->total_amount, 2) }}</span>
                    <span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold {{ $bill->payment_status === \App\Enums\PaymentStatus::Paid ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800' }}">
                        {{ $bill->payment_status === \App\Enums\PaymentStatus::Paid ? __('Paid') : __('Unpaid') }}
                    </span>
                </li>
            @endforeach
        </ul>
        <p class="mt-2 text-[11px] text-gray-500">{{ __('Each bill is paid on its own page — its own discounts, payments and receipt. To add an order to a bill, open that bill.') }}</p>
        @if (\App\Services\SplitBill::canUndo($order))
            <form method="POST" action="{{ route('orders.split-bill.undo', $order) }}" class="mt-2"
                  onsubmit="return confirm('{{ __('Put every bill back on one slip?') }}')">
                @csrf
                @method('DELETE')
                <button type="submit" class="text-xs font-semibold text-red-700 hover:underline">{{ __('Undo split') }}</button>
            </form>
        @endif
    </div>
@elseif ($canSplit)
    <div x-data="{
            open: false,
            bills: 2,
            max: {{ \App\Services\SplitBill::MAX_BILLS }},
            lines: @js($splitLines->map(fn ($line) => $line + ['assign' => [1 => $line['qty']]])->all()),
            billNumbers() { return Array.from({ length: this.bills }, (_, i) => i + 1); },
            qtyOn(line, bill) { return Number(line.assign[bill] ?? 0) || 0; },
            assigned(line) { return this.billNumbers().reduce((sum, bill) => sum + this.qtyOn(line, bill), 0); },
            wholeBill(line) { return this.billNumbers().find((bill) => this.qtyOn(line, bill) > 0) ?? 1; },
            setWhole(line, bill) { line.assign = { [bill]: line.qty }; },
            billTotal(bill) { return this.lines.reduce((sum, line) => sum + this.qtyOn(line, bill) * line.unit, 0); },
            problems() {
                const out = [];
                this.lines.forEach((line) => { if (this.assigned(line) !== line.qty) out.push(line.name + ': ' + this.assigned(line) + ' / ' + line.qty); });
                this.billNumbers().forEach((bill) => { if (! this.lines.some((line) => this.qtyOn(line, bill) > 0)) out.push('{{ __('Bill') }} ' + bill + ' {{ __('is empty') }}'); });
                return out;
            },
            setBills(n) {
                this.bills = n;
                // Anything on a bill that no longer exists goes back to Bill 1.
                this.lines.forEach((line) => {
                    Object.keys(line.assign).forEach((bill) => {
                        if (Number(bill) > n) {
                            line.assign[1] = this.qtyOn(line, 1) + this.qtyOn(line, bill);
                            delete line.assign[bill];
                        }
                    });
                });
            },
        }" class="mt-2">
        <button type="button" @click="open = true"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-[11px] font-bold text-[#8A3330] transition hover:border-[#8A3330] hover:bg-white">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="h-3.5 w-3.5" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 21 3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5" />
            </svg>
            {{ __('Split bill') }}
        </button>

        <div x-show="open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @keydown.escape.window="open = false">
            <form method="POST" action="{{ route('orders.split-bill', $order) }}" @click.outside="open = false"
                  class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-5 shadow-xl">
                @csrf
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h3 class="text-base font-bold text-gray-900">{{ __('Split bill') }} · {{ $order->orderNumber() }}</h3>
                        <p class="mt-0.5 text-xs text-gray-500">{{ __('Put each item on a bill. Every bill is then paid on its own — with its own discounts (Senior, PWD…), payments and receipt.') }}</p>
                    </div>
                    <button type="button" @click="open = false" class="text-gray-400 hover:text-gray-700" aria-label="{{ __('Close') }}">&times;</button>
                </div>

                <div class="mt-4 flex items-center gap-2 text-sm">
                    <span class="font-semibold text-gray-700">{{ __('Number of bills') }}</span>
                    @for ($n = 2; $n <= \App\Services\SplitBill::MAX_BILLS; $n++)
                        <button type="button" @click="setBills({{ $n }})"
                                class="h-8 w-8 rounded-lg border text-sm font-bold"
                                :class="bills === {{ $n }} ? 'border-[#8A3330] bg-[#8A3330] text-white' : 'border-slate-200 bg-white text-gray-700 hover:border-[#8A3330]'">{{ $n }}</button>
                    @endfor
                    <input type="hidden" name="bills" :value="bills">
                </div>

                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-sm tabular-nums">
                        <thead>
                            <tr class="text-left text-[11px] uppercase tracking-wider text-slate-500">
                                <th class="py-2 pr-3">{{ __('Item') }}</th>
                                <th class="px-2 py-2 text-center">{{ __('Qty') }}</th>
                                <template x-for="bill in billNumbers()" :key="'h' + bill">
                                    <th class="px-2 py-2 text-center" x-text="'{{ __('Bill') }} ' + bill"></th>
                                </template>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <template x-for="line in lines" :key="line.id">
                                <tr :class="assigned(line) !== line.qty && 'bg-red-50'">
                                    <td class="py-2 pr-3">
                                        <span class="text-gray-900" x-text="line.name"></span>
                                        <span x-show="line.whole" class="ml-1 text-[10px] text-slate-500">({{ __('whole line') }})</span>
                                    </td>
                                    <td class="px-2 py-2 text-center text-gray-600" x-text="line.qty"></td>
                                    <template x-for="bill in billNumbers()" :key="line.id + '-' + bill">
                                        <td class="px-2 py-2 text-center">
                                            <template x-if="line.whole">
                                                <input type="radio" :name="'whole-' + line.id" :checked="wholeBill(line) === bill" @change="setWhole(line, bill)"
                                                       class="text-[#8A3330] focus:ring-[#8A3330]/30">
                                            </template>
                                            <template x-if="! line.whole">
                                                <input type="number" min="0" :max="line.qty" inputmode="numeric"
                                                       :value="qtyOn(line, bill)" @input="line.assign[bill] = Math.max(0, Math.min(line.qty, Math.floor(Number($event.target.value) || 0)))"
                                                       class="h-8 w-14 rounded-lg border-slate-200 text-center text-sm focus:border-[#8A3330] focus:ring-[#8A3330]/20">
                                            </template>
                                            <input type="hidden" :name="'assign[' + line.id + '][' + bill + ']'" :value="qtyOn(line, bill)">
                                        </td>
                                    </template>
                                </tr>
                            </template>
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-slate-200 font-semibold">
                                <td class="py-2 pr-3 text-gray-700" colspan="2">{{ __('Bill total (before discounts)') }}</td>
                                <template x-for="bill in billNumbers()" :key="'t' + bill">
                                    <td class="px-2 py-2 text-center text-gray-900" x-text="'₱' + billTotal(bill).toFixed(2)"></td>
                                </template>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <ul x-show="problems().length" class="mt-3 list-disc space-y-0.5 rounded-lg bg-red-50 py-2 pl-7 pr-3 text-xs font-semibold text-red-700">
                    <template x-for="problem in problems()" :key="problem"><li x-text="problem"></li></template>
                </ul>

                <div class="mt-5 flex justify-end gap-3">
                    <button type="button" @click="open = false" class="text-sm font-medium text-gray-600 hover:text-gray-900">{{ __('Cancel') }}</button>
                    <button type="submit" :disabled="problems().length > 0"
                            class="rounded-md bg-[#8A3330] px-4 py-2 text-sm font-medium text-white hover:bg-[#742927] disabled:cursor-not-allowed disabled:opacity-50"
                            x-text="'{{ __('Split into') }} ' + bills + ' {{ __('bills') }}'"></button>
                </div>
            </form>
        </div>
    </div>
@endif

@error('split')
    <p class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">{{ $message }}</p>
@enderror
