@php
    $td = 'border border-slate-200 dark:border-slate-700 px-4 py-2.5';
    $select = 'rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500 cursor-pointer max-w-full';
    $unchecked = $reasonRows->firstWhere('key', 'unchecked');
@endphp
<form method="GET" action="{{ route('rts-report', ['tab' => 'reasons']) }}" class="flex flex-wrap items-center gap-3 mb-4">
    <input type="hidden" name="date_from" value="{{ $dateFrom }}">
    <input type="hidden" name="date_to" value="{{ $dateTo }}">
    <select name="tsa" aria-label="TSA" class="{{ $select }}" onchange="this.form.submit()">
        <option value="">All TSAs</option>
        @foreach($reasonTsas as $key => $name)
        <option value="{{ $key }}" @selected($key === $reasonTsa)>{{ $name }}</option>
        @endforeach
    </select>
    <select name="product" aria-label="Product" class="{{ $select }}" onchange="this.form.submit()">
        <option value="">All products</option>
        @foreach($reasonProducts as $id => $name)
        @if($id)<option value="{{ $id }}" data-product-name data-product-real="{{ $name }}" data-product-index="{{ $loop->iteration }}" @selected($id === $reasonProduct)>{{ $name }}</option>
        @else<option value="0" @selected($reasonProduct === 0)>{{ $name }}</option>@endif
        @endforeach
    </select>
</form>
@if($unchecked)
<p class="mb-4 rounded-lg border border-amber-300 bg-amber-50 dark:bg-amber-950/40 dark:border-amber-800 px-4 py-3 text-sm text-amber-900 dark:text-amber-200">Still getting reasons from Pancake: {{ number_format($unchecked['qty']) }} returned {{ $unchecked['qty'] === 1 ? 'order' : 'orders' }} to go. This fills in on its own.</p>
@endif
@if($reasonRows->isEmpty())
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm py-16 px-4 text-center font-mono text-sm text-slate-400">No returned upsell orders for {{ $rangeLabel }}. Orders usually take a week or more to come back, so try earlier dates.</div>
@else
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm overflow-hidden">
    <div class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700 flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-sm font-bold text-slate-700 dark:text-slate-200 font-mono">Why Orders Were Returned</h2>
        <div class="flex items-center gap-3">
            <span class="text-xs font-mono text-slate-400">{{ $rangeLabel }}</span>
            @include('partials.table-actions', ['target' => 'rtsReasonTable', 'name' => 'rts-reasons'])
        </div>
    </div>
    <div class="overflow-x-auto" id="rtsReasonTable" data-scroll-shadow
         data-dd-team="all" data-dd-endpoint="{{ route('rts-report.drilldown') }}" data-dd-date-from="{{ $dateFrom }}" data-dd-date-to="{{ $dateTo }}" data-dd-product="{{ $reasonProduct }}">
    <table class="w-full border-collapse text-xs font-mono text-slate-700 dark:text-slate-200">
        <thead><tr class="bg-slate-100 dark:bg-slate-800 uppercase text-[11px]">
            <th class="{{ $td }} text-left">Reason</th>
            <th class="{{ $td }} text-right">Returned orders</th>
            <th class="{{ $td }} text-left" style="min-width:170px">Share</th>
            <th class="{{ $td }} text-right">Upsell returned</th>
        </tr></thead>
        <tbody>
            @foreach($reasonRows as $group)
            @foreach(collect([$group])->concat($group['reasons']) as $row)
            @php $main = $loop->first; @endphp
            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800 {{ $main ? 'font-semibold' : 'text-slate-500 dark:text-slate-400' }}" style="cursor:pointer" title="Click to see the {{ $row['qty'] }} order(s)"
                data-drilldown data-dd-tsa="{{ $reasonTsa }}" data-dd-column="life-reason-{{ $row['key'] }}">
                <td class="{{ $td }}" style="min-width:220px;{{ $main ? '' : 'padding-left:36px' }}">{{ $row['label'] }}</td>
                <td class="{{ $td }} text-right">{{ number_format($row['qty']) }}</td>
                <td class="{{ $td }}"><span class="flex items-center gap-2"><span style="width:44px" class="shrink-0 text-right">{{ number_format($row['share'], 1) }}%</span>@if($main)<span class="flex-1" aria-hidden="true"><span class="block rounded-r bg-rose-600" style="height:8px;width:{{ round($row['share'] / max($reasonRows->max('share'), 1) * 100, 1) }}%"></span></span>@endif</span></td>
                <td class="{{ $td }} text-right">₱{{ number_format($row['amount'], 2) }}</td>
            </tr>
            @endforeach
            @endforeach
        </tbody>
        <tfoot><tr class="bg-slate-900 text-white font-bold">
            <td class="border border-slate-700 px-4 py-3 uppercase">Total returned</td>
            <td class="border border-slate-700 px-4 py-3 text-right">{{ number_format($reasonRows->sum('qty')) }}</td>
            <td class="border border-slate-700 px-4 py-3"><span style="display:inline-block;width:44px" class="text-right">100%</span></td>
            <td class="border border-slate-700 px-4 py-3 text-right">₱{{ number_format($reasonRows->sum('amount'), 2) }}</td>
        </tr></tfoot>
    </table>
    </div>
</div>
<p class="mt-3 text-xs text-slate-500 dark:text-slate-400">Reasons come from Pancake, by the date ordered. Similar ones are grouped, with Pancake's own wording under each group. Orders still on their way back are included. Click a row to see each order with J&amp;T's own reason and how many days its delivery failed.</p>
@endif
