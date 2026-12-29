import './bootstrap';

// ─── Dark mode toggle ────────────────────────────────────────────────────────
// The actual dark/light class is applied by an inline <head> script (before
// paint, to avoid a flash of the wrong theme) — this just wires up the button
// to flip it after load and persist the explicit choice. Once a user has
// toggled at all, that stored choice always wins over the OS preference on
// every future load (see the inline script in layouts/app.blade.php).
(function () {
    const toggle  = document.getElementById('themeToggle');
    const sunIcon = document.getElementById('themeIconSun');
    const moonIcon = document.getElementById('themeIconMoon');
    if (!toggle) return;

    function syncIcon() {
        const isDark = document.documentElement.classList.contains('dark');
        sunIcon?.classList.toggle('hidden', !isDark);
        moonIcon?.classList.toggle('hidden', isDark);
    }
    syncIcon();

    toggle.addEventListener('click', () => {
        const isDark = document.documentElement.classList.toggle('dark');
        localStorage.setItem('theme', isDark ? 'dark' : 'light');
        syncIcon();
    });
})();

// ─── Reload button ───────────────────────────────────────────────────────────
// Global, every page (layouts/app.blade.php) — a quick client-side refresh of
// the current view via softRefresh, with no outbound Pancake POS call (unlike
// Dashboard's Sync button, which is a real, slower sync). Wired here rather
// than per-page since softRefresh itself isn't defined until below — this
// listener just needs to exist once, globally.
(function () {
    const btn = document.getElementById('reloadBtn');
    if (!btn) return;

    btn.addEventListener('click', () => {
        const icon = document.getElementById('reloadIcon');
        btn.disabled = true;
        icon.classList.add('animate-spin');

        window.softRefresh(window.location.href, { showLoading: true })
            .then((ok) => { if (!ok) window.location.reload(); })
            .finally(() => { btn.disabled = false; icon.classList.remove('animate-spin'); });
    });
})();

// ─── Soft refresh ────────────────────────────────────────────────────────────
// Fetches a page and swaps only <main>'s content in place — no full navigation,
// so there's no white flash, no scroll loss, and header controls (date picker,
// sync button, product dropdown) keep their state and listeners.
//
// Script re-execution is opt-in via [data-rerun] (e.g. the Analytics chart
// inits, whose canvases live inside the swapped region): re-running the whole
// scripts stack would double-bind header controls that were never replaced.
// Re-run scripts are taken from the freshly fetched document, so any @json
// data baked into them is current, not stale.
// Explicit request, 2026-08-27, root-caused on Insights: a slow response
// (real production data can take several seconds to compute) plus a form
// whose hidden fields carry the CURRENT filter state meant that clicking a
// second filter/tab before the first request finished sent the OLD, still-
// on-page hidden value — a fast double-click silently discarded the first
// click's choice, looking like "the filter resets." abortController lets a
// NEW call cancel whatever's still in flight; requestGeneration is the
// belt-and-suspenders check for the rare case a stale request's .then()
// still fires after abort (or on a browser that ignores the abort) — either
// way, only the MOST RECENTLY STARTED call is ever allowed to swap <main> or
// pushState, so the last click always wins regardless of response order.
let softRefreshAbortController = null;
let softRefreshGeneration = 0;

window.softRefresh = async function (url = window.location.href, { pushUrl = false, showLoading = false } = {}) {
    softRefreshAbortController?.abort();
    const abortController = (softRefreshAbortController = new AbortController());
    const generation = ++softRefreshGeneration;

    // showLoading is opt-in: the silent 2-minute background refresh (below)
    // deliberately stays invisible, but a user-initiated filter change (team,
    // product, date range) should never look frozen for the length of the
    // round-trip — #loadingOverlay (layouts/app.blade.php, a sibling of <main>
    // so the innerHTML swap below never wipes it out) covers the table until
    // this resolves either way.
    const overlay = showLoading ? document.getElementById('loadingOverlay') : null;
    overlay?.classList.remove('hidden');
    try {
        const res = await fetch(url, {
            headers: { 'X-Soft-Refresh': '1' },
            credentials: 'same-origin',
            signal: abortController.signal,
        });

        // A newer call already started (and possibly already applied its own
        // swap) while this one was in flight — this response is stale no
        // matter what it contains. Report success (true) rather than false:
        // this wasn't a real failure, and the caller's own fallback
        // (window.location.href = url) would otherwise incorrectly navigate
        // to THIS call's now-outdated url.
        if (generation !== softRefreshGeneration) return true;

        // A redirect to another page (e.g. session expired → /login) can't be
        // swapped in place — report failure so callers fall back to a real
        // navigation, which handles the redirect properly.
        if (!res.ok) return false;
        if (res.redirected && new URL(res.url).pathname !== new URL(url, window.location.href).pathname) return false;

        const html    = await res.text();
        const doc     = new DOMParser().parseFromString(html, 'text/html');
        const newMain = doc.querySelector('main');
        const main    = document.querySelector('main');
        if (!newMain || !main) return false;

        if (pushUrl && url !== window.location.href) history.pushState({}, '', url);
        document.title = doc.title;

        // The page heading + subtitle live in <header>, OUTSIDE the <main> swapped
        // below — without this they'd go stale (e.g. TSA Performance still titled
        // with yesterday's date after the picker changed it, making two pages showing
        // identical data look like they disagree).
        for (const sel of ['header h1', 'header h1 + p']) {
            const fresh = doc.querySelector(sel);
            const current = document.querySelector(sel);
            if (fresh && current) current.textContent = fresh.textContent;
        }

        // Nothing changed → skip the swap entirely (avoids needless chart
        // redraws on the 2-minute background refresh).
        if (newMain.innerHTML === main.innerHTML) return true;

        // Preserve every scroll position, not just the page's own: cards with
        // their own scrollbox (e.g. the Orders list capped at 60vh) and wide
        // tables scrolled horizontally would otherwise snap back to top/left
        // on swap. Containers are re-found in the new content by tag + class +
        // occurrence order — the page structure is identical between refreshes
        // of the same URL, only the data inside changes.
        const keyOf = (el) => el.tagName + '|' + (el.className || '');
        const savedScrolls = [];
        for (const el of main.querySelectorAll('*')) {
            if (el.scrollTop || el.scrollLeft) {
                const key = keyOf(el);
                const idx = [...main.querySelectorAll(el.tagName)].filter(s => keyOf(s) === key).indexOf(el);
                savedScrolls.push({ key, idx, top: el.scrollTop, left: el.scrollLeft });
            }
        }

        const scrollTop = main.scrollTop;

        // Crossfade the swap (150ms out, 150ms in) instead of an instant snap —
        // content replacement should read as one continuous transition, not a
        // jump cut. Skipped entirely under prefers-reduced-motion.
        const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (!reduceMotion) {
            main.style.transition = 'opacity 150ms ease-out';
            main.style.opacity = '0';
            await new Promise((r) => setTimeout(r, 150));
        }

        main.innerHTML = newMain.innerHTML;
        main.scrollTop = scrollTop;

        for (const { key, idx, top, left } of savedScrolls) {
            const el = [...main.querySelectorAll(key.split('|')[0])].filter(s => keyOf(s) === key)[idx];
            if (el) { el.scrollTop = top; el.scrollLeft = left; }
        }

        // Header controls (team/tab filter buttons, etc.) live in
        // @push('topbar-right') — outside <main> — so their server-computed
        // active/inactive classes go stale here since only <main> was just
        // swapped. Sync each one from the freshly fetched document by matching
        // name+value (never by replacing the node, so listeners stay intact).
        // Covers back/forward and any refresh triggered by something other
        // than clicking the button itself (Sync, date picker, auto-refresh).
        doc.querySelectorAll('[data-filter-btn]').forEach((fresh) => {
            const current = document.querySelector(
                `[data-filter-btn][name="${fresh.name}"][value="${fresh.value}"]`
            );
            if (current) current.className = fresh.className;
        });

        // TSA Performance's product dropdown can't use the name+value className
        // copy above: switching TEAM changes which PRODUCTS exist at all (SH
        // Naturals vs Eyecare have entirely different catalogs), so the stale
        // panel doesn't just have wrong highlighting — it lists the wrong
        // team's products outright, with no matching value to sync onto.
        // Replace the whole panel's contents instead. Safe to do even though
        // it discards the existing button nodes: their submit handling is a
        // single delegated document-level 'submit' listener (added once, up
        // top), not a per-button listener, so nothing is lost — and the panel
        // container itself (referenced by the dropdown's own open/close toggle
        // script, run once at initial load) is never replaced, just its innerHTML.
        const freshProductPanel = doc.querySelector('#productPanel');
        const currentProductPanel = document.querySelector('#productPanel');
        if (freshProductPanel && currentProductPanel) currentProductPanel.innerHTML = freshProductPanel.innerHTML;

        // Same staleness problem as [data-filter-btn] above, but for the Sync button
        // itself (dashboard.blade.php, also in @push('topbar-right') outside <main>)
        // — its red/yellow background, title and aria-label reflect $stats['sync_stale']
        // as of the ORIGINAL page load. A successful sync just bumped last_synced,
        // which the freshly-fetched document already reflects correctly (it's a real
        // server render) — this just copies that fresh state onto the live button so
        // its "stale" warning clears without a full reload. No-op on any page that
        // doesn't have a #syncBtn (every page except the Dashboard).
        const freshSyncBtn = doc.querySelector('#syncBtn');
        const currentSyncBtn = document.querySelector('#syncBtn');
        if (freshSyncBtn && currentSyncBtn) {
            currentSyncBtn.className = freshSyncBtn.className;
            currentSyncBtn.title = freshSyncBtn.title;
            currentSyncBtn.setAttribute('aria-label', freshSyncBtn.getAttribute('aria-label'));
        }

        // Same staleness problem, but for the product dropdown's own trigger
        // label (TSA Performance) — it reads $selectedProduct on the ORIGINAL
        // page load, so picking a product from the panel (whose whole contents
        // were just replaced above) left the trigger itself still reading
        // "All Products" (or whatever was selected before) since it's outside
        // <main> and nothing was copying its text over.
        //
        // innerHTML, not textContent (2026-10-09 fix) — the label can itself
        // contain a [data-product-name] span (the product-name anonymizer's
        // own markup, when a real product is selected) whose data-product-real/
        // data-product-index attributes a plain textContent copy would
        // silently discard, leaving a bare text node the anonymizer's own
        // page:refreshed listener (fired right after this, see below) has
        // nothing to re-process — confirmed live: toggling ALL↔a team while
        // anonymized left this ONE label showing the real name even though
        // every [data-product-name] span inside <main> correctly re-masked.
        const freshProductLabel = doc.querySelector('#productTriggerLabel');
        const currentProductLabel = document.querySelector('#productTriggerLabel');
        if (freshProductLabel && currentProductLabel) currentProductLabel.innerHTML = freshProductLabel.innerHTML;

        // Same staleness problem, but for the topbar filter form's hidden
        // fallback fields (team, product, range, ...) — these carry the actual
        // VALUE a later submit through a different control (e.g. the date
        // picker's Apply) will send, not just its visual state. Only <main>'s
        // content was just swapped, so a hidden field living in the topbar
        // still holds whatever it had at initial page load — meaning after
        // clicking e.g. "Eyecare" (which only updates the button's className
        // via the sync above, not this field), applying a date filter would
        // silently resubmit the ORIGINAL team instead of the one currently
        // selected. Skip anything inside <main> — that content is already
        // fresh from the innerHTML swap above.
        document.querySelectorAll('input[type="hidden"][name]').forEach((current) => {
            if (main.contains(current)) return;
            const fresh = doc.querySelector(`input[type="hidden"][name="${current.name}"]`);
            if (fresh) current.value = fresh.value;
        });

        doc.querySelectorAll('script[data-rerun]').forEach((orig) => {
            const s = document.createElement('script');
            s.textContent = orig.textContent;
            document.body.appendChild(s);
            s.remove();
        });

        if (!reduceMotion) main.style.opacity = '1';
        document.dispatchEvent(new CustomEvent('page:refreshed'));
        return true;
    } catch (err) {
        // A newer call aborted THIS fetch (see abortController above) —
        // that's a deliberate supersession, not a real failure. Returning
        // false here would make the caller's own fallback (window.location.
        // href = url) navigate to this call's now-stale url, undoing
        // whatever the newer call already did. true = "nothing more to do,"
        // same as the generation check above.
        if (err?.name === 'AbortError') return true;
        return false;
    } finally {
        // Only the CURRENT generation's overlay/button state is this call's
        // to clean up — an aborted older call's finally would otherwise hide
        // the overlay (and, via the submit handler's own finally, re-enable
        // filter buttons) while a newer call is still genuinely in flight.
        if (generation === softRefreshGeneration) overlay?.classList.add('hidden');
    }
};

// ─── Silent auto-refresh ─────────────────────────────────────────────────────
// Pages showing "today" opt in by rendering partials/live-indicator.blade.php
// (the hidden #liveRefreshMarker). Refreshes in place every 2 minutes so
// background-synced changes appear on their own — no visible reload, no
// scroll loss. Hidden tabs skip the tick; they catch up when next viewed.
(function () {
    if (!document.getElementById('liveRefreshMarker')) return;

    setInterval(() => {
        if (document.hidden) return;
        window.softRefresh();
    }, 120000);
})();

