@php
    $total = $funnel['steps'][0];
    $share = fn ($qty) => $total['qty'] > 0 ? $qty / $total['qty'] * 100 : 0;
    $stepColors = ['all' => 'bg-slate-500', 'shipped_out' => 'bg-sky-500', 'delivered' => 'bg-green-500'];
    $td = 'border border-slate-200 dark:border-slate-700 px-4 py-2.5';
    $click = 'data-drilldown style="cursor:pointer" title="Click to see the orders"';
@endphp
@if($total['qty'] === 0)
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm py-16 text-center font-mono text-sm text-slate-400">No upsell orders for {{ $rangeLabel }}</div>
@else
<div data-dd-team="all" data-dd-endpoint="{{ route('rts-report.drilldown') }}" data-dd-date-from="{{ $dateFrom }}" data-dd-date-to="{{ $dateTo }}">
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm p-5 mb-6">
    <div class="flex items-center justify-between mb-4">
        <h2 class="text-sm font-bold text-slate-700 dark:text-slate-200 font-mono">Order Funnel</h2>
        <span class="text-xs font-mono text-slate-400">Ordered {{ $rangeLabel }}</span>
    </div>
    @foreach($funnel['steps'] as $step)
    <div class="mb-4 font-mono text-xs {{ $step['qty'] ? 'cursor-pointer' : '' }}" @if($step['qty']) {!! $click !!} data-dd-column="life-{{ $step['column'] }}" data-dd-cell-product="step" @endif>
        <div class="flex items-center justify-between mb-1 text-slate-700 dark:text-slate-200">
            <span class="font-bold">{{ $step['label'] }}</span>
            <span>{{ number_format($step['qty']) }} · ₱{{ number_format($step['amount'], 2) }} · {{ number_format($share($step['qty']), 1) }}%</span>
        </div>
        <div class="h-6 rounded bg-slate-100 dark:bg-slate-800 overflow-hidden"><div class="h-full rounded {{ $stepColors[$step['column']] }}" style="width:{{ round($share($step['qty']), 2) }}%"></div></div>
    </div>
    @endforeach
    <p class="text-xs font-mono text-slate-400">Recent orders are still moving, so a date range from a few weeks ago gives the truest delivered rate.</p>
</div>

<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm overflow-hidden">
    <div class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700 flex items-center justify-between">
        <h2 class="text-sm font-bold text-slate-700 dark:text-slate-200 font-mono">Where They Are Now</h2>
        @include('partials.table-actions', ['target' => 'rtsFunnelTable', 'name' => 'order-funnel'])
    </div>
    <div class="overflow-x-auto" id="rtsFunnelTable">
    <table class="w-full border-collapse text-xs font-mono text-slate-700 dark:text-slate-200">
        <thead><tr class="bg-slate-100 dark:bg-slate-800 uppercase text-[11px]">
            <th class="{{ $td }} text-left">Stage</th><th class="{{ $td }} text-right">Orders</th><th class="{{ $td }} text-right">Share</th><th class="{{ $td }} text-right">Sales</th>
        </tr></thead>
        <tbody>
            @foreach($funnel['stages'] as $stage)
            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800">
                <td class="{{ $td }}">{{ $stage['label'] }}</td>
                <td class="{{ $td }} text-right" @if($stage['qty']) {!! $click !!} data-dd-column="life-{{ $stage['column'] }}" @endif>{{ number_format($stage['qty']) }}</td>
                <td class="{{ $td }} text-right">{{ number_format($share($stage['qty']), 1) }}%</td>
                <td class="{{ $td }} text-right" @if($stage['qty']) {!! $click !!} data-dd-column="life-{{ $stage['column'] }}" data-dd-cell-product="amount" @endif>₱{{ number_format($stage['amount'], 2) }}</td>
            </tr>
            @endforeach
        </tbody>
        <tfoot><tr class="bg-slate-900 text-white font-bold">
            <td class="border border-slate-700 px-4 py-3 uppercase">Total</td>
            <td class="border border-slate-700 px-4 py-3 text-right">{{ number_format($total['qty']) }}</td>
            <td class="border border-slate-700 px-4 py-3 text-right">100.0%</td>
            <td class="border border-slate-700 px-4 py-3 text-right">₱{{ number_format($total['amount'], 2) }}</td>
        </tr></tfoot>
    </table>
    </div>
</div>
</div>
@endif
