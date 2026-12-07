{{-- One reward choice card on Target Rewards (daily or streak, 2026-12-07). --}}
@php $left = $r->daily_stock === null ? null : max(0, $r->daily_stock - ($taken[$r->id] ?? 0)); @endphp
<article class="group flex flex-col gap-4 p-5 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 shadow-sm transition-all duration-200 hover:-translate-y-0.5 hover:shadow-md {{ $r->active ? '' : 'opacity-60' }}" data-reward-card>
    <div class="flex items-start gap-3">
        @if($r->kind === 'streak')
        <span class="w-11 h-11 shrink-0 rounded-xl bg-orange-100 text-orange-600 dark:bg-orange-950/50 dark:text-orange-300 flex items-center justify-center text-xl" aria-hidden="true">🔥</span>
        @else
        <span class="w-11 h-11 shrink-0 rounded-xl bg-primary/15 text-primary-dark dark:bg-primary/20 dark:text-primary flex items-center justify-center">{!! $giftSvg !!}</span>
        @endif
        <div class="min-w-0 flex-1">
            <h3 class="text-[15px] font-bold text-ink dark:text-slate-100 break-words">{{ $r->name }}</h3>
            @if($r->note)<p class="mt-0.5 text-sm text-slate-600 dark:text-slate-400 break-words">{{ $r->note }}</p>@endif
        </div>
        <button type="button" role="switch" aria-checked="{{ $r->active ? 'true' : 'false' }}" aria-label="Offer “{{ $r->name }}” to TSAs"
                data-active-url="{{ route('calls.target-rewards.update', $r) }}"
                class="tr-active relative shrink-0 w-11 h-6 rounded-full transition-colors duration-200 {{ $r->active ? 'bg-emerald-500' : 'bg-slate-300 dark:bg-slate-600' }} cursor-pointer">
            <span class="absolute top-0.5 left-0.5 w-5 h-5 rounded-full bg-white shadow transition-transform duration-200 {{ $r->active ? 'translate-x-5' : '' }}"></span>
        </button>
    </div>
    <div class="flex flex-wrap gap-2 text-xs font-semibold">
        @if($r->kind === 'streak')
        <span class="px-2.5 py-1 rounded-full bg-orange-100 text-orange-800 dark:bg-orange-950/50 dark:text-orange-300">🔥 {{ $r->streak_days }}-day streak</span>
        @endif
        <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">
            @if($r->daily_stock === null) Unlimited @else {{ $left }} of {{ $r->daily_stock }} left today @endif
        </span>
        <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ $r->team ? ($teams[$r->team] ?? $r->team) : 'All TSAs' }}</span>
    </div>
    <div class="mt-auto flex items-center gap-2 pt-1">
        <button type="button" class="tr-edit inline-flex items-center gap-1.5 h-9 px-3 rounded-lg text-sm font-semibold text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 cursor-pointer"
                data-action="{{ route('calls.target-rewards.update', $r) }}" data-kind="{{ $r->kind }}" data-days="{{ $r->streak_days }}" data-name="{{ $r->name }}" data-note="{{ $r->note }}" data-stock="{{ $r->daily_stock }}" data-team="{{ $r->team }}">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m16.9 3.6 3.5 3.5L8 19.5l-4.5 1 1-4.5L16.9 3.6Z"/></svg>
            Edit
        </button>
        <form method="POST" action="{{ route('calls.target-rewards.destroy', $r) }}" class="ml-auto"
              data-confirm-modal="Remove “{{ $r->name }}”?" data-confirm-detail="TSAs won’t see it anymore. Past picks stay in the history." data-confirm-ok="Remove">
            @csrf @method('DELETE')
            <button type="submit" class="inline-flex items-center gap-1.5 h-9 px-3 rounded-lg text-sm font-semibold text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40 cursor-pointer">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m5 5v6m4-6v6"/></svg>
                Remove
            </button>
        </form>
    </div>
</article>
