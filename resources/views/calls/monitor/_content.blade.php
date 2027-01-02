{{--
    Monitor TSA's pollable content (explicit request, 2026-08-20) — split out
    from monitor.blade.php exactly like Leads' own index/_table split, so
    MonitorController::index() can return just this partial on an
    X-Table-Refresh poll (see monitor.blade.php's own inline script) without
    the toolbar/search box above it ever being touched — retyping a search
    box mid-poll would be a bad time.

    Status color classes are computed HERE, not in a PHP model/controller
    file — this app's Tailwind content scanning only covers resources/**
    (see resources/css/calls.css's @source lines), so a literal class string
    living in app/Models/TsaShift.php would never be picked up by the
    build. Same reasoning Dashboard's own $statusDot/$statusBadge closures
    already follow (dashboard.blade.php) — this is a 3rd, more granular
    variant (9 distinct statuses, not just login/logout/locked/other) since
    Monitor's whole point is telling every status apart at a glance.
--}}
@php
    $statusDotClass = fn (string $s) => match ($s) {
        \App\Models\TsaShift::STATUS_LOGIN,
        \App\Models\TsaShift::STATUS_READY_TO_CALL => 'bg-emerald-500',
        \App\Models\TsaShift::STATUS_CALLING    => 'bg-red-500',
        \App\Models\TsaShift::STATUS_WRAP_UP    => 'bg-orange-500',
        \App\Models\TsaShift::STATUS_CALL_BACKS => 'bg-teal-500',
        \App\Models\TsaShift::STATUS_BREAK      => 'bg-yellow-400',
        \App\Models\TsaShift::STATUS_LUNCH      => 'bg-amber-800',
        \App\Models\TsaShift::STATUS_COACHING   => 'bg-blue-500',
        \App\Models\TsaShift::STATUS_DNA_HUDDLE => 'bg-purple-500',
        \App\Models\TsaShift::STATUS_HUDDLE     => 'bg-sky-400',
        \App\Models\TsaShift::STATUS_OTHERS     => 'bg-slate-500',
        \App\Models\TsaShift::STATUS_LOGOUT     => 'bg-slate-300 dark:bg-slate-600',
        \App\Models\TsaShift::STATUS_LOCKED     => 'bg-red-700',
        default => 'bg-slate-400',
    };
    $statusBadgeClass = fn (string $s) => match ($s) {
        \App\Models\TsaShift::STATUS_LOGIN,
        \App\Models\TsaShift::STATUS_READY_TO_CALL => 'bg-emerald-100 dark:bg-emerald-900/40 text-emerald-700 dark:text-emerald-400',
        \App\Models\TsaShift::STATUS_CALLING    => 'bg-red-100 dark:bg-red-900/40 text-red-700 dark:text-red-400',
        \App\Models\TsaShift::STATUS_WRAP_UP    => 'bg-orange-100 dark:bg-orange-900/40 text-orange-700 dark:text-orange-400',
        \App\Models\TsaShift::STATUS_CALL_BACKS => 'bg-teal-100 dark:bg-teal-900/40 text-teal-700 dark:text-teal-400',
        \App\Models\TsaShift::STATUS_BREAK      => 'bg-yellow-100 dark:bg-yellow-900/40 text-yellow-700 dark:text-yellow-400',
        \App\Models\TsaShift::STATUS_LUNCH      => 'bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-400',
        \App\Models\TsaShift::STATUS_COACHING   => 'bg-blue-100 dark:bg-blue-900/40 text-blue-700 dark:text-blue-400',
        \App\Models\TsaShift::STATUS_DNA_HUDDLE => 'bg-purple-100 dark:bg-purple-900/40 text-purple-700 dark:text-purple-400',
        \App\Models\TsaShift::STATUS_HUDDLE     => 'bg-sky-100 dark:bg-sky-900/40 text-sky-700 dark:text-sky-400',
        \App\Models\TsaShift::STATUS_OTHERS     => 'bg-slate-100 dark:bg-slate-700 text-slate-600 dark:text-slate-300',
        \App\Models\TsaShift::STATUS_LOGOUT     => 'bg-slate-100 dark:bg-slate-700 text-slate-600 dark:text-slate-300',
        \App\Models\TsaShift::STATUS_LOCKED     => 'bg-red-100 dark:bg-red-900/40 text-red-800 dark:text-red-400',
        default => 'bg-slate-100 dark:bg-slate-700 text-slate-600 dark:text-slate-300',
    };
    $statusBorderClass = fn (string $s) => match ($s) {
        \App\Models\TsaShift::STATUS_LOGIN,
        \App\Models\TsaShift::STATUS_READY_TO_CALL => 'border-t-emerald-500',
        \App\Models\TsaShift::STATUS_CALLING    => 'border-t-red-500',
        \App\Models\TsaShift::STATUS_WRAP_UP    => 'border-t-orange-500',
        \App\Models\TsaShift::STATUS_CALL_BACKS => 'border-t-teal-500',
        \App\Models\TsaShift::STATUS_BREAK      => 'border-t-yellow-400',
        \App\Models\TsaShift::STATUS_LUNCH      => 'border-t-amber-800',
        \App\Models\TsaShift::STATUS_COACHING   => 'border-t-blue-500',
        \App\Models\TsaShift::STATUS_DNA_HUDDLE => 'border-t-purple-500',
        \App\Models\TsaShift::STATUS_HUDDLE     => 'border-t-sky-400',
        \App\Models\TsaShift::STATUS_OTHERS     => 'border-t-slate-500',
        \App\Models\TsaShift::STATUS_LOGOUT     => 'border-t-slate-300',
        \App\Models\TsaShift::STATUS_LOCKED     => 'border-t-red-700',
        default => 'border-t-slate-400',
    };

    // "3 min" below an hour, "20h 2m" at/above — same threshold and shape
    // for current-status-time, every daily-record line, and the total.
    // abs(): Carbon's diffInSeconds() returns a SIGNED value depending on
    // which of the two instants is earlier (confirmed live, 2026-08-20 —
    // an earlier version of this used max(0, ...) here instead, which
    // silently clamped every negative diff to 0 rather than surfacing that
    // the sign was wrong, making every "Current status time" read as a
    // flat 0 min regardless of how long a TSA had actually been in that
    // status).
    // Explicit request (2026-08-20): down to the second now — "24m 13s" /
    // "1h 4m 50s" instead of rounding everything down to a whole minute.
    $formatSeconds = function (int $totalSeconds) {
        $totalSeconds = abs($totalSeconds);
        $hours   = intdiv($totalSeconds, 3600);
        $minutes = intdiv($totalSeconds % 3600, 60);
        $seconds = $totalSeconds % 60;

        if ($hours > 0) {
            return "{$hours}h {$minutes}m {$seconds}s";
        }
        if ($minutes > 0) {
            return "{$minutes}m {$seconds}s";
        }
        return "{$seconds}s";
    };

    // "Daily minute record" reads correctly for the common case (today);
    // once the date picker's actually used (explicit request, 2026-08-20),
    // the label says so instead of silently showing a past/other day's
    // numbers under a heading that still says "Daily".
    $isSingleDay = $dateFrom->isSameDay($dateTo);
    $dailyRecordLabel = $isSingleDay && $dateFrom->isToday()
        ? 'Daily minute record'
        : ($isSingleDay
            ? 'Minute record — ' . $dateFrom->format('M j, Y')
            : 'Minute record — ' . $dateFrom->format('M j') . ' to ' . $dateTo->format('M j, Y'));
@endphp

<div class="mb-6 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-2xl px-5 py-3 text-sm font-mono text-slate-600 dark:text-slate-300">
    <strong class="text-slate-800 dark:text-slate-100">Automatic time tracking:</strong> every status accumulates minutes while active. This is a live view only —
    status changes happen from TSA Management or a TSA's own topbar dropdown, and show up here automatically.
    <strong class="text-slate-800 dark:text-slate-100">Calling</strong> starts the moment a lead's number is clicked, and
    <strong class="text-slate-800 dark:text-slate-100">Wrap Up</strong> starts automatically once that call ends —
    neither is ever set by hand. Wrap Up no longer auto-expires — a TSA stays in it until they pick their next status themselves.
</div>

<div class="flex flex-wrap items-center gap-x-5 gap-y-2 mb-4 text-xs font-mono font-semibold text-slate-600 dark:text-slate-300">
    @foreach(\App\Models\TsaShift::MONITOR_LEGEND_STATUSES as $s)
    <span class="flex items-center gap-1.5">
        <span class="w-2 h-2 rounded-full shrink-0 {{ $statusDotClass($s) }}"></span>
        {{ strtoupper(\App\Models\TsaShift::STATUSES[$s]['label']) }}
    </span>
    @endforeach
</div>

{{-- One equal-width column per status on wide screens (explicit request,
     2026-10-17: HUDDLE/OTHERS were wrapping alone onto a 2nd row under a
     fixed 9-col grid) — grid-flow-col + auto-cols-fr sizes to however many
     statuses MONITOR_LEGEND_STATUSES has, so adding one never re-wraps. --}}
<div class="grid grid-cols-3 sm:grid-cols-4 lg:grid-cols-6 xl:grid-cols-none xl:grid-flow-col xl:auto-cols-fr gap-3 mb-6">
    @foreach(\App\Models\TsaShift::MONITOR_LEGEND_STATUSES as $s)
    <div class="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-700 px-2 py-3 text-center">
        <p class="flex items-center justify-center gap-1.5 text-[9px] font-bold font-mono uppercase tracking-wide text-slate-400 mb-1 truncate">
            <span class="w-1.5 h-1.5 rounded-full shrink-0 {{ $statusDotClass($s) }}"></span>
            {{ \App\Models\TsaShift::STATUSES[$s]['label'] }}
        </p>
        <p class="text-xl font-bold text-slate-800 dark:text-slate-100 font-mono">{{ $statusCounts[$s] ?? 0 }}</p>
    </div>
    @endforeach
</div>

{{-- TSA Call Queue (explicit request, 2026-09-18) — a flat, scannable
     name/status/minutes table right under the status-count cards above,
     same data those cards already summarize (live $tsa->status) but
     broken out per TSA instead of only as totals. The Minutes column is
     time in the CURRENT status specifically (matches each card's own
     per-TSA "Current status time" further down this same page, not the
     Daily minute record's running total) — formatted with the same
     h/m/s $formatSeconds() every other elapsed-time readout on this page
     already uses (explicit follow-up, 2026-09-18: a bare minute count
     was showing nonsense values like "41922" for a TSA who'd been
     logged out since a much earlier day — status_changed_at that stale
     isn't wrong data, just genuinely a huge number of raw minutes; the
     h/m/s format reads sanely at any magnitude the same way "Current
     status time" already does). Ticks live client-side via the same
     generic [data-status-changed-at] + tickStatusTimes() mechanism
     monitor.blade.php's own script already drives for the per-TSA
     cards — no separate JS needed here, and no data-minutes-only flag
     anymore now that this matches that same format exactly. Only
     rendered for a picked range that includes today (same "current
     status has no meaning for a past day" reasoning the per-TSA cards
     below already apply) and only when there's at least one TSA to show
     — avoids an empty 3-column table sitting above the "No TSAs match"
     message the section below already renders for that case. --}}
@if($isSingleDay && $dateFrom->isToday() && $tsas->isNotEmpty())
<div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 overflow-hidden mb-6">
    <div class="px-5 py-3 border-b border-slate-200 dark:border-slate-700">
        <p class="text-xs font-bold font-mono uppercase tracking-wide text-slate-400">TSA Call Queue</p>
    </div>
    <table class="w-full text-sm">
        <thead>
            <tr class="bg-slate-50 dark:bg-slate-800/60 text-left">
                <th class="px-5 py-2.5 text-[10px] font-bold font-mono uppercase tracking-wide text-slate-400">TSA Name</th>
                <th class="px-5 py-2.5 text-[10px] font-bold font-mono uppercase tracking-wide text-slate-400">Status</th>
                <th class="px-5 py-2.5 text-[10px] font-bold font-mono uppercase tracking-wide text-slate-400 text-right">Minutes</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
            @foreach($tsas as $queueTsa)
            @php
                $queueSecondsElapsed = $queueTsa->status_changed_at ? now('Asia/Manila')->diffInSeconds($queueTsa->status_changed_at) : 0;
            @endphp
            <tr>
                <td class="px-5 py-3 font-semibold text-slate-800 dark:text-slate-100">{{ $queueTsa->display_name }}</td>
                <td class="px-5 py-3">
                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wide {{ $statusBadgeClass($queueTsa->status) }}">
                        <span class="w-1.5 h-1.5 rounded-full shrink-0 {{ $statusDotClass($queueTsa->status) }}"></span>
                        {{ \App\Models\TsaShift::STATUSES[$queueTsa->status]['label'] ?? $queueTsa->status }}
                    </span>
                </td>
                <td class="px-5 py-3 text-right font-bold font-mono text-slate-800 dark:text-slate-100"
                    id="queueMinutes-{{ $queueTsa->id }}" data-status-changed-at="{{ optional($queueTsa->status_changed_at)->toIso8601String() }}">
                    {{ $formatSeconds($queueSecondsElapsed) }}
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif

{{-- Lead-queue health (explicit request, 2026-08-21) — Monitor previously
     showed TSA status/time only, with zero visibility into whether any of
     them actually have leads piling up. Same date-scoped definitions
     LeadController's own Overdue/Callbacks views use (see
     MonitorController::index()'s own comment), summed here for an
     at-a-glance total rather than making a supervisor add up every card
     below by eye. Kept visually distinct from the TSA-status legend above
     it — this is about the LEADS, not who's doing what right now. --}}
@php
    // + $unassignedCallbacksDueCount (regression fix, 2026-09-17) — an
    // unassigned lead can carry a real due callback (a Pancake tag noticed
    // before anyone was ever assigned), invisible to $leadCounts' own
    // per-TSA sum below since that only ever sums KNOWN tsa_ids — see
    // MonitorController::index()'s own comment on this exact gap.
    $totalOverdueLeads   = $leadCounts->sum('overdue');
    $totalCallbacksDue   = $leadCounts->sum('callbacks') + $unassignedCallbacksDueCount;
@endphp
<div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-6">
    <div class="bg-white dark:bg-slate-900 rounded-xl border {{ $unassignedLeadsCount > 0 ? 'border-amber-300 dark:border-amber-700' : 'border-slate-200 dark:border-slate-700' }} px-4 py-3">
        <p class="text-[10px] font-bold font-mono uppercase tracking-wide text-slate-400 mb-1">Unassigned Leads</p>
        <p class="text-2xl font-bold font-mono {{ $unassignedLeadsCount > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-slate-800 dark:text-slate-100' }}">{{ $unassignedLeadsCount }}</p>
    </div>
    <div class="bg-white dark:bg-slate-900 rounded-xl border {{ $totalOverdueLeads > 0 ? 'border-red-300 dark:border-red-700' : 'border-slate-200 dark:border-slate-700' }} px-4 py-3">
        <p class="text-[10px] font-bold font-mono uppercase tracking-wide text-slate-400 mb-1">Overdue Leads</p>
        <p class="text-2xl font-bold font-mono {{ $totalOverdueLeads > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-800 dark:text-slate-100' }}">{{ $totalOverdueLeads }}</p>
    </div>
    <div class="bg-white dark:bg-slate-900 rounded-xl border {{ $totalCallbacksDue > 0 ? 'border-orange-300 dark:border-orange-700' : 'border-slate-200 dark:border-slate-700' }} px-4 py-3">
        <p class="text-[10px] font-bold font-mono uppercase tracking-wide text-slate-400 mb-1">Callbacks Due</p>
        <p class="text-2xl font-bold font-mono {{ $totalCallbacksDue > 0 ? 'text-orange-600 dark:text-orange-400' : 'text-slate-800 dark:text-slate-100' }}">{{ $totalCallbacksDue }}</p>
    </div>
</div>

{{-- TSA cards (left) + "Leads waiting" panel (right), 2026-10-26 --}}
<div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_22rem] gap-5 items-start">
<div class="min-w-0">
@if($tsas->isEmpty())
<div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 py-16 text-center text-sm font-mono text-slate-400">
    No TSAs match this search/filter.
</div>
@else
<div class="grid grid-cols-1 md:grid-cols-2 2xl:grid-cols-3 gap-5">
    @foreach($tsas as $tsa)
    @php
        $tsaSeconds = $dailyRecords[$tsa->id] ?? [];
        $statusSecondsElapsed = $tsa->status_changed_at ? now('Asia/Manila')->diffInSeconds($tsa->status_changed_at) : 0;
    @endphp
    {{-- transition-all + hover lift (explicit request, 2026-08-20) — the
         border-t color swaps status-to-status, so animating "all" (not just
         transform/shadow) means that swap eases smoothly too instead of
         snapping, on top of the same hover-lift .stat-card already uses
         elsewhere (calls.css) for a consistent feel. --}}
    <div class="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-700 border-t-4 {{ $statusBorderClass($tsa->status) }} shadow-sm p-5 transition-all duration-300 hover:-translate-y-1 hover:shadow-lg">
        <div class="flex items-start justify-between gap-3 mb-4">
            <div class="min-w-0">
                <p class="font-bold text-slate-800 dark:text-slate-100 truncate">{{ $tsa->display_name }}</p>
                <p class="text-xs text-slate-400 font-mono truncate">{{ $teamNames[$tsa->team] ?? $tsa->team }}</p>
            </div>
            {{-- Current-status badge only makes sense for TODAY (explicit
                 request, 2026-08-24) — $tsa->status/status_changed_at is
                 always the TSA's live, right-now status, with no concept of
                 "what were they doing on Aug 20" — showing it (and the
                 "Current status time"/End Call block below) next to a past
                 day's minute-record data read as if it belonged to that day,
                 when it's really just whatever they happen to be doing at
                 this exact moment regardless of which date is selected. --}}
            @if($isSingleDay && $dateFrom->isToday())
            <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wide shrink-0 {{ $statusBadgeClass($tsa->status) }}">
                <span class="w-1.5 h-1.5 rounded-full shrink-0 {{ $statusDotClass($tsa->status) }}"></span>
                {{ \App\Models\TsaShift::STATUSES[$tsa->status]['label'] ?? $tsa->status }}
            </span>
            @endif
        </div>

        @php
            $tsaLeadCounts = $leadCounts[$tsa->id] ?? ['overdue' => 0, 'callbacks' => 0, 'callbackCount' => 0, 'unansweredCount' => 0, 'callsCalled' => 0, 'leadsAssigned' => 0];
            // Same $cap/$atCap shape Leads Setup's own table already uses
            // (round-robin-setup/_table.blade.php) — kept identical here so
            // the two pages can never visually disagree about what "at cap"
            // means for the same TSA.
            $leadsCap = $tsa->daily_lead_cap;
            $leadsAtCap = $leadsCap !== null && $tsaLeadCounts['leadsAssigned'] >= $leadsCap;
        @endphp
        @if($tsaLeadCounts['overdue'] > 0 || $tsaLeadCounts['callbacks'] > 0)
        {{-- Lead-queue health pills — only shown when there's actually
             something to flag, same "quiet card, nothing to see" convention
             the rest of this page already follows (e.g. the End Call button
             below only renders while actually Calling). --}}
        <div class="flex items-center gap-2 mb-2 flex-wrap">
            @if($tsaLeadCounts['overdue'] > 0)
            <span class="inline-flex items-center gap-1 px-2 py-1 rounded-lg text-[10px] font-bold font-mono uppercase tracking-wide bg-red-50 dark:bg-red-950/30 text-red-600 dark:text-red-400 border border-red-200 dark:border-red-800">
                {{ $tsaLeadCounts['overdue'] }} Overdue
            </span>
            @endif
            @if($tsaLeadCounts['callbacks'] > 0)
            <span class="inline-flex items-center gap-1 px-2 py-1 rounded-lg text-[10px] font-bold font-mono uppercase tracking-wide bg-orange-50 dark:bg-orange-950/30 text-orange-600 dark:text-orange-400 border border-orange-200 dark:border-orange-800">
                {{ $tsaLeadCounts['callbacks'] }} Callback{{ $tsaLeadCounts['callbacks'] === 1 ? '' : 's' }} Due
            </span>
            @endif
        </div>
        @endif

        {{-- Second pill row (explicit request, 2026-09-22: "COUNT OF
             CALLBACK, UNANSWERED CALLS, LEADS CALLED") — deliberately
             separate booleans from the row above: Callback Count/
             Unanswered Calls are the BROADER "currently carries this tag"
             totals (not just due-now, see MonitorController::index()'s own
             comment on $callbackKeywordFilter/$unansweredKeywordFilter),
             so a TSA can have e.g. 8 Callback Count while the "Callbacks
             Due" pill above reads lower (or zero) if none are due yet —
             two genuinely different questions, not a duplicate display of
             the same number. Calls Called is this TSA's own click-to-call
             total for the day (LeadActivity.user_id = the viewer who
             clicked, not lead.tsa_id — see that query's own comment). --}}
        @if($tsaLeadCounts['callbackCount'] > 0 || $tsaLeadCounts['unansweredCount'] > 0 || $tsaLeadCounts['callsCalled'] > 0)
        <div class="flex items-center gap-2 mb-4 flex-wrap">
            @if($tsaLeadCounts['callbackCount'] > 0)
            <span class="inline-flex items-center gap-1 px-2 py-1 rounded-lg text-[10px] font-bold font-mono uppercase tracking-wide bg-amber-50 dark:bg-amber-950/30 text-amber-700 dark:text-amber-400 border border-amber-200 dark:border-amber-800">
                Callback Count: {{ $tsaLeadCounts['callbackCount'] }}
            </span>
            @endif
            @if($tsaLeadCounts['callsCalled'] > 0)
            <span class="inline-flex items-center gap-1 px-2 py-1 rounded-lg text-[10px] font-bold font-mono uppercase tracking-wide bg-blue-50 dark:bg-blue-950/30 text-blue-700 dark:text-blue-400 border border-blue-200 dark:border-blue-800">
                Calls Called: {{ $tsaLeadCounts['callsCalled'] }}
            </span>
            @endif
            @if($tsaLeadCounts['unansweredCount'] > 0)
            <span class="inline-flex items-center gap-1 px-2 py-1 rounded-lg text-[10px] font-bold font-mono uppercase tracking-wide bg-yellow-50 dark:bg-yellow-950/30 text-yellow-800 dark:text-yellow-500 border border-yellow-200 dark:border-yellow-800">
                Unanswered Calls: {{ $tsaLeadCounts['unansweredCount'] }}
            </span>
            @endif
        </div>
        @endif

        {{-- Leads Assigned (explicit request, 2026-09-23: "is it possible
             that can be see in the tsa monitor page how many leads they got
             every tsa like in the leads setup") — same "assigned in this
             range vs. daily cap" number Leads Setup's own table shows
             (TsaShift::leadsAssignedBetween(), see MonitorController::
             index()'s own comment), same X/Y-plus-progress-bar treatment,
             same red-once-at-cap color. Unlike the pills above, shown even
             at 0 — "this TSA got zero leads today" is itself something a
             supervisor watching this page would want to see at a glance,
             not something to hide as "nothing to flag." --}}
        <div class="mb-4">
            <p class="text-[10px] text-slate-400 font-mono uppercase tracking-wide mb-1">Leads Assigned</p>
            @if($leadsCap !== null)
            <div class="flex items-center gap-2.5">
                <div class="flex-1 h-1.5 rounded-full bg-slate-100 dark:bg-slate-800 overflow-hidden max-w-[10rem]">
                    <div class="h-full rounded-full {{ $leadsAtCap ? 'bg-red-500' : 'bg-primary' }}" style="width: {{ min(100, round($tsaLeadCounts['leadsAssigned'] / max($leadsCap, 1) * 100)) }}%"></div>
                </div>
                <span class="text-sm font-mono font-bold tabular-nums {{ $leadsAtCap ? 'text-red-600 dark:text-red-400' : 'text-slate-800 dark:text-slate-100' }}">{{ $tsaLeadCounts['leadsAssigned'] }}/{{ $leadsCap }}</span>
            </div>
            @else
            <span class="text-sm font-mono font-bold tabular-nums text-slate-800 dark:text-slate-100">{{ $tsaLeadCounts['leadsAssigned'] }}</span>
            @endif
        </div>

        @if($isSingleDay && $dateFrom->isToday())
        <div class="mb-4">
            <p class="text-[10px] text-slate-400 font-mono uppercase tracking-wide">Current status time</p>
            {{-- Ticks live client-side (explicit request, 2026-08-24) — this
                 used to only update on the 15s poll/a manual reload, visibly
                 frozen in between on a screen meant to just sit there and be
                 watched. data-status-changed-at is the one fixed point in
                 time this needs; monitor.blade.php's own tickStatusTimes()
                 recomputes "now - that" every second and reformats it with
                 the same h/m/s rules $formatSeconds() uses server-side, so
                 the two never visibly disagree — this is just what fills the
                 15s gaps between real polls, not a second source of truth. --}}
            <p id="statusTime-{{ $tsa->id }}" data-status-changed-at="{{ optional($tsa->status_changed_at)->toIso8601String() }}"
               class="text-2xl font-bold text-slate-800 dark:text-slate-100 font-mono">{{ $formatSeconds($statusSecondsElapsed) }}</p>
        </div>

        {{-- Admin-only — the page itself is open to TSAs since 2026-10-14,
             but calls.monitor.end-call stays behind role:super_admin,admin. --}}
        @if($tsa->status === \App\Models\TsaShift::STATUS_CALLING && auth()->user()?->isAtLeastAdmin())
        <form method="POST" action="{{ route('calls.monitor.end-call', $tsa) }}" class="monitor-end-call-form mb-4">
            @csrf
            <button type="submit" class="w-full flex items-center justify-center gap-1.5 text-xs font-bold font-mono uppercase tracking-wide text-red-600 dark:text-red-400 bg-red-50 dark:bg-red-950/30 border border-red-200 dark:border-red-800 rounded-lg px-3 py-2 cursor-pointer hover:bg-red-100 dark:hover:bg-red-900/40">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 4.5v5.25h5.25M19.5 19.5v-5.25h-5.25M4.5 9.75L9 5.25M19.5 14.25L15 18.75"/>
                </svg>
                End Call &rarr; Auto Wrap Up
            </button>
        </form>
        @endif
        @endif

        <div class="border-t border-slate-100 dark:border-slate-700 pt-3">
            <p class="text-[10px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wide mb-2">{{ strtoupper($dailyRecordLabel) }}</p>
            <div class="space-y-1.5">
                @foreach(\App\Models\TsaShift::MONITOR_LEGEND_STATUSES as $recStatus)
                <div class="flex items-center justify-between text-xs font-mono">
                    <span class="flex items-center gap-1.5 text-slate-600 dark:text-slate-300">
                        <span class="w-1.5 h-1.5 rounded-full shrink-0 {{ $statusDotClass($recStatus) }}"></span>
                        {{ \App\Models\TsaShift::STATUSES[$recStatus]['label'] }}
                    </span>
                    <span class="text-slate-700 dark:text-slate-200 font-semibold">{{ $formatSeconds($tsaSeconds[$recStatus] ?? 0) }}</span>
                </div>
                @endforeach
            </div>
            @php
                // Sum only the statuses actually listed above (explicit
                // request, 2026-08-20: Logout was silently included here
                // despite never having its own line item — a TSA who'd been
                // logged out all day showed a "Total tracked" that didn't
                // match anything visibly added up above it). Locked is
                // excluded the same way, for the same reason — neither
                // appears in MONITOR_LEGEND_STATUSES.
                $totalTrackedSeconds = 0;
                foreach (\App\Models\TsaShift::MONITOR_LEGEND_STATUSES as $__s) {
                    $totalTrackedSeconds += $tsaSeconds[$__s] ?? 0;
                }
            @endphp
            <div class="flex items-center justify-between text-xs font-mono font-bold border-t border-slate-100 dark:border-slate-700 mt-2 pt-2">
                <span class="text-slate-700 dark:text-slate-200">Total tracked</span>
                <span class="text-slate-800 dark:text-slate-100">{{ $formatSeconds($totalTrackedSeconds) }}</span>
            </div>
        </div>
    </div>
    @endforeach
</div>
@endif
</div>

@php
    $waitShort = function ($since) {
        if (! $since) return '—';
        $m = (int) floor(now()->diffInMinutes($since, true));
        return $m < 1 ? 'just now' : ($m < 60 ? "{$m}m" : floor($m / 60) . 'h ' . ($m % 60) . 'm');
    };
    $waitTone = function ($since) {
        $m = $since ? now()->diffInMinutes($since, true) : 0;
        return $m >= 15 ? 'bg-rose-50 text-rose-700 ring-rose-200 dark:bg-rose-500/10 dark:text-rose-300 dark:ring-rose-500/30'
            : ($m >= 5 ? 'bg-amber-50 text-amber-700 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30'
            : 'bg-emerald-50 text-emerald-700 ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/30');
    };
@endphp
<aside class="flex min-h-[24rem] flex-col xl:sticky xl:top-4 xl:h-[calc(100vh-2rem)] overflow-hidden rounded-2xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 shadow-sm" aria-label="Leads waiting">
    <div class="flex shrink-0 items-center justify-between gap-3 border-b border-slate-200 dark:border-slate-700 px-5 py-4">
        <div class="flex items-center gap-3">
            <span class="flex h-9 w-9 items-center justify-center rounded-xl {{ $waitingLeads->isNotEmpty() ? 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300' : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' }}">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </span>
            <div>
                <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">Leads waiting</h3>
                <p class="text-[11px] font-mono text-slate-500 dark:text-slate-400">Unassigned · newest first</p>
            </div>
        </div>
        <span class="inline-flex min-w-8 items-center justify-center rounded-full px-2.5 py-1 text-sm font-bold tabular-nums {{ $waitingLeadsCount > 0 ? 'bg-amber-500 text-white' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400' }}">{{ $waitingLeadsCount }}</span>
    </div>

    @if($pendingAssigneeOrders->isNotEmpty())
        {{-- Held by the lead sync until it gets an Assignee in Pancake or
             its 5 minutes are up (2026-10-29) — not a lead yet, so no link. --}}
        <div class="shrink-0 border-b border-slate-200 dark:border-slate-700">
            <p class="px-5 pt-3 pb-1 text-[11px] font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Waiting for assignee · {{ $pendingAssigneeOrders->count() }}</p>
            <ul class="max-h-60 divide-y divide-slate-100 overflow-y-auto dark:divide-slate-800">
                @foreach($pendingAssigneeOrders as $pending)
                @php $secsLeft = max(0, (int) now()->diffInSeconds($pending->release_at, false)); @endphp
                <li class="flex items-center gap-3 px-5 py-2.5">
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-semibold text-slate-700 dark:text-slate-200">{{ $pending->customer_name ?: 'Customer' }}</span>
                        <span class="mt-0.5 flex items-center gap-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                            <span class="truncate rounded-md bg-slate-100 px-1.5 py-0.5 font-medium text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ $pending->product?->display_name }}</span>
                            <span class="shrink-0 font-mono">#{{ $pending->pancake_order_id }}</span>
                        </span>
                    </span>
                    <span class="shrink-0 rounded-full bg-sky-50 px-2 py-0.5 text-[11px] font-semibold tabular-nums text-sky-700 ring-1 ring-inset ring-sky-200 dark:bg-sky-500/10 dark:text-sky-300 dark:ring-sky-500/30" title="Goes to a free TSA at {{ $pending->release_at->timezone('Asia/Manila')->format('g:i A') }}, or sooner if it gets an Assignee">{{ $secsLeft < 60 ? 'under 1m' : 'in ' . intdiv($secsLeft, 60) . 'm' }}</span>
                </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($waitingLeads->isEmpty())
        <div class="flex flex-1 flex-col items-center justify-center px-6 py-12 text-center">
            <span class="flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10 dark:text-emerald-300">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/></svg>
            </span>
            <p class="mt-3 text-sm font-semibold text-slate-700 dark:text-slate-200">No leads waiting</p>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Every new lead has a TSA.</p>
        </div>
    @else
        <ol class="min-h-0 flex-1 divide-y divide-slate-100 overflow-y-auto dark:divide-slate-800">
            @php $unassignedReasons = \App\Support\UnassignedReason::forLeads($waitingLeads); @endphp
            @foreach($waitingLeads as $i => $lead)
            <li>
                <a href="{{ route('calls.leads.show', $lead) }}" target="_blank" rel="noopener"
                   class="group flex items-center gap-3 px-5 py-3 transition hover:bg-slate-50 dark:hover:bg-slate-800/50">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-slate-100 text-[11px] font-bold tabular-nums text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ $i + 1 }}</span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-semibold text-slate-800 group-hover:text-primary dark:text-slate-100">{{ $lead->customer_name ?: 'Customer' }}</span>
                        <span class="mt-0.5 flex items-center gap-1.5 text-[11px] text-slate-500 dark:text-slate-400">
                            <span class="truncate rounded-md bg-slate-100 px-1.5 py-0.5 font-medium text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ $lead->product?->display_name }}</span>
                            <span class="shrink-0 font-mono">#{{ $lead->pancake_order_id }}</span>
                            @if($lead->high_rts)<span class="shrink-0 rounded-md bg-rose-600 px-1.5 py-0.5 text-[10px] font-bold uppercase text-white" title="Not auto-assigned — HIGH RTS customer. Assign by hand if needed.">High RTS</span>@else @include('calls.leads._unassigned-reason', ['reason' => $unassignedReasons[$lead->id] ?? null])@endif
                        </span>
                    </span>
                    <span class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums ring-1 ring-inset {{ $waitTone($lead->pancake_created_at) }}" title="Waiting since {{ $lead->pancake_created_at?->timezone('Asia/Manila')->format('g:i A') }}">{{ $waitShort($lead->pancake_created_at) }}</span>
                </a>
            </li>
            @endforeach
        </ol>
        @if($waitingLeadsCount > $waitingLeads->count())
        <p class="shrink-0 border-t border-slate-100 px-5 py-2.5 text-center text-[11px] text-slate-500 dark:border-slate-800 dark:text-slate-400">+ {{ $waitingLeadsCount - $waitingLeads->count() }} more</p>
        @endif
    @endif
</aside>
</div>
