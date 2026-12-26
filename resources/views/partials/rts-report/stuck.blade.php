@php
    $td = 'border border-slate-200 dark:border-slate-700 px-4 py-2.5';
    // Same product = same "Product N" across every group when names are anonymized.
    $productIndex = $stuckGroups->flatMap(fn ($g) => $g['rows']->pluck('product'))->filter()->unique()->values()->flip();
@endphp
<p class="mb-4 text-xs font-mono text-slate-500 dark:text-slate-400">
    Upsell orders from the last {{ \App\Support\OrderLifecycle::STUCK_LOOKBACK_DAYS }} days with no update in Pancake for too long. Any edit in Pancake (a tag or note, too) restarts the count.
</p>
@if($stuckGroups->every(fn ($g) => $g['rows']->isEmpty()))
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm py-16 text-center font-mono text-sm text-slate-400">No stuck orders</div>
@endif
@foreach($stuckGroups as $group)
@continue($group['rows']->isEmpty())
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm overflow-hidden mb-6">
    <div class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700 flex items-center justify-between">
        <h2 class="text-sm font-bold text-slate-700 dark:text-slate-200 font-mono">{{ $group['label'] }} <span class="font-normal text-slate-400">· {{ $group['days'] }}+ days</span></h2>
        <div class="flex items-center gap-3">
            <span class="text-xs font-mono text-slate-500 dark:text-slate-400">{{ number_format($group['rows']->count()) }} orders · ₱{{ number_format($group['amount'], 2) }}</span>
            <input type="text" data-table-filter="rtsStuck-{{ $loop->index }}" placeholder="Filter…" aria-label="Filter {{ $group['label'] }}"
                   class="w-40 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 px-3 py-1.5 text-xs font-mono text-slate-800 dark:text-slate-100 placeholder-slate-400 dark:placeholder-slate-500 focus:outline-none focus:ring-2 focus:ring-yellow-500">
            @include('partials.table-actions', ['target' => 'rtsStuck-' . $loop->index, 'name' => 'stuck-' . \Illuminate\Support\Str::slug($group['label'])])
        </div>
    </div>
    <div class="overflow-auto" style="max-height:420px" id="rtsStuck-{{ $loop->index }}" data-sortable-table data-scroll-shadow>
    <table class="w-full border-collapse text-xs font-mono text-slate-700 dark:text-slate-200">
        <thead><tr class="bg-slate-100 dark:bg-slate-800 uppercase text-[11px]">
            <th class="{{ $td }} text-left" data-sort-key="id">Order</th>
            <th class="{{ $td }} text-left" data-sort-key="tsa">TSA</th>
            <th class="{{ $td }} text-left" data-sort-key="product">Product</th>
            <th class="{{ $td }} text-left" data-sort-key="status">Status</th>
            <th class="{{ $td }} text-right" data-sort-key="amount">Upsell</th>
            <th class="{{ $td }} text-right" data-sort-key="ordered">Ordered</th>
            <th class="{{ $td }} text-right" data-sort-key="days">Days without update</th>
        </tr></thead>
        <tbody>
            @foreach($group['rows'] as $row)
            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800">
                <td class="{{ $td }}" data-sort-key="id" data-sort-value="{{ $row['id'] }}">{{ $row['id'] }}</td>
                <td class="{{ $td }}" data-sort-key="tsa" data-sort-value="{{ $row['tsa'] }}">{{ $row['tsa'] }}</td>
                <td class="{{ $td }}" data-sort-key="product" data-sort-value="{{ $row['product'] }}">@if($row['product'])<span data-product-name data-product-real="{{ $row['product'] }}" data-product-index="{{ $productIndex[$row['product']] + 1 }}">{{ $row['product'] }}</span>@else—@endif</td>
                <td class="{{ $td }}" data-sort-key="status" data-sort-value="{{ $row['status'] }}">{{ $row['status'] }}</td>
                <td class="{{ $td }} text-right" data-sort-key="amount" data-sort-value="{{ $row['amount'] }}">₱{{ number_format($row['amount'], 2) }}</td>
                <td class="{{ $td }} text-right whitespace-nowrap" data-sort-key="ordered" data-sort-value="{{ $row['ordered']->timestamp }}">{{ $row['ordered']->format('M j') }}</td>
                <td class="{{ $td }} text-right font-bold text-rose-700 dark:text-rose-400" data-sort-key="days" data-sort-value="{{ $row['days'] }}">{{ $row['days'] }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    </div>
</div>
@endforeach
