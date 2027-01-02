{{-- Why this lead is still Unassigned — see App\Support\UnassignedReason.
     Amber = someone has to act, grey = it clears up by itself. --}}
@if($reason ?? null)
<span data-unassigned-reason title="{{ $reason['detail'] }}"
      class="inline-block shrink-0 rounded-md px-1.5 py-0.5 text-[10px] font-semibold whitespace-nowrap {{ $reason['action'] ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300' }}">{{ $reason['label'] }}</span>
@endif