// ─── GET filter forms → soft refresh ─────────────────────────────────────────
// Every report's topbar filter (team buttons, product dropdown, Load, the date
// picker's Apply) is a GET form submit. Intercept those and swap content in
// place instead of navigating; the URL still updates (pushState) so reload,
// back button and bookmarks behave exactly as before. POST forms (login,
// settings, CRUD) are untouched. Falls back to a real navigation on any error.
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.method.toLowerCase() !== 'get') return;

    // Instant feedback: flip the clicked filter button's active state right
    // away rather than waiting on the fetch — a state change should never
    // sit frozen for the length of a network round-trip. softRefresh's
    // header-sync (above) reconciles this against the server's actual
    // response once it lands, so it's always eventually correct too.
    const submitter = e.submitter;
    if (submitter?.hasAttribute('data-filter-btn')) {
        const activeClasses   = ['bg-primary', 'text-white'];
        const inactiveClasses = ['bg-white', 'text-slate-500', 'hover:bg-slate-50'];
        form.querySelectorAll(`[data-filter-btn][name="${submitter.name}"]`).forEach((btn) => {
            const isNowActive = btn === submitter;
            btn.classList.remove(...(isNowActive ? inactiveClasses : activeClasses));
            btn.classList.add(...(isNowActive ? activeClasses : inactiveClasses));
        });
    }

    // A clicked filter button (e.g. a team tab) and the form's own hidden
    // same-name fallback field (kept so OTHER submits, like the date picker's
    // Apply, don't drop the current team) both end up in this FormData — the
    // button's value is appended after the stale hidden one, so the LAST
    // occurrence is always the correct new value. Query-string duplicates
    // resolve the same way server-side, but leaving both in the URL is
    // confusing to read and fragile to rely on — collapse to one value per key.
    const rawParams = new URLSearchParams(new FormData(form, e.submitter || undefined));
    const params = new URLSearchParams();
    for (const [key, value] of rawParams) params.set(key, value);
    const query  = params.toString();
    const url    = form.action.split('?')[0] + (query ? '?' + query : '');

    // Disable every filter control on the page (not just this form's) for
    // the duration of this request — explicit request, 2026-08-27, root-
    // caused on Insights: with real production data a filter response can
    // take several seconds, and clicking a SECOND filter/tab before the
    // first one landed captured that second submit's hidden fields (team,
    // date, ...) straight off the still-stale, not-yet-synced DOM — sending
    // the OLD value and silently discarding the first click. Looked exactly
    // like "the filter resets." Disabling closes that window entirely: a
    // second click physically can't submit until this one's result (or its
    // fallback navigation) is fully applied and hidden fields are current
    // again. softRefresh's own last-click-wins guard (abort + generation
    // check) is the second layer, for the rare case a click still lands in
    // the gap between the fetch settling and this handler re-enabling.
    const filterBtns = document.querySelectorAll('[data-filter-btn]');
    filterBtns.forEach((btn) => { btn.disabled = true; btn.classList.add('opacity-60', 'cursor-wait'); });

    e.preventDefault();
    const pending = window.softRefresh(url, { pushUrl: true, showLoading: true });
    // Captured AFTER calling softRefresh (not before): its generation counter
    // increments synchronously before its first await, so by the time the
    // call above returns a pending promise, softRefreshGeneration already
    // reflects THIS click. If a NEWER click starts before this one settles,
    // softRefreshGeneration will have moved on again by the time this
    // .finally() runs — skipping the re-enable here defers it to whichever
    // click is actually last, so buttons never flip back to clickable while
    // a genuinely newer request is still in flight (which would reopen the
    // exact stale-hidden-field race this disabling exists to close).
    const mySubmitGeneration = softRefreshGeneration;
    pending.then((ok) => {
        if (!ok) window.location.href = url;
    }).finally(() => {
        if (mySubmitGeneration !== softRefreshGeneration) return;
        document.querySelectorAll('[data-filter-btn]').forEach((btn) => {
            btn.disabled = false;
            btn.classList.remove('opacity-60', 'cursor-wait');
        });
    });
});

// Back/forward after a pushState above re-renders the restored URL in place.
window.addEventListener('popstate', () => window.softRefresh(window.location.href, { showLoading: true }));

// ─── Table export: CSV + PNG snapshot ────────────────────────────────────────
// Every report table renders partials/table-actions.blade.php — two icon
// buttons carrying data-export-csv / data-export-png with the id of the
// wrapper whose <table> to export. Delegated from document (same reasoning as
// the GET-form handler above: survives softRefresh's <main> swaps).
//
// CSV walks the live DOM rather than re-querying the server: what you see is
// exactly what you get, filters and all. colspan cells are padded with empty
// columns so headers stay aligned in Excel; rowspan isn't padded (only the
// hour-label column uses it, and losing the repeat is fine in a flat file).
function tableToCsv(table) {
    const rows = [];
    for (const tr of table.querySelectorAll('tr')) {
        // Skip rows hidden by the sortable-table live filter (data-table-filter,
        // added later in this file) — "what you see is exactly what you get,
        // filters and all" above was written before that filter existed, but a
        // hidden row is still a real <tr> in the DOM, so without this check it
        // would silently leak into the export despite being filtered out on
        // screen.
        if (tr.classList.contains('hidden')) continue;
        const cells = [];
        for (const cell of tr.querySelectorAll('th, td')) {
            // <br> inside header labels reads as a space, not a squashed word
            const clone = cell.cloneNode(true);
            clone.querySelectorAll('br').forEach((br) => br.replaceWith(' '));
            const text = clone.textContent.replace(/\s+/g, ' ').trim();
            cells.push('"' + text.replace(/"/g, '""') + '"');
            for (let i = 1; i < (cell.colSpan || 1); i++) cells.push('""');
        }
        rows.push(cells.join(','));
    }
    return rows.join('\r\n');
}

function downloadBlob(blob, filename) {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    a.click();
    URL.revokeObjectURL(a.href);
}

// html2canvas-pro (NOT plain html2canvas: 1.4.1 chokes on the oklch() colors
// Tailwind v4 emits — "unsupported color function oklch") is ~200kb — only
// fetched the first time a snapshot is taken, never on page load. Cached
// promise so repeat clicks don't re-inject.
let html2canvasReady = null;
function loadHtml2Canvas() {
    if (window.html2canvas) return Promise.resolve();
    if (!html2canvasReady) {
        html2canvasReady = new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = 'https://cdn.jsdelivr.net/npm/html2canvas-pro@1.5.11/dist/html2canvas-pro.min.js';
            s.onload = resolve;
            s.onerror = () => { html2canvasReady = null; reject(new Error('html2canvas failed to load')); };
            document.head.appendChild(s);
        });
    }
    return html2canvasReady;
}

document.addEventListener('click', async (e) => {
    const csvBtn = e.target.closest('[data-export-csv]');
    const pngBtn = e.target.closest('[data-export-png]');
    if (!csvBtn && !pngBtn) return;

    const btn     = csvBtn || pngBtn;
    const target  = document.getElementById(btn.dataset.exportCsv || btn.dataset.exportPng);
    // Card-based targets (Expected Income's product cards, no <table> at
    // all) wrap their full-width content in a `.w-max` flex row INSIDE the
    // `overflow-x-auto` scroll container `target` itself is — capturing
    // `target` directly (the old fallback) handed html2canvas an element
    // clipped to its own visible scroll width, so the PNG only showed
    // whichever cards happened to be in view, not the full row (bug
    // report, 2026-10-08: Taguro/Sinuxyl cut off on the right edge).
    // `.w-max` has no overflow of its own, so its full scrollWidth IS its
    // rendered width — the right element for html2canvas to measure.
    const table   = target?.querySelector('table') || target?.querySelector(':scope > .w-max') || target;
    if (!table) return;

    const name = (btn.dataset.exportName || 'export') + '-' + new Date().toISOString().slice(0, 10);

    if (csvBtn) {
        // UTF-8 BOM: Excel needs it to render ₱ signs correctly
        downloadBlob(new Blob(['﻿' + tableToCsv(table)], { type: 'text/csv;charset=utf-8' }), name + '.csv');
        return;
    }

    // PNG: capture the <table> element itself, not its scroll container, so a
    // horizontally-scrolled wide table is captured in full, not cropped to the
    // visible slice. Button shows a busy state — capture takes a beat.
    btn.disabled = true;
    btn.classList.add('opacity-40');

    // Exported images are meant to be shared/printed, so they're always rendered
    // in light mode regardless of the viewer's current on-screen theme — forcing
    // html2canvas's backgroundColor to white while the table's live computed
    // colors are dark-mode grays/whites would otherwise produce a near-illegible,
    // low-contrast PNG. Stripped right before capture, restored in `finally` so
    // a capture error never leaves the page stuck in light mode.
    const wasDark = document.documentElement.classList.contains('dark');
    // data-export-keep-theme opts out: a card that draws its own light and dark
    // surfaces (Telesales Aurora) exports exactly as it looks on screen.
    if (wasDark && !btn.hasAttribute('data-export-keep-theme')) document.documentElement.classList.remove('dark');

    // Browser zoom (Ctrl/Cmd +/-, not to be confused with OS display scaling)
    // sets a CSS `zoom` factor on the page that html2canvas measures DOM
    // boxes/fonts against incorrectly at anything other than 100% — confirmed
    // live: at 75% zoom, captured text overlapped/ran together ("GROSSSALES",
    // "TSAname") and in one real report came out fully mirrored/upside-down.
    // This was the actual root cause of every earlier "mirrored snapshot"
    // report in this feature's history — never reproducible in automated
    // testing because Playwright has no browser-zoom equivalent, so every
    // prior test ran at an implicit 100%. Reset to 100% for the capture,
    // restored in `finally` — same pattern as the dark-mode strip above,
    // and for the same reason: a capture error must never leave the page
    // visibly rezoomed for the user.
    const prevZoom = document.documentElement.style.zoom;
    document.documentElement.style.zoom = '1';
    // Force a layout flush before anything below reads offsetWidth/offsetHeight
    // (swapInputsForSnapshot) — a bare style write doesn't guarantee the new
    // zoom has actually been applied to computed layout by the very next line.
    void document.documentElement.offsetHeight;

    // The chart panel next to this table can be resized live by the user
    // (the drag handle in pie-chart-panel.blade.php) purely for on-screen
    // viewing, but a snapshot should always come out at the same normal
    // size regardless of that (explicit request, 2026-08-14) — squeezing
    // the table wrapper down that far also forces it to scroll
    // horizontally, and html2canvas is well known to mis-render
    // `position: sticky` columns (this table's product/time column, see
    // .sticky-col in layouts/app.blade.php) once a scroll offset is
    // involved, so resetting to default fixes both the tiny-chart and the
    // scrambled-table cases together. Snapping the panel to that default
    // width instantly read as a jarring flash — animating the resize
    // instead (explicit request: "make it has animation... expand and go
    // back again") turns the same mechanism into an intentional transition.
    // The `transition` is only added for this one resize, not left on
    // permanently — permanently on would make the drag handle feel laggy,
    // easing into place after every mouse-move instead of tracking the
    // cursor directly.
    const chartCanvas  = btn.dataset.exportChart ? document.getElementById(btn.dataset.exportChart) : null;
    const chartFrame   = chartCanvas?.parentElement;
    const chartPanel   = chartFrame?.parentElement;
    const restoreWidth = chartPanel?.style.width || '';
    const ANIMATE_MS   = 350;

    // The chart panel's own width-transition is a real layout property, not
    // a GPU-composited transform — unavoidable, since the table sibling
    // genuinely needs to grow/shrink in sync with it (a pure transform
    // leaves a visual gap instead, since transforms never move siblings).
    // BUT that same flex row also contains the table itself — a ~15-column,
    // 1400px-wide, position:sticky-header table — as a `flex-1 min-w-0`
    // sibling, which means the BROWSER was recomputing that table's own
    // full layout (sticky column offsets included) on every single
    // animation frame too, not just the chart panel's own box. That's the
    // real source of the visible stutter/overlap (confirmed live,
    // 2026-10-09 — screen recording showed the table and chart panel
    // visibly overlapping mid-transition, consistent with layout thrash on
    // BOTH flex children at once rather than just the one actually meant
    // to animate). Freezing the table wrapper to its OWN current pixel
    // width for the animation's duration (inline style briefly overriding
    // flex-1's auto-sizing) means only the chart panel's own much simpler
    // box (border + padding + one canvas) has to relayout each frame —
    // the table visually stays put, same end result once the panel
    // finishes animating and the freeze is released in `finally`.
    const restoreTableWidth = target && target.style.width;
    const freezeTableWidth = () => {
        if (!target || !chartPanel) return;
        target.style.width = target.getBoundingClientRect().width + 'px';
    };
    const unfreezeTableWidth = () => {
        if (!target) return;
        target.style.width = restoreTableWidth || '';
    };

    const animatePanelWidth = (targetWidth) => new Promise((resolve) => {
        if (!chartPanel) return resolve();
        chartPanel.style.transition = `width ${ANIMATE_MS}ms cubic-bezier(0.4, 0, 0.2, 1)`;
        // Redrawing the full pie (arcs + per-label text measurement) on
        // every intermediate layout tick a width transition fires is
        // expensive enough to visibly stutter the animation instead of
        // gliding smoothly (explicit report, 2026-08-14: "not like
        // glitching") — paused for the animation's duration so the canvas
        // just stretches as a cheap bitmap scale, then window.__redrawAll
        // PieCharts() does one crisp redraw once it's actually settled.
        window.__pieRedrawPaused = true;
        freezeTableWidth();
        // Two rAF ticks so the transition property itself is committed
        // before the width changes — setting both in the same tick can get
        // coalesced into an instant jump instead of an animated one.
        requestAnimationFrame(() => requestAnimationFrame(() => {
            chartPanel.style.width = targetWidth;
            setTimeout(() => {
                window.__pieRedrawPaused = false;
                window.__redrawAllPieCharts?.();
                unfreezeTableWidth();
                resolve();
            }, ANIMATE_MS + 50);
        }));
    });

    if (chartPanel && restoreWidth) await animatePanelWidth('');

    // html2canvas can't reliably paint live form controls: a <input type="date">
    // renders its native picker chrome mirrored/garbled, and text/number inputs
    // render their placeholder instead of the actually-typed value with the
    // browser's default black instead of the input's own computed color (confirmed
    // live on the Telesales Department card's snapshot button — dates came out
    // backwards, "TSA name"/"Team name" placeholders showed instead of the typed
    // names, and every value rendered flat bold black instead of green for a
    // positive Net Income). Every table on this page is plain text/no inputs, so
    // this never surfaced before the Dashboard's editable summary card. Fixed
    // generically here (not special-cased to one card) by swapping each live
    // <input> for a plain <span> carrying its current value/placeholder and
    // computed text color right before capture, then restoring the originals
    // in `finally` — html2canvas paints text nodes correctly, just not form
    // control internals.
    //
    // Root cause of the first fix attempt still rendering garbled/mirrored
    // text: getComputedStyle(input).font — the shorthand — computes to an
    // EMPTY STRING for <input type="number">/<input type="date"> in Chrome
    // (confirmed live via page.evaluate: {font: '', fontFamily: '"Fira
    // Code"...'}), even though every individual font-* longhand resolves
    // normally. `font: ${computed.font}` therefore emitted the literal
    // invalid declaration `font: ;`, silently dropped by the browser, so the
    // swapped <span> carried NO font at all. html2canvas's glyph-rendering
    // path apparently mishandles that gap when a monospace font (Fira Code)
    // was in use elsewhere in the same capture, producing upside-down/
    // mirrored glyphs instead of just falling back to a default font. Fixed
    // by setting font-family/font-size/font-weight/font-style individually
    // (swapInputsForSnapshot below) instead of relying on the shorthand.
    const restoreInputs = swapInputsForSnapshot(table);

    // [data-snapshot-hide] — a generic opt-in for any export target that
    // wants its snapshot to look different from the live page (explicit
    // request, 2026-09-09: the Telesales Department card's "Click any value
    // to edit" hint and camera button don't belong in a static exported
    // image — nothing in a PNG can be clicked). Hidden/restored the same way
    // as the input swap above — display:none instead of remove(), so
    // nothing needs to be re-created afterward.
    const hiddenForSnapshot = Array.from(table.querySelectorAll('[data-snapshot-hide]'));
    const hiddenDisplays = hiddenForSnapshot.map((el) => el.style.display);
    hiddenForSnapshot.forEach((el) => { el.style.display = 'none'; });

    // html2canvas clips its render against every ANCESTOR's overflow AND
    // any height/max-height constraint, not just the captured element's
    // own — so pointing `table` at the full-content element alone isn't
    // enough whenever it sits inside a scroll container. Two real,
    // distinct report layouts hit this:
    //  - Expected Income's card row: `overflow-x-auto`, horizontal only,
    //    no height cap (confirmed live, 2026-10-08: Sinuxyl/Taguro cut off
    //    on the right).
    //  - Leads Report / TSA Performance's wide tables: `overflow-auto`
    //    (BOTH axes) + an inline `max-height:calc(100vh - 180px)` on the
    //    exact same wrapper (confirmed live, 2026-10-09: captured PNGs cut
    //    off on the TOP, starting mid-row/mid-table — the vertical clip
    //    this fix's first version never accounted for, only ever checking
    //    overflowX/scrollLeft).
    // Walking up from `table` to `target` and lifting EVERY clip source on
    // each ancestor — overflow (both axes), max-height, and height — plus
    // resetting both scroll offsets, removes all of it for the capture.
    // All of it restored in `finally`, same pattern as every other
    // temporary style change in this handler.
    const restoreOverflow = [];
    for (let el = table; el && el !== target?.parentElement; el = el.parentElement) {
        const cs = getComputedStyle(el);
        const clips = cs.overflowX === 'auto' || cs.overflowX === 'scroll' || cs.overflowX === 'hidden'
            || cs.overflowY === 'auto' || cs.overflowY === 'scroll' || cs.overflowY === 'hidden'
            || cs.maxHeight !== 'none';
        if (clips) {
            restoreOverflow.push([el, el.style.overflow, el.style.overflowX, el.style.overflowY, el.style.maxHeight, el.style.height, el.scrollLeft, el.scrollTop]);
            el.style.overflow = 'visible';
            el.style.overflowX = 'visible';
            el.style.overflowY = 'visible';
            el.style.maxHeight = 'none';
            el.scrollLeft = 0;
            el.scrollTop = 0;
        }
        if (el === target) break;
    }

    try {
        await loadHtml2Canvas();
        // x/y/width/height deliberately NOT overridden — html2canvas's own
        // documented defaults already derive them from the element's own
        // getBoundingClientRect() (html2canvas.hertzen.com/configuration:
        // "Default: Element x-offset" etc.), so passing them explicitly
        // only risks re-introducing a clip if rect is read at the wrong
        // moment relative to the overflow-lift reflow above. scrollX/
        // scrollY:0 is the one override worth keeping — without it
        // html2canvas falls back to the PAGE's own window.scrollX/scrollY,
        // which have nothing to do with this element's own (already
        // zeroed) internal scroll position.
        const tableCanvas = await window.html2canvas(table, {
            // data-export-bg="transparent" — a card with its own rounded dark
            // surface (Telesales Aurora) would otherwise get white corners.
            backgroundColor: btn.dataset.exportBg === 'transparent' ? null : '#ffffff',
            scale: 2,
            scrollX: 0,
            scrollY: 0,
        });

        // Optional adjacent chart (Leads Report's disposition pie) — composited
        // beside the table so the exported image matches what's on screen, not
        // just the table half of it. The chart canvas is Chart.js's own already-
        // rendered bitmap (drawImage handles the scale-up cleanly), not a second
        // html2canvas pass — its legend/label colors read fine on a white
        // background in either theme (both --chart-label values are mid-gray,
        // confirmed in app.css), so no re-render-in-light-mode dance is needed
        // here the way the table gets above.
        // The canvas's own bordered wrapper (see leads-report.blade.php) — read
        // for its padding/border so the export frames the chart the same way
        // the page does, not just the bare canvas. Read fresh here (post-reset
        // above), so this always reflects the default, undragged proportions.
        const chartBox    = chartCanvas?.getBoundingClientRect();
        const frameBox    = chartFrame?.getBoundingClientRect();
        let finalCanvas   = tableCanvas;

        if (chartCanvas && chartBox && frameBox && chartBox.width > 0) {
            const scale   = 2; // matches the table capture's own scale above
            const gap     = 16 * scale;
            const padX    = (frameBox.width - chartBox.width) / 2 * scale;
            const padY    = (frameBox.height - chartBox.height) / 2 * scale;
            const frameW  = frameBox.width * scale;
            const frameH  = frameBox.height * scale;

            finalCanvas = document.createElement('canvas');
            finalCanvas.width  = tableCanvas.width + gap + frameW;
            finalCanvas.height = Math.max(tableCanvas.height, frameH);

            // Vertically centered against the table's own height, matching the
            // on-screen layout (flex items-center) — not pinned to the top,
            // which left it floating disconnected from the table below it.
            const frameY = (finalCanvas.height - frameH) / 2;

            const ctx = finalCanvas.getContext('2d');
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, finalCanvas.width, finalCanvas.height);
            ctx.drawImage(tableCanvas, 0, 0);

            const frameX = tableCanvas.width + gap;
            ctx.fillStyle   = '#ffffff';
            ctx.fillRect(frameX, frameY, frameW, frameH);
            ctx.strokeStyle = '#e2e8f0'; // border-slate-200, matching the on-screen frame
            ctx.lineWidth   = 1 * scale;
            ctx.strokeRect(frameX, frameY, frameW, frameH);
            ctx.drawImage(chartCanvas, frameX + padX, frameY + padY, chartBox.width * scale, chartBox.height * scale);
        }

        // Title bar: the table element captured above never includes its own
        // heading (that h2 lives in a sibling div on the page), so without this
        // a downloaded/shared snapshot has no way to identify which table/
        // product it's showing. Drawn as its own band on top of whatever was
        // captured so far (table alone, or table+chart composite).
        const title    = btn.dataset.exportTitle;
        const subtitle = btn.dataset.exportSubtitle;
        if (title) {
            const scale      = 2; // matches the table capture's own scale above
            // Two-line band (title + date subtitle) needs more room than a
            // title-only one — fixed heights rather than measuring text, since
            // both lines use a known, unchanging font size.
            const bandHeight = (subtitle ? 84 : 56) * scale;
            const titled     = document.createElement('canvas');
            titled.width  = finalCanvas.width;
            titled.height = finalCanvas.height + bandHeight;

            const tctx = titled.getContext('2d');
            tctx.fillStyle = '#ffffff';
            tctx.fillRect(0, 0, titled.width, titled.height);
            tctx.textBaseline = 'middle';
            tctx.fillStyle = '#334155'; // slate-700, matching the on-screen h2
            tctx.font = `bold ${20 * scale}px ui-monospace, monospace`;
            tctx.fillText(title, 24 * scale, subtitle ? 32 * scale : bandHeight / 2);
            if (subtitle) {
                tctx.fillStyle = '#94a3b8'; // slate-400, matching the on-screen rangeLabel
                tctx.font = `${13 * scale}px ui-monospace, monospace`;
                tctx.fillText(subtitle, 24 * scale, 60 * scale);
            }
            tctx.strokeStyle = '#e2e8f0'; // border-slate-200
            tctx.lineWidth = 1 * scale;
            tctx.beginPath();
            tctx.moveTo(0, bandHeight);
            tctx.lineTo(titled.width, bandHeight);
            tctx.stroke();
            tctx.drawImage(finalCanvas, 0, bandHeight);

            finalCanvas = titled;
        }

        finalCanvas.toBlob((blob) => blob && downloadBlob(blob, name + '.png'), 'image/png');
    } catch (err) {
        console.error('Table snapshot failed:', err);
    } finally {
        restoreInputs();
        hiddenForSnapshot.forEach((el, i) => { el.style.display = hiddenDisplays[i]; });
        restoreOverflow.forEach(([el, overflow, overflowX, overflowY, maxHeight, height, scrollLeft, scrollTop]) => {
            el.style.overflow = overflow;
            el.style.overflowX = overflowX;
            el.style.overflowY = overflowY;
            el.style.maxHeight = maxHeight;
            el.style.height = height;
            el.scrollLeft = scrollLeft;
            el.scrollTop = scrollTop;
        });
        if (chartPanel && restoreWidth) await animatePanelWidth(restoreWidth);
        if (chartPanel) chartPanel.style.transition = ''; // don't leave the drag handle feeling laggy afterward
        if (wasDark) document.documentElement.classList.add('dark');
        document.documentElement.style.zoom = prevZoom;
        btn.disabled = false;
        btn.classList.remove('opacity-40');
    }
});

