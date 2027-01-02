{{-- Announcement bar (2026-12-04): a thin bar across the very top of every
     page (Hub and every module, all roles) while an announcement is showing
     and this person hasn't dismissed it. X / "Got it" dismisses it in this
     browser and moves to the next one; "Read more" opens the full text.
     Important ones have no X: they stay until they end or are removed
     (2026-12-04). Several rotate on their own every 10 s, paused while
     hovered or while Read more is open (2026-12-09: no arrows). TSAs who
     hit today's Daily Target are added after the posted ones as regular
     (dismissable) items, read from the shared 30 s team-total cache the
     admin target bubble already fills (TsaDailyTarget::cachedTeamTotal()).
     z-index 45 (was 55): under every z-50 modal/drawer, so a modal's
     backdrop covers the bar instead of the bar cutting off the modal's top.
     Self-contained (inline CSS + JS, no Vite bundle) so app.js pages,
     calls.js pages and the Hub all get it. Include right after <body>.
     Admins post and remove announcements from the Hub's megaphone icon. --}}
@auth
@php
    $anbItems = \App\Models\Announcement::showing()->with('author')->orderByDesc('important')->latest()->limit(10)->get()
        ->map(fn ($a) => [
            'id' => $a->id,
            'title' => $a->title,
            'body' => (string) $a->body,
            'preview' => \Illuminate\Support\Str::squish((string) $a->body),
            'important' => (bool) $a->important,
            'meta' => ($a->ends_on ? 'Ends ' . $a->ends_on->format('M j') . ' · ' : '') . 'Posted by ' . ($a->author?->name ?? 'Admin') . ' · ' . $a->created_at->diffForHumans(),
        ])->values();
    try {
        $anbTeam = \App\Support\TsaDailyTarget::cachedTeamTotal();
    } catch (\Throwable $e) {
        report($e);
        $anbTeam = null;
    }
    $anbPeso = fn ($v) => '₱' . number_format((float) $v);
    $anbHits = collect($anbTeam['rows'] ?? [])->where('hit', true)
        ->sortBy(fn ($r) => $r['hit_at'] ? \Carbon\Carbon::createFromFormat('g:i A', $r['hit_at'])->format('Hi') : '9999')
        ->map(fn ($r) => [
            'id' => 'hit-' . today()->toDateString() . '-' . $r['id'],
            'title' => ($r['first'] ? '👑 ' : '🎯 ') . $r['name'] . ' hit today\'s target!',
            'body' => $r['name'] . ' reached ' . $anbPeso($r['achieved']) . ' of a ' . $anbPeso($r['target']) . ' Daily Target' . ($r['hit_at'] ? ' at ' . $r['hit_at'] : '') . '.' . ($r['first'] ? "\nFirst on " . $r['team'] . ' to hit it today.' : ''),
            'preview' => $anbPeso($r['achieved']) . ' of ' . $anbPeso($r['target']) . ($r['hit_at'] ? ' · ' . $r['hit_at'] : ''),
            'important' => false,
            'meta' => 'Daily Target · Today',
        ]);
    // Weekly RTS summary (2026-12-29): admins only, new every Monday.
    $anbRts = null;
    if (auth()->user()->isAtLeastAdmin() && !\App\Support\DataSet::isPartners()) {
        try {
            $anbRts = \App\Support\WeeklyRts::notice();
        } catch (\Throwable $e) {
            report($e);
        }
    }
    // System alerts (2027-01-02): failed jobs, stopped syncs, page errors.
    $anbAlerts = auth()->user()->isAtLeastAdmin() ? \App\Support\SystemAlerts::barItems() : collect();
    $anbItems = $anbAlerts->concat($anbItems)->concat($anbRts ? [$anbRts] : [])->concat($anbHits)->values();
@endphp
@if($anbItems->isNotEmpty())
<style>
    :root { --anb-h: 48px; --anb-accent: var(--color-primary, var(--primary, #CA8A04)); }
    html.anb-on body { padding-top: var(--anb-h); }
    @media (max-width: 767px) { html.anb-on #sidebar { top: var(--anb-h); } }
    .anb { position: fixed; top: 0; left: 0; right: 0; z-index: 45; height: var(--anb-h); box-sizing: border-box;
        display: flex; align-items: center; gap: 12px; padding: 0 8px 0 16px; background: #0f172a; color: #e2e8f0;
        font-size: 14px; line-height: 1.2; animation: anb-in .32s cubic-bezier(.22,1,.36,1) both; }
    html.dark .anb { background: #111827; box-shadow: 0 1px 0 rgba(255,255,255,.08); }
    .anb[hidden] { display: none; }
    .anb-icon { width: 28px; height: 28px; flex: none; border-radius: 999px; background: var(--anb-accent); color: #ffffff;
        display: inline-flex; align-items: center; justify-content: center; }
    .anb-badge { flex: none; padding: 2px 7px; border-radius: 6px; background: #f43f5e; color: #ffffff; font-size: 10px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; }
    .anb-badge[hidden], .anb-x[hidden] { display: none; }
    .anb-text { flex: 0 1 auto; min-width: 0; margin: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; color: #cbd5e1; }
    .anb-text b { margin-right: 6px; color: #ffffff; font-weight: 700; }
    .anb-text.anb-swap { animation: anb-swap .26s ease-out both; }
    .anb-more { flex: none; height: 32px; padding: 0 14px; border: 0; border-radius: 999px; background: var(--anb-accent); color: #ffffff;
        font: inherit; font-size: 13px; font-weight: 700; cursor: pointer; }
    .anb-more:hover { filter: brightness(1.1); }
    .anb-x { flex: none; margin-left: auto; width: 40px; height: 40px; border: 0; border-radius: 10px; background: transparent; color: #94a3b8;
        cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
    .anb-x:hover { background: rgba(255,255,255,.08); color: #ffffff; }
    .anb :focus-visible { outline: 2px solid #ffffff; outline-offset: 2px; }
    @media (max-width: 640px) { .anb { gap: 8px; padding-left: 10px; } .anb-badge, .anb-text span { display: none; } }
    @keyframes anb-in { from { transform: translateY(-100%); } }
    @keyframes anb-swap { from { opacity: 0; transform: translateY(-4px); } }

    .anb-dlg { margin: auto; width: min(480px, calc(100vw - 32px)); box-sizing: border-box; border: 0; border-radius: 20px; padding: 24px; background: #ffffff; color: #0f172a;
        box-shadow: 0 24px 60px -18px rgba(15,23,42,.35); font-family: inherit; }
    html.dark .anb-dlg { background: #151b26; color: #f1f5f9; }
    .anb-dlg[open] { animation: anb-pop-in .32s cubic-bezier(.22,1,.36,1) both; }
    .anb-dlg[open]::backdrop { background: rgba(15,23,42,.4); animation: anb-fade-in .22s ease-out both; }
    .anb-dlg.is-closing { animation: anb-pop-out .18s ease-in both; }
    .anb-dlg.is-closing::backdrop { animation: anb-fade-out .18s ease-in both; }
    @keyframes anb-pop-in { from { opacity: 0; transform: translateY(12px) scale(.96); } }
    @keyframes anb-pop-out { to { opacity: 0; transform: translateY(8px) scale(.97); } }
    @keyframes anb-fade-in { from { opacity: 0; } }
    @keyframes anb-fade-out { to { opacity: 0; } }
    .anb-d-head { display: flex; align-items: center; gap: 10px; }
    .anb-d-meta { font-size: 13px; color: #64748b; }
    html.dark .anb-d-meta { color: #94a3b8; }
    .anb-d-x { margin: -8px -10px -8px auto; width: 40px; height: 40px; flex: none; border: 0; border-radius: 10px; background: transparent; color: #64748b;
        cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
    .anb-d-x:hover { background: rgba(148,163,184,.18); }
    .anb-dlg h2 { margin: 10px 0 10px; font-size: 24px; line-height: 1.2; font-weight: 800; letter-spacing: -0.02em; }
    .anb-d-body { margin: 0; max-height: 50vh; overflow-y: auto; font-size: 16px; line-height: 1.65; white-space: pre-line; color: #334155; }
    html.dark .anb-d-body { color: #cbd5e1; }
    .anb-d-body[hidden] { display: none; }
    .anb-d-ok { margin-top: 20px; height: 44px; padding: 0 20px; border: 0; border-radius: 12px; background: var(--anb-accent); color: #ffffff;
        font: inherit; font-size: 15px; font-weight: 700; cursor: pointer; }
    @media (prefers-reduced-motion: reduce) { .anb, .anb-text.anb-swap, .anb-dlg[open], .anb-dlg[open]::backdrop, .anb-dlg.is-closing, .anb-dlg.is-closing::backdrop { animation: none; } }
</style>
<div class="anb" id="anb" role="region" aria-label="Announcement" hidden>
    <span class="anb-icon" aria-hidden="true"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg></span>
    <span class="anb-badge" data-anb-important hidden>Important</span>
    <p class="anb-text" data-anb-text><b data-anb-title></b><span data-anb-preview></span></p>
    <button type="button" class="anb-more" data-anb-more>Read more</button>
    <button type="button" class="anb-x" data-anb-ok aria-label="Got it, hide this announcement" title="Got it"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
</div>
<dialog class="anb-dlg" id="anbRead" aria-labelledby="anbReadTitle">
    <div class="anb-d-head"><span class="anb-d-meta" data-anb-meta></span><button type="button" class="anb-d-x" data-anb-close aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>
    <h2 id="anbReadTitle" data-anb-rtitle></h2>
    <p class="anb-d-body" data-anb-rbody></p>
    <p data-anb-rlink hidden style="margin:16px 0 0"><a style="color:inherit;font-weight:700;text-decoration:underline"></a></p>
    <button type="button" class="anb-d-ok" data-anb-rok>Got it</button>
</dialog>
<script id="anbData" type="application/json">@json($anbItems)</script>
<script>
(function () {
    const bar = document.getElementById('anb');
    const dlg = document.getElementById('anbRead');
    let items = [];
    try { items = JSON.parse(document.getElementById('anbData').textContent || '[]'); } catch (_) {}
    const KEY = 'hub.ackAnnouncements';
    const load = (k) => { try { return (JSON.parse(localStorage.getItem(k) || '[]') || []).map(String); } catch (_) { return []; } };
    // Only X / "Got it" in this bar counts (2026-12-04: opening one on the
    // old Hub board no longer hides it here).
    const acked = load(KEY);
    const save = () => { try { localStorage.setItem(KEY, JSON.stringify(acked.slice(-300))); } catch (_) {} };
    const smooth = !matchMedia('(prefers-reduced-motion: reduce)').matches;
    const q = (s) => bar.querySelector(s);
    let current = null;
    let idx = 0;

    // Important ones can't be dismissed, so they always stay in the list.
    const render = (swap) => {
        const left = items.filter((a) => a.important || !acked.includes(String(a.id)));
        if (!left.length) { current = null; return false; }
        idx = (idx + left.length) % left.length;
        current = left[idx];
        q('[data-anb-title]').textContent = current.title;
        q('[data-anb-preview]').textContent = current.preview;
        q('[data-anb-important]').hidden = !current.important;
        q('[data-anb-ok]').hidden = current.important;
        dlg.querySelector('[data-anb-rok]').textContent = current.important ? 'Close' : 'Got it';
        if (swap && smooth) { const t = q('[data-anb-text]'); t.classList.remove('anb-swap'); void t.offsetWidth; t.classList.add('anb-swap'); }
        return true;
    };
    // Shown before the page paints, so nothing jumps.
    if (!render(false)) return;
    bar.hidden = false;
    document.documentElement.classList.add('anb-on');

    const hideBar = () => {
        const done = () => { bar.hidden = true; document.documentElement.classList.remove('anb-on'); };
        if (!smooth) { done(); return; }
        bar.animate([{ transform: 'translateY(0)' }, { transform: 'translateY(-100%)' }], { duration: 220, easing: 'ease-in' }).onfinish = done;
    };
    const ack = () => {
        if (!current || current.important) return;
        acked.push(String(current.id));
        save();
        if (!render(true)) hideBar();
    };
    const closeDlg = (then) => {
        if (!dlg.open || dlg.classList.contains('is-closing')) return;
        const done = () => { dlg.close(); dlg.classList.remove('is-closing'); if (then) then(); };
        if (!smooth) { done(); return; }
        dlg.classList.add('is-closing');
        setTimeout(done, 180);
    };
    q('[data-anb-ok]').addEventListener('click', ack);
    // Auto-rotate every 10 s (2026-12-09), held while the pointer or focus
    // is on the bar or Read more is open, so nothing changes under a click.
    let hold = false;
    bar.addEventListener('mouseenter', () => { hold = true; });
    bar.addEventListener('mouseleave', () => { hold = false; });
    bar.addEventListener('focusin', () => { hold = true; });
    bar.addEventListener('focusout', () => { hold = false; });
    setInterval(() => {
        if (hold || dlg.open || bar.hidden || document.hidden) return;
        const before = current;
        idx += 1;
        if (render(false) && current !== before) render(true);
    }, 10000);
    q('[data-anb-more]').addEventListener('click', () => {
        if (!current) return;
        dlg.querySelector('[data-anb-meta]').textContent = current.meta;
        dlg.querySelector('[data-anb-rtitle]').textContent = current.title;
        const b = dlg.querySelector('[data-anb-rbody]');
        b.textContent = current.body;
        b.hidden = !current.body;
        const link = dlg.querySelector('[data-anb-rlink]');
        link.hidden = !current.url;
        if (current.url) { link.firstElementChild.href = current.url; link.firstElementChild.textContent = current.link; }
        dlg.classList.remove('is-closing');
        dlg.showModal();
    });
    dlg.querySelector('[data-anb-rok]').addEventListener('click', () => closeDlg(current && current.important ? null : ack));
    dlg.addEventListener('cancel', (e) => { e.preventDefault(); closeDlg(); });
    dlg.addEventListener('click', (e) => {
        if (e.target.closest('[data-anb-close]')) { closeDlg(); return; }
        if (e.target !== dlg) return;
        const r = dlg.getBoundingClientRect();
        if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) closeDlg();
    });
})();
</script>
@endif
@endauth
