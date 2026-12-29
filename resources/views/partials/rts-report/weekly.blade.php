@php
    ['week' => $week, 'before' => $before, 'trend' => $trend] = $weekly;
    $td = 'border border-slate-200 dark:border-slate-700 px-4 py-2.5';
    $card = 'bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 shadow-sm overflow-hidden';
    $pctText = fn ($v) => $v === null ? '—' : number_format($v, 1) . '%';
    $change = \App\Support\WeeklyRts::change($week, $before);
    $worse = $change && str_starts_with($change, 'up');
    $better = $change && str_starts_with($change, 'down');
    $tiles = [
        ['RTS %', $pctText($week['rts_pct']), $change ? ucfirst($change) . ' from ' . $pctText($before['rts_pct']) : 'Nothing to compare with', $worse ? 'text-rose-700 dark:text-rose-400' : ($better ? 'text-green-700 dark:text-green-400' : '')],
        ['Returned orders', number_format($week['returned']), number_format($before['returned']) . ' the week before', ''],
        ['Upsell returned', '₱' . number_format($week['amount']), '₱' . number_format($before['amount']) . ' the week before', ''],
        ['Delivered orders', number_format($week['delivered']), number_format($before['delivered']) . ' the week before', ''],
    ];
@endphp
<form method="GET" action="{{ route('rts-report', ['tab' => 'weekly']) }}" class="flex flex-wrap items-center gap-3 mb-4">
    <label for="rtsWeek" class="text-sm font-semibold text-slate-700 dark:text-slate-200">Orders placed</label>
    <select id="rtsWeek" name="week" onchange="this.form.submit()" class="rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500 cursor-pointer">
        @foreach(\App\Support\WeeklyRts::weeks() as $monday)
        <option value="{{ $monday }}" @selected($monday === $week['monday'])>{{ \App\Support\WeeklyRts::label($monday) }}</option>
        @endforeach
    </select>
    <span class="text-xs text-slate-500 dark:text-slate-400">compared with {{ $before['label'] }}</span>
</form>
@if($week['orders'] && !$week['ready'])
<p class="mb-4 rounded-lg border border-amber-300 bg-amber-50 dark:bg-amber-950/40 dark:border-amber-800 px-4 py-3 text-sm text-amber-900 dark:text-amber-200">Too early to judge: {{ number_format($week['open']) }} of {{ number_format($week['orders']) }} orders aren't finished yet, so this week's RTS % will still change.</p>
@endif

<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    @foreach($tiles as [$name, $value, $note, $color])
    <div class="{{ $card }} px-5 py-4">
        <p class="text-xs font-semibold text-slate-500 dark:text-slate-400">{{ $name }}</p>
        <p class="mt-1 text-2xl font-bold text-slate-800 dark:text-slate-100">{{ $value }}</p>
        <p class="mt-1 text-xs {{ $color ?: 'text-slate-500 dark:text-slate-400' }}">{{ $note }}</p>
    </div>
    @endforeach
</div>

@if($week['returned'])
<div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
    @foreach(['reasons' => ['Top Reasons', 'Reason', 'Share'], 'products' => ['Products With Most Returns', 'Product', 'RTS %'], 'provinces' => ['Provinces With Most Returns', 'Province', 'RTS %']] as $list => [$heading, $first, $last])
    <div class="{{ $card }}">
        <h2 class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700 text-sm font-bold text-slate-700 dark:text-slate-200 font-mono">{{ $heading }}</h2>
        <div class="overflow-x-auto" id="rtsWeek-{{ $list }}" data-dd-team="all" data-dd-endpoint="{{ route('rts-report.drilldown') }}" data-dd-date-from="{{ $week['monday'] }}" data-dd-date-to="{{ $week['to'] }}">
        <table class="w-full border-collapse text-xs font-mono text-slate-700 dark:text-slate-200">
            <thead><tr class="bg-slate-100 dark:bg-slate-800 text-[11px]">
                <th class="{{ $td }} text-left">{{ $first }}</th>
                <th class="{{ $td }} text-right">Returned</th>
                <th class="{{ $td }} text-right">Week before</th>
                <th class="{{ $td }} text-right">{{ $last }}</th>
            </tr></thead>
            <tbody>
                @foreach(\App\Support\WeeklyRts::top($week, $before, $list) as $line)
                <tr class="hover:bg-slate-50 dark:hover:bg-slate-800"
                    @if($list === 'reasons') data-drilldown data-dd-column="life-reason-{{ $line['key'] }}" style="cursor:pointer" title="Click to see the orders"
                    @elseif($list === 'products') data-drilldown data-dd-cell-product="{{ $line['key'] }}" data-dd-column="life-returns" style="cursor:pointer" title="Click to see the orders" @endif>
                    <td class="{{ $td }}">@if($list === 'products' && $line['key'])<span data-product-name data-product-real="{{ $line['name'] }}" data-product-index="{{ $loop->iteration }}">{{ $line['name'] }}</span>@else{{ $line['name'] }}@endif</td>
                    <td class="{{ $td }} text-right font-semibold">{{ $line['returned'] }}</td>
                    <td class="{{ $td }} text-right text-slate-500 dark:text-slate-400">{{ $line['was'] }}</td>
                    <td class="{{ $td }} text-right">{{ $pctText($list === 'reasons' ? $line['share'] : $line['rts_pct']) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </div>
    @endforeach
</div>
@else
<div class="{{ $card }} py-16 px-4 text-center font-mono text-sm text-slate-400">No returned upsell orders for {{ $week['label'] }}.</div>
@endif

@if($week['tsas']['rows'])
@include('partials.rts-report.tsa-returns', ['table' => $week['tsas'], 'from' => $week['monday'], 'to' => $week['to'], 'label' => $week['label']])
@endif

<div class="{{ $card }} mt-6">
    <h2 class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700 text-sm font-bold text-slate-700 dark:text-slate-200 font-mono">Last {{ count($trend) }} Weeks</h2>
    <div class="overflow-x-auto" data-scroll-shadow>
    <table class="w-full border-collapse text-xs font-mono text-slate-700 dark:text-slate-200">
        <thead><tr class="bg-slate-100 dark:bg-slate-800 text-[11px]">
            <th class="{{ $td }} text-left">Orders placed</th>
            @foreach(['Orders', 'Delivered', 'Returned', 'Not finished yet', 'RTS %'] as $heading)
            <th class="{{ $td }} text-right">{{ $heading }}</th>
            @endforeach
        </tr></thead>
        <tbody>
            @foreach($trend as $w)
            <tr class="{{ $w['monday'] === $week['monday'] ? 'font-bold' : '' }}">
                <td class="{{ $td }} whitespace-nowrap"><a class="hover:underline" href="{{ route('rts-report', ['tab' => 'weekly', 'week' => $w['monday']]) }}">{{ $w['label'] }}</a></td>
                @foreach(['orders', 'delivered', 'returned', 'open'] as $key)
                <td class="{{ $td }} text-right">{{ number_format($w[$key]) }}</td>
                @endforeach
                <td class="{{ $td }} text-right whitespace-nowrap">@if($w['orders'] && !$w['ready'])<span class="mr-2 font-normal text-amber-700 dark:text-amber-400">Too early</span>@endif{{ $pctText($w['rts_pct']) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    </div>
</div>
<p class="mt-3 text-xs text-slate-500 dark:text-slate-400">Weeks run Monday to Sunday, by the date ordered. This opens on the latest week with at least 90% of its orders finished, because returns take a week or more to come back. Numbers update every 10 minutes.</p>