// Swaps every <input>/<textarea>/<select> inside `root` for a plain <span>
// showing its current value (or its own placeholder, styled at reduced
// opacity, when empty — matching what the field visually shows on screen)
// right before an html2canvas capture — see the doc comment at this
// function's call site for why. Returns a restore() callback that puts the
// originals back exactly where they were, via a marker comment node, so
// this never has to guess at surrounding siblings/index.
function swapInputsForSnapshot(root) {
    // [data-tss-date-input] is excluded: it's a 14px, opacity-0, pointer-
    // events-none calendar-icon click target backing an already-visible
    // friendly-formatted label (data-tss-date-label, e.g. "September 16,
    // 2026") — see the two telesales-summary-*.blade.php partials' own
    // comments. Swapping it in generically like any other field ignored its
    // opacity-0/absolute positioning and rendered its raw MM/DD/YYYY value
    // at full opacity right on top of the label (confirmed live: "09/16/2026"
    // overlapping "September 16, 2026" in the Telesales Department card's
    // exported PNG). The label already reflects this input's value, so it's
    // simply left alone (still invisible, as on the live page).
    const fields = Array.from(root.querySelectorAll('input, textarea, select'))
        .filter((field) => !field.matches('[data-tss-date-input]'));
    if (fields.length === 0) return () => {};

    const swaps = fields.map((field) => {
        const computed = getComputedStyle(field);
        const hasValue = field.value !== '' && field.value !== null;
        let text = hasValue
            ? (field.tagName === 'SELECT' ? field.options[field.selectedIndex]?.text ?? '' : field.value)
            : (field.placeholder || '');

        // type="date" stores/reports its value as ISO (YYYY-MM-DD), but the
        // browser always DISPLAYS it locale-formatted (e.g. MM/DD/YYYY) — the
        // swapped <span> must match what was actually on screen, not the raw
        // value attribute, or the snapshot's dates read differently than the
        // live page did right before the button was clicked.
        if (hasValue && field.type === 'date') {
            const [y, m, d] = field.value.split('-');
            text = `${m}/${d}/${y}`;
        }

        // white-space: nowrap — an <input>'s text never wraps regardless of its
        // width (it scrolls/clips instead), but a plain <span> defaults to
        // `white-space: normal` and WILL wrap at the swapped-in fixed width,
        // which the original field's layout (siblings placed right after it,
        // e.g. the "- 5" count and remove button following a team-name field)
        // never accounted for — confirmed live: "Team Gretchen" wrapped to 2
        // lines and collided with the "Add team" button below it once swapped.
        const span = document.createElement('span');
        span.textContent = text;
        span.style.cssText = `
            display: inline-block;
            width: ${field.offsetWidth}px;
            height: ${field.offsetHeight}px;
            line-height: ${field.offsetHeight}px;
            box-sizing: border-box;
            padding: ${computed.paddingTop} ${computed.paddingRight} ${computed.paddingBottom} ${computed.paddingLeft};
            border: ${computed.borderWidth} ${computed.borderStyle} ${computed.borderColor};
            border-radius: ${computed.borderRadius};
            background: ${computed.backgroundColor};
            color: ${computed.color};
            font-family: ${computed.fontFamily};
            font-size: ${computed.fontSize};
            font-weight: ${computed.fontWeight};
            font-style: ${computed.fontStyle};
            letter-spacing: ${computed.letterSpacing};
            text-align: ${computed.textAlign};
            opacity: ${hasValue ? '1' : '0.5'};
            vertical-align: middle;
            white-space: nowrap;
        `;

        field.parentNode.insertBefore(span, field);
        field.style.display = 'none';

        return { field, span };
    });

    return function restore() {
        swaps.forEach(({ field, span }) => {
            field.style.display = '';
            span.remove();
        });
    };
}

