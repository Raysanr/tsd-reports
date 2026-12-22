{{-- Leads Report's Active / Inactive / All product filter + the admins' "Products"
     button. Lives inside <main>, so softRefresh keeps it current.
     Expects: $productStatus, $otherStatusLeads, $selectedTeam, $mode, $dateFrom, $dateTo. --}}
<div class="flex items-center gap-3 flex-wrap mb-3">
    <form method="GET" action="{{ route('leads-report') }}" class="flex rounded-lg border border-slate-200 dark:border-slate-700 overflow-hidden">
        <input type="hidden" name="team" value="{{ $selectedTeam }}">
        <input type="hidden" name="range" value="{{ $mode }}">
        <input type="hidden" name="date_from" value="{{ $dateFrom }}">
        <input type="hidden" name="date_to" value="{{ $dateTo }}">
        @foreach(['active' => 'Active', 'inactive' => 'Inactive', 'all' => 'All'] as $key => $label)
        <button type="submit" name="product_status" value="{{ $key }}" data-filter-btn aria-pressed="{{ $productStatus === $key ? 'true' : 'false' }}"
                class="px-3 py-1.5 text-xs font-semibold font-mono cursor-pointer transition-colors duration-200 motion-reduce:transition-none
                       {{ $productStatus === $key ? 'bg-primary text-white' : 'bg-white dark:bg-slate-900 text-slate-500 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800' }}">
            {{ $label }}
        </button>
        @endforeach
    </form>

    @if(auth()->user()?->isAtLeastAdmin())
    <button type="button" data-product-status-open
            class="px-3 py-1.5 text-xs font-semibold font-mono rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-500 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors cursor-pointer">
        Set active products
    </button>
    @endif

    @if($otherStatusLeads > 0)
    <span class="text-xs font-mono text-slate-400">
        {{ $otherStatusLeads }} {{ \Illuminate\Support\Str::plural('lead', $otherStatusLeads) }} in {{ $productStatus === 'active' ? 'inactive' : 'active' }} products not shown
    </span>
    @endif
</div>
