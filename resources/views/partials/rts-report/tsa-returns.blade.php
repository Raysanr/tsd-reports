{{-- Each TSA's return rate and main reasons (TsaReturns::table()). Needs $table, $from, $to, $label. --}}
@php
    $td = 'border border-slate-200 dark:border-slate-700 px-4 py-2.5';
    $tdTotal = 'border border-slate-700 px-4 py-3 text-right';
    $pctText = fn ($v) => $v === null ? '—' : number_format($v, 1) . '%';
@endphp
<div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm overflow-hidden mt-6">
    <div class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700 flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-sm font-bold text-slate-700 dark:text-slate-200 font-mono">Why Each TSA's Orders Came Back</h2>
        <div class="flex items-center gap-3">
            <span class="text-xs font-mono text-slate-400">{{ $label }}</span>
            @include('partials.table-actions', ['target' => 'rtsTsaReasonTable', 'name' => 'rts-reasons-per-tsa'])
        </div>
    </div>
    <div class="overflow-x-auto" id="rtsTsaReasonTable" data-sortable-table data-scroll-shadow
         data-dd-team="all" data-dd-endpoint="{{ route('rts-report.drilldown') }}" data-dd-date-from="{{ $from }}" data-dd-date-to="{{ $to }}">
    <table class="w-full border-collapse text-xs font-mono text-slate-700 dark:text-slate-200">
        <thead><tr class="bg-slate-100 dark:bg-slate-800 uppercase text-[11px]">
            <th class="{{ $td }} text-left" data-sort-key="name">TSA</th>
            <th class="{{ $td }} text-right" data-sort-key="rts_pct" title="Returned ÷ (Returned + Delivered), by amount">RTS %</th>
            <th class="{{ $td }} text-right" data-sort-key="returned">Returned orders</th>
            <th class="{{ $td }} text-right" data-sort-key="finished" title="Returned + Delivered">Finished orders</th>
            @foreach($table['reasons'] as $key => $reason)
            <th class="{{ $td }} text-right" style="min-width:130px" data-sort-key="why-{{ $key }}">{{ $reason }}</th>
            @endforeach
            <th class="{{ $td }} text-right" data-sort-key="other">All other reasons</th>
        </tr></thead>
        <tbody>
            @foreach($table['rows'] as $row)
            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800">
                <td class="{{ $td }} whitespace-nowrap" data-sort-key="name" data-sort-value="{{ $row['name'] }}"><a class="font-semibold hover:underline" title="See all of {{ $row['name'] }}'s return reasons" href="{{ route('rts-report', ['tab' => 'reasons', 'tsa' => $row['key'], 'product' => '', 'date_from' => $from, 'date_to' => $to]) }}">{{ $row['name'] }}</a></td>
                <td class="{{ $td }} text-right whitespace-nowrap {{ $row['high'] ? 'font-bold text-rose-700 dark:text-rose-400' : '' }}" data-sort-key="rts_pct" data-sort-value="{{ $row['rts_pct'] ?? -1 }}">@if($row['high'])<span class="mr-2 rounded bg-rose-100 dark:bg-rose-900/50 px-1.5 py-0.5 text-[10px]">High</span>@endif{{ $pctText($row['rts_pct']) }}</td>
                <td class="{{ $td }} text-right" data-sort-key="returned" data-sort-value="{{ $row['returned'] }}"
                    @if($row['returned']) data-drilldown style="cursor:pointer" data-dd-tsa="{{ $row['key'] }}" data-dd-column="life-returns" title="Click to see the orders" @endif>{{ number_format($row['returned']) }}</td>
                <td class="{{ $td }} text-right" data-sort-key="finished" data-sort-value="{{ $row['finished'] }}">{{ number_format($row['finished']) }}</td>
                @foreach($row['why'] as $key => $qty)
                <td class="{{ $td }} text-right" data-sort-key="why-{{ $key }}" data-sort-value="{{ $qty }}"
                    @if($qty) data-drilldown style="cursor:pointer" data-dd-tsa="{{ $row['key'] }}" data-dd-column="life-reason-{{ $key }}" title="Click to see the orders" @endif>{{ $qty }}@if($qty) <span class="text-slate-500 dark:text-slate-400">({{ round($qty / $row['returned'] * 100) }}%)</span>@endif</td>
                @endforeach
                <td class="{{ $td }} text-right" data-sort-key="other" data-sort-value="{{ $row['other'] }}">{{ $row['other'] }}@if($row['other']) <span class="text-slate-500 dark:text-slate-400">({{ round($row['other'] / $row['returned'] * 100) }}%)</span>@endif</td>
            </tr>
            @endforeach
        </tbody>
        <tfoot><tr class="bg-slate-900 text-white font-bold">
            <td class="border border-slate-700 px-4 py-3 uppercase">All TSAs</td>
            <td class="{{ $tdTotal }}">{{ $pctText($table['total']['rts_pct']) }}</td>
            <td class="{{ $tdTotal }}">{{ number_format($table['total']['returned']) }}</td>
            <td class="{{ $tdTotal }}">{{ number_format($table['total']['finished']) }}</td>
            @foreach($table['total']['why'] as $qty)
            <td class="{{ $tdTotal }}">{{ $qty }}@if($qty) ({{ round($qty / $table['total']['returned'] * 100) }}%)@endif</td>
            @endforeach
            <td class="{{ $tdTotal }}">{{ $table['total']['other'] }}@if($table['total']['other']) ({{ round($table['total']['other'] / $table['total']['returned'] * 100) }}%)@endif</td>
        </tr></tfoot>
    </table>
    </div>
</div>
<p class="mt-3 text-xs text-slate-500 dark:text-slate-400">Percentages in brackets are shares of that TSA's returned orders. "High" means {{ \App\Support\TsaReturns::HIGH_POINTS }} or more points above all TSAs together, with at least {{ \App\Support\TsaReturns::HIGH_MIN_FINISHED }} finished orders. Click a number to see the orders, or a name for all of that TSA's reasons.</p>