// ─── TSA Performance: click a leads-count cell to see its orders ─────────────
// Every [data-drilldown] <td> in tsa-performance.blade.php carries which
// TSA/hour/column it represents (data-dd-tsa/-hour/-column); the shared team/
// product/date context lives once on the table wrapper (#tsaPerfTable,
// data-dd-team etc.) instead of being repeated on every cell. Delegated click
// (same reasoning as CSV/PNG export above): survives softRefresh's <main>
// swaps without needing to re-bind anything.
(function () {
    let popover = null;

    function closePopover() {
        popover?.remove();
        popover = null;
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, (c) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        })[c]);
    }

    function positionPopover(cell, el) {
        const rect = cell.getBoundingClientRect();
        // Fixed positioning (not absolute) so it isn't clipped by the table's
        // own overflow-auto scroll container — computed from the cell's
        // viewport coordinates instead.
        const maxLeft = window.innerWidth - Math.max(240, el.offsetWidth + 8);
        el.style.left = `${Math.max(8, Math.min(rect.left, maxLeft))}px`;

        // Flip above the cell when there isn't enough room below (bug fix,
        // 2026-09-10: confirmed live — a click on the Grand Total row, which
        // sits at the very bottom of the table/viewport, always opened the
        // popover mostly or entirely below the visible page with no way to
        // see it without the page itself scrolling, since this only ever
        // computed rect.bottom + 4 with no downward-space check at all).
        // el.offsetHeight only reads correctly once the element is actually
        // in the render tree — this runs AFTER document.body.appendChild(el)
        // at every call site, so it reflects real content height already
        // (or the CSS max-height cap, whichever is smaller).
        const margin = 8;
        const spaceBelow = window.innerHeight - rect.bottom;
        const fitsBelow  = spaceBelow >= el.offsetHeight + margin || spaceBelow >= rect.top;
        if (fitsBelow) {
            el.style.top    = `${rect.bottom + 4}px`;
            el.style.bottom = '';
        } else {
            // Anchor from the BOTTOM of the viewport instead of a fixed top,
            // so a popover taller than the space above the cell still clips
            // at the viewport's own top edge (via its max-height + internal
            // scroll) rather than running off-screen upward.
            el.style.top    = '';
            el.style.bottom = `${window.innerHeight - rect.top + 4}px`;
        }
    }

    document.addEventListener('click', (e) => {
        const cell = e.target.closest('[data-drilldown]');
        if (!cell) {
            if (popover && !popover.contains(e.target)) closePopover();
            return;
        }

        const wrapper = cell.closest('[data-dd-team]');
        if (!wrapper) return;

        // Toggle: clicking the same cell again closes it instead of
        // re-fetching/re-showing the identical popover. ddCellProduct is set by
        // Leads Report's per-product-row cells (see below), but NOT its own
        // Grand Total row (2026-09-07 — that row combines every product, so
        // there's no single product to name) — folded in so each product row's
        // cell counts as a distinct cell from the others, which ddTsa/ddHour/
        // ddColumn alone can't tell apart there (none of them vary per row on
        // that page). The Grand Total row's own Total cell is the one cell with
        // no column AND no product — still unique on the page, so no collision.
        const cellKey = [cell.dataset.ddTsa, cell.dataset.ddHour, cell.dataset.ddColumn, cell.dataset.ddCellProduct, cell.dataset.ddCellDate].join('|');
        const wasOpenForThisCell = popover?.dataset.forCell === cellKey;
        closePopover();
        if (wasOpenForThisCell) return;

        // ddCellProduct overrides the wrapper's own ddProduct (a page-wide product
        // FILTER, meaningless to Leads Report) with the specific product THIS row
        // is about — the one thing that actually varies per cell on that page.
        // ddCellDate similarly overrides the wrapper's own page-wide date range
        // to a single day (2026-09-07) — needed for Leads Report's per-hour rows
        // under 'last24h' mode, where a single hourly row can belong to
        // yesterday or today depending on the current hour (see index()'s own
        // $slots construction); a TOTAL/Grand Total cell has no ddCellDate and
        // keeps querying the wrapper's own full page-wide range.
        const cellDate = cell.dataset.ddCellDate;
        const params = new URLSearchParams({
            team:      wrapper.dataset.ddTeam,
            date_from: cellDate || wrapper.dataset.ddDateFrom,
            date_to:   cellDate || wrapper.dataset.ddDateTo,
        });
        // Omitted entirely (not just empty) when neither is set — e.g. the
        // Grand Total row's own cells, which combine every product — same
        // "undefined stringifies to the literal text 'undefined'" fix
        // already applied to tsa/column/hour below (2026-09-07).
        // Leads Report's Active / Inactive filter, so a Grand Total cell lists
        // only the products it added up.
        if (wrapper.dataset.ddProductStatus) {
            params.set('product_status', wrapper.dataset.ddProductStatus);
        }
        const cellProduct = cell.dataset.ddCellProduct || wrapper.dataset.ddProduct;
        if (cellProduct !== undefined && cellProduct !== '') {
            params.set('product', cellProduct);
        }
        // tsa/column/hour: omitted entirely (not just empty) when a cell doesn't
        // set the attribute — e.g. Leads Report's plain Total Leads cell sets
        // neither tsa nor column. Root-caused 2026-08-17: URLSearchParams
        // silently stringifies a JS `undefined` to the literal text "undefined"
        // rather than dropping the key, and the backend's `if ($column)` treated
        // that non-empty string as a real (but unrecognized) column filter,
        // falling through to an empty result — "No orders found" on every Total
        // Leads cell regardless of its actual count. Same reasoning already
        // applied to 'hour' below; tsa/column just hadn't gotten it.
        if (cell.dataset.ddTsa !== undefined && cell.dataset.ddTsa !== '') {
            params.set('tsa', cell.dataset.ddTsa);
        }
        if (cell.dataset.ddColumn !== undefined && cell.dataset.ddColumn !== '') {
            params.set('column', cell.dataset.ddColumn);
        }
        // Omitted entirely (not just empty) for a Grand Total cell — the
        // endpoint reads a missing 'hour' as "every hour", not hour 0.
        if (cell.dataset.ddHour !== undefined && cell.dataset.ddHour !== '') {
            params.set('hour', cell.dataset.ddHour);
        }

        popover = document.createElement('div');
        popover.dataset.forCell = cellKey;
        popover.className = 'fixed z-50 bg-white dark:bg-slate-900 rounded-xl shadow-2xl border border-slate-200 dark:border-slate-700 py-1 overflow-y-auto text-xs font-mono';
        popover.style.minWidth  = '220px';
        popover.style.maxHeight = '280px';
        popover.innerHTML = '<p class="px-3 py-3 text-slate-400">Loading…</p>';
        document.body.appendChild(popover);
        positionPopover(cell, popover);

        // Defaults to the TSA Performance endpoint (its cells never set this
        // attribute); Leads Report's product-total cells set their own.
        const endpoint = wrapper.dataset.ddEndpoint || '/tsa-performance/drilldown';

        fetch(`${endpoint}?${params.toString()}`)
            .then(r => r.json())
            .then((orders) => {
                if (popover?.dataset.forCell !== cellKey) return; // superseded by a newer click
                if (!orders.length) {
                    popover.innerHTML = '<p class="px-3 py-3 text-slate-400">No orders found.</p>';
                    return;
                }
                // 'status' is only present from Leads Report's drilldown (a local
                // order status, e.g. to spot one Pancake has since cancelled/deleted
                // that hasn't re-synced) — TSA Performance's response has no such
                // field, so that middle span just doesn't render there. Canceled/
                // Deleted-recently orders never reach here at all (explicit request,
                // 2026-08-18 — LeadsReportController::drilldown() excludes them
                // outright now, same as every other column already did), so every
                // row shown is always one the Total Leads count above included.
                //
                // Order ID is click-to-copy (data-copy-order-id, handled below) —
                // status/time get style="user-select:none" so a drag-select across
                // the row (or several rows) can't pick them up too; only the ID
                // itself is ever selectable/copyable here. The "#" is drawn via
                // .order-id-copy's own ::before rule (app.css), not real text, so
                // a drag-select (single row or many) copies bare digits only —
                // matches what the click-to-copy handler below already copied.
                popover.innerHTML = orders.map(o => `
                    <div class="flex items-center justify-between gap-4 px-3 py-1.5 border-b border-slate-100 dark:border-slate-800 last:border-b-0">
                        <span class="text-primary font-semibold cursor-pointer hover:underline order-id-copy" data-copy-order-id="${escapeHtml(o.id)}" title="Click to copy">${escapeHtml(o.id)}</span>
                        ${o.status ? `<span class="text-slate-400 dark:text-slate-500" style="user-select:none">${escapeHtml(o.status)}${o.reason ? `<span class="block text-slate-600 dark:text-slate-300" style="max-width:240px">${escapeHtml(o.reason)}</span>` : ''}${o.courier ? `<span class="block" style="max-width:240px">J&amp;T: ${escapeHtml(o.courier)}</span>` : ''}</span>` : ''}
                        <span class="text-slate-400 dark:text-slate-500 whitespace-nowrap" style="user-select:none">${escapeHtml(o.time || '—')}</span>
                    </div>
                `).join('');
                positionPopover(cell, popover);
            })
            .catch(() => {
                if (popover?.dataset.forCell === cellKey) popover.innerHTML = '<p class="px-3 py-3 text-rose-500">Failed to load.</p>';
            });
    });

    // Click-to-copy the order ID — separate listener (not folded into the
    // drilldown one above) so a click on the ID inside an already-open
    // popover doesn't also run that listener's own cell/close-popover logic.
    document.addEventListener('click', (e) => {
        const idEl = e.target.closest('[data-copy-order-id]');
        if (!idEl) return;

        navigator.clipboard.writeText(idEl.dataset.copyOrderId).then(() => {
            const original = idEl.textContent;
            idEl.textContent = 'Copied!';
            setTimeout(() => { idEl.textContent = original; }, 900);
        }).catch(() => {});
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closePopover();
    });

    // Any scroll OUTSIDE the popover (including the table's own internal
    // overflow-auto scroll, which doesn't bubble to document without
    // capture:true) moves the cell out from under a fixed-position popover —
    // close it rather than let it drift stale. Scrolling the popover's OWN
    // list (Leads Report's product totals can be 100+ orders, well past its
    // own max-height) must NOT trigger this, or it closes itself the instant
    // you try to scroll through it.
    document.addEventListener('scroll', (e) => {
        if (popover?.contains(e.target)) return;
        closePopover();
    }, true);
})();

// ─── Toast notifications ─────────────────────────────────────────────────────
// window.showToast(message, variant) is the one entry point every part of the
// app uses for transient feedback — server-flashed messages (see the bootstrap
// script in layouts/app.blade.php) and client-side actions (e.g. the Dashboard's
// Sync button) both go through this. Reuses the exact card styling the old
// per-page session('success') banners used (bg-{color}-50/border-{color}-200/
// rounded-xl), just floated in a fixed corner instead of inline in the page.
const TOAST_VARIANTS = {
    success: {
        classes      : 'bg-green-50 border-green-200',
        iconClasses  : 'text-green-500',
        textClasses  : 'text-green-700',
        closeClasses : 'text-green-400 hover:text-green-600',
        // Checkmark — identical glyph to the banner this replaces.
        iconPath     : 'M5 13l4 4L19 7',
    },
    error: {
        classes      : 'bg-red-50 border-red-200',
        iconClasses  : 'text-red-500',
        textClasses  : 'text-red-700',
        closeClasses : 'text-red-400 hover:text-red-600',
        // x-circle — distinct SHAPE from success, not just color, so the
        // variant reads correctly for colorblind users too.
        iconPath     : 'M9.75 9.75l4.5 4.5m0-4.5l-4.5 4.5M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
    },
    info: {
        classes      : 'bg-blue-50 border-blue-200',
        iconClasses  : 'text-blue-500',
        textClasses  : 'text-blue-700',
        closeClasses : 'text-blue-400 hover:text-blue-600',
        // info-circle — deliberately not the brand yellow (bg-yellow-*): that
        // color is reserved elsewhere in this app for "a custom date filter is
        // active" (see partials/date-picker.blade.php's dot indicator), and
        // reusing it here would make a toast read as that unrelated signal.
        iconPath     : 'M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z',
    },
};

window.showToast = function (message, variant = 'success') {
    const container = document.getElementById('toastContainer');
    if (!container) return;

    let v = TOAST_VARIANTS[variant];
    if (!v) console.warn(`showToast: unknown variant "${variant}", falling back to "success"`);
    v = v || TOAST_VARIANTS.success;
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const toast = document.createElement('div');
    // Errors must interrupt (assertive), not just politely queue — toasts
    // auto-dismiss after 4s, and a "polite" announcement can be missed
    // entirely before it's gone. success/info stay polite.
    toast.setAttribute('role', variant === 'error' ? 'alert' : 'status');
    toast.className = 'pointer-events-auto flex items-center gap-3 border rounded-xl px-4 py-3 shadow-lg '
        + v.classes + ' opacity-0 transition-all duration-200 ease-out'
        + (reduceMotion ? '' : ' translate-x-4');

    // Icon + close button are built from fixed, developer-controlled strings
    // (safe as innerHTML). The message itself is set via textContent below,
    // NEVER interpolated into innerHTML — flashed messages can contain
    // admin-entered free text (e.g. a product/TSA/user display name), and
    // building HTML from that would be a stored XSS hole.
    toast.innerHTML = `
        <svg class="w-4 h-4 ${v.iconClasses} shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="${v.iconPath}"/>
        </svg>
        <p class="text-sm font-mono ${v.textClasses} flex-1"></p>
        <button type="button" class="${v.closeClasses} shrink-0 cursor-pointer" aria-label="Dismiss">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
            </svg>
        </button>
    `;
    toast.querySelector('p').textContent = message;

    container.appendChild(toast);

    // Animate in next frame (so the initial opacity-0/translate-x-4 actually
    // paints first — setting the "in" classes in the same tick would collapse
    // into one state and skip the transition).
    requestAnimationFrame(() => {
        toast.classList.remove('opacity-0');
        toast.classList.add('opacity-100');
        if (!reduceMotion) {
            toast.classList.remove('translate-x-4');
            toast.classList.add('translate-x-0');
        }
    });

    let dismissTimer = null;
    const dismiss = () => {
        clearTimeout(dismissTimer);
        toast.classList.remove('opacity-100', 'translate-x-0');
        toast.classList.add('opacity-0');
        if (!reduceMotion) toast.classList.add('translate-x-4');
        toast.classList.replace('duration-200', 'duration-150');
        toast.classList.replace('ease-out', 'ease-in');
        setTimeout(() => toast.remove(), reduceMotion ? 0 : 150);
    };

    const startTimer = () => { dismissTimer = setTimeout(dismiss, 4000); };
    startTimer();

    toast.addEventListener('mouseenter', () => clearTimeout(dismissTimer));
    toast.addEventListener('mouseleave', startTimer);
    // Mirror the hover pause for keyboard users: tabbing to the close button
    // (focusin) shouldn't have the toast vanish out from under them before
    // they can act; focusout resumes the timer just like mouseleave.
    toast.addEventListener('focusin', () => clearTimeout(dismissTimer));
    toast.addEventListener('focusout', startTimer);
    toast.querySelector('button').addEventListener('click', dismiss);
};

// ─── Sync Health: "Fix Now" reconcile, in-page + cancelable ──────────────────
// sync-health.blade.php's form used to be a plain POST — a full page reload
// for an action that can run long on a wide date range (explicit request,
// 2026-08-14). Submitted via fetch instead, showing an in-page loading state
// with a Cancel button. Guarded on the form's existence, same as every other
// page-specific block in this file — a no-op everywhere but Sync Health.
//
// Cancel is soft, not hard: aborting the fetch only stops THIS PAGE from
// waiting on/showing the result. Artisan::call() inside reconcileStatuses()
// runs synchronously with no cancellation hook of its own, so the fix keeps
// running to completion on the server regardless of whether anyone's still
// watching — see that method's own comment for why a real mid-run cancel
// would need background-job infrastructure this app doesn't have running.
(function () {
    const form = document.getElementById('reconcileForm');
    if (!form) return;

    const submitBtn = document.getElementById('reconcileSubmitBtn');
    const cancelBtn = document.getElementById('reconcileCancelBtn');
    const iconIdle  = document.getElementById('reconcileIconIdle');
    const iconBusy  = document.getElementById('reconcileIconBusy');
    const label     = document.getElementById('reconcileBtnLabel');

    let controller = null;

    const setBusy = (busy) => {
        submitBtn.disabled = busy;
        iconIdle.classList.toggle('hidden', busy);
        iconBusy.classList.toggle('hidden', !busy);
        cancelBtn.classList.toggle('hidden', !busy);
        label.textContent = busy ? 'Fixing…' : 'Fix Now';
    };

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        controller = new AbortController();
        setBusy(true);

        fetch(form.action, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: new FormData(form),
            signal: controller.signal,
        })
            .then((r) => r.json().then((data) => ({ ok: r.ok, data })))
            .then(({ ok, data }) => {
                window.showToast(data.message || 'Done.', (ok && data.success) ? 'success' : 'error');
            })
            .catch((err) => {
                if (err.name === 'AbortError') {
                    window.showToast('Cancelled — the fix may still finish running on the server.', 'info');
                    return;
                }
                window.showToast('Something went wrong — check your connection and try again.', 'error');
            })
            .finally(() => {
                setBusy(false);
                controller = null;
            });
    });

    cancelBtn.addEventListener('click', () => controller?.abort());
})();

