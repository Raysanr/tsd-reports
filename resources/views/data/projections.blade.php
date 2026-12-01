@extends('layouts.data')
@section('title', 'Projections')
@section('subtitle', 'P&L targets & planning — every figure auto-saves as you type')

@section('content')

<style>
    /* Row drag-reorder drop indicator (explicit request, 2026-10-02) —
       top border = will drop ABOVE this row, bottom border = will drop
       BELOW it, so the final position is clear before you release
       (root-caused live: the drop used to always land one row off from
       where it visually looked like it would). Both borders transition in
       (explicit follow-up, 2026-10-06: "smooth transition ... not like
       blinking") instead of snapping on/off as the cursor crosses row
       boundaries — a plain 2px solid border has nothing to transition
       FROM, so each starts at 0 width/transparent and animates to its
       real value; box-sizing keeps the row's own height from jumping by
       ~2px as the border grows in. */
    .pj-row { border-top: 2px solid transparent; border-bottom: 2px solid transparent; box-sizing: border-box; transition: border-color 120ms ease; }
    .pj-row-drag-over-before { border-top-color: var(--color-primary, #CA8A04); }
    .pj-row-drag-over:not(.pj-row-drag-over-before) { border-bottom-color: var(--color-primary, #CA8A04); }
</style>

{{-- Intro paragraph removed (explicit request, 2026-09-23: "i want you te
     remove this") — the OPENING TEAM / CLOSING TEAM row labels below now
     carry that context instead. --}}
<div class="mb-6 flex items-end justify-between gap-4 flex-wrap">
    <div class="flex items-end gap-3 flex-wrap">
        {{-- Month picker (explicit request, 2026-10-01: "add date picker
             like in the other tabs" then "like month only the
             selection"; wired up for real, 2026-10-02, once Projections
             became per-month — "it will be one date picker and one add
             projection button") — picking a month here navigates
             straight to it (same "pick it, see it immediately" pattern
             Expected Income's own date-range filter uses), reading
             whichever month already has data or seeding a blank new one. --}}
        @include('data._month-picker', ['name' => 'month', 'value' => $month, 'navigate' => true])

        {{-- Add Projection (explicit request, 2026-10-02: "add (add
             projection) button and then when user click that it will pop
             up modal that can select month that can be select") — opens
             its own modal with a SEPARATE copy of the same month-grid
             widget (navigate: false, so picking a cell there only updates
             that modal's own display/hidden field, waiting for the
             explicit "Add" button below instead of navigating
             immediately the way the top filter does). Picking a month
             that already has data just switches to viewing it (explicit
             decision, same day) — ensureSeededForMonth() makes creating
             a brand-new month and opening an existing one the exact same
             server-side action. --}}
        <button type="button" id="pjAddProjectionBtn"
                class="inline-flex items-center gap-1.5 text-sm font-mono font-semibold px-3 py-2 rounded-lg border border-line dark:border-slate-600 bg-white dark:bg-slate-800 text-ink dark:text-slate-100 shadow-sm hover:border-primary/50 hover:text-primary transition-colors cursor-pointer">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
            Add Projection
        </button>
    </div>
    <div class="flex items-center gap-3">
        <span id="pjSaveStatus" class="text-xs font-mono text-slate-400 dark:text-slate-500 min-h-[1.25rem]"></span>
        {{-- PNG only — this page is card-based, not a <table>/<tr> (see
             table-actions.blade.php's own 'pngOnly' doc comment), so a
             CSV export has nothing to walk. --}}
        @include('partials.table-actions', ['target' => 'pjColumns', 'name' => 'projections-' . $month, 'title' => 'Projections', 'subtitle' => \Illuminate\Support\Carbon::createFromFormat('Y-m', $month)->format('F Y'), 'pngOnly' => true])
    </div>
</div>

{{-- Add Projection modal — same shared/visual shell as the existing
     "Add Row" modal further down this page, just with a month-grid
     instead of a name/type form. --}}
<div id="pjAddProjectionModal" hidden class="fixed inset-0 z-50 flex items-center justify-center p-4">
    <div class="absolute inset-0 bg-black/50" data-close-add-projection-modal></div>
    <div class="relative bg-white dark:bg-slate-900 rounded-2xl shadow-xl w-full max-w-sm p-6 font-mono">
        <h3 class="text-sm font-bold uppercase tracking-wide text-ink dark:text-slate-100 mb-4">Add Projection</h3>
        <p class="text-xs text-ink-muted dark:text-slate-400 mb-4">Pick a month — a month with no data yet starts blank; one that already has data just opens it.</p>
        @include('data._month-picker', ['name' => 'add_projection_month', 'value' => now()->format('Y-m'), 'navigate' => false])
        <p id="pjAddProjectionError" class="text-xs text-red-600 dark:text-red-400 hidden mt-3"></p>
        <div class="flex justify-end gap-2 pt-5">
            <button type="button" data-close-add-projection-modal class="text-sm px-4 py-2 rounded-lg border border-line dark:border-slate-600 text-ink dark:text-slate-100">Cancel</button>
            <button type="button" id="pjAddProjectionConfirm" class="text-sm px-4 py-2 rounded-lg bg-primary text-white font-semibold">Add</button>
        </div>
    </div>
</div>

@php
    // 3x2 grid — Shift/Individual Monthly/Individual Daily columns,
    // Opening/Closing rows (explicit request, 2026-09-24, per a hand-drawn
    // layout diagram) — Telesales Department pulled OUT of this grid
    // entirely and rendered separately, floated to the right and
    // vertically centered against the whole 2-row block.
    // One row per shift column — Opening/Closing, or one per partner in
    // Partners Data Management (ProjectionColumn::shiftKeys()).
    $shiftRows = collect(\App\Models\ProjectionColumn::shiftKeys())->map(function ($shiftKey) use ($computed) {
        $rowKeys = \App\Models\ProjectionColumn::shiftRowKeys($shiftKey);
        return $computed->whereIn('column.key', $rowKeys)->sortBy(fn ($e) => array_search($e['column']->key, $rowKeys));
    });
    $telesalesEntry = $computed->firstWhere('column.key', 'telesales_department');
@endphp

{{-- Telesales Department (left) + the 3-column x 2-row Opening/Closing
     grid (right) now share ONE SINGLE horizontal scroll container
     (explicit correction, 2026-10-02: "i want make it fix and the only
     scrollable is the whole including Telesales Department" — reverses
     the earlier 2026-09-24 "each side keeps its own independent
     horizontal scroll" decision, which cut the grid off mid-card on
     narrow screens with no way to scroll Telesales Department back into
     view at the same time). Telesales Department no longer centers
     vertically against the grid (items-center dropped) since both now
     sit inside the SAME flex row and must scroll together, not float
     independently. --}}
<div id="pjColumns" class="overflow-x-auto -mx-4 md:-mx-8 px-4 md:px-8 pb-2">
    <div class="flex items-start gap-5 w-max">
        {{-- Same natural card width as the other 6 (no more hardcoded
             300px, explicit request 2026-09-24: "the card of Telesales
             Department is same as other cards"). --}}
        @if($telesalesEntry)
        <div class="shrink-0 w-[22rem]">
            @include('data.projections._column', ['entry' => $telesalesEntry])
        </div>
        @endif

        <div class="grid grid-cols-3 gap-5">
            @foreach($shiftRows as $shiftRow)
                @foreach($shiftRow as $entry)
                    @include('data.projections._column', ['entry' => $entry])
                @endforeach
            @endforeach
        </div>
    </div>
</div>

{{-- Add-custom-row modal (explicit request, 2026-09-26: "add like + icon
     on Selling And Marketing and Operating Costs ... has modal ... if it
     is editable or fixed") — ONE shared modal for every card's own + icon,
     not one per card, since only Opening/Closing Shift ever show the icon
     in the first place. #pjAddRowModal starts hidden; pj.js's own
     openAddRowModal()/closeAddRowModal() toggle the [hidden] attribute. --}}
<div id="pjAddRowModal" hidden class="fixed inset-0 z-50 flex items-center justify-center p-4">
    <div class="absolute inset-0 bg-black/50" data-close-add-row-modal></div>
    <div class="relative bg-white dark:bg-slate-900 rounded-2xl shadow-xl w-full max-w-sm p-6 font-mono">
        <h3 class="text-sm font-bold uppercase tracking-wide text-ink dark:text-slate-100 mb-4">Add Row</h3>
        <form id="pjAddRowForm" class="space-y-4">
            <div>
                <label class="block text-[11px] font-semibold tracking-widest text-ink-muted dark:text-slate-400 uppercase mb-1">Row Name</label>
                <input type="text" name="label" required maxlength="255"
                       class="w-full text-sm border border-line dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-ink dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-primary/40">
            </div>
            <div>
                <label class="block text-[11px] font-semibold tracking-widest text-ink-muted dark:text-slate-400 uppercase mb-1">Starting Amount (optional)</label>
                <input type="text" inputmode="decimal" name="initial_value" placeholder="0.00"
                       class="w-full text-sm text-right border border-line dark:border-slate-600 rounded-lg px-3 py-2 bg-white dark:bg-slate-800 text-ink dark:text-slate-100 focus:outline-none focus:ring-2 focus:ring-primary/40">
            </div>
            <div>
                <label class="block text-[11px] font-semibold tracking-widest text-ink-muted dark:text-slate-400 uppercase mb-2">Type</label>
                <div class="flex gap-4 text-sm text-ink dark:text-slate-100">
                    <label class="inline-flex items-center gap-1.5 cursor-pointer">
                        <input type="radio" name="is_fixed" value="0" checked class="text-primary focus:ring-primary/40">
                        Editable
                    </label>
                    <label class="inline-flex items-center gap-1.5 cursor-pointer">
                        <input type="radio" name="is_fixed" value="1" class="text-primary focus:ring-primary/40">
                        Fixed
                    </label>
                </div>
                <p class="text-xs text-ink-muted dark:text-slate-400 mt-1.5">Editable rows can be changed later on Opening/Closing Shift. Fixed rows only change here.</p>
            </div>
            <p id="pjAddRowError" class="text-xs text-red-600 dark:text-red-400 hidden"></p>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" data-close-add-row-modal class="text-sm px-4 py-2 rounded-lg border border-line dark:border-slate-600 text-ink dark:text-slate-100">Cancel</button>
                <button type="submit" class="text-sm px-4 py-2 rounded-lg bg-primary text-white font-semibold">Add Row</button>
            </div>
        </form>
    </div>
</div>

@push('scripts')
<script>
(function () {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const saveTimers = new WeakMap();
    const globalStatus = document.getElementById('pjSaveStatus');
    const columnsEl = document.getElementById('pjColumns');

    function fmtMoney(n) {
        return Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    function fmtNumber(n, decimals = 0) {
        return Number(n).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
    }
    function fmtPct(n) {
        return (Number(n) * 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '%';
    }
    // Money inputs are type="text" (explicit request, 2026-09-23: "i want
    // has comma... like for example 1,000") — a native type="number" can't
    // display thousands separators at all. parseMoney strips them back out
    // before anything numeric happens.
    function parseMoney(str) {
        return Number(String(str).replace(/,/g, ''));
    }

    // Live comma-formatting AS the user types (explicit follow-up,
    // 2026-09-23: "auto comma even when typing not just when it is
    // saved") — reformats on every keystroke while preserving cursor
    // position by counting digits-from-the-end rather than a raw index,
    // since inserting/removing commas shifts everything after them. Only
    // the integer part gets grouped; a decimal point and what follows it
    // pass through untouched so "1234.5" can still become "12345" as more
    // digits are typed after the point.
    function liveFormatMoney(input) {
        const raw = input.value;
        const caretFromEnd = raw.length - (input.selectionStart ?? raw.length);

        const cleaned = raw.replace(/[^0-9.]/g, '');
        const firstDot = cleaned.indexOf('.');
        const intPart = firstDot === -1 ? cleaned : cleaned.slice(0, firstDot);
        const fracPart = firstDot === -1 ? '' : cleaned.slice(firstDot);
        const grouped = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        const formatted = grouped + fracPart;

        if (formatted === raw) return;
        input.value = formatted;
        const pos = Math.max(0, formatted.length - caretFromEnd);
        input.setSelectionRange(pos, pos);
    }

    function flashStatus(text, isError) {
        if (!globalStatus) return;
        globalStatus.textContent = text;
        globalStatus.classList.toggle('text-red-500', !!isError);
        globalStatus.classList.toggle('text-slate-400', !isError);
        clearTimeout(flashStatus._t);
        flashStatus._t = setTimeout(() => { if (globalStatus.textContent === text) globalStatus.textContent = ''; }, 2500);
    }

    // Rewrites every derived (read-only) figure in one column's card from a
    // freshly computed payload — same shape ProjectionCalculator::forColumn()
    // returns, so both updateColumn() and updateRates() responses work here
    // unchanged. P&L row $ values now live in <input> elements (explicit
    // request, 2026-09-23: "the number are editable not the percentage"),
    // so those are updated via .value, not .textContent — and only when
    // NOT the focused element, so a save triggered by one row's own edit
    // never clobbers what the user is still typing in it.
    function applyComputed(card, computed) {
        const t = computed.target_card, p = computed.pnl;

        card.querySelectorAll('[data-out]').forEach((el) => {
            const key = el.dataset.out;
            // leads_stat is this new top-of-card block's own key (NOT
            // "leads_needed" — that one stays 0-decimal further down this
            // same card as "Total Leads Needed"; this one is money-style
            // 2-decimal, matching the real template screenshot), reading
            // from the exact same t.leads_needed figure.
            if (key === 'leads_stat') {
                if (el.tagName !== 'INPUT') el.textContent = fmtMoney(t.leads_needed);
                return;
            }
            if (!(key in t)) return;
            // average_order_value/conversion_rate (top-of-card stats block,
            // 2026-09-28) can be real <input>s now (editable per column,
            // same as every other pj-field) as well as read-only spans —
            // skip inputs here, setValue()/dedicated handling below covers
            // them so a focused field is never clobbered mid-type, same
            // convention as every other editable figure on this page.
            if (el.tagName === 'INPUT') return;
            // average_order_value/conversion_rate format differently from
            // every other [data-out] key here — money with 2 decimals, and
            // ×100 with a % sign, respectively — so they're handled as
            // their own cases rather than falling into the generic
            // fmtNumber() path below.
            if (key === 'average_order_value') { el.textContent = fmtMoney(t[key]); return; }
            if (key === 'conversion_rate') { el.textContent = fmtPct(t[key]); return; }
            const decimals = (key === 'orders_needed' && t[key] < 100) || key === 'upselling_rate' ? 2 : 0;
            el.textContent = fmtNumber(t[key], decimals);
        });

        // average_order_value/leads_needed/conversion_rate <input>s (this
        // new top block, plus AOV's pre-existing target-card input) —
        // resynced across every matching element on this card, same
        // "querySelectorAll, not querySelector" reasoning as setValue()
        // below, so both AOV fields (or both Leads fields, if a future
        // change adds a second) never drift apart after a save.
        card.querySelectorAll('input[data-field="average_order_value"]').forEach((el) => {
            if (document.activeElement !== el) el.value = fmtMoney(t.average_order_value);
        });
        card.querySelectorAll('input[data-field="leads_override"]').forEach((el) => {
            if (document.activeElement !== el) el.value = fmtNumber(t.leads_needed, 2);
        });
        card.querySelectorAll('input[data-field="conversion_rate_override"]').forEach((el) => {
            if (document.activeElement !== el) el.value = fmtNumber(t.conversion_rate * 100, 2);
        });

        // Only Opening Shift's P&L rows are real <input>s (explicit
        // decision, 2026-09-23, after the cross-card formula chain was
        // found: the other 3 cards' rows are read-only <span>s, since
        // they're pure =F39/6-style formulas in the real sheet, not
        // independent cells) — this one helper handles both shapes by
        // checking the element's tag, so applyComputed() doesn't need to
        // know which card it's refreshing.
        // querySelectorAll, not querySelector — the new top-of-card stats
        // block (explicit request, 2026-09-28) duplicates # of Orders/
        // Average Order Value as read-only displays alongside their
        // original spots on this same card, so every matching element
        // needs to stay in sync on a live edit, not just the first one
        // found.
        const setValue = (selector, val, isPct = false) => {
            const els = card.querySelectorAll(selector);
            if (!els.length) return;
            const text = isPct ? fmtPct(val) : fmtMoney(val);
            els.forEach((el) => {
                if (el.tagName === 'INPUT') {
                    if (document.activeElement !== el) el.value = text;
                } else {
                    el.textContent = text;
                }
            });
        };
        const setPct = (rateKey, val) => {
            const el = card.querySelector(`[data-rate-pct="${rateKey}"]`);
            if (el) el.textContent = fmtPct(p.gross_sales ? val / p.gross_sales : 0);
        };

        setValue('[data-orders="1"]', p.orders);
        setValue('[data-gross-sales="1"]', p.gross_sales);
        setValue('[data-pnl-input="cancelled"], [data-pnl="cancelled"]', p.cancelled);
        setPct('cancelled', p.cancelled);
        setValue('[data-pnl-input="returns"], [data-pnl="returns"]', p.returns);
        setPct('returns', p.returns);
        setValue('[data-pnl-input="delivered"], [data-pnl="delivered"]', p.delivered);
        setPct('delivered', p.delivered);
        setValue('[data-pnl-input="tax_allocation"], [data-pnl="tax_allocation"]', p.tax_allocation);
        setPct('tax_allocation', p.tax_allocation);
        setValue('[data-pnl-input="product_cost"], [data-pnl="product_cost"]', p.product_cost);
        setPct('product_cost', p.product_cost);
        setValue('[data-pnl="gross_profit"]', p.gross_profit);
        setValue('[data-pnl="gross_profit_pct"]', p.gross_profit_pct, true);
        setValue('[data-pnl="total_selling_costs"]', p.total_selling_costs);
        setValue('[data-pnl="total_selling_costs_pct"]', p.total_selling_costs_pct, true);
        setValue('[data-pnl="income_before_opex"]', p.income_before_opex);
        setValue('[data-pnl="income_before_opex_pct"]', p.income_before_opex_pct, true);
        const incomeBeforeOpexEl = card.querySelector('[data-pnl="income_before_opex"]');
        if (incomeBeforeOpexEl) {
            incomeBeforeOpexEl.classList.toggle('text-red-600', p.income_before_opex < 0);
            incomeBeforeOpexEl.classList.toggle('dark:text-red-400', p.income_before_opex < 0);
        }
        setValue('[data-pnl="total_operating_costs"]', p.total_operating_costs);
        setValue('[data-pnl="total_operating_costs_pct"]', p.total_operating_costs_pct, true);
        setValue('[data-pnl="net_income"]', p.net_income);
        setValue('[data-pnl="net_income_pct"]', p.net_income_pct, true);
        // Explicit request, 2026-09-28: "the net income it should be green
        // if positive ... and if negative it should be red," applied here
        // too so a live edit recolors it the same way a fresh page load
        // already does (see _column.blade.php's own static render).
        const netIncomeEl = card.querySelector('[data-pnl="net_income"]');
        if (netIncomeEl) {
            netIncomeEl.classList.toggle('text-red-600', p.net_income < 0);
            netIncomeEl.classList.toggle('dark:text-red-400', p.net_income < 0);
            netIncomeEl.classList.toggle('text-green-600', p.net_income >= 0);
            netIncomeEl.classList.toggle('dark:text-green-400', p.net_income >= 0);
        }

        // Target Upselling Rate / Pick-up Rate live in the target card, not
        // the P&L table, so they're not plain $ values — reuse setValue's
        // input-vs-span handling but format as a plain number, not money.
        const upsellEl = card.querySelector('[data-field="upselling_rate_override"]');
        if (upsellEl && document.activeElement !== upsellEl) upsellEl.value = fmtNumber(t.upselling_rate, 2);
        const pickupEl = card.querySelector('[data-rate="pickup_rate"][data-mode="leads"]');
        if (pickupEl && document.activeElement !== pickupEl) pickupEl.value = fmtNumber(t.pickup_rate, 0);

        Object.entries(p.selling_lines || {}).forEach(([key, val]) => {
            setValue(`[data-line-input="${key}"], [data-line="${key}"]`, val);
            setPct(key, val);
        });
        Object.entries(p.operating_lines || {}).forEach(([key, val]) => {
            setValue(`[data-line-input="${key}"], [data-line="${key}"]`, val);
            setPct(key, val);
        });
    }

    // Rate inputs exist once PER COLUMN (each column shows every row's own
    // $ or %), but they all share the same underlying Setting — after any
    // rate save, every OTHER column's matching input must be resynced to
    // the authoritative saved fraction (converted back to THAT column's
    // own $ amount for dollar-mode inputs, since the same fraction means a
    // different dollar figure in each column's own Gross Sales), not just
    // this one. This is the fix for the corruption seen earlier: inputs
    // were never resynced after save, so a stale on-screen value could get
    // edited again and re-submitted on top of an already-changed server
    // value.
    function syncRateInputs(key, fraction, computedByKey) {
        columnsEl.querySelectorAll(`.pj-rate-field[data-rate="${key}"]`).forEach((el) => {
            if (document.activeElement === el) return;
            if (el.dataset.mode === 'dollar') {
                const card = el.closest('.pj-card');
                const grossSales = computedByKey?.[card?.dataset.key]?.pnl?.gross_sales;
                if (grossSales) el.value = fmtMoney(fraction * grossSales);
            } else if (el.dataset.mode === 'leads') {
                // Target Pick-up Rate's displayed value is Leads Needed ×
                // this fraction — resync against THIS column's own Leads
                // Needed, same per-column back-solve convention as
                // data-mode="dollar" above uses Gross Sales.
                const card = el.closest('.pj-card');
                const leadsNeeded = computedByKey?.[card?.dataset.key]?.target_card?.leads_needed;
                if (leadsNeeded != null) el.value = fmtNumber(fraction * leadsNeeded, 0);
            } else {
                el.value = Math.round(fraction * 100 * 10000) / 10000;
            }
        });
    }

    // --- Column inputs (label, net_income_target, average_order_value, tsa_count) ---
    function saveColumnField(input) {
        const card = input.closest('.pj-card');
        const status = card?.querySelector('.pj-card-status');
        if (!card) return;

        clearTimeout(saveTimers.get(input));
        saveTimers.delete(input);
        if (status) status.textContent = 'Saving…';

        const field = input.dataset.field;
        // Every numeric field arrives comma-formatted from the server
        // (e.g. Number of Leads "2,500.00"), so strip commas for all of
        // them, not only data-money ones — a raw "2,500.00" failed the
        // server's numeric check with a 422 (2026-12-01). Only the card
        // label is free text.
        // An emptied box still sends '' (clears a nullable override).
        const typed = (field === 'label' || input.value.trim() === '') ? input.value : parseMoney(input.value);
        if (field !== 'label' && Number.isNaN(typed)) { if (status) status.textContent = 'Failed'; return; }

        // Gross Sales and # of Orders are two views of the SAME stored
        // field (orders_override — explicit request, 2026-09-23: "the
        // Gross Sales is editable and the number of orders"): # of Orders
        // saves the typed number as-is, Gross Sales back-solves it to
        // orders first (÷ this column's own Average Order Value) before
        // saving, since the server only ever stores orders_override, never
        // a separate gross-sales override.
        let sendValue = typed;
        if (input.dataset.grossSales === '1') {
            const aovInput = card.querySelector('[data-field="average_order_value"]');
            const aov = aovInput ? parseMoney(aovInput.value) : 0;
            if (!aov) { if (status) status.textContent = 'Failed'; return; }
            sendValue = typed / aov;
        }
        // conversion_rate_override is typed as a whole percent (20.00 =
        // 20%, matching every other rate input on this page) but stored as
        // a fraction (0.20) — same convention as every pj-rate-field.
        if (input.dataset.mode === 'percent') {
            sendValue = Number(typed) / 100;
        }

        const body = new URLSearchParams();
        body.set(field, sendValue);
        body.set('_method', 'PATCH');

        fetch(card.dataset.action, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: body.toString(),
        })
            .then((res) => (res.ok ? res.json() : Promise.reject(res)))
            .then((data) => {
                if (status) {
                    status.textContent = 'Saved';
                    setTimeout(() => { if (status.textContent === 'Saved') status.textContent = ''; }, 1500);
                }
                if (input.dataset.money === '1' && document.activeElement !== input) {
                    input.value = fmtMoney(typed);
                }
                // Editing Opening Shift's own Orders/Net Income Target/AOV
                // cascades into the other 3 DERIVED cards (×2/÷6/÷24 — see
                // ProjectionCalculator's own doc comment), so every
                // column's fresh figures come back as `all`, not just this
                // one — apply every one of them, not only `computed`
                // (this card's own), or the other 3 cards stay stale until
                // a manual reload (explicit request, 2026-09-23: "no need
                // to reload the page to see the updated").
                if (Array.isArray(data?.all)) {
                    data.all.forEach((entry) => {
                        const entryCard = columnsEl.querySelector(`.pj-card[data-key="${entry.column.key}"]`);
                        if (entryCard) applyComputed(entryCard, entry);
                    });
                } else if (data?.computed) {
                    applyComputed(card, data.computed);
                }
            })
            .catch(() => {
                if (status) status.textContent = 'Failed';
                window.showToast?.('Could not save — try again.', 'error');
            });
    }

    // --- Rate inputs. Two flavors share this one PATCH endpoint (the
    // underlying Setting is always a fraction, 0.05 = 5%): the target-card
    // inputs (target_margin/conversion_rate/pickup_rate) are typed as
    // whole percents, unchanged; the P&L row inputs (data-mode="dollar",
    // explicit request 2026-09-23: "the number are editable not the
    // percentage") are typed as a dollar amount and back-solved into a
    // fraction using THIS row's own column's current Gross Sales before
    // sending — editing $500 of Cancelled on a column with 3,840,000
    // Gross Sales saves rate 500/3840000, same as if 0.013% had been
    // typed directly. ---
    function saveRate(input) {
        clearTimeout(saveTimers.get(input));
        saveTimers.delete(input);
        const key = input.dataset.rate;
        const isDollar = input.dataset.mode === 'dollar';
        const isLeads = input.dataset.mode === 'leads';
        const typed = isDollar ? parseMoney(input.value) : Number(input.value);
        if (Number.isNaN(typed)) return;

        let fraction;
        if (isLeads) {
            // Target Pick-up Rate's displayed value is Leads Needed × this
            // fraction — back-solve against THIS column's own Leads Needed
            // (already on-screen, read-only), same convention as the
            // dollar-mode branch below uses Gross Sales.
            const ownCard = input.closest('.pj-card');
            const leadsNeededEl = ownCard?.querySelector('[data-out="leads_needed"]');
            const leadsNeeded = leadsNeededEl ? Number(leadsNeededEl.textContent.replace(/,/g, '')) : 0;
            if (!leadsNeeded) {
                window.showToast?.('Not saved: set this card\'s Number of Leads first.', 'error');
                return;
            }
            fraction = typed / leadsNeeded;
        } else if (input.dataset.amount === '1') {
            // Partners' Tax Allocation and Operating Costs: saved as the
            // typed ₱ amount itself, per card (2026-12-01 for Operating).
            fraction = typed;
        } else if (isDollar) {
            // Every rate is shared, but only the 2 BASE shifts (Opening
            // and, since 2026-09-23, Closing — "okay now in the downpart
            // is the closing team") are actually computed from Orders ×
            // AOV × rate — every other card is DERIVED from one of them
            // (×2/sum / ÷tsaCount / ÷24 — see ProjectionCalculator's own
            // doc comment, root-caused 2026-09-23 from the user's own
            // sheet screenshot showing "=F39/6"). Dollar-mode rows are
            // only ever rendered as <input>s on those 2 base cards (see
            // _column.blade.php's own $editable), so back-solving against
            // THIS input's own card's Gross Sales is always correct here
            // — Opening's edit uses Opening's own Gross Sales, Closing's
            // uses Closing's own, never the other shift's (an earlier bug
            // this session hardcoded Opening's card unconditionally,
            // which was fine before Closing existed but would have been
            // wrong the moment Closing became independently editable).
            const ownCard = input.closest('.pj-card');
            const grossSalesEl = ownCard?.querySelector('[data-gross-sales="1"]');
            const grossSales = grossSalesEl ? parseMoney(grossSalesEl.value) : 0;
            // A ₱ amount is stored as a % of Gross Sales, so with Gross
            // Sales at 0 there is nothing to store — say so instead of
            // silently dropping the edit (2026-12-01, "it can't save").
            if (!grossSales) {
                window.showToast?.('Not saved: enter Gross Sales (or Number of Leads / Orders) on this card first. Costs are kept as a % of Gross Sales.', 'error');
                return;
            }
            fraction = typed / grossSales;
        } else {
            fraction = typed / 100;
        }
        const isAmount = input.dataset.amount === '1';
        const shift = (key === 'tax_allocation' || isAmount) ? input.closest('.pj-card')?.dataset.key : null;

        fetch('{{ route('data.projections.update-rates') }}', {
            method: 'PATCH',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-TOKEN': csrfToken,
            },
            // Tax Allocation is saved per shift, never shared across cards.
            body: `key=${encodeURIComponent(key)}&value=${encodeURIComponent(fraction)}` + (shift ? `&shift=${encodeURIComponent(shift)}` : '') + (isAmount && key !== 'tax_allocation' ? '&amount=1' : ''),
        })
            .then((res) => (res.ok ? res.json() : Promise.reject(res)))
            .then((data) => {
                flashStatus('Saved — recalculated', false);
                const computedByKey = {};
                if (Array.isArray(data?.computed)) {
                    data.computed.forEach((computed) => { computedByKey[computed.column.key] = computed; });
                }
                if (!shift && data?.rates && key in data.rates) syncRateInputs(key, data.rates[key], computedByKey);
                if (Array.isArray(data?.computed)) {
                    data.computed.forEach((computed) => {
                        const card = columnsEl.querySelector(`.pj-card[data-key="${computed.column.key}"]`);
                        if (card) applyComputed(card, computed);
                    });
                }
            })
            .catch(() => {
                flashStatus('Could not save — try again.', true);
                window.showToast?.('Could not save this rate — try again.', 'error');
            });
    }

    columnsEl.addEventListener('input', (e) => {
        const field = e.target.closest('.pj-field');
        const rate = e.target.closest('.pj-rate-field');
        const input = field || rate;
        if (!input) return;

        // Live comma-formatting as the user types (explicit follow-up,
        // 2026-09-23: "auto comma even when typing not just when it is
        // saved") — every money-flavored input (data-money="1" pj-fields,
        // data-mode="dollar" pj-rate-fields), not just after a save
        // settles.
        if (input.dataset.money === '1' || input.dataset.mode === 'dollar') {
            liveFormatMoney(input);
        }

        if (field) {
            const status = field.closest('.pj-card')?.querySelector('.pj-card-status');
            if (status) status.textContent = '';
        }

        clearTimeout(saveTimers.get(input));
        saveTimers.set(input, setTimeout(() => (field ? saveColumnField(field) : saveRate(rate)), 600));
    });

    // capture phase — 'blur' doesn't bubble, delegation needs it. Guards
    // against double-submitting a value already flushed by the debounce
    // timer a moment earlier (the timer is cleared/deleted inside each
    // save*() call, so a stale blur firing right after finds nothing
    // pending and safely re-sends the CURRENT input.value instead of
    // racing an in-flight request with different data).
    columnsEl.addEventListener('blur', (e) => {
        const field = e.target.closest('.pj-field');
        const rate = e.target.closest('.pj-rate-field');
        if (field) saveColumnField(field);
        else if (rate) saveRate(rate);
    }, true);

    // Select-all-on-focus (explicit request, 2026-10-09: typing "5" into a
    // field showing "0" was producing "50" — the leading 0 is a real value,
    // not a placeholder, so with nothing selected a click just drops the
    // caret next to it instead of replacing it).
    columnsEl.addEventListener('focus', (e) => {
        const input = e.target.closest('.pj-field, .pj-rate-field');
        if (input) input.select();
    }, true);

    columnsEl.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter') return;
        const input = e.target.closest('.pj-field, .pj-rate-field');
        if (input) { e.preventDefault(); input.blur(); }
    });

    // --- Add/remove custom rows (explicit request, 2026-09-26: "add like
    // + icon on Selling And Marketing and Operating Costs ... has modal
    // ... if it is editable or fixed"). A new/removed row changes every
    // card's own row LIST, not just a value — applyComputed() above only
    // ever updates existing elements' text, so both actions reload the
    // page on success rather than trying to inject new row markup into
    // every card's own DOM by hand. ---
    const addRowModal = document.getElementById('pjAddRowModal');
    const addRowForm = document.getElementById('pjAddRowForm');
    const addRowError = document.getElementById('pjAddRowError');
    let addRowContext = null; // { section, card } — set when + is clicked.

    function openAddRowModal(section, card) {
        addRowContext = { section, card };
        addRowError.classList.add('hidden');
        addRowForm.reset();
        addRowModal.hidden = false;
        addRowForm.querySelector('[name="label"]').focus();
    }
    function closeAddRowModal() {
        addRowModal.hidden = true;
        addRowContext = null;
    }

    columnsEl.addEventListener('click', async (e) => {
        // Lock toggle (explicit request, 2026-10-02: "add lock icon ...
        // when it is lock it can't edit", then "make a smooth transition
        // of lock ... like animation") — locking swaps every one of this
        // card's own fields between a real <input> and a read-only <span>,
        // a structural change applyComputed() can't express in place, so
        // the server renders the card's own fresh partial (updateColumn()'s
        // own 'cardHtml', only present on an is_locked save) and this
        // cross-fades the OLD card out, swaps the DOM, then fades the NEW
        // one in — no page reload at all.
        const lockBtn = e.target.closest('[data-pj-lock-toggle]');
        if (lockBtn) {
            const card = lockBtn.closest('.pj-card');
            const nowLocked = lockBtn.dataset.locked !== '1';
            const body = new URLSearchParams();
            body.set('is_locked', nowLocked ? '1' : '0');
            body.set('_method', 'PATCH');
            lockBtn.disabled = true;
            card.style.transition = 'opacity 180ms ease';
            card.style.opacity = '0.25';
            fetch(card.dataset.action, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: body.toString(),
            })
                .then((res) => (res.ok ? res.json() : Promise.reject(res)))
                .then((data) => {
                    if (!data?.cardHtml) { window.location.reload(); return; }
                    const wrapper = document.createElement('div');
                    wrapper.innerHTML = data.cardHtml.trim();
                    const freshCard = wrapper.firstElementChild;
                    // Starts invisible, same transition as the old card's
                    // own fade-out, so the swap reads as one continuous
                    // cross-fade rather than an instant cut mid-animation.
                    freshCard.style.transition = 'opacity 180ms ease';
                    freshCard.style.opacity = '0';
                    card.replaceWith(freshCard);
                    requestAnimationFrame(() => { freshCard.style.opacity = '1'; });
                })
                .catch(() => {
                    lockBtn.disabled = false;
                    card.style.opacity = '1';
                    window.showToast?.(`Could not ${nowLocked ? 'lock' : 'unlock'} this card — try again.`, 'error');
                });
            return;
        }

        const addBtn = e.target.closest('[data-add-custom-row]');
        if (addBtn) {
            openAddRowModal(addBtn.dataset.addCustomRow, addBtn.closest('.pj-card'));
            return;
        }

        const removeBtn = e.target.closest('[data-remove-custom-row]');
        if (removeBtn) {
            if (!(await window.confirmDataModal('Remove this row from every card?'))) return;
            const rowId = removeBtn.dataset.removeCustomRow;
            fetch(`{{ \App\Support\DataSet::url('projections/custom-rows') }}/${rowId}`, {
                method: 'DELETE',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
            })
                .then((res) => (res.ok ? res.json() : Promise.reject(res)))
                .then(() => window.location.reload())
                .catch(() => window.showToast?.('Could not remove this row — try again.', 'error'));
        }
    });

    addRowModal.querySelectorAll('[data-close-add-row-modal]').forEach((el) => {
        el.addEventListener('click', closeAddRowModal);
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !addRowModal.hidden) closeAddRowModal();
    });

    addRowForm.addEventListener('submit', (e) => {
        e.preventDefault();
        if (!addRowContext) return;

        const label = addRowForm.querySelector('[name="label"]').value.trim();
        if (!label) return;
        const isFixed = addRowForm.querySelector('[name="is_fixed"]:checked').value;
        const initialValue = parseMoney(addRowForm.querySelector('[name="initial_value"]').value);
        const grossSalesEl = addRowContext.card?.querySelector('[data-gross-sales="1"]');
        const grossSales = grossSalesEl ? parseMoney(grossSalesEl.value ?? grossSalesEl.textContent) : 0;

        const submitBtn = addRowForm.querySelector('button[type="submit"]');
        submitBtn.disabled = true;

        const body = new URLSearchParams();
        body.set('section', addRowContext.section);
        body.set('label', label);
        body.set('is_fixed', isFixed);
        body.set('initial_value', initialValue);
        body.set('gross_sales', grossSales);

        fetch('{{ route('data.projections.custom-rows.store') }}', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: body.toString(),
        })
            .then((res) => (res.ok ? res.json() : res.json().then((data) => Promise.reject(data))))
            .then(() => window.location.reload())
            .catch((data) => {
                submitBtn.disabled = false;
                addRowError.textContent = data?.message || 'Could not add this row — try again.';
                addRowError.classList.remove('hidden');
            });
    });

    // Add Projection modal (explicit request, 2026-10-02: "add (add
    // projection) button and then when user click that it will pop up
    // modal that can select month that can be select") — its own copy of
    // the month-picker widget (navigate: false) just updates the hidden
    // field; the explicit Add button below navigates to ?month= itself,
    // the same mechanism the top filter uses, so an existing month just
    // switches to it and a new one gets seeded blank server-side.
    const addProjectionModal = document.getElementById('pjAddProjectionModal');
    const addProjectionBtn = document.getElementById('pjAddProjectionBtn');
    const addProjectionConfirm = document.getElementById('pjAddProjectionConfirm');
    const addProjectionError = document.getElementById('pjAddProjectionError');

    function openAddProjectionModal() {
        addProjectionError.classList.add('hidden');
        addProjectionModal.hidden = false;
    }
    function closeAddProjectionModal() {
        addProjectionModal.hidden = true;
    }

    addProjectionBtn.addEventListener('click', openAddProjectionModal);
    addProjectionModal.querySelectorAll('[data-close-add-projection-modal]').forEach((el) => {
        el.addEventListener('click', closeAddProjectionModal);
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !addProjectionModal.hidden) closeAddProjectionModal();
    });

    addProjectionConfirm.addEventListener('click', () => {
        const hidden = addProjectionModal.querySelector('[data-role="month-hidden"]');
        const ym = hidden ? hidden.value : '';
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(ym)) {
            addProjectionError.textContent = 'Pick a month first.';
            addProjectionError.classList.remove('hidden');
            return;
        }
        const url = new URL(window.location.href);
        url.searchParams.set('month', ym);
        window.location.href = url.toString();
    });

    // Row drag-reorder (explicit request, 2026-10-02: "can you make the
    // row can be draggable and can change the position by other row") —
    // every Selling/Operating row, built-in or custom, on EVERY card
    // (dragging reorders them all at once, same as every card already
    // shows the same rows in the same order) shares ONE order with
    // Expected Income's own identical rows (App\Support\RowOrder) — the
    // frontend moves the dragged row's own DOM element in EVERY card
    // optimistically on drop (data-row-key identifies the same logical
    // row across cards), then persists it via data.rows.reorder; a failed
    // save reloads the page rather than leaving the DOM out of sync with
    // the server.
    // Root-caused live, 2026-10-02 ("why is it so much to drag? ... when
    // in the down is will drag to the top it is changing the position and
    // sometimes the drag is will wrong the position"): drop used to
    // ALWAYS insert the dragged row immediately AFTER whichever row the
    // cursor last happened to be over, regardless of where in that row
    // the cursor actually was — dragging upward and releasing on the TOP
    // half of a target row still dropped it one row too low (after, not
    // before), which is exactly backwards from what dragging "to the top"
    // visually suggests. Now tracks whether the cursor is in the top or
    // bottom half of the hovered row and inserts before/after accordingly
    // — the pj-row-drag-over indicator (border-top vs border-bottom) shows
    // which side it'll land on BEFORE you release, so the drop position
    // is never a surprise.
    let draggedRowKey = null;
    let draggedFromSection = null;
    let dropBefore = false;
    document.addEventListener('dragstart', (e) => {
        const row = e.target.closest('.pj-row');
        if (!row) return;
        draggedRowKey = row.dataset.rowKey;
        draggedFromSection = row.dataset.rowSection;
        row.classList.add('opacity-40');
        e.dataTransfer.effectAllowed = 'move';
    });
    document.addEventListener('dragend', (e) => {
        const row = e.target.closest('.pj-row');
        if (row) row.classList.remove('opacity-40');
        draggedRowKey = null;
        document.querySelectorAll('.pj-row-drag-over').forEach((el) => el.classList.remove('pj-row-drag-over', 'pj-row-drag-over-before'));
    });
    // COD Fee/Fulfillment Fee can never leave Selling & Marketing (see
    // RowOrder::LOCKED_TO_SELLING's own doc comment for why — their
    // dollar value is a hardcoded formula that always lands in Total
    // Selling Costs regardless of what section they'd otherwise report
    // under). The server already refuses this move (moveAfter() ignores
    // it), but blocking it here too means a drag toward Operating just
    // never shows a drop indicator there at all, instead of accepting the
    // drop and then reloading to silently snap it back.
    const lockedToSellingKeys = @json(\App\Support\RowOrder::LOCKED_TO_SELLING);
    document.addEventListener('dragover', (e) => {
        if (!draggedRowKey) return;
        const row = e.target.closest('.pj-row');
        if (!row || row.dataset.rowKey === draggedRowKey) return;
        if (lockedToSellingKeys.includes(draggedRowKey) && row.dataset.rowSection !== 'selling') return;
        e.preventDefault();
        const rect = row.getBoundingClientRect();
        dropBefore = (e.clientY - rect.top) < rect.height / 2;
        document.querySelectorAll('.pj-row-drag-over').forEach((el) => el.classList.remove('pj-row-drag-over', 'pj-row-drag-over-before'));
        row.classList.add('pj-row-drag-over');
        if (dropBefore) row.classList.add('pj-row-drag-over-before');
    });
    document.addEventListener('drop', (e) => {
        if (!draggedRowKey) return;
        const targetRow = e.target.closest('.pj-row');
        if (!targetRow || targetRow.dataset.rowKey === draggedRowKey) return;
        e.preventDefault();
        const section = targetRow.dataset.rowSection;
        const targetKey = targetRow.dataset.rowKey;

        // Recomputed from targetRow HERE, not trusted from the module-level
        // `dropBefore` the last dragover set — root-caused live ("why is
        // the saved drag sometimes different from what i dragged"):
        // dragover and drop each independently resolve their own row via
        // e.target.closest('.pj-row'), and on a fast drag/release the
        // browser can fire drop on a DIFFERENT row (or a different point
        // within the same row) than whichever one the LAST dragover event
        // happened to land on and compute dropBefore for — the save then
        // silently used a stale top/bottom-half reading from a row that
        // isn't even the one drop resolved to. Recalculating against
        // targetRow's own current rect makes the saved position always
        // match the row actually under the cursor on release.
        const targetRect = targetRow.getBoundingClientRect();
        dropBefore = (e.clientY - targetRect.top) < targetRect.height / 2;

        // after_row_key computed BEFORE the DOM mutation below — reading
        // targetRow.previousElementSibling AFTER inserting the dragged row
        // right before it would just find the dragged row itself (it was
        // only just placed there), not the row that was actually there
        // first. When dropping BEFORE the target, that previous sibling is
        // null if the target was already first ("move to the very front"),
        // and skipped entirely (falls through to the target's OWN
        // previous-previous sibling) if it's the dragged row itself — e.g.
        // dropping back onto the top half of the row immediately after it,
        // a no-op move that would otherwise compute "after itself".
        let afterRowKey = targetKey;
        if (dropBefore) {
            let prev = targetRow.previousElementSibling;
            if (prev && prev.dataset.rowKey === draggedRowKey) prev = prev.previousElementSibling;
            afterRowKey = prev?.dataset.rowKey ?? null;
        }

        // A cross-section drop (Selling <-> Operating — explicit request,
        // 2026-10-06: "is it possible that row in the Selling And
        // Marketing can change ... drag to Operating Costs ... vise
        // versa") moves the row into a DIFFERENT total (Total Selling
        // Costs vs Total Operating Costs), which cascades into Income
        // Before OPEX/Net Income on EVERY card — not just this row's own
        // position, so the same-section optimistic DOM move below (just
        // relocating one <div>) isn't enough on its own here. Instead of
        // reloading the whole page (explicit follow-up, 2026-10-06: "when
        // i drag to another row i want to make it it will not reload the
        // whole page"), the server additionally returns 'cardsHtml' (every
        // card's own freshly rendered partial, keyed by column key) ONLY
        // when the move actually crossed sections — swapped in below, same
        // cross-fade pattern the lock-toggle handler above already uses,
        // just for every card instead of one.
        const crossingSections = section !== draggedFromSection;

        if (!crossingSections) {
            // Moves the dragged row to sit immediately before/after the
            // drop target (per dropBefore, set live by the last dragover
            // above), in EVERY dropzone sharing this section (every card
            // on the page) — same row key, same new position, everywhere
            // at once.
            //
            // FLIP-animated (explicit follow-up, 2026-10-06: "i want to
            // make it smooth transition of the dragged like it is not like
            // blinking") — insertAdjacentElement itself is instant, which
            // read as every affected row (the dragged one AND every row
            // that shifted up/down to make room for it) teleporting to its
            // new spot with no animation. First: record every row's CURRENT
            // position in each zone. [the actual move happens, unchanged].
            // Last+Invert+Play: for every row whose position changed,
            // transform it back to where it visually WAS (zero perceived
            // motion), then transition that transform to none on the very
            // next frame — the browser animates the real delta instead of
            // a hand-picked distance, so it stays correct regardless of
            // how many rows shifted or by how much.
            const zones = document.querySelectorAll(`[data-row-dropzone="${section}"]`);
            const firstRects = new Map(); // zone -> (rowKey -> DOMRect)
            zones.forEach((zone) => {
                const rects = new Map();
                zone.querySelectorAll('.pj-row').forEach((row) => rects.set(row.dataset.rowKey, row.getBoundingClientRect()));
                firstRects.set(zone, rects);
            });

            zones.forEach((zone) => {
                const dragged = zone.querySelector(`.pj-row[data-row-key="${draggedRowKey}"]`);
                const target = zone.querySelector(`.pj-row[data-row-key="${targetKey}"]`);
                if (dragged && target) target.insertAdjacentElement(dropBefore ? 'beforebegin' : 'afterend', dragged);
            });

            zones.forEach((zone) => {
                const firsts = firstRects.get(zone);
                zone.querySelectorAll('.pj-row').forEach((row) => {
                    const first = firsts.get(row.dataset.rowKey);
                    if (!first) return;
                    const last = row.getBoundingClientRect();
                    const deltaY = first.top - last.top;
                    if (Math.abs(deltaY) < 1) return; // didn't actually move — skip the transition entirely, avoids a no-op transitionend never firing cleanly.
                    row.style.transition = 'none';
                    row.style.transform = `translateY(${deltaY}px)`;
                    requestAnimationFrame(() => {
                        row.style.transition = 'transform 180ms ease';
                        row.style.transform = '';
                        row.addEventListener('transitionend', () => { row.style.transition = ''; }, { once: true });
                    });
                });
            });
        }

        fetch('{{ route('data.rows.reorder') }}', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: new URLSearchParams({ _method: 'PATCH', row_key: draggedRowKey, after_row_key: afterRowKey ?? '', section }).toString(),
        })
            .then((res) => (res.ok ? res.json() : Promise.reject(res)))
            .then((body) => {
                // 'cardsHtml' is only present when the server itself
                // resolved a genuine cross-section move (it checks the
                // row's own before/after section, not this request's
                // guess) — absent both when this was already a
                // same-section drag AND when a LOCKED_TO_SELLING row's
                // cross-section attempt got silently refused (its own
                // dragover guard above should have already stopped that
                // case from reaching here at all; this is the fallback if
                // it somehow didn't).
                // Absent 'cardsHtml' with crossingSections true means the
                // locked-row refusal case (COD Fee/Fulfillment Fee) — the
                // optimistic DOM move was already skipped above (see the
                // `if (!crossingSections)` guard), so there's nothing to
                // undo here.
                if (body?.cardsHtml) {
                    Object.entries(body.cardsHtml).forEach(([key, html]) => {
                        const card = document.querySelector(`.pj-card[data-key="${key}"]`);
                        if (!card) return;
                        const wrapper = document.createElement('div');
                        wrapper.innerHTML = html.trim();
                        const freshCard = wrapper.firstElementChild;
                        freshCard.style.transition = 'opacity 180ms ease';
                        freshCard.style.opacity = '0';
                        card.replaceWith(freshCard);
                        requestAnimationFrame(() => { freshCard.style.opacity = '1'; });
                    });
                }
            })
            .catch(() => {
                window.showToast?.('Could not save the new row order — try again.', 'error');
                window.location.reload();
            });
    });
})();
</script>
@endpush

@endsection
