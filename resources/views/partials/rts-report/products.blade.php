@php
    $fmt = fn ($v) => $v === null ? '—' : number_format($v, 2) . '%';
    $td = 'border border-slate-200 dark:border-slate-700 px-4 py-2.5';
    $cols = [
        'all'       => ['Sales', ''],
        'delivered' => ['Delivered', 'text-green-700 dark:text-green-400'],
        'returns'   => ['Returned (RTS)', 'text-rose-700 dark:text-rose-400'],
        'cancelled' => ['Canceled', 'text-orange-700 dark:text-orange-400'],
    ];
@endphp
@if($productRows->isEmpty())
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm py-16 text-center font-mono text-sm text-slate-400">No upsell orders for {{ $rangeLabel }}</div>
@else
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm overflow-hidden">
    <div class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700 flex items-center justify-between">
        <h2 class="text-sm font-bold text-slate-700 dark:text-slate-200 font-mono">Returns &amp; Cancellations per Product</h2>
        <div class="flex items-center gap-3">
            <input type="text" data-table-filter="rtsProductTable" placeholder="Filter…" aria-label="Filter products"
                   class="w-40 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 px-3 py-1.5 text-xs font-mono text-slate-800 dark:text-slate-100 placeholder-slate-400 dark:placeholder-slate-500 focus:outline-none focus:ring-2 focus:ring-yellow-500">
            <span class="text-xs font-mono text-slate-400">{{ $rangeLabel }}</span>
            @include('partials.table-actions', ['target' => 'rtsProductTable', 'name' => 'rts-per-product'])
        </div>
    </div>
    <div class="overflow-x-auto" id="rtsProductTable" data-sortable-table data-scroll-shadow
         data-dd-team="all" data-dd-endpoint="{{ route('rts-report.drilldown') }}" data-dd-date-from="{{ $dateFrom }}" data-dd-date-to="{{ $dateTo }}">
    <table class="w-full border-collapse text-xs font-mono text-slate-700 dark:text-slate-200">
        <thead><tr class="bg-slate-100 dark:bg-slate-800 uppercase text-[11px]">
            <th class="{{ $td }} text-left" data-sort-key="name">Product</th>
            <th class="{{ $td }} text-right" data-sort-key="qty">Orders</th>
            @foreach($cols as $key => [$label, $color])
            <th class="{{ $td }} text-right {{ $color }}" data-sort-key="{{ $key }}">{{ $label }}</th>
            @endforeach
            <th class="{{ $td }} text-right" data-sort-key="rts_pct" title="Returned ÷ (Returned + Delivered)">RTS %</th>
            <th class="{{ $td }} text-right" data-sort-key="cancel_pct" title="Canceled ÷ Sales">Cancel %</th>
        </tr></thead>
        <tbody>
            @foreach($productRows as $row)
            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800">
                <td class="{{ $td }}" data-sort-key="name" data-sort-value="{{ $row['name'] }}">@if($row['product_id'])<span data-product-name data-product-real="{{ $row['name'] }}" data-product-index="{{ $loop->iteration }}">{{ $row['name'] }}</span>@else{{ $row['name'] }}@endif</td>
                <td class="{{ $td }} text-right" data-sort-key="qty" data-sort-value="{{ $row['all']['qty'] }}">{{ number_format($row['all']['qty']) }}</td>
                @foreach($cols as $key => [$label, $color])
                <td class="{{ $td }} text-right {{ $color }}" data-sort-key="{{ $key }}" data-sort-value="{{ $row[$key]['amount'] }}"
                    @if($row[$key]['qty']) data-drilldown style="cursor:pointer" data-dd-cell-product="{{ $row['product_id'] }}" data-dd-column="life-{{ $key }}" title="Click to see the {{ $row[$key]['qty'] }} order(s)" @endif>₱{{ number_format($row[$key]['amount'], 2) }}</td>
                @endforeach
                <td class="{{ $td }} text-right" data-sort-key="rts_pct" data-sort-value="{{ $row['rts_pct'] ?? -1 }}">{{ $fmt($row['rts_pct']) }}</td>
                <td class="{{ $td }} text-right" data-sort-key="cancel_pct" data-sort-value="{{ $row['cancel_pct'] ?? -1 }}">{{ $fmt($row['cancel_pct']) }}</td>
            </tr>
            @endforeach
        </tbody>
        <tfoot><tr class="bg-slate-900 text-white font-bold">
            <td class="border border-slate-700 px-4 py-3 uppercase">Total</td>
            <td class="border border-slate-700 px-4 py-3 text-right">{{ number_format($productTotal['all']['qty']) }}</td>
            @foreach($cols as $key => $col)
            <td class="border border-slate-700 px-4 py-3 text-right">₱{{ number_format($productTotal[$key]['amount'], 2) }}</td>
            @endforeach
            <td class="border border-slate-700 px-4 py-3 text-right">{{ $fmt($productTotal['rts_pct']) }}</td>
            <td class="border border-slate-700 px-4 py-3 text-right">{{ $fmt($productTotal['cancel_pct']) }}</td>
        </tr></tfoot>
    </table>
    </div>
</div>
@endif