// ─── Sync Health: "Run Backfill" (duplicated-by-logistics), in-page + cancelable ──
// Same exact shape as the "Fix Now" block above, for the same reason (follow-up
// fix, 2026-08-22): this form started as a plain POST, and unlike the other
// plain-POST actions on this page (Retry a Date), this one can genuinely run a
// minute or more — a bare full-page load with no feedback for that long reads
// as a frozen/broken page rather than a slow-but-working one, and a user who
// thinks it's stuck is likely to reload or click again, which only adds MORE
// concurrent load to the exact single-process bottleneck this is already
// straining (confirmed live the same day: a 2-day run produced a real
// "upstream error" on production). See the Fix Now block's own comment for why
// Cancel here is soft too — Artisan::call() has no cancellation hook of its own.
(function () {
    const form = document.getElementById('backfillForm');
    if (!form) return;

    const submitBtn = document.getElementById('backfillSubmitBtn');
    const cancelBtn = document.getElementById('backfillCancelBtn');
    const iconIdle  = document.getElementById('backfillIconIdle');
    const iconBusy  = document.getElementById('backfillIconBusy');
    const label     = document.getElementById('backfillBtnLabel');

    let controller = null;

    const setBusy = (busy) => {
        submitBtn.disabled = busy;
        iconIdle.classList.toggle('hidden', busy);
        iconBusy.classList.toggle('hidden', !busy);
        cancelBtn.classList.toggle('hidden', !busy);
        label.textContent = busy ? 'Running…' : 'Run Backfill';
    };

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        controller = new AbortController();
        setBusy(true);

        fetch(form.action, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: new FormData(form),
            signal: controller.signal,
        })
            .then((r) => r.json().then((data) => ({ ok: r.ok, data })))
            .then(({ ok, data }) => {
                window.showToast(data.message || 'Done.', (ok && data.success) ? 'success' : 'error');
            })
            .catch((err) => {
                if (err.name === 'AbortError') {
                    window.showToast('Cancelled — the backfill may still finish running on the server.', 'info');
                    return;
                }
                window.showToast('Something went wrong — check your connection and try again.', 'error');
            })
            .finally(() => {
                setBusy(false);
                controller = null;
            });
    });

    cancelBtn.addEventListener('click', () => controller?.abort());
})();

// ─── Confirm modal ────────────────────────────────────────────────────────────
// window.showConfirm(message, opts) replaces every destructive-action
// confirm() across the app (delete, bulk delete, move team, etc.) — the
// browser's native confirm() always prefixes its dialog with the page's own
// hostname ("localhost:8000 says", unstylable) since it's a browser chrome
// element, not page content. This is a real modal instead, matching the rest
// of the app's styling. Returns a Promise<boolean> (true = confirmed) so
// call sites just `if (!await window.showConfirm(...)) return;`, the same
// shape the old `if (!confirm(...)) return;` calls already had.
//
// opts.withDate = { label, value, max } (2026-11-04, removing a TSA asks for
// her last working day) adds a date field under the message; the Promise
// then resolves to the picked 'YYYY-MM-DD' (or false when cancelled).
window.showConfirm = function (message, { title = 'Are you sure?', confirmText = 'Confirm', cancelText = 'Cancel', danger = true, withDate = null } = {}) {
    const modal      = document.getElementById('confirmModal');
    const titleEl     = document.getElementById('confirmModalTitle');
    const messageEl   = document.getElementById('confirmModalMessage');
    const cancelBtn   = document.getElementById('confirmModalCancel');
    const confirmBtn  = document.getElementById('confirmModalConfirm');
    if (!modal) return Promise.resolve(false);

    titleEl.textContent = title;
    messageEl.textContent = message;
    cancelBtn.textContent = cancelText;
    confirmBtn.textContent = confirmText;
    confirmBtn.className = 'px-4 py-2 text-xs font-semibold text-white rounded-lg transition-colors cursor-pointer '
        + (danger ? 'bg-red-600 hover:bg-red-700' : 'bg-yellow-700 hover:bg-yellow-800');

    messageEl.parentElement.querySelector('[data-confirm-date]')?.remove();
    let dateInput = null;
    if (withDate) {
        const wrap = document.createElement('label');
        wrap.dataset.confirmDate = '';
        wrap.className = 'mt-3 flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300';
        wrap.textContent = withDate.label || 'Date';
        dateInput = document.createElement('input');
        dateInput.type = 'date';
        dateInput.value = withDate.value || '';
        if (withDate.max) dateInput.max = withDate.max;
        dateInput.className = 'rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 px-3 py-2 text-sm font-normal text-slate-900 dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-yellow-500';
        wrap.appendChild(dateInput);
        messageEl.insertAdjacentElement('afterend', wrap);
    }

    modal.classList.remove('hidden');

    return new Promise((resolve) => {
        // One-shot listeners, rebound fresh on every call — a stale listener
        // from a previous confirm() left attached would double-fire (or
        // resolve the WRONG call's promise) on the next one.
        function cleanup(result) {
            modal.classList.add('hidden');
            cancelBtn.removeEventListener('click', onCancel);
            confirmBtn.removeEventListener('click', onConfirm);
            modal.removeEventListener('click', onBackdrop);
            document.removeEventListener('keydown', onKeydown);
            resolve(result);
        }
        function onCancel()  { cleanup(false); }
        function onConfirm() {
            if (dateInput && !dateInput.value) { dateInput.focus(); return; }
            cleanup(dateInput ? dateInput.value : true);
        }
        function onBackdrop(e) { if (e.target === modal) cleanup(false); }
        function onKeydown(e)  { if (e.key === 'Escape') cleanup(false); }

        cancelBtn.addEventListener('click', onCancel);
        confirmBtn.addEventListener('click', onConfirm);
        modal.addEventListener('click', onBackdrop);
        document.addEventListener('keydown', onKeydown);
    });
};

// ─── Global search ────────────────────────────────────────────────────────────
// Topbar search box (layouts/app.blade.php) — debounced fetch to /search,
// grouped TSA/Product results rendered as a dropdown. Click or Enter navigates;
// Escape or clicking outside closes it. No arrow-key result navigation — matches
// this app's existing dropdown patterns (e.g. the date-picker), which are also
// click-only.
(function () {
    const input   = document.getElementById('globalSearchInput');
    const results = document.getElementById('globalSearchResults');
    if (!input || !results) return;

    let debounceTimer = null;
    let currentRequest = 0;

    const escapeHtml = (s) => s.replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[c]);

    function renderGroup(label, items) {
        if (!items.length) return '';
        const rows = items.map(item => `
            <a href="${item.url}" class="block px-3 py-2 text-sm font-mono text-slate-700 dark:text-slate-200 hover:bg-yellow-50 dark:hover:bg-yellow-950/40 hover:text-yellow-700 dark:hover:text-yellow-400 transition-colors truncate">
                ${escapeHtml(item.label)}
            </a>
        `).join('');
        return `
            <div class="px-3 pt-2 pb-1 text-[10px] font-mono font-semibold tracking-widest text-slate-400 uppercase">${label}</div>
            ${rows}
        `;
    }

    function showResults(data) {
        // users/auditLog are only ever non-empty for an admin (SearchController
        // gates them server-side) — a normal user's response just has [] for
        // both, so this renders identically to before their sections existed.
        const groups = [
            renderGroup('TSA Agents', data.tsas || []),
            renderGroup('Products', data.products || []),
            renderGroup('Orders', data.orders || []),
            renderGroup('Users', data.users || []),
            renderGroup('Activity Log', data.auditLog || []),
        ];
        const html = groups.join('');

        results.innerHTML = html || '<p class="px-3 py-3 text-sm font-mono text-slate-400">No results.</p>';
        results.classList.remove('hidden');
    }

    function hideResults() {
        // Cancel any pending debounce timer and invalidate any in-flight fetch's
        // stale-response check — every dismissal path (Escape, outside-click,
        // clearing the input below 2 chars) routes through here, so without this
        // a fetch kicked off just before dismissal would still land ~250ms later
        // and re-open the dropdown right after the user explicitly closed it.
        clearTimeout(debounceTimer);
        currentRequest++;
        results.classList.add('hidden');
    }

    input.addEventListener('input', () => {
        clearTimeout(debounceTimer);
        const query = input.value.trim();

        if (query.length < 2) {
            hideResults();
            return;
        }

        debounceTimer = setTimeout(() => {
            const requestId = ++currentRequest;
            fetch('/search?q=' + encodeURIComponent(query))
                .then(r => r.json())
                .then(data => {
                    // Stale-response guard: if the user kept typing, only the
                    // latest request's result should ever render.
                    if (requestId === currentRequest) showResults(data);
                })
                .catch(() => {});
        }, 250);
    });

    input.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            hideResults();
            input.blur();
        }
    });

    document.addEventListener('click', (e) => {
        if (!results.contains(e.target) && e.target !== input) hideResults();
    });
})();

// ─── Sortable + filterable tables ────────────────────────────────────────────
// Opt-in via data-sortable-table on a wrapper div containing exactly one
// <table>. Click a <th data-sort-key="..."> to sort by that column (client-side,
// re-sorts the DOM rows already rendered — no server round-trip). A sibling
// input[data-table-filter="<wrapper-id>"] live-filters rows by substring match
// across the row's visible text. Both are independent — a table can have
// sort only, filter only, both, or (for time-pivot/hourly tables) neither.
//
// Delegated from document, like the CSV/PNG export buttons and the GET-form
// interceptor above — NOT bound directly to the <th>/<input> nodes. Every page
// these tables live on renders partials/live-indicator, which calls
// window.softRefresh() every 2 minutes AND after any team/date/product filter
// click on the page (see the GET-form handler above); softRefresh replaces
// main.innerHTML wholesale, discarding and recreating every node inside
// <main> — including this table and its header cells. A listener bound
// directly to those nodes at initial script-run time would silently stop
// firing the first time that happens (no error, nothing visibly broken, sort
// just quietly stops working). Delegating from document sidesteps this
// entirely: document itself is never replaced, so the listener keeps matching
// freshly-swapped-in nodes via e.target.closest() forever.
//
// Sort direction is likewise state that must survive a swap, so it can't live
// in a closure variable captured once at script-run time (a fresh table after
// a swap would have no memory of a prior click) — it's persisted on the
// <table> element itself via data-sort-key/data-sort-dir, re-read fresh on
// every click. cursor-pointer/select-none and the sort-direction chevron are
// plain CSS (th[data-sort-key] in app.css), for the same reason: a JS
// classList.add() run once at load would never reach a node created later by
// softRefresh, but a CSS attribute-selector rule applies to it automatically.
//
// Sort-value lookup: each sortable <td> carries BOTH data-sort-key (matching
// its column's <th>) and data-sort-value (the raw comparable value — a plain
// number or an ISO-ish sortable string, never the formatted display text, e.g.
// a "₱1,000.00" cell carries data-sort-value="1000.00" so it sorts numerically
// instead of alphabetically). Looked up per-row via
// row.querySelector('[data-sort-key="<key>"]').dataset.sortValue — falling
// back to the cell's own text if a particular row is missing the attribute.
document.addEventListener('click', (e) => {
    const th = e.target.closest('[data-sortable-table] th[data-sort-key]');
    if (!th) return;

    const table = th.closest('table');
    const tbody = table?.querySelector('tbody');
    if (!tbody) return;

    const key     = th.dataset.sortKey;
    const prevKey = table.dataset.sortKey;
    const prevDir = parseInt(table.dataset.sortDir || '1', 10);
    const dir     = (prevKey === key) ? -prevDir : 1; // 1 = ascending, -1 = descending
    table.dataset.sortKey = key;
    table.dataset.sortDir = String(dir);

    const rows = Array.from(tbody.querySelectorAll('tr'));
    rows.sort((a, b) => {
        const cellA = a.querySelector(`[data-sort-key="${key}"]`);
        const cellB = b.querySelector(`[data-sort-key="${key}"]`);
        const valA = cellA ? (cellA.dataset.sortValue ?? cellA.textContent.trim()) : '';
        const valB = cellB ? (cellB.dataset.sortValue ?? cellB.textContent.trim()) : '';

        // Guardrail for future columns: parseFloat expects a bare number and
        // stops at the first non-numeric character, so a comma-formatted raw
        // value like "1,000.00" would silently parse as just 1 and misorder.
        // Not a live bug today — every data-sort-value this app emits is
        // already a plain unformatted number/string (see the block comment
        // above) — but never put thousands-separators in data-sort-value,
        // only in the cell's visible display text.
        const numA = parseFloat(valA);
        const numB = parseFloat(valB);
        const bothNumeric = valA.trim() !== '' && valB.trim() !== '' && !isNaN(numA) && !isNaN(numB);

        const cmp = bothNumeric
            ? (numA - numB)
            : valA.localeCompare(valB, undefined, { numeric: true, sensitivity: 'base' });
        return cmp * dir;
    });
    rows.forEach((row) => tbody.appendChild(row));

    table.querySelectorAll('th[data-sort-key]').forEach((h) => h.removeAttribute('data-sort-active'));
    th.setAttribute('data-sort-active', dir === 1 ? 'asc' : 'desc');
});

document.addEventListener('input', (e) => {
    const input = e.target.closest('[data-table-filter]');
    if (!input) return;

    const wrapper = document.getElementById(input.dataset.tableFilter);
    if (!wrapper) return;

    const query = input.value.trim().toLowerCase();
    wrapper.querySelectorAll('tbody tr').forEach((row) => {
        const matches = !query || row.textContent.toLowerCase().includes(query);
        row.classList.toggle('hidden', !matches);
    });
});

// ─── Saved filter presets ────────────────────────────────────────────────────
// "Presets" dropdown next to each report's other topbar filter controls (Leads
// Report, TSA Performance, RTS Report) — lets a user save the page's current
// TOP-LEVEL filters (team, date range, product — whatever's in the URL query
// string) under a name and reapply them in one click, instead of re-clicking
// the same combination every visit. Entirely client-side: a preset is just
// { name, query } (query = a captured window.location.search), stored in
// localStorage under `filterPresets:<key>` — one array per page, keyed by the
// trigger button's data-preset-key (e.g. "leads-report"), so Leads Report's
// saved views never bleed into TSA Performance's list or vice versa. No
// backend/database involvement.
//
// One shared implementation drives every page's dropdown — each trigger button
// carries data-preset-key (the localStorage key) and data-preset-base-url (the
// page's own route, e.g. {{ route('leads-report') }}) — rather than duplicating
// this logic per view.
//
// Delegated from document, for consistency with this file's other
// dropdown-closing patterns (e.g. the global-search dropdown above) — NOT
// because it's required to survive softRefresh: @push('topbar-right') content
// (which is where every one of these dropdowns lives) renders inside <header>,
// outside <main>, and softRefresh only ever replaces main.innerHTML.
const PRESET_STORAGE_PREFIX = 'filterPresets:';

