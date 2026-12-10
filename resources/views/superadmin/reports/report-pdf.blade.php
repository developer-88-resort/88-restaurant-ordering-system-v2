<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: 'Nanum Gothic Coding', 'DejaVu Sans', sans-serif; font-size: 11px; color: #222; margin: 0; padding: 24px; }
        .center { text-align: center; }
        .logo { display: block; margin: 0 auto 6px auto; }
        .name { font-weight: bold; text-transform: uppercase; letter-spacing: 1px; font-size: 15px; }
        .muted { color: #777; font-size: 10px; }
        .period { font-size: 13px; font-weight: bold; color: #8A3330; margin-top: 4px; }
        .rule { border-top: 1px solid #ddd; margin: 14px 0; }

        .stat-table { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        .stat-table td { width: 25%; padding: 8px 6px; border: 1px solid #E5DDD0; vertical-align: top; }
        .stat-label { color: #8A7B9E; font-size: 9px; text-transform: uppercase; letter-spacing: 0.5px; }
        .stat-value { font-size: 15px; font-weight: bold; margin-top: 3px; }
        .stat-value.revenue { color: #8A3330; }
        .stat-trend { font-size: 9px; margin-top: 3px; }
        .stat-trend.up { color: #16803c; }
        .stat-trend.down { color: #c0392b; }
        .stat-trend.flat, .stat-trend.new { color: #777; }

        h3 { font-size: 12px; margin: 18px 0 6px 0; color: #222; border-bottom: 1px solid #E5DDD0; padding-bottom: 4px; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { text-align: left; font-size: 9px; text-transform: uppercase; color: #8A7B9E; padding: 4px 6px; border-bottom: 1px solid #E5DDD0; }
        table.data td { padding: 4px 6px; border-bottom: 1px solid #F3EEE4; font-size: 10px; }
        table.data .right { text-align: right; }
        table.data .percent-col { width: 50px; }
        .empty { color: #999; font-size: 10px; padding: 8px 0; }

        .footer { text-align: center; color: #999; font-size: 9px; margin-top: 24px; }
    </style>
</head>
<body>
    @php
        $renderTrend = function (?array $data, bool $invert = false) {
            if (! $data) {
                return '';
            }
            $percent = $data['percent'];
            if (is_null($percent)) {
                return '<p class="stat-trend new">'.__('New').' &middot; '.$data['label'].'</p>';
            }
            $isFlat = abs($percent) < 0.05;
            $isUp = $percent >= 0.05;
            $class = $isFlat ? 'flat' : (($isUp xor $invert) ? 'up' : 'down');
            $arrow = $isFlat ? '' : ($isUp ? '&#9650; ' : '&#9660; ');

            return '<p class="stat-trend '.$class.'">'.$arrow.number_format(abs($percent), 1).'% '.$data['label'].'</p>';
        };
    @endphp
    @php $setting = \App\Models\Setting::current(); @endphp
    <div class="center">
        @if (file_exists(public_path('images/logo.png')))
            <img class="logo" src="{{ public_path('images/logo.png') }}" width="48" height="48">
        @endif
        <p class="name">{{ $setting->invoiceBusinessName() }}</p>
        <p class="muted">{{ $posReport ? __(':department Sales Report', ['department' => $posReport->label()]) : __('Sales Report') }}</p>
        <p class="period">{{ $rangeLabel }}</p>
    </div>

    <div class="rule"></div>

    <table class="stat-table">
        <tr>
            <td>
                <div class="stat-label">{{ __('Total Revenue') }}</div>
                <div class="stat-value revenue">&#8369;{{ number_format($totalRevenue, 2) }}</div>
                {!! $renderTrend($comparison['totalRevenue'] ?? null) !!}
            </td>
            <td>
                <div class="stat-label">{{ __('Paid Orders') }}</div>
                <div class="stat-value">{{ $paidOrderCount }}</div>
                {!! $renderTrend($comparison['paidOrderCount'] ?? null) !!}
            </td>
            <td>
                <div class="stat-label">{{ __('Average per Paid Order') }}</div>
                <div class="stat-value">&#8369;{{ number_format($averageOrderValue, 2) }}</div>
                {!! $renderTrend($comparison['averageOrderValue'] ?? null) !!}
            </td>
            <td>
                <div class="stat-label">{{ __('Unpaid / Open Orders') }}</div>
                <div class="stat-value">{{ $openOrderCount }}</div>
                {!! $renderTrend($comparison['openOrderCount'] ?? null, true) !!}
            </td>
            <td>
                <div class="stat-label">{{ __('Cancelled Orders') }}</div>
                <div class="stat-value">{{ $cancelledOrders }}</div>
                {!! $renderTrend($comparison['cancelledOrders'] ?? null, true) !!}
            </td>
        </tr>
    </table>

    {{-- The ordering system's orders: the Massage report has its own section instead. --}}
    @unless ($massageReport)
    <h3>{{ __('Collected by Payment Method') }}</h3>
    {{-- Every collected method has a line, ₱0 included. Room charges are
         not collected here and have their own table below. --}}
    <p class="empty">{{ __('Room, locker and kubo charges are not included here — see their own tables below.') }}</p>
    @if ($separateSections->isNotEmpty())
        <p class="empty">{{ __('Sales from :names are not included here — each has its own section below.', ['names' => $separateSections->pluck('label')->implode(', ')]) }}</p>
    @endif
        <table class="data">
            <thead>
                <tr><th>{{ __('Method') }}</th><th class="right">{{ __('Entries') }}</th><th class="right">{{ __('Amount') }}</th><th class="right percent-col">%</th></tr>
            </thead>
            <tbody>
                @foreach ($paymentMethods as $row)
                    <tr>
                        <td>{{ $row->method_label }}</td>
                        <td class="right">{{ $row->entry_count }}</td>
                        <td class="right">&#8369;{{ number_format($row->total_amount, 2) }}</td>
                        <td class="right">{{ number_format($row->percent, 0) }}%</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>{{ __('Grand Total') }}</strong></td>
                    <td class="right"><strong>{{ $paymentMethodsCount }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($paymentMethodsTotal, 2) }}</strong></td>
                    <td class="right"></td>
                </tr>
            </tbody>
        </table>

    {{-- Where the IHAWAN money came from, area by area. --}}
    @if ($mainAreaBreakdown['rows']->isNotEmpty())
        <p class="empty">{{ $posReport ? __('Where it comes from — every :main order, by area. Collected + Charged (room / locker / kubo) = that area\'s Sales by Area.', ['main' => $mainLabel]) : __('Where it comes from — IHAWAN = every table not tallied in its own section, plus takeout. Collected + Charged (room / locker / kubo) = that area\'s Sales by Area.') }}</p>
        <table class="data">
            <thead>
                <tr><th>{{ __('Area') }}</th><th class="right">{{ __('Collected') }}</th><th class="right">{{ __('Charged') }}</th><th class="right">{{ __('Total sales') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($mainAreaBreakdown['rows'] as $area)
                    <tr>
                        <td>{{ $area->area_name }}</td>
                        <td class="right">&#8369;{{ number_format($area->collected, 2) }}</td>
                        <td class="right">{{ $area->charged > 0 ? '₱'.number_format($area->charged, 2) : '—' }}</td>
                        <td class="right">&#8369;{{ number_format($area->total, 2) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>{{ $mainLabel }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($mainAreaBreakdown['collected'], 2) }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($mainAreaBreakdown['charged'], 2) }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($mainAreaBreakdown['total'], 2) }}</strong></td>
                </tr>
            </tbody>
        </table>
    @endif
    @endunless

    {{-- Every room charge of the period, all outlets together — the total
         that tallies against the front desk's postings. --}}
    <h3>{{ __('All Room Charges') }}</h3>
    <table class="data">
        <thead>
            <tr><th>{{ __('Outlet') }}</th><th class="right">{{ __('Entries') }}</th><th class="right">{{ __('Amount') }}</th></tr>
        </thead>
        <tbody>
            @foreach ($allRoomCharges['byOutlet'] as $outlet)
                <tr>
                    <td>{{ $outlet->label }}</td>
                    <td class="right">{{ $outlet->count }}</td>
                    <td class="right">&#8369;{{ number_format($outlet->total, 2) }}</td>
                </tr>
            @endforeach
            <tr>
                <td><strong>{{ __('All outlets') }}</strong></td>
                <td class="right"><strong>{{ $allRoomCharges['count'] }}</strong></td>
                <td class="right"><strong>&#8369;{{ number_format($allRoomCharges['total'], 2) }}</strong></td>
            </tr>
        </tbody>
    </table>
    @if ($allRoomCharges['count'] > 0)
        @include('superadmin.reports.partials.room-charges-table-pdf', [
            'byRoom' => $allRoomCharges['byRoom'],
            'legacy' => $allRoomCharges['legacyRoomCharges'],
            'legacyTotal' => $allRoomCharges['legacyRoomChargesTotal'],
            'total' => $allRoomCharges['total'],
            'count' => $allRoomCharges['count'],
        ])
    @endif

    {{-- Every Locker / Kubo Charge of the period, all outlets together —
         like All Room Charges. --}}
    @foreach ($allSpotCharges as $spotAll)
        <h3>{{ __('All :methods', ['methods' => \Illuminate\Support\Str::plural($spotAll['label'])]) }}</h3>
        <table class="data">
            <thead>
                <tr><th>{{ __('Outlet') }}</th><th class="right">{{ __('Entries') }}</th><th class="right">{{ __('Amount') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($spotAll['byOutlet'] as $outlet)
                    <tr>
                        <td>{{ $outlet->label }}</td>
                        <td class="right">{{ $outlet->count }}</td>
                        <td class="right">&#8369;{{ number_format($outlet->total, 2) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>{{ __('All outlets') }}</strong></td>
                    <td class="right"><strong>{{ $spotAll['count'] }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($spotAll['total'], 2) }}</strong></td>
                </tr>
            </tbody>
        </table>
        @if ($spotAll['count'] > 0)
            @include('superadmin.reports.partials.spot-charges-table-pdf', [
                'bySpot' => $spotAll['bySpot'],
                'spotHeading' => $spotAll['spotName'],
                'total' => $spotAll['total'],
                'count' => $spotAll['count'],
            ])
        @endif
    @endforeach
    {{-- The ordering system's orders: the Massage report has its own section instead. --}}
    @unless ($massageReport)
    {{-- Each room charge, for the front desk to bill against. --}}
    <h3>{{ $posReport ? __('Room Charges — :main', ['main' => $mainLabel]) : __('Room Charges — Main tables (IHAWAN)') }}</h3>
    @if ($roomCharges->isEmpty())
        <p class="empty">{{ __('No room charges in this period.') }}</p>
    @else
        {{-- Subtotal per mode of payment, then the overall total. --}}
        <table class="data">
            <thead>
                <tr><th>{{ __('Mode of payment') }}</th><th class="right">{{ __('Entries') }}</th><th class="right">{{ __('Amount') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($roomChargesByMode as $mode)
                    <tr>
                        <td>{{ $mode->label }}</td>
                        <td class="right">{{ $mode->entry_count }}</td>
                        <td class="right">&#8369;{{ number_format($mode->total_amount, 2) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>{{ __('Overall total') }}</strong></td>
                    <td class="right"><strong>{{ $roomChargesCount }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($roomChargesTotal, 2) }}</strong></td>
                </tr>
            </tbody>
        </table>

        @include('superadmin.reports.partials.room-charges-table-pdf', [
            'byRoom' => $roomChargesByRoom,
            'legacy' => $legacyRoomCharges,
            'legacyTotal' => $legacyRoomChargesTotal,
            'total' => $roomChargesTotal,
            'count' => $roomChargesCount,
        ])
    @endif

    {{-- The main tables' own Locker / Kubo charges, like Room Charges above. --}}
    @foreach ($mainSpotCharges as $spotMain)
        <h3>{{ \Illuminate\Support\Str::plural($spotMain['label']) }} — {{ $posReport ? $mainLabel : __('Main tables (IHAWAN)') }}</h3>
        @if ($spotMain['count'] === 0)
            <p class="empty">{{ __('No :methods in this period.', ['methods' => mb_strtolower(\Illuminate\Support\Str::plural($spotMain['label']))]) }}</p>
        @else
            @include('superadmin.reports.partials.spot-charges-table-pdf', [
                'bySpot' => $spotMain['bySpot'],
                'spotHeading' => $spotMain['spotName'],
                'total' => $spotMain['total'],
                'count' => $spotMain['count'],
            ])
        @endif
    @endforeach
    @endunless
    {{-- Korean resto tables, on their own — none of it is in the two
         tables above. --}}
    @foreach ($separateSections as $separateSales)
        <h3>{{ $separateSales['label'] }}</h3>
        <p class="empty">{{ $separateSales['description'] ?? __('Sales from the :name tables, counted separately from the tables above.', ['name' => $separateSales['label']]) }}</p>
        <table class="data">
            <thead>
                <tr><th>{{ __('Method') }}</th><th class="right">{{ __('Entries') }}</th><th class="right">{{ __('Amount') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($separateSales['paymentMethods'] as $row)
                    <tr>
                        <td>{{ $row->method_label }}</td>
                        <td class="right">{{ $row->entry_count }}</td>
                        <td class="right">&#8369;{{ number_format($row->total_amount, 2) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>{{ __('Subtotal — collected') }}</strong></td>
                    <td class="right"><strong>{{ $separateSales['paymentMethodsCount'] }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($separateSales['paymentMethodsTotal'], 2) }}</strong></td>
                </tr>
                <tr>
                    <td>{{ __('Room Charge') }}</td>
                    <td class="right">{{ $separateSales['roomChargesCount'] }}</td>
                    <td class="right">&#8369;{{ number_format($separateSales['roomChargesTotal'], 2) }}</td>
                </tr>
                @foreach ($separateSales['spotCharges']['byMethod'] as $method)
                    <tr>
                        <td>{{ $method->label }}</td>
                        <td class="right">{{ $method->count }}</td>
                        <td class="right">&#8369;{{ number_format($method->total, 2) }}</td>
                    </tr>
                @endforeach
                @isset($separateSales['complimentaryTotal'])
                    <tr>
                        <td>{{ __('Complimentary (Others) — not collected, not in the Grand Total') }}</td>
                        <td class="right">{{ $separateSales['complimentaryCount'] }}</td>
                        <td class="right">&#8369;{{ number_format($separateSales['complimentaryTotal'], 2) }}</td>
                    </tr>
                @endisset
                <tr>
                    <td><strong>{{ __('Grand Total') }}</strong></td>
                    <td class="right"><strong>{{ $separateSales['paymentMethodsCount'] + $separateSales['roomChargesCount'] + $separateSales['spotCharges']['count'] }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($separateSales['grandTotal'], 2) }}</strong></td>
                </tr>
            </tbody>
        </table>

        @if ($separateSales['roomCharges']->isNotEmpty())
            @include('superadmin.reports.partials.room-charges-table-pdf', [
                'byRoom' => $separateSales['roomChargesByRoom'],
                'legacy' => $separateSales['legacyRoomCharges'],
                'legacyTotal' => $separateSales['legacyRoomChargesTotal'],
            ])
        @endif
        @if ($separateSales['spotCharges']['count'] > 0)
            @include('superadmin.reports.partials.spot-charges-table-pdf', ['bySpot' => $separateSales['spotCharges']['bySpot']])
        @endif
        @if (! empty($separateSales['breakfastOrders']) && $separateSales['breakfastOrders']->isNotEmpty())
            <table class="data">
                <thead>
                    <tr><th>{{ __('Order') }}</th><th>{{ __('Items') }}</th><th class="right">{{ __('Breakfast menu') }}</th><th class="right">{{ __('Regular menu') }}</th></tr>
                </thead>
                <tbody>
                    @foreach ($separateSales['breakfastOrders'] as $row)
                        <tr>
                            <td>{{ $row->number }}<br><span style="color:#888">{{ $row->location }}</span></td>
                            <td>
                                @foreach ($row->lines as $line)
                                    {{ $line->quantity }}× {{ $line->name }}@unless ($line->breakfast) <em>({{ __('Regular menu') }})</em>@endunless — ₱{{ number_format($line->amount, 2) }}<br>
                                @endforeach
                            </td>
                            <td class="right">&#8369;{{ number_format($row->breakfastTotal, 2) }}</td>
                            <td class="right">{{ $row->regularTotal > 0 ? '₱'.number_format($row->regularTotal, 2) : '—' }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td colspan="2"><strong>{{ __('Total') }} ({{ $separateSales['breakfastOrders']->count() }})</strong></td>
                        <td class="right"><strong>&#8369;{{ number_format($separateSales['breakfastMenuTotal'], 2) }}</strong></td>
                        <td class="right"><strong>&#8369;{{ number_format($separateSales['regularMenuTotal'], 2) }}</strong></td>
                    </tr>
                </tbody>
            </table>
        @endif
    @endforeach

    {{-- The ordering system's orders: the Massage report has its own section instead. --}}
    @unless ($massageReport)
    <h3>{{ __('Tax & Discount Summary') }}</h3>
    <table class="stat-table">
        <tr>
            <td>
                <div class="stat-label">{{ __('Net Collected') }}</div>
                <div class="stat-value revenue">&#8369;{{ number_format($taxSummary['netAmountCollected'], 2) }}</div>
            </td>
            <td>
                <div class="stat-label">{{ __('VATable Sales') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['vatableSales'], 2) }}</div>
            </td>
            <td>
                <div class="stat-label">{{ __('VAT-Exempt Sales') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['vatExemptSales'], 2) }}</div>
            </td>
            <td>
                <div class="stat-label">{{ __('VAT Amount') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['vatAmount'], 2) }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="stat-label">{{ __('Senior Discounts') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['seniorDiscounts'], 2) }}</div>
            </td>
            <td>
                <div class="stat-label">{{ __('PWD Discounts') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['pwdDiscounts'], 2) }}</div>
            </td>
            <td>
                <div class="stat-label">{{ __('Custom % Discounts') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['customPercentDiscounts'], 2) }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="stat-label">{{ __('Custom Amount Discounts') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['amountDiscounts'], 2) }}</div>
            </td>
            {{-- Shown only when a retired or later-added rule actually
                 contributed; see the matching note on the web report. --}}
            @if ($taxSummary['otherDiscounts'] > 0)
                <td>
                    <div class="stat-label">{{ __('Other Discounts') }}</div>
                    <div class="stat-value">&#8369;{{ number_format($taxSummary['otherDiscounts'], 2) }}</div>
                </td>
            @endif
            <td>
                <div class="stat-label">{{ __('Total Discounts') }}</div>
                <div class="stat-value revenue">&#8369;{{ number_format($taxSummary['totalDiscounts'], 2) }}</div>
            </td>
            <td>
                <div class="stat-label">{{ __('SC/PWD VAT Exemption') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['vatExemptionAmount'], 2) }}</div>
            </td>
            <td>
                <div class="stat-label">{{ __('Service Charges') }}</div>
                <div class="stat-value">&#8369;{{ number_format($taxSummary['serviceCharges'], 2) }}</div>
            </td>
            <td>
                <div class="stat-label">{{ __('Voided Invoices') }}</div>
                <div class="stat-value">{{ $taxSummary['voidedInvoices'] }}</div>
            </td>
        </tr>
    </table>

    <h3>{{ __('Discounts Given') }}</h3>
    @if ($taxSummary['discountsByRule']->isEmpty())
        <p class="empty">{{ __('No discounts were given in this period.') }}</p>
    @else
        <table class="data">
            <thead>
                <tr><th>{{ __('Discount Given') }}</th><th>{{ __('Type') }}</th><th class="right">{{ __('Times Used') }}</th><th class="right">{{ __('Total') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($taxSummary['discountsByRule'] as $rule)
                    <tr>
                        <td>{{ $rule->rule_name }}</td>
                        <td>{{ $rule->calculation_mode === 'fixed' ? __('Fixed Amount') : __('Percentage') }}</td>
                        <td class="right">{{ $rule->times_used }}</td>
                        <td class="right">&#8369;{{ number_format($rule->total_amount, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h3>{{ __('Daily Revenue') }}</h3>
    @if ($dailySales->isEmpty())
        <p class="empty">{{ __('No sales data for this period.') }}</p>
    @else
        <table class="data">
            <thead>
                <tr><th>{{ __('Date') }}</th><th class="right">{{ __('Revenue') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($dailySales as $day)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($day->sale_date)->format('M d, Y') }}</td>
                        <td class="right">&#8369;{{ number_format($day->revenue, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    {{-- The restaurant's Sales by Cuisine lists every dish, so Best-Selling
         Items is only on a POS's report. --}}
    @unless ($cuisineSales)
    <h3>{{ __('Best-Selling Items') }}</h3>
    @if ($bestSellers->isEmpty())
        <p class="empty">{{ __('No item sales for this period.') }}</p>
    @else
        <table class="data">
            <thead>
                <tr><th>{{ __('Item') }}</th><th class="right">{{ __('Qty Sold') }}</th><th class="right">{{ __('Revenue') }}</th><th class="right percent-col">%</th></tr>
            </thead>
            <tbody>
                @foreach ($bestSellers as $item)
                    <tr>
                        <td>{{ $item->item_name }}</td>
                        <td class="right">
                            @if ($item->line_type === 'weighed')
                                {{ number_format($item->total_net_grams / 1000, 3) }} {{ __('kg') }}
                            @else
                                {{ $item->total_qty }} {{ __('pc') }}
                            @endif
                        </td>
                        <td class="right">&#8369;{{ number_format($item->total_revenue, 2) }}</td>
                        <td class="right">{{ number_format($item->percent, 0) }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @endunless

    <h3>{{ __('Sales by Category') }}</h3>
    @if ($categorySales->isEmpty())
        <p class="empty">{{ __('No category sales for this period.') }}</p>
    @else
        <table class="data">
            <thead>
                <tr><th>{{ __('Category') }}</th><th class="right">{{ __('Revenue') }}</th><th class="right percent-col">%</th></tr>
            </thead>
            <tbody>
                @foreach ($categorySales as $category)
                    <tr>
                        <td>{{ $category->category_name }}</td>
                        <td class="right">&#8369;{{ number_format($category->total_revenue, 2) }}</td>
                        <td class="right">{{ number_format($category->percent, 0) }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h3>{{ __('Sales by Area') }}</h3>
    <p class="empty">{{ __('Invoices issued in the period: Gross − discounts − SC/PWD VAT exemption + event VAT = Net Collected.') }}</p>
    @if ($areaSales->isEmpty())
        <p class="empty">{{ __('No area sales for this period.') }}</p>
    @else
        <table class="data">
            <thead>
                <tr><th>{{ __('Area') }}</th><th class="right">{{ __('Orders') }}</th><th class="right">{{ __('Gross') }}</th><th class="right">{{ __('Less discounts') }}</th><th class="right">{{ __('Less SC/PWD VAT exemption') }}</th>@if ($areaSales->sum('event_vat') > 0)<th class="right">{{ __('+ Event VAT') }}</th>@endif<th class="right">{{ __('Net Collected') }}</th><th class="right percent-col">%</th></tr>
            </thead>
            <tbody>
                @foreach ($areaSales as $area)
                    <tr>
                        <td>{{ $area->area_name }}</td>
                        <td class="right">{{ $area->order_count }}</td>
                        <td class="right">&#8369;{{ number_format($area->gross_sales, 2) }}</td>
                        <td class="right">{{ $area->discounts > 0 ? '-'.number_format($area->discounts, 2) : '—' }}</td>
                        <td class="right">{{ $area->vat_exemption > 0 ? '-'.number_format($area->vat_exemption, 2) : '—' }}</td>
                        @if ($areaSales->sum('event_vat') > 0)<td class="right">{{ $area->event_vat > 0 ? '+'.number_format($area->event_vat, 2) : '—' }}</td>@endif
                        <td class="right">&#8369;{{ number_format($area->total_revenue, 2) }}</td>
                        <td class="right">{{ number_format($area->percent, 0) }}%</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>{{ __('Total') }}</strong></td>
                    <td class="right"><strong>{{ $areaSales->sum('order_count') }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($areaSales->sum('gross_sales'), 2) }}</strong></td>
                    <td class="right"><strong>-{{ number_format($areaSales->sum('discounts'), 2) }}</strong></td>
                    <td class="right"><strong>-{{ number_format($areaSales->sum('vat_exemption'), 2) }}</strong></td>
                    @if ($areaSales->sum('event_vat') > 0)<td class="right"><strong>+{{ number_format($areaSales->sum('event_vat'), 2) }}</strong></td>@endif
                    <td class="right"><strong>&#8369;{{ number_format($areaSales->sum('total_revenue'), 2) }}</strong></td>
                    <td></td>
                </tr>
            </tbody>
        </table>
    @endif

    @if ($cuisineSales)
        <h3>{{ __('Sales by Cuisine') }}</h3>
        <p class="empty">{{ __('Each dish counts by its menu category\'s cuisine; together they make Net Collected.') }}</p>
        <table class="data">
            <thead>
                <tr><th>{{ __('Cuisine') }}</th><th class="right">{{ __('Item sales') }}</th><th class="right">{{ __('Net Collected') }}</th><th class="right percent-col">%</th></tr>
            </thead>
            <tbody>
                @foreach ($cuisineSales['rows'] as $row)
                    <tr>
                        <td>{{ $row['label'] }}</td>
                        <td class="right">&#8369;{{ number_format($row['item_sales'], 2) }}</td>
                        <td class="right">&#8369;{{ number_format($row['net'], 2) }}</td>
                        <td class="right">{{ number_format($row['percent'], 1) }}%</td>
                    </tr>
                @endforeach
                <tr>
                    <td><strong>{{ __('Total Restaurant Sales') }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($cuisineSales['item_sales'], 2) }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($cuisineSales['net'], 2) }}</strong></td>
                    <td></td>
                </tr>
            </tbody>
        </table>

        @if (count($cuisineSales['daily']) > 1)
            <table class="data">
                <thead>
                    <tr><th>{{ __('Date') }}</th>@foreach ($cuisineSales['rows'] as $row)<th class="right">{{ $row['label'] }}</th>@endforeach<th class="right">{{ __('Total') }}</th></tr>
                </thead>
                <tbody>
                    @foreach ($cuisineSales['daily'] as $day)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($day['date'])->format('M d, D') }}</td>
                            @foreach ($cuisineSales['rows'] as $row)<td class="right">&#8369;{{ number_format($day[$row['key']], 2) }}</td>@endforeach
                            <td class="right"><strong>&#8369;{{ number_format($day['total'], 2) }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        {{-- Dish by dish per cuisine, most sold first. --}}
        @foreach ($cuisineSales['rows'] as $row)
            <h3>{{ __(':cuisine — Dishes', ['cuisine' => $row['label']]) }}</h3>
            @if (empty($row['dishes']))
                <p class="empty">{{ __('No sales for this period.') }}</p>
            @else
                <table class="data">
                    <thead>
                        <tr><th>{{ __('Dish') }}</th><th class="right">{{ __('Qty Sold') }}</th><th class="right">{{ __('Item sales') }}</th><th class="right percent-col">%</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($row['dishes'] as $dish)
                            <tr>
                                <td>{{ $dish['name'] }}</td>
                                <td class="right">{{ $dish['weighed'] ? number_format($dish['kg'], 3).' '.__('kg') : $dish['qty'].' '.__('pc') }}</td>
                                <td class="right">&#8369;{{ number_format($dish['item_sales'], 2) }}</td>
                                <td class="right">{{ number_format($dish['percent'], 1) }}%</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endforeach
    @endif
    @endunless

    {{-- Event pricing: bills quoted VAT-exclusive, VAT added on top — its
         own section, apart from the foreign card surcharge. --}}
    @if ($taxSummary['eventVatInvoices']->isNotEmpty())
        <h3>{{ __('Event VAT — VAT-exclusive pricing') }}</h3>
        <p class="empty">{{ __('Event bills quoted without VAT: the bill, the VAT added on top, and what was paid. Not a surcharge — it is counted as VAT.') }}</p>
        <table class="data">
            <thead>
                <tr><th>{{ __('Order') }}</th><th>{{ __('Area') }}</th><th class="right">{{ __('Bill (VAT-exclusive)') }}</th><th class="right">{{ __('+ VAT') }}</th><th class="right">{{ __('Total paid') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($taxSummary['eventVatInvoices'] as $event)
                    <tr>
                        <td>{{ $event->order_number }} <span class="empty">{{ $event->invoice_number }}{{ $event->buyer_name ? ' · '.$event->buyer_name : '' }}</span></td>
                        <td>{{ $event->area_name }}</td>
                        <td class="right">&#8369;{{ number_format($event->bill, 2) }}</td>
                        <td class="right">+{{ number_format($event->vat_added, 2) }}</td>
                        <td class="right">&#8369;{{ number_format($event->total, 2) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td colspan="2"><strong>{{ __('Total') }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($taxSummary['eventVatInvoices']->sum('bill'), 2) }}</strong></td>
                    <td class="right"><strong>+{{ number_format($taxSummary['eventVatAmount'], 2) }}</strong></td>
                    <td class="right"><strong>&#8369;{{ number_format($taxSummary['eventVatInvoices']->sum('total'), 2) }}</strong></td>
                </tr>
            </tbody>
        </table>
    @endif

    {{-- Weighing is the restaurant's alone: not on a POS's own report. --}}
    @unless ($posReport)
    <h3>{{ __('Weighed Items') }}</h3>
    @if ($weighedItems->isEmpty())
        <p class="empty">{{ __('No weighed-item sales for this period.') }}</p>
    @else
        <table class="data">
            <thead>
                <tr>
                    <th>{{ __('Item') }}</th>
                    <th class="right">{{ __('Total kg') }}</th>
                    <th class="right">{{ __('Lines') }}</th>
                    <th class="right">{{ __('Total Revenue') }}</th>
                    <th class="right">{{ __('Avg Rate/kg') }}</th>
                    <th class="right">{{ __('Variance Total') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($weighedItems as $item)
                    <tr>
                        <td>{{ $item->item_name }}</td>
                        <td class="right">{{ number_format($item->total_kg, 3) }} {{ __('kg') }}</td>
                        <td class="right">{{ $item->total_lines }}</td>
                        <td class="right">&#8369;{{ number_format($item->total_revenue, 2) }}</td>
                        <td class="right">&#8369;{{ number_format($item->avg_rate_per_kilo, 2) }}</td>
                        <td class="right">{{ $item->variance_total >= 0 ? '+' : '' }}&#8369;{{ number_format($item->variance_total, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @endunless

    <p class="footer">{{ __('Generated') }} {{ now()->format('M d, Y g:i A') }}</p>
</body>
</html>
