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

    {{-- Success / error messages come from layouts/calls (a side toast for
         success since 2026-12-07); a copy here showed them twice. --}}

    {{-- Master switches (2026-12-07: daily and streak rewards each on/off) --}}
    <div class="grid gap-4 grid-cols-1 md:grid-cols-2">
        @foreach([
            ['type' => 'daily', 'on' => $enabled, 'title' => 'Daily target rewards', 'icon' => $giftSvg, 'bg' => 'bg-primary-dark shadow-primary-dark/20',
             'text' => 'When a TSA hits today’s target, their bubble asks them to pick one reward. Off: just the normal celebration.'],
            ['type' => 'streak', 'on' => $streakEnabled, 'title' => 'Streak rewards', 'icon' => '<span class="text-xl leading-none" aria-hidden="true">🔥</span>', 'bg' => 'bg-gradient-to-br from-orange-600 to-rose-700 shadow-orange-700/20',
             'text' => 'When a TSA’s days in a row on target reach a streak you set, they pick a streak reward too.'],
        ] as $sw)
        <section class="relative overflow-hidden rounded-3xl p-6 {{ $sw['bg'] }} text-white shadow-lg">
            <div class="flex items-center justify-between gap-4">
                <div class="flex items-center gap-4 min-w-0 flex-1">
                    <span class="w-12 h-12 shrink-0 rounded-2xl bg-white/15 flex items-center justify-center">{!! $sw['icon'] !!}</span>
                    <div class="min-w-0">
                        <p class="text-lg font-bold">{{ $sw['title'] }}: <span data-tr-state>{{ $sw['on'] ? 'on' : 'off' }}</span></p>
                        <p class="text-sm text-white/90">{{ $sw['text'] }}</p>
                    </div>
                </div>
                <button type="button" role="switch" aria-checked="{{ $sw['on'] ? 'true' : 'false' }}" aria-label="{{ $sw['title'] }} on or off"
                        data-url="{{ route('calls.target-rewards.toggle') }}" data-type="{{ $sw['type'] }}"
                        class="tr-master relative shrink-0 w-14 h-8 rounded-full transition-colors duration-200 {{ $sw['on'] ? 'bg-emerald-400' : 'bg-white/25' }} cursor-pointer focus-visible:outline focus-visible:outline-2 focus-visible:outline-white">
                    <span class="absolute top-1 left-1 w-6 h-6 rounded-full bg-white shadow transition-transform duration-200 {{ $sw['on'] ? 'translate-x-6' : '' }}"></span>
                </button>
            </div>
        </section>
        @endforeach
    </div>

    {{-- Choices --}}
    <section aria-labelledby="trChoicesTitle" class="flex flex-col gap-3">
        <div class="flex items-end justify-between gap-3">
            <div>
                <h2 id="trChoicesTitle" class="text-base font-bold text-ink dark:text-slate-100">Daily target reward choices</h2>
                <p class="text-sm text-slate-600 dark:text-slate-400">Add as many as you like. A switched-off choice is hidden from TSAs but kept here.</p>
            </div>
        </div>

        <div class="grid gap-4 grid-cols-1 sm:grid-cols-2 lg:grid-cols-3">
            @foreach($rewards as $r)
                @include('calls.target-rewards._card', ['r' => $r])
            @endforeach

            <button type="button" data-tr-add="daily" class="flex flex-col items-center justify-center gap-2 min-h-[176px] p-5 rounded-2xl border-2 border-dashed border-slate-300 dark:border-slate-600 text-slate-600 dark:text-slate-300 hover:border-primary hover:text-primary-dark dark:hover:text-primary hover:bg-primary/5 dark:hover:bg-primary/10 transition-colors cursor-pointer">
                <span class="w-11 h-11 rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                </span>
                <span class="text-sm font-bold">Add a reward</span>
                @if($rewards->isEmpty())<span class="text-xs text-center">e.g. Free milk tea · Leave 30 minutes early · ₱100 GCash</span>@endif
            </button>
        </div>
    </section>

    {{-- Streak rewards (2026-12-07). Streaks are set up here on the page
         ("make it one set up only for days, outside of the modal"); each
         streak holds its own rewards. Two rewards on 3 days = the TSA picks
         one of them on day 3; one on 5 days = that's her 5-day reward. --}}
    <section aria-labelledby="trStreakTitle" class="flex flex-col gap-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="min-w-0 flex-1">
                <h2 id="trStreakTitle" class="text-base font-bold text-ink dark:text-slate-100">Streak rewards</h2>
                <p class="text-sm text-slate-600 dark:text-slate-400">Add a streak (days in a row on target), then its rewards. On the day a TSA reaches it, they pick one of that streak’s rewards, on top of the daily one.</p>
            </div>
            <form method="POST" action="{{ route('calls.target-rewards.streaks.store') }}" class="flex items-center gap-2 p-2 pl-4 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 shadow-sm">
                @csrf
                <label for="trNewStreak" class="text-sm font-semibold text-ink dark:text-slate-100">🔥 Days in a row</label>
                <input id="trNewStreak" name="days" type="number" min="2" max="60" required placeholder="3" class="h-10 w-20 px-3 rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-[15px] font-bold text-center focus:outline-none focus:ring-2 focus:ring-orange-400">
                <button type="submit" class="h-10 px-4 rounded-xl text-sm font-semibold text-white bg-gradient-to-br from-orange-600 to-rose-700 hover:opacity-90 cursor-pointer">Add streak</button>
            </form>
        </div>

        @forelse($streaks as $days => $list)
        <div class="flex flex-col gap-3 p-4 sm:p-5 rounded-3xl bg-orange-50/70 dark:bg-orange-950/15 border border-orange-200/70 dark:border-orange-900/40">
            <div class="flex flex-wrap items-center gap-3">
                <form method="POST" action="{{ route('calls.target-rewards.streaks.update', $days) }}" class="flex items-center gap-2" data-streak-days-form>
                    @csrf @method('PATCH')
                    <span class="text-lg" aria-hidden="true">🔥</span>
                    <input name="days" type="number" min="2" max="60" required value="{{ $days }}" aria-label="Days in a row for this streak" class="h-10 w-20 px-3 rounded-xl border border-slate-300 dark:border-slate-600 bg-white dark:bg-slate-800 text-[15px] font-bold text-center focus:outline-none focus:ring-2 focus:ring-orange-400">
                    <span class="text-base font-bold text-ink dark:text-slate-100">days in a row</span>
                    <button type="submit" hidden class="h-9 px-3 rounded-lg text-sm font-semibold text-white bg-ink dark:bg-white dark:text-slate-900 cursor-pointer">Save</button>
                </form>
                <span class="text-sm text-slate-600 dark:text-slate-400">
                    @if($list->isEmpty()) No reward yet @elseif($list->count() === 1) 1 reward @else {{ $list->count() }} rewards · they pick one @endif
                </span>
                <form method="POST" action="{{ route('calls.target-rewards.streaks.destroy', $days) }}" class="ml-auto"
                      data-confirm-modal="Remove the {{ $days }}-day streak?" data-confirm-detail="{{ $list->isEmpty() ? 'It has no rewards yet.' : 'Its ' . $list->count() . ' reward' . ($list->count() === 1 ? '' : 's') . ' go too. Past picks stay in the history.' }}" data-confirm-ok="Remove">
                    @csrf @method('DELETE')
                    <button type="submit" class="inline-flex items-center gap-1.5 h-9 px-3 rounded-lg text-sm font-semibold text-red-700 hover:bg-red-100/60 dark:text-red-400 dark:hover:bg-red-950/40 cursor-pointer">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m5 5v6m4-6v6"/></svg>
                        Remove streak
                    </button>
                </form>
            </div>
            <div class="grid gap-4 grid-cols-1 sm:grid-cols-2 lg:grid-cols-3">
                @foreach($list as $r)
                    @include('calls.target-rewards._card', ['r' => $r])
                @endforeach
                <button type="button" data-tr-add="streak" data-days="{{ $days }}" class="flex flex-col items-center justify-center gap-2 min-h-[150px] p-5 rounded-2xl border-2 border-dashed border-orange-300 dark:border-orange-800 text-orange-800 dark:text-orange-300 hover:bg-orange-100/60 dark:hover:bg-orange-950/30 transition-colors cursor-pointer">
                    <span class="w-10 h-10 rounded-full bg-white dark:bg-slate-800 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                    </span>
                    <span class="text-sm font-bold">Add a reward for {{ $days }} days</span>
                </button>
            </div>
        </div>
        @empty
        <p class="px-5 py-6 rounded-2xl border-2 border-dashed border-slate-300 dark:border-slate-600 text-sm text-center text-slate-600 dark:text-slate-400">No streaks yet. Type the days above (e.g. 3) and press <b>Add streak</b>, then add its rewards.</p>
        @endforelse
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
                <p class="text-sm text-slate-600 dark:text-slate-400">{{ $c->reward ? \App\Support\TargetRewards::label($c) : 'Removed reward' }} · picked {{ $c->updated_at->format('g:i A') }}</p>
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
                            <td class="py-2">{{ $c->reward ? \App\Support\TargetRewards::label($c) : 'Removed reward' }}</td>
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
        <input type="hidden" name="kind" value="daily" id="trKind">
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
        <input type="hidden" name="streak_days" id="trStreak">
        <p id="trStreakWrap" hidden class="px-3 py-2 rounded-xl bg-orange-50 text-orange-800 dark:bg-orange-950/40 dark:text-orange-300 text-sm font-semibold"></p>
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

    // Master switches: daily and streak (2026-12-07)
    document.querySelectorAll('.tr-master').forEach((sw) => sw.addEventListener('click', () => {
        const on = sw.getAttribute('aria-checked') !== 'true';
        post(sw.dataset.url, { enabled: on, type: sw.dataset.type }).then((d) => {
            sw.setAttribute('aria-checked', d.enabled ? 'true' : 'false');
            sw.classList.toggle('bg-emerald-400', d.enabled);
            sw.classList.toggle('bg-white/25', !d.enabled);
            sw.firstElementChild.classList.toggle('translate-x-6', d.enabled);
            sw.closest('section').querySelector('[data-tr-state]').textContent = d.enabled ? 'on' : 'off';
            window.showToast?.(`${sw.dataset.type === 'streak' ? 'Streak rewards' : 'Daily target rewards'} switched ${d.enabled ? 'on' : 'off'}.`, 'success');
        }).catch(() => window.showToast?.('Could not save. Try again.', 'error'));
    }));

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
        const streak = data.kind === 'streak';
        form.action = mode === 'edit' ? data.action : @json(route('calls.target-rewards.store'));
        document.getElementById('trMethod').value = mode === 'edit' ? 'PATCH' : 'POST';
        document.getElementById('trKind').value = streak ? 'streak' : 'daily';
        document.getElementById('trStreakWrap').hidden = !streak;
        document.getElementById('trStreakWrap').textContent = streak ? `🔥 For the ${data.days}-day streak` : '';
        document.getElementById('trStreak').value = streak ? (data.days || '') : '';
        document.getElementById('trDialogTitle').textContent = mode === 'edit' ? (streak ? 'Edit streak reward' : 'Edit reward') : (streak ? `Add a ${data.days}-day streak reward` : 'Add a reward');
        document.getElementById('trSubmit').textContent = mode === 'edit' ? 'Save' : 'Add reward';
        document.getElementById('trName').value = data.name || '';
        document.getElementById('trNote').value = data.note || '';
        document.getElementById('trStock').value = data.stock || '';
        document.getElementById('trTeam').value = data.team || '';
        dlg.showModal();
        document.getElementById('trName').focus();
    };
    document.querySelectorAll('[data-tr-add]').forEach((b) => b.addEventListener('click', () => open('add', { kind: b.dataset.trAdd, days: b.dataset.days })));

    // Streak days, typed right on the page: a Save button shows once changed.
    document.querySelectorAll('[data-streak-days-form]').forEach((f) => {
        const input = f.querySelector('input[name="days"]');
        const save = f.querySelector('button[type="submit"]');
        input.addEventListener('input', () => { save.hidden = input.value === input.defaultValue; });
    });
    document.querySelectorAll('.tr-edit').forEach((b) => b.addEventListener('click', () => open('edit', b.dataset)));
})();
</script>
@endsection