function getPresets(key) {
    try {
        const parsed = JSON.parse(localStorage.getItem(PRESET_STORAGE_PREFIX + key) || '[]');
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

function setPresets(key, presets) {
    try {
        localStorage.setItem(PRESET_STORAGE_PREFIX + key, JSON.stringify(presets));
    } catch {
        // Storage unavailable/full (e.g. private browsing) — fail silently,
        // same spirit as showToast's "no container, do nothing" guard.
    }
}

// Same-name save overwrites in place (no duplicate-name confirmation) — the
// simplest reasonable behavior per this feature's scope.
function savePreset(key, name, query) {
    const presets = getPresets(key).filter((p) => p.name !== name);
    presets.push({ name, query });
    setPresets(key, presets);
}

function deletePreset(key, name) {
    setPresets(key, getPresets(key).filter((p) => p.name !== name));
}

function escapePresetHtml(s) {
    return String(s).replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[c]);
}

// Rebuilds a dropdown panel's contents from localStorage — called on open, and
// again after any save/delete so the list reflects the change immediately.
function renderPresetPanel(panel, key) {
    const presets = getPresets(key);

    const rows = presets.map((p) => `
        <div class="flex items-center" data-preset-row data-preset-name="${escapePresetHtml(p.name)}">
            <button type="button" data-preset-apply
                class="flex-1 min-w-0 text-left px-3 py-1.5 text-xs font-mono text-slate-600 dark:text-slate-400 hover:bg-yellow-50 dark:hover:bg-yellow-950/40 hover:text-yellow-700 dark:hover:text-yellow-400 transition-colors truncate cursor-pointer">
                ${escapePresetHtml(p.name)}
            </button>
            <button type="button" data-preset-delete aria-label="Delete preset ${escapePresetHtml(p.name)}"
                class="px-2 text-slate-300 dark:text-slate-600 hover:text-red-500 dark:hover:text-red-400 transition-colors cursor-pointer shrink-0">&times;</button>
        </div>
    `).join('');

    panel.innerHTML = `
        ${presets.length
            ? '<div class="px-3 pt-2 pb-1 text-[10px] font-mono font-semibold tracking-widest text-slate-400 uppercase">Saved Views</div>'
            : '<p class="px-3 pt-2 pb-1 text-xs font-mono text-slate-400">No saved views yet</p>'}
        ${rows}
        <div class="border-t border-slate-100 dark:border-slate-700 mt-1 pt-1">
            <button type="button" data-preset-save
                class="w-full text-left px-3 py-1.5 text-xs font-mono text-yellow-700 dark:text-yellow-400 hover:bg-yellow-50 dark:hover:bg-yellow-950/40 transition-colors cursor-pointer">
                + Save current filters...
            </button>
        </div>
    `;
}

// Click-outside-to-close lives in THIS same listener, as the final fallthrough
// branch below, rather than a second document 'click' listener — the two used
// to be separate, but save/delete both re-render the panel via
// panel.innerHTML (see renderPresetPanel), which detaches the just-clicked
// button from the DOM. A second listener running afterward on that same click
// event would call e.target.closest('[data-preset-widget]') on the
// now-detached button, get null back, and immediately hide the panel it had
// just re-rendered open — so every save/delete looked like it silently did
// nothing. Keeping every branch (including the outside-click check) as
// mutually-exclusive early-return checks on ONE listener means a save/delete
// click can never also fall through to the "outside click" branch within the
// same dispatch.
document.addEventListener('click', async (e) => {
    const trigger = e.target.closest('[data-preset-trigger]');
    if (trigger) {
        const panel = trigger.closest('[data-preset-widget]')?.querySelector('[data-preset-panel]');
        if (!panel) return;
        const isHidden = panel.classList.contains('hidden');
        // Only one preset panel is ever on a page, but close-all-first keeps
        // this correct even if that ever changes (same guard the date-picker
        // pattern doesn't need, since each of its instances owns its own panel).
        document.querySelectorAll('[data-preset-panel]').forEach((p) => p.classList.add('hidden'));
        document.querySelectorAll('[data-preset-trigger]').forEach((t) => t.setAttribute('aria-expanded', 'false'));
        if (isHidden) {
            renderPresetPanel(panel, trigger.dataset.presetKey);
            panel.classList.remove('hidden');
            trigger.setAttribute('aria-expanded', 'true');
        }
        return;
    }

    const applyBtn = e.target.closest('[data-preset-apply]');
    if (applyBtn) {
        const widget = applyBtn.closest('[data-preset-widget]');
        const widgetTrigger = widget?.querySelector('[data-preset-trigger]');
        const row = applyBtn.closest('[data-preset-row]');
        if (!widgetTrigger || !row) return;
        const preset = getPresets(widgetTrigger.dataset.presetKey).find((p) => p.name === row.dataset.presetName);
        // Plain navigation, not softRefresh: applying a preset can change the
        // team (a different route segment's worth of data entirely, e.g.
        // leads-report-all vs leads-report), which softRefresh's in-place
        // <main> swap isn't guaranteed to render correctly for — a full
        // navigation is the same trade every other filter control on this
        // page already makes when its target view differs from the current one.
        if (preset) window.location.href = widgetTrigger.dataset.presetBaseUrl + preset.query;
        return;
    }

    const deleteBtn = e.target.closest('[data-preset-delete]');
    if (deleteBtn) {
        const widget = deleteBtn.closest('[data-preset-widget]');
        const widgetTrigger = widget?.querySelector('[data-preset-trigger]');
        const panel = widget?.querySelector('[data-preset-panel]');
        const row = deleteBtn.closest('[data-preset-row]');
        if (!widgetTrigger || !panel || !row) return;
        const name = row.dataset.presetName;
        if (!await window.showConfirm(`Delete saved view "${name}"?`, { confirmText: 'Delete' })) return;
        deletePreset(widgetTrigger.dataset.presetKey, name);
        renderPresetPanel(panel, widgetTrigger.dataset.presetKey);
        return;
    }

    const saveBtn = e.target.closest('[data-preset-save]');
    if (saveBtn) {
        const widget = saveBtn.closest('[data-preset-widget]');
        const widgetTrigger = widget?.querySelector('[data-preset-trigger]');
        const panel = widget?.querySelector('[data-preset-panel]');
        if (!widgetTrigger || !panel) return;
        const name = (prompt('Name this preset:') || '').trim();
        if (!name) return;
        savePreset(widgetTrigger.dataset.presetKey, name, window.location.search);
        renderPresetPanel(panel, widgetTrigger.dataset.presetKey);
        return;
    }

    // Outside click: only reached if none of the branches above matched —
    // i.e. the click wasn't on a trigger/apply/delete/save control (whether
    // or not that control is still attached to the DOM by this point).
    if (e.target.closest('[data-preset-widget]')) return;
    document.querySelectorAll('[data-preset-panel]:not(.hidden)').forEach((p) => p.classList.add('hidden'));
    document.querySelectorAll('[data-preset-trigger]').forEach((t) => t.setAttribute('aria-expanded', 'false'));
});

document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    document.querySelectorAll('[data-preset-panel]:not(.hidden)').forEach((p) => p.classList.add('hidden'));
    document.querySelectorAll('[data-preset-trigger]').forEach((t) => t.setAttribute('aria-expanded', 'false'));
});

// ─── Horizontal-scroll shadow for wide tables ─────────────────────────────────
// UI/UX review finding: every [data-scroll-shadow] container (Leads Report's
// 13+-column hourly tables, TSA Performance's pivot table, etc.) scrolls
// sideways with no visible hint that there's more off-screen — a first-time
// viewer has no reason to suspect a column is cut off, on desktop or mobile.
//
// The overlay divs are NOT children of the scrolling element itself — an
// absolutely-positioned child of an overflow:auto box is still part of that
// box's own scrollable content and drifts sideways with everything else,
// which would defeat the point. Each [data-scroll-shadow] element is wrapped
// in an extra position:relative parent that does NOT scroll; the shadows are
// absolutely positioned against THAT wrapper instead, so they stay pinned to
// the visible left/right edge regardless of the inner scroll offset.
//
// The wrapper copies el's COMPUTED flex/grid sizing (not its classes) so it
// takes over el's spot in whatever layout it was sitting in (e.g. Leads
// Report's table-beside-a-pie-chart row needs flex-1/min-w-0 preserved) —
// copying classes instead would double up el's own card styling (border/
// shadow/background) wherever the scrollable div IS the visible card, like
// TSA Performance's pivot table, not just a layout participant.
function initScrollShadows() {
    document.querySelectorAll('[data-scroll-shadow]').forEach((el) => {
        if (el.dataset.scrollShadowReady) {
            updateScrollShadow(el);
            return;
        }
        el.dataset.scrollShadowReady = '1';

        const computed = getComputedStyle(el);
        const wrapper = document.createElement('div');
        wrapper.style.position  = 'relative';
        wrapper.style.overflow  = 'visible';
        wrapper.style.flex      = computed.flex;
        wrapper.style.minWidth  = computed.minWidth;
        wrapper.style.maxWidth  = computed.maxWidth;
        wrapper.style.width     = computed.display === 'block' ? '' : computed.width;
        wrapper.style.alignSelf = computed.alignSelf;
        el.parentNode.insertBefore(wrapper, el);
        wrapper.appendChild(el);

        const make = (side) => {
            const div = document.createElement('div');
            div.style.cssText = `position:absolute; top:0; bottom:0; ${side}:0; width:32px;
                pointer-events:none; z-index:20; opacity:0; transition:opacity 150ms ease;
                background:linear-gradient(to ${side === 'left' ? 'right' : 'left'}, rgba(0,0,0,0.28), transparent);`;
            wrapper.appendChild(div);
            return div;
        };
        el.__scrollShadowLeft  = make('left');
        el.__scrollShadowRight = make('right');
        updateScrollShadow(el);
    });
}

function updateScrollShadow(el) {
    const canLeft  = el.scrollLeft > 0;
    const canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 1;
    if (el.__scrollShadowLeft)  el.__scrollShadowLeft.style.opacity  = canLeft  ? '1' : '0';
    if (el.__scrollShadowRight) el.__scrollShadowRight.style.opacity = canRight ? '1' : '0';
}

// scroll doesn't bubble, so this has to be delegated in the capture phase to
// catch it from any descendant scrolling container.
document.addEventListener('scroll', (e) => {
    if (e.target.nodeType === 1 && e.target.hasAttribute('data-scroll-shadow')) {
        updateScrollShadow(e.target);
    }
}, true);

window.addEventListener('resize', () => {
    document.querySelectorAll('[data-scroll-shadow]').forEach(updateScrollShadow);
});

document.addEventListener('DOMContentLoaded', initScrollShadows);

// softRefresh only swaps <main>'s content — wrap it so any newly-inserted
// scrollable table gets its overlay + initial state without a separate
// per-page re-init call (same reasoning as [data-rerun] above, but this
// needs to run for every softRefresh, not just opt-in pages).
const __baseSoftRefresh = window.softRefresh;
window.softRefresh = async function (...args) {
    const result = await __baseSoftRefresh.apply(this, args);
    initScrollShadows();
    // Re-stamp the Telesales Department card's friendly date labels AND
    // comma-formatted money fields — a softRefresh (team/date filter change
    // on the Dashboard) replaces <main>'s whole innerHTML with fresh
    // server-rendered markup, whose date labels start empty and whose money
    // fields carry plain uncommaed values straight from the DB again (see
    // tssInitOnLoad below); this only runs once on true first page load via
    // the separate DOMContentLoaded/readyState check otherwise.
    tssInitOnLoad();
    return result;
};

// TELESALES SUMMARY CARD (Dashboard's whiteboard-style editable Recent
// Orders replacement, 2026-09-09) — event-delegated from document, not
// direct listeners on each entry, since softRefresh (the team/date filter
// forms elsewhere on the Dashboard) replaces <main>'s content wholesale and
// would silently drop any directly-attached listener (same reasoning as the
// Include Restocking toggle's own delegated listener in dashboard.blade.php).
//
// Fixed 3-slot layout matching the physical whiteboard exactly (explicit
// request, 2026-09-09: "no scroll because it is like this in the picture
// only") — 2 small prior-day columns ([data-tss-small], gross/net only) and
// one large today block ([data-tss-today], full fields) — never an
// open-ended add/delete history list.
//
// Follow-up request (2026-09-09): each slot's date is independently
// editable via a native <input type="date"> (data-tss-date-input) instead
// of fixed to whatever the server computed on page load — changing it
// AJAX-loads that date's saved summary via GET /telesales-summary
// (tssLoadDate below) so switching, say, the left small column from "Sep 8"
// to "Sep 3" shows Sep 3's real numbers instead of silently keeping Sep 8's
// values under a relabeled date. data-date always mirrors the date input's
// current value — it exists only so save/load helpers below don't need to
// re-read the <input> in every call site.
function tssCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

// A saved zero shows as the grey placeholder, never as a real value, so
// nobody has to erase "0.00" before typing. Save still sends 0 for a blank.
function tssBlankIfZero(value) {
    return Number(String(value ?? '').replace(/,/g, '')) === 0 ? '' : value;
}

function tssSetFieldValue(container, name, value) {
    const el = tssField(container, name);
    if (!el) return;
    el.value = el.hasAttribute('data-money-field') ? tssBlankIfZero(value) : (value ?? '');
    if (el.hasAttribute('data-money-field') && el.value !== '') tssFormatMoneyInput(el);
}

async function tssLoadDate(container, date) {
    container.dataset.date = date;
    const isToday = container.hasAttribute('data-tss-today');

    try {
        const res = await fetch(`/telesales-summary?date=${encodeURIComponent(date)}`, {
            headers: { 'Accept': 'application/json' },
        });
        const data = await res.json();
        const summary = data.summary || null;

        tssSetFieldValue(container, 'gross_sales', summary?.gross_sales ?? '');
        tssSetFieldValue(container, 'net_income', summary?.net_income ?? '');

        if (isToday) {
            tssSetFieldValue(container, 'top_seller_name', summary?.top_seller_name ?? '');
            tssSetFieldValue(container, 'top_seller_gross_sales', summary?.top_seller_gross_sales ?? '');
            tssSetFieldValue(container, 'top_seller_net_income', summary?.top_seller_net_income ?? '');
            tssSetFieldValue(container, 'top_team_name', summary?.top_team_name ?? '');
            tssSetFieldValue(container, 'top_team_gross_sales', summary?.top_team_gross_sales ?? '');
            tssSetFieldValue(container, 'top_team_net_income', summary?.top_team_net_income ?? '');

            // Fixed rows now (one per configured team, not a free-form
            // add/remove list) — just re-stamp each row's own count by slug
            // instead of tearing down and rebuilding the DOM.
            const savedBySlug = new Map((summary?.sub_team_counts || []).map(row => [row.slug, row.count]));
            container.querySelectorAll('[data-subteam-row]').forEach(row => {
                const countInput = row.querySelector('[data-subteam-count]');
                const saved = savedBySlug.get(row.dataset.subteamSlug);
                countInput.value = tssBlankIfZero(saved);
            });
            tssUpdateOverallTsas(container);
        }
    } catch {
        window.showToast('Failed to load that date — request error.', 'error');
    }
    tssRenderAurora();
}

