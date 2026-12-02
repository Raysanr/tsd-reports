@extends('layouts.calls')
@section('title', 'Target Rewards')
@section('subtitle', 'Rewards a TSA can pick when they hit today’s target.')

@section('content')
{{-- Target Rewards (2026-12-02): admins add, edit, switch off or remove the
     reward choices; TSAs pick one in their Daily Target bubble once they hit
     the target. See App\Support\TargetRewards. --}}
@php
    $giftSvg = '<svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M20 12v8a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-8M2 8h20v4H2zM12 8v13M12 8S10.5 3 8 3a2.5 2.5 0 0 0 0 5h4Zm0 0s1.5-5 4-5a2.5 2.5 0 0 1 0 5h-4Z"/></svg>';
@endphp

<div class="max-w-6xl mx-auto flex flex-col gap-6">

    @if(session('success'))
    <p role="status" class="px-4 py-3 rounded-xl bg-emerald-50 text-emerald-800 text-sm font-semibold dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('success') }}</p>
    @endif
    @if($errors->any())
    <p role="alert" class="px-4 py-3 rounded-xl bg-red-50 text-red-700 text-sm font-semibold dark:bg-red-950/40 dark:text-red-300">{{ $errors->first() }}</p>
    @endif

    {{-- Master switch --}}
    <section class="relative overflow-hidden rounded-3xl p-6 sm:p-7 bg-primary-dark text-white shadow-lg shadow-primary-dark/20">
        <div class="flex items-center justify-between gap-5">
            <div class="flex items-center gap-4 min-w-0 flex-1">
                <span class="w-12 h-12 shrink-0 rounded-2xl bg-white/15 flex items-center justify-center">{!! $giftSvg !!}</span>
                <div class="min-w-0">
                    <p class="text-lg font-bold">Rewards are <span id="trState">{{ $enabled ? 'on' : 'off' }}</span></p>
                    <p class="text-sm text-white/85">When a TSA hits today’s target, their bubble asks them to pick one reward below. Switched off, they just get the normal celebration.</p>
                </div>
            </div>
            <button type="button" id="trToggle" role="switch" aria-checked="{{ $enabled ? 'true' : 'false' }}" aria-label="Rewards on or off"
                    data-url="{{ route('calls.target-rewards.toggle') }}"
                    class="relative shrink-0 w-14 h-8 rounded-full transition-colors duration-200 {{ $enabled ? 'bg-emerald-400' : 'bg-white/25' }} cursor-pointer focus-visible:outline focus-visible:outline-2 focus-visible:outline-white">
                <span class="absolute top-1 left-1 w-6 h-6 rounded-full bg-white shadow transition-transform duration-200 {{ $enabled ? 'translate-x-6' : '' }}"></span>
            </button>
        </div>
    </section>

    {{-- Choices --}}
    <section aria-labelledby="trChoicesTitle" class="flex flex-col gap-3">
        <div class="flex items-end justify-between gap-3">
            <div>
                <h2 id="trChoicesTitle" class="text-base font-bold text-ink dark:text-slate-100">Reward choices</h2>
                <p class="text-sm text-slate-600 dark:text-slate-400">Add as many as you like. A switched-off choice is hidden from TSAs but kept here.</p>
            </div>
        </div>

        <div class="grid gap-4 grid-cols-1 sm:grid-cols-2 lg:grid-cols-3">
            @foreach($rewards as $r)
            @php $left = $r->daily_stock === null ? null : max(0, $r->daily_stock - ($taken[$r->id] ?? 0)); @endphp
            <article class="group flex flex-col gap-4 p-5 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 shadow-sm transition-all duration-200 hover:-translate-y-0.5 hover:shadow-md {{ $r->active ? '' : 'opacity-60' }}" data-reward-card>
                <div class="flex items-start gap-3">
                    <span class="w-11 h-11 shrink-0 rounded-xl bg-primary/15 text-primary-dark dark:bg-primary/20 dark:text-primary flex items-center justify-center">{!! $giftSvg !!}</span>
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
                    <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                        @if($r->daily_stock === null) Unlimited @else {{ $left }} of {{ $r->daily_stock }} left today @endif
                    </span>
                    <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ $r->team ? ($teams[$r->team] ?? $r->team) : 'All TSAs' }}</span>
                </div>
                <div class="mt-auto flex items-center gap-2 pt-1">
                    <button type="button" class="tr-edit inline-flex items-center gap-1.5 h-9 px-3 rounded-lg text-sm font-semibold text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 cursor-pointer"
                            data-action="{{ route('calls.target-rewards.update', $r) }}" data-name="{{ $r->name }}" data-note="{{ $r->note }}" data-stock="{{ $r->daily_stock }}" data-team="{{ $r->team }}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m16.9 3.6 3.5 3.5L8 19.5l-4.5 1 1-4.5L16.9 3.6Z"/></svg>
                        Edit
                    </button>
                    <form method="POST" action="{{ route('calls.target-rewards.destroy', $r) }}" onsubmit="return confirm('Remove “{{ addslashes($r->name) }}”? Past picks stay in the history.')" class="ml-auto">
                        @csrf @method('DELETE')
                        <button type="submit" class="inline-flex items-center gap-1.5 h-9 px-3 rounded-lg text-sm font-semibold text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40 cursor-pointer">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m5 5v6m4-6v6"/></svg>
                            Remove
                        </button>
                    </form>
                </div>
            </article>
            @endforeach

            <button type="button" id="trAdd" class="flex flex-col items-center justify-center gap-2 min-h-[176px] p-5 rounded-2xl border-2 border-dashed border-slate-300 dark:border-slate-600 text-slate-600 dark:text-slate-300 hover:border-primary hover:text-primary-dark dark:hover:text-primary hover:bg-primary/5 dark:hover:bg-primary/10 transition-colors cursor-pointer">
                <span class="w-11 h-11 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                </span>
                <span class="text-sm font-bold">Add a reward</span>
                @if($rewards->isEmpty())<span class="text-xs text-center">e.g. Free milk tea · Leave 30 minutes early · ₱100 GCash</span>@endif
            </button>
        </div>
    </section>

    {{-- Today's picks --}}
    <section aria-labelledby="trTodayTitle" class="rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 shadow-sm">
        <div class="flex items-center justify-between gap-3 px-5 pt-5 pb-3">
            <h2 id="trTodayTitle" class="text-base font-bold text-ink dark:text-slate-100">Today’s picks</h2>
            <span class="text-sm text-slate-600 dark:text-slate-400">{{ $today->whereNull('given_at')->count() }} waiting</span>
        </div>
        @forelse($today as $c)
        <div class="flex flex-wrap items-center gap-3 px-5 py-3 border-t border-slate-100 dark:border-slate-800">
            <span class="w-9 h-9 shrink-0 rounded-full bg-primary/15 text-primary-dark dark:bg-primary/20 dark:text-primary flex items-center justify-center text-sm font-bold">{{ mb_strtoupper(mb_substr($c->tsa?->display_name ?: '?', 0, 1)) }}</span>
            <div class="min-w-0 flex-1">
                <p class="text-sm font-bold text-ink dark:text-slate-100">{{ $c->tsa?->display_name ?? 'Removed TSA' }}</p>
                <p class="text-sm text-slate-600 dark:text-slate-400">{{ $c->reward?->name ?? 'Removed reward' }} · picked {{ $c->updated_at->format('g:i A') }}</p>
            </div>
            @if($c->given_at)
                <span class="px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300 text-xs font-bold">Given {{ $c->given_at->format('g:i A') }}{{ $c->giver ? ' by ' . \Illuminate\Support\Str::before($c->giver->name, ' ') : '' }}</span>
                <form method="POST" action="{{ route('calls.target-rewards.given', $c) }}">@csrf<input type="hidden" name="given" value="0">
                    <button type="submit" class="h-9 px-3 rounded-lg text-sm font-semibold text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 cursor-pointer">Undo</button>
                </form>
            @else
                <span class="px-2.5 py-1 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300 text-xs font-bold">Waiting</span>
                <form method="POST" action="{{ route('calls.target-rewards.given', $c) }}">@csrf
                    <button type="submit" class="h-9 px-4 rounded-lg bg-ink text-white dark:bg-white dark:text-slate-900 text-sm font-semibold hover:opacity-90 cursor-pointer">Mark as given</button>
                </form>
            @endif
        </div>
        @empty
        <p class="px-5 pb-5 text-sm text-slate-600 dark:text-slate-400">No picks yet today. They show here as soon as a TSA hits the target and chooses.</p>
        @endforelse

        @if($earlier->isNotEmpty())
        <details class="border-t border-slate-100 dark:border-slate-800">
            <summary class="px-5 py-3 text-sm font-semibold text-slate-700 dark:text-slate-300 cursor-pointer select-none">Last 7 days ({{ $earlier->count() }})</summary>
            <div class="px-5 pb-4 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-slate-500 dark:text-slate-400"><th class="py-2 font-semibold">Date</th><th class="py-2 font-semibold">TSA</th><th class="py-2 font-semibold">Reward</th><th class="py-2 font-semibold">Status</th></tr></thead>
                    <tbody>
                    @foreach($earlier as $c)
                        <tr class="border-t border-slate-100 dark:border-slate-800 text-ink dark:text-slate-200">
                            <td class="py-2">{{ $c->claim_date->format('M j') }}</td>
                            <td class="py-2">{{ $c->tsa?->display_name ?? 'Removed TSA' }}</td>
                            <td class="py-2">{{ $c->reward?->name ?? 'Removed reward' }}</td>
                            <td class="py-2">{{ $c->given_at ? 'Given' : 'Not given' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </details>
        @endif
    </section>
</div>

{{-- Add / edit dialog --}}
<dialog id="trDialog" aria-labelledby="trDialogTitle" class="m-auto max-h-[calc(100vh-32px)] w-[min(460px,calc(100vw-32px))] rounded-3xl p-0 bg-white dark:bg-slate-900 text-ink dark:text-slate-100 shadow-2xl backdrop:bg-slate-900/50 backdrop:backdrop-blur-sm">
    <form id="trForm" method="POST" action="{{ route('calls.target-rewards.store') }}" class="flex flex-col gap-4 p-6">
        @csrf
        <input type="hidden" name="_method" value="POST" id="trMethod">
        <div class="flex items-center gap-3">
            <span class="w-10 h-10 rounded-xl bg-primary/15 text-primary-dark dark:bg-primary/20 dark:text-primary flex items-center justify-center">{!! $giftSvg !!}</span>
            <h3 id="trDialogTitle" class="text-lg font-bold">Add a reward</h3>
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="trName" class="text-sm font-semibold">Reward *</label>
            <input id="trName" name="name" required maxlength="80" placeholder="e.g. Free milk tea" class="h-11 px-3 rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-[15px] focus:outline-none focus:ring-2 focus:ring-primary">
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="trNote" class="text-sm font-semibold">Short note (optional)</label>
            <input id="trNote" name="note" maxlength="160" placeholder="e.g. Claim from Allaisa before 6 PM" class="h-11 px-3 rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-[15px] focus:outline-none focus:ring-2 focus:ring-primary">
        </div>
        <div class="grid grid-cols-2 gap-3">
            <div class="flex flex-col gap-1.5">
                <label for="trStock" class="text-sm font-semibold">How many a day</label>
                <input id="trStock" name="daily_stock" type="number" min="1" max="999" placeholder="Unlimited" class="h-11 px-3 rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-[15px] focus:outline-none focus:ring-2 focus:ring-primary">
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="trTeam" class="text-sm font-semibold">For</label>
                <select id="trTeam" name="team" class="h-11 px-3 rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-[15px] focus:outline-none focus:ring-2 focus:ring-primary">
                    <option value="">All TSAs</option>
                    @foreach($teams as $orderTeam => $label)<option value="{{ $orderTeam }}">{{ $label }}</option>@endforeach
                </select>
            </div>
        </div>
        <p class="text-xs text-slate-600 dark:text-slate-400">With a daily limit, the first TSAs to hit the target get it; it shows as taken for the rest that day.</p>
        <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="this.closest('dialog').close()" class="h-11 px-5 rounded-xl text-sm font-semibold bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 cursor-pointer">Cancel</button>
            <button type="submit" id="trSubmit" class="h-11 px-5 rounded-xl text-sm font-semibold text-white bg-primary-dark hover:opacity-90 cursor-pointer">Add reward</button>
        </div>
    </form>
</dialog>

<script>
(function () {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const post = (url, body, method = 'POST') => fetch(url, {
        method, credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify(body),
    }).then((r) => (r.ok ? r.json() : Promise.reject(r)));

    // Master switch
    const toggle = document.getElementById('trToggle');
    toggle?.addEventListener('click', () => {
        const on = toggle.getAttribute('aria-checked') !== 'true';
        post(toggle.dataset.url, { enabled: on }).then((d) => {
            toggle.setAttribute('aria-checked', d.enabled ? 'true' : 'false');
            toggle.classList.toggle('bg-emerald-400', d.enabled);
            toggle.classList.toggle('bg-white/25', !d.enabled);
            toggle.firstElementChild.classList.toggle('translate-x-6', d.enabled);
            document.getElementById('trState').textContent = d.enabled ? 'on' : 'off';
        }).catch(() => window.showToast?.('Could not save. Try again.', 'error'));
    });

    // Per-reward on/off
    document.querySelectorAll('.tr-active').forEach((sw) => sw.addEventListener('click', () => {
        const on = sw.getAttribute('aria-checked') !== 'true';
        post(sw.dataset.activeUrl, { active: on }, 'PATCH').then((d) => {
            sw.setAttribute('aria-checked', d.active ? 'true' : 'false');
            sw.classList.toggle('bg-emerald-500', d.active);
            sw.classList.toggle('bg-slate-300', !d.active);
            sw.firstElementChild.classList.toggle('translate-x-5', d.active);
            sw.closest('[data-reward-card]')?.classList.toggle('opacity-60', !d.active);
        }).catch(() => window.showToast?.('Could not save. Try again.', 'error'));
    }));

    // Add / edit dialog
    const dlg = document.getElementById('trDialog');
    const form = document.getElementById('trForm');
    const open = (mode, data = {}) => {
        form.action = mode === 'edit' ? data.action : @json(route('calls.target-rewards.store'));
        document.getElementById('trMethod').value = mode === 'edit' ? 'PATCH' : 'POST';
        document.getElementById('trDialogTitle').textContent = mode === 'edit' ? 'Edit reward' : 'Add a reward';
        document.getElementById('trSubmit').textContent = mode === 'edit' ? 'Save' : 'Add reward';
        document.getElementById('trName').value = data.name || '';
        document.getElementById('trNote').value = data.note || '';
        document.getElementById('trStock').value = data.stock || '';
        document.getElementById('trTeam').value = data.team || '';
        dlg.showModal();
        document.getElementById('trName').focus();
    };
    document.getElementById('trAdd')?.addEventListener('click', () => open('add'));
    document.querySelectorAll('.tr-edit').forEach((b) => b.addEventListener('click', () => open('edit', b.dataset)));
})();
</script>
@endsection