function tssReadSubTeamRows(container) {
    return Array.from(container.querySelectorAll('[data-subteam-row]')).map(row => ({
        slug:  row.dataset.subteamSlug,
        name:  row.dataset.subteamName,
        count: parseInt(row.querySelector('[data-subteam-count]').value, 10) || 0,
    }));
}

// "Overall Working TSA's" is derived, not typed in — always the live sum of
// the fixed per-team count fields (explicit request, 2026-09-10: "the
// overall working tsa is automatically equal to the per team"), so it can
// never disagree with the two numbers it represents. Re-run on every
// keystroke in a count field (see the 'input' listener below) and right
// after a date-switch AJAX load re-stamps the fields (tssLoadDate above).
function tssUpdateOverallTsas(today) {
    const display = today.querySelector('[data-overall-tsas]');
    if (!display) return;
    const total = Array.from(today.querySelectorAll('[data-subteam-count]'))
        .reduce((sum, el) => sum + (parseInt(el.value, 10) || 0), 0);
    display.textContent = total;
}

function tssField(container, name) {
    return container.querySelector(`[data-field="${name}"]`);
}

// Money fields (Gross Sales, Net Income, Top Seller/Team Gross & Net) are
// plain text inputs, not type="number" — the browser rejects commas
// outright in a number field, and there's no live way to insert them as the
// user types one, so live comma-formatting (explicit request, 2026-09-10:
// "even like 3,000 it should be like this") requires text + manual
// formatting instead. tssMoneyValue() strips the display commas back out
// before a value is read for submission — the backend's numeric validation
// (DashboardController::storeTelesalesSummary) has no idea about commas and
// must never see them.
function tssMoneyValue(container, name) {
    const el = tssField(container, name);
    return el ? el.value.replace(/,/g, '') : '';
}

// Formats a raw numeric string as the user types: strips everything but
// digits/one decimal point, inserts thousand separators into the integer
// part, and preserves the cursor position relative to the END of the
// string (typing always happens at the end for a plain amount field — this
// avoids the cursor visibly jumping to the wrong spot every time a comma is
// inserted/removed as digits are added).
function tssFormatMoneyInput(input) {
    const raw = input.value;
    const cursorFromEnd = raw.length - input.selectionEnd;

    // Keep digits, at most one leading minus (Net Income can go negative),
    // and at most one decimal point with up to 2 digits after it.
    let cleaned = raw.replace(/[^\d.-]/g, '');
    const isNegative = cleaned.startsWith('-');
    cleaned = cleaned.replace(/-/g, '');
    const firstDot = cleaned.indexOf('.');
    if (firstDot !== -1) {
        cleaned = cleaned.slice(0, firstDot + 1) + cleaned.slice(firstDot + 1).replace(/\./g, '').slice(0, 2);
    }

    const [intPart, decPart] = cleaned.split('.');
    const withCommas = (intPart || '').replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const formatted = (isNegative ? '-' : '') + withCommas + (decPart !== undefined ? '.' + decPart : '');

    input.value = formatted;
    const newPos = Math.max(0, formatted.length - cursorFromEnd);
    input.setSelectionRange(newPos, newPos);
}

async function tssPost(body, button) {
    button.disabled = true;
    try {
        const res = await fetch('/telesales-summary', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-TOKEN': tssCsrfToken(),
                'Accept': 'application/json',
            },
            body,
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            window.showToast(data.message || 'Failed to save — check the values and try again.', 'error');
            return false;
        }
        window.showToast('Saved.', 'success');
        return true;
    } catch {
        window.showToast('Failed to save: request error.', 'error');
        return false;
    } finally {
        button.disabled = false;
    }
}

async function tssSaveSmall(small, button) {
    const body = new URLSearchParams();
    body.set('summary_date', small.dataset.date);
    body.set('gross_sales', tssMoneyValue(small, 'gross_sales') || '0');
    body.set('net_income', tssMoneyValue(small, 'net_income') || '0');
    await tssPost(body, button);
}

async function tssSaveToday(today, button) {
    const body = new URLSearchParams();
    body.set('summary_date', today.dataset.date);
    body.set('gross_sales', tssMoneyValue(today, 'gross_sales') || '0');
    body.set('net_income', tssMoneyValue(today, 'net_income') || '0');
    body.set('top_seller_name', tssField(today, 'top_seller_name').value);
    body.set('top_seller_gross_sales', tssMoneyValue(today, 'top_seller_gross_sales') || '0');
    body.set('top_seller_net_income', tssMoneyValue(today, 'top_seller_net_income') || '0');
    body.set('top_team_name', tssField(today, 'top_team_name').value);
    body.set('top_team_gross_sales', tssMoneyValue(today, 'top_team_gross_sales') || '0');
    body.set('top_team_net_income', tssMoneyValue(today, 'top_team_net_income') || '0');
    body.set('sub_team_counts', JSON.stringify(tssReadSubTeamRows(today)));
    await tssPost(body, button);
}

document.addEventListener('click', (e) => {
    const smallSaveBtn = e.target.closest('[data-tss-small-save]');
    if (smallSaveBtn) {
        const small = smallSaveBtn.closest('[data-tss-small]');
        if (small) tssSaveSmall(small, smallSaveBtn);
        return;
    }

    const todaySaveBtn = e.target.closest('[data-tss-today-save]');
    if (todaySaveBtn) {
        const today = todaySaveBtn.closest('[data-tss-today]');
        if (today) tssSaveToday(today, todaySaveBtn);
        return;
    }
});

// Live comma-formatting for every money field (explicit request, 2026-09-10:
// "even like 3,000 it should be like this") — reformats on every keystroke
// so the separators appear as soon as the value crosses a thousand, not
// just after the field loses focus.
document.addEventListener('input', (e) => {
    if (e.target.matches('[data-money-field]')) tssFormatMoneyInput(e.target);

    // "Overall Working TSA's" (explicit request, 2026-09-10: "automatically
    // equal to the per team") — re-sum live on every keystroke in either
    // team's own count field, not just on save/load.
    if (e.target.matches('[data-subteam-count]')) {
        const today = e.target.closest('[data-tss-today]');
        if (today) tssUpdateOverallTsas(today);
    }

    if (e.target.closest('#telesalesSummaryCard')) tssRenderAurora();
});

// Friendly date label (explicit request, 2026-09-10: "September 09, 2026"
// instead of the native date input's own "09/09/2026" display) — the
// native <input type="date"> is kept as the real control (its text just
// made invisible via CSS, see the two partials' own comments), so this
// only ever updates the overlay <span data-tss-date-label> sitting on top
// of it, never the input's own value.
const TSS_DATE_FORMATS = {
    long:  { month: 'long', day: '2-digit', year: 'numeric' },
    short: { month: 'short', day: 'numeric' },
    full:  { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' },
};

function tssFormatDateLabel(container) {
    const dateInput = container.querySelector('[data-tss-date-input]');
    const label = container.querySelector('[data-tss-date-label]');
    if (!dateInput || !label || !dateInput.value) return;

    // Parsed as local calendar date, not UTC — new Date('2026-09-09') would
    // otherwise parse as UTC midnight, which underflows to Sept 8 in any
    // timezone behind UTC (e.g. US timezones), same class of bug the shared
    // date-picker partial's own toLocalISO() comment documents.
    const [y, m, d] = dateInput.value.split('-').map(Number);
    const parsed = new Date(y, m - 1, d);
    label.textContent = parsed.toLocaleDateString('en-US', TSS_DATE_FORMATS[label.dataset.dateFormat] ?? TSS_DATE_FORMATS.long);
}

function tssFormatAllDateLabels() {
    document.querySelectorAll('[data-tss-small], [data-tss-today]').forEach(tssFormatDateLabel);
}

// Server-rendered Blade sets a money field's initial value as the plain
// number straight from the DB (e.g. value="89102.00") — comma-formatting
// only ever ran on live typing (the 'input' listener) and on an AJAX date-
// switch's own tssSetFieldValue(), so a value that arrived via a normal
// full page load/reload (the common case: opening the Dashboard, or
// reloading after Save) never got formatted at all. Confirmed live: saved
// values displayed as "89102.00" with no comma until the field was
// actually retyped. Runs the same pass this file already uses for date
// labels, at the same two call sites (initial load, softRefresh).
function tssFormatAllMoneyFields() {
    document.querySelectorAll('[data-money-field]').forEach((el) => {
        el.value = tssBlankIfZero(el.value);
        if (el.value !== '') tssFormatMoneyInput(el);
    });
    document.querySelectorAll('[data-subteam-count]').forEach((el) => {
        el.value = tssBlankIfZero(el.value);
    });
}

function tssInitOnLoad() {
    tssFormatAllDateLabels();
    tssFormatAllMoneyFields();
    tssRenderAurora();
    // Input widths are measured from the real font; before Sora arrives they
    // come out too narrow and clip the last digit.
    document.fonts?.ready.then(tssRenderAurora);
}

// Telesales Aurora design (2026-11-05): everything here is derived display —
// the 3-day net curve, vs-previous delta, margin, and share bars.
// Nothing derived is stored; the saved fields stay exactly as before. Runs on
// load, softRefresh, every keystroke in the card, and after a date switch.
// [data-tss-small] blocks are nested inside [data-tss-today], so the hero's
// gross/net fields must stay FIRST in the DOM: tssField() returns the first
// match, and Save/load for today depend on that.
const TSS_PESO = '<span class="tsa-peso" role="img" aria-label="peso">P</span>';

function tssAmount(value, decimals = 2) {
    return Math.abs(value).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

function tssMoney(value, decimals = 2) {
    return (value < 0 ? '−' : '') + TSS_PESO + tssAmount(value, decimals);
}

function tssShortDate(iso) {
    const [y, m, d] = (iso || '').split('-').map(Number);
    return y ? new Date(y, m - 1, d).toLocaleDateString('en-US', TSS_DATE_FORMATS.short) : '';
}

// Inputs here look like plain text, so each one is sized to its own content —
// that keeps the peso sign snug against the number at any length.
function tssFitInput(input) {
    const probe = document.createElement('span');
    const cs = getComputedStyle(input);
    probe.style.cssText = `position:absolute;visibility:hidden;white-space:pre;font-family:${cs.fontFamily};font-size:${cs.fontSize};font-weight:${cs.fontWeight};letter-spacing:${cs.letterSpacing}`;
    probe.textContent = input.value || input.placeholder;
    document.body.appendChild(probe);
    input.style.width = `${Math.ceil(probe.getBoundingClientRect().width) + 6}px`;
    probe.remove();
}

// The person's accent from Settings → Appearance, as plain values. The chart's
// SVG is rasterized on export, where CSS variables don't resolve, and the glow
// needs rgb channels to vary its strength between light and dark mode.
function tssAuroraAccent(card) {
    const root = getComputedStyle(document.documentElement);
    const hex = (name, fallback) => {
        const value = root.getPropertyValue(name).trim();
        return /^#[0-9a-f]{6}$/i.test(value) ? value : fallback;
    };
    const rgb = (color) => [1, 3, 5].map((i) => parseInt(color.slice(i, i + 2), 16));
    const primary = hex('--color-primary', '#CA8A04');
    const secondary = hex('--color-secondary', '#EAB308');
    const [r, g, b] = rgb(primary);

    card.style.setProperty('--tsa-a', primary);
    card.style.setProperty('--tsa-b', secondary);
    card.style.setProperty('--tsa-a-rgb', rgb(primary).join(','));
    card.style.setProperty('--tsa-b-rgb', rgb(secondary).join(','));
    card.style.setProperty('--tsa-on-a', (0.299 * r + 0.587 * g + 0.114 * b) > 125 ? '#17120A' : '#FFFFFF');
    return { primary, fill: rgb(primary).join(',') };
}

function tssAuroraChart(days, accent) {
    // Two points when today has no net income yet: one above each day panel.
    const xs = days.length === 2 ? [25, 75] : [16.67, 50, 83.33];
    const nets = days.map((d) => d.net);
    const hi = Math.max(0, ...nets);
    const lo = Math.min(0, ...nets);
    const y = (v) => 14 + (hi - v) / ((hi - lo) || 1) * 72;
    const pts = nets.map((v, i) => [xs[i], y(v)]);

    let line = `M${pts[0][0]} ${pts[0][1]}`;
    for (let i = 1; i < pts.length; i++) {
        const mid = (pts[i - 1][0] + pts[i][0]) / 2;
        line += ` C${mid} ${pts[i - 1][1]} ${mid} ${pts[i][1]} ${pts[i][0]} ${pts[i][1]}`;
    }
    const area = `M0 ${pts[0][1]} L${line.slice(1)} L100 ${pts[pts.length - 1][1]} L100 100 L0 100 Z`;

    const marks = pts.map(([px, py], i) => {
        const neg = nets[i] < 0;
        return `<i class="tsa-pt ${i === 2 ? 'is-now' : ''}" style="left:${px}%;top:${py}%"></i>`
            + `<span class="tsa-lab ${neg ? 'is-neg' : ''}" style="left:${px}%;top:calc(${py}% ${neg ? '+ 12px' : '- 26px'})"><em>${tssShortDate(days[i].date)}</em> ${tssMoney(nets[i], 0)}</span>`;
    }).join('');

    return `<div class="tsa-zero" style="top:${y(0)}%"></div>`
        + `<svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true"><defs><linearGradient id="tsaFill" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="rgba(${accent.fill},.3)"/><stop offset="1" stop-color="rgba(${accent.fill},0)"/></linearGradient></defs>`
        + `<path d="${area}" fill="url(#tsaFill)"/><path d="${line}" fill="none" stroke="${accent.primary}" stroke-width="2.5" vector-effect="non-scaling-stroke" stroke-linecap="round"/></svg>${marks}`;
}

function tssRenderAurora() {
    const card = document.getElementById('telesalesSummaryCard');
    const today = card?.querySelector('[data-tss-today]');
    if (!today) return;

    const amount = (container, name) => parseFloat(tssMoneyValue(container, name)) || 0;
    const slot = (container) => ({ date: container.dataset.date, gross: amount(container, 'gross_sales'), net: amount(container, 'net_income') });
    const days = [...today.querySelectorAll('[data-tss-small]')].map(slot);
    const now = slot(today);
    const previous = days[days.length - 1];
    const set = (selector, html) => { const el = today.querySelector(selector); if (el) el.innerHTML = html; };

    today.querySelectorAll('[data-money-field]').forEach((input) => {
        tssFitInput(input);
        input.classList.toggle('is-neg', parseFloat(input.value.replace(/,/g, '')) < 0);
    });

    // A blank today isn't a ₱0 day: until net income is entered there's nothing
    // to compare, so no delta and no today point (otherwise every morning reads
    // as a big loss).
    const hasToday = tssMoneyValue(today, 'net_income') !== '';
    const change = now.net - previous.net;
    set('[data-tsa-delta]', hasToday ? `${change < 0 ? '−' : '+'}${TSS_PESO}${tssAmount(change)} vs ${tssShortDate(previous.date)}` : '');
    today.querySelector('[data-tsa-delta]')?.classList.toggle('is-neg', hasToday && change < 0);

    set('[data-tsa-plot]', tssAuroraChart(hasToday ? [...days, now] : days, tssAuroraAccent(card)));
    set('[data-tsa-margin]', hasToday && now.gross ? `${(now.net / now.gross * 100).toFixed(1)}%` : '—');

    [['seller', 'top_seller'], ['team', 'top_team']].forEach(([key, field]) => {
        const name = tssField(today, `${field}_name`)?.value.trim() || '';
        const gross = amount(today, `${field}_gross_sales`);
        const share = now.gross > 0 ? gross / now.gross * 100 : 0;
        const letters = name.split(/\s+/).map((w) => w[0] || '').slice(0, key === 'team' ? 1 : 2).join('').toUpperCase();
        const avatar = today.querySelector(`[data-tsa-avatar="${key}"]`);
        if (avatar) avatar.textContent = letters || '—';
        const bar = today.querySelector(`[data-tsa-bar="${key}"]`);
        if (bar) bar.style.width = `${Math.max(0, Math.min(100, share))}%`;
        set(`[data-tsa-share="${key}"]`, now.gross > 0 ? `${share.toFixed(1)}% of today's gross` : 'No gross yet today');
    });
}

// Bare 'DOMContentLoaded' alone risks silently never firing this: app.js is
// loaded as a Vite module script, which defers execution until after the
// HTML is parsed — by the time this line runs, the event may already have
// fired (timing is genuinely borderline per spec, and was confirmed live to
// leave every date label permanently blank on first page load in at least
// one real environment). readyState check covers both orderings: run now
// if the DOM is already ready, otherwise wait for the event like normal.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', tssInitOnLoad);
} else {
    tssInitOnLoad();
}

document.addEventListener('change', (e) => {
    const dateInput = e.target.closest('[data-tss-date-input]');
    if (!dateInput) return;

    const container = dateInput.closest('[data-tss-small], [data-tss-today]');
    if (!container || !dateInput.value) return;

    tssFormatDateLabel(container);
    tssLoadDate(container, dateInput.value);
});

// Calendar-picker-only date fields (explicit follow-up, 2026-09-11: "why
// is it like hidden date picker... i want only they will pick in the
// calendar") — the <input type="date"> itself is opacity-0 and
// pointer-events-none (see the two partials' own comments for why), so a
// real click can never reach it or its native day/month/year segments
// directly; only the calendar-icon trigger (data-tss-date-trigger) below
// can ever open a picker.
//
// The picker itself used to be the OS-native showPicker() popup — replaced
// with a Tailwind-styled dropdown calendar (explicit request, 2026-09-12:
// "make date picker has design use tailwind css components") since
// showPicker()'s own popup is rendered by the browser/OS and cannot be
// restyled with CSS at all (confirmed: no CSS pierces it in any browser).
// tssBuildCalendar() below renders a real HTML/Tailwind month grid instead;
// picking a day still just sets the hidden <input type="date">'s value and
// fires 'change' on it, so every downstream listener (tssFormatDateLabel,
// tssLoadDate) keeps working unmodified.
let tssOpenCalendar = null;
let tssOpenCalendarInput = null;

function tssCloseCalendar() {
    if (!tssOpenCalendar) return;
    tssOpenCalendar.remove();
    tssOpenCalendar = null;
    tssOpenCalendarInput = null;
    document.removeEventListener('mousedown', tssOutsideCalendarClick, true);
}

function tssOutsideCalendarClick(e) {
    if (tssOpenCalendar && !tssOpenCalendar.contains(e.target)) tssCloseCalendar();
}

function tssBuildCalendar(dateInput) {
    const popup = document.createElement('div');
    popup.className = 'absolute z-50 top-full right-0 mt-2 w-64 rounded-xl border-2 border-black bg-white dark:bg-slate-800 shadow-lg p-3 font-mono';

    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const max = dateInput.max ? new Date(dateInput.max + 'T00:00:00') : null;
    const [vy, vm, vd] = (dateInput.value || dateInput.max).split('-').map(Number);
    let viewYear = vy, viewMonth = vm - 1;
    const selected = dateInput.value ? new Date(vy, vm - 1, vd) : null;

    function render() {
        popup.innerHTML = '';

        const header = document.createElement('div');
        header.className = 'flex items-center justify-between mb-2';

        const prevBtn = document.createElement('button');
        prevBtn.type = 'button';
        prevBtn.className = 'w-7 h-7 flex items-center justify-center rounded-md hover:bg-amber-100 dark:hover:bg-amber-900/30 text-slate-600 dark:text-slate-300 cursor-pointer';
        prevBtn.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>';
        prevBtn.addEventListener('click', () => {
            viewMonth--;
            if (viewMonth < 0) { viewMonth = 11; viewYear--; }
            render();
        });

        const label = document.createElement('span');
        label.className = 'text-sm font-bold text-slate-800 dark:text-slate-100';
        label.textContent = new Date(viewYear, viewMonth, 1).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });

        const nextBtn = document.createElement('button');
        nextBtn.type = 'button';
        nextBtn.className = 'w-7 h-7 flex items-center justify-center rounded-md hover:bg-amber-100 dark:hover:bg-amber-900/30 text-slate-600 dark:text-slate-300 cursor-pointer';
        nextBtn.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>';
        nextBtn.addEventListener('click', () => {
            viewMonth++;
            if (viewMonth > 11) { viewMonth = 0; viewYear++; }
            render();
        });

        header.append(prevBtn, label, nextBtn);
        popup.appendChild(header);

        const grid = document.createElement('div');
        grid.className = 'grid grid-cols-7 gap-1 text-center';

        ['S', 'M', 'T', 'W', 'T', 'F', 'S'].forEach((d) => {
            const cell = document.createElement('span');
            cell.className = 'text-[10px] font-semibold text-slate-400 uppercase';
            cell.textContent = d;
            grid.appendChild(cell);
        });

        const firstDay = new Date(viewYear, viewMonth, 1).getDay();
        const daysInMonth = new Date(viewYear, viewMonth + 1, 0).getDate();

        for (let i = 0; i < firstDay; i++) grid.appendChild(document.createElement('span'));

        for (let day = 1; day <= daysInMonth; day++) {
            const cellDate = new Date(viewYear, viewMonth, day);
            const isFuture = max && cellDate > max;
            const isToday = cellDate.getTime() === today.getTime();
            const isSelected = selected && cellDate.getTime() === selected.getTime();

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = day;
            btn.disabled = isFuture;

            let cls = 'w-8 h-8 flex items-center justify-center rounded-full text-xs transition-colors ';
            if (isFuture) {
                cls += 'text-slate-300 dark:text-slate-600 cursor-not-allowed';
            } else if (isSelected) {
                cls += 'bg-primary text-white font-bold cursor-pointer';
            } else if (isToday) {
                cls += 'border border-primary text-primary font-bold cursor-pointer hover:bg-amber-100 dark:hover:bg-amber-900/30';
            } else {
                cls += 'text-slate-700 dark:text-slate-200 cursor-pointer hover:bg-amber-100 dark:hover:bg-amber-900/30';
            }
            btn.className = cls;

            if (!isFuture) {
                btn.addEventListener('click', () => {
                    const iso = `${cellDate.getFullYear()}-${String(cellDate.getMonth() + 1).padStart(2, '0')}-${String(cellDate.getDate()).padStart(2, '0')}`;
                    dateInput.value = iso;
                    dateInput.dispatchEvent(new Event('change', { bubbles: true }));
                    tssCloseCalendar();
                });
            }

            grid.appendChild(btn);
        }

        popup.appendChild(grid);

        const todayRow = document.createElement('div');
        todayRow.className = 'mt-2 pt-2 border-t border-slate-200 dark:border-slate-700 flex justify-center';
        const todayBtn = document.createElement('button');
        todayBtn.type = 'button';
        todayBtn.className = 'text-xs font-semibold text-primary hover:underline cursor-pointer';
        todayBtn.textContent = 'Today';
        todayBtn.addEventListener('click', () => {
            const iso = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
            dateInput.value = iso;
            dateInput.dispatchEvent(new Event('change', { bubbles: true }));
            tssCloseCalendar();
        });
        todayRow.appendChild(todayBtn);
        popup.appendChild(todayRow);
    }

    render();
    return popup;
}

document.addEventListener('click', (e) => {
    const trigger = e.target.closest('[data-tss-date-trigger]');
    if (!trigger) {
        return;
    }

    const container = trigger.closest('[data-tss-small], [data-tss-today]');
    const dateInput = container?.querySelector('[data-tss-date-input]');
    if (!dateInput) return;

    // Clicking the trigger for an already-open popup just closes it;
    // clicking a DIFFERENT trigger closes the old one and opens the new.
    const alreadyOpenForThis = tssOpenCalendarInput === dateInput;
    if (tssOpenCalendar) tssCloseCalendar();
    if (alreadyOpenForThis) return;

    // Positioning anchor needs its own relative wrapper — the trigger's own
    // parent (the date row) is already `relative` in both partials for the
    // label/icon overlay, so the popup anchors to that same box.
    const anchor = trigger.closest('.relative') || container;
    const popup = tssBuildCalendar(dateInput, anchor);
    anchor.style.position = anchor.style.position || 'relative';
    anchor.appendChild(popup);
    tssOpenCalendar = popup;
    tssOpenCalendarInput = dateInput;

    // Deferred so this same click doesn't immediately re-trigger the
    // outside-click listener and close the popup it just opened.
    setTimeout(() => document.addEventListener('mousedown', tssOutsideCalendarClick, true), 0);
});

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && tssOpenCalendar) tssCloseCalendar();
});

// Defense in depth: the input is pointer-events-none so a mouse/touch
// click can't focus it directly, but keyboard Tab order can still reach
// it — without this, arrow keys/typed digits could silently change the
// date with the visible label lagging behind until the next 'change'
// (blur or Enter). Escape/Tab/Shift are left alone so focus can still
// leave normally; every other key that would edit an open date input is
// blocked outright.
document.addEventListener('keydown', (e) => {
    if (!e.target.matches('[data-tss-date-input]')) return;
    if (['Tab', 'Escape'].includes(e.key)) return;
    e.preventDefault();
});

// ─── Product name anonymizer (Leads Report module-wide) ──────────────────────
// Explicit request, 2026-10-09: a toggle (layouts/app.blade.php, ALWAYS
// present there — not page-pushed) that, when on, shows every product as
// "Product 1" / "Product 2" / etc. instead of its real name, across every
// page under this layout (Dashboard, Leads Report, TSA Performance x3, RTS
// Report, Analytics/Charts) — originally built Leads-Report-local, widened
// here after a direct follow-up ("all in the leads report module ... like
// in the dashboard, and others") to one shared control/state instead of a
// per-page one. Admin/config pages (Product Management, TSA Management)
// share this same layout but deliberately carry NO [data-product-name]
// spans in their own templates — real names are required there to actually
// manage data, so this toggle has nothing to act on even though it's
// visible on those pages too.
//
// [data-product-name] + its data-product-real/data-product-index siblings
// are added per-page (e.g. leads-report.blade.php's Product Summary row and
// per-product heading) — this function only drives the shared toggle/
// state, never assumes which pages have the markup.
const PRODUCT_ANON_STORAGE_KEY = 'productNameAnonymized';

function applyProductNameAnonymizer(anonymized) {
    document.querySelectorAll('[data-product-name]').forEach((el) => {
        el.textContent = anonymized ? ('Product ' + el.dataset.productIndex) : el.dataset.productReal;
    });
    // A PNG-snapshot export button's own title (app.js's table-actions
    // export handler reads btn.dataset.exportTitle at CLICK time, not live
    // DOM text) — kept in sync here too, so an export taken while
    // anonymized doesn't leak the real name into the downloaded image's own
    // title bar. Only buttons whose card contains a [data-product-name]
    // heading are touched — a page's other export buttons (e.g. "Product
    // Summary"/"Grand Total" on Leads Report, whose titles are generic
    // strings, never product names) are left alone.
    document.querySelectorAll('[data-export-png]').forEach((btn) => {
        const card = btn.closest('.bg-white.dark\\:bg-slate-900.rounded-xl');
        const heading = card?.querySelector('h2 [data-product-name]');
        if (heading) {
            btn.dataset.exportTitle = anonymized ? ('Product ' + heading.dataset.productIndex) : heading.dataset.productReal;
        }
    });
}

function wireProductNameAnonymizer() {
    const toggle = document.getElementById('productNameToggle');
    if (!toggle) return;

    let anonymized = false;
    try { anonymized = localStorage.getItem(PRODUCT_ANON_STORAGE_KEY) === '1'; } catch { /* private window etc. */ }
    toggle.checked = anonymized;
    applyProductNameAnonymizer(anonymized);

    // The toggle itself lives in <header>, outside <main> — softRefresh
    // never touches it, so this listener only needs to attach once, not
    // re-wire on every page:refreshed the way the [data-product-name]
    // re-apply below does.
    if (!toggle.dataset.anonWired) {
        toggle.dataset.anonWired = '1';
        toggle.addEventListener('change', () => {
            applyProductNameAnonymizer(toggle.checked);
            try { localStorage.setItem(PRODUCT_ANON_STORAGE_KEY, toggle.checked ? '1' : '0'); } catch { /* best-effort */ }
        });
    }
}

document.addEventListener('DOMContentLoaded', wireProductNameAnonymizer);
// <main>'s own [data-product-name] spans are swapped out wholesale on every
// softRefresh (team/date/product filter change) — re-apply the CURRENT
// toggle state against the fresh DOM, same "state lives in the toggle
// itself, re-stamp after every swap" pattern as initScrollShadows() above.
// Reads toggle.checked directly rather than localStorage again since
// they're already in sync (the toggle's own 'change' handler keeps both
// updated together).
document.addEventListener('page:refreshed', () => {
    const toggle = document.getElementById('productNameToggle');
    if (toggle) applyProductNameAnonymizer(toggle.checked);
});
