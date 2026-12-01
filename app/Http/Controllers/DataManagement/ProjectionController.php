<?php

namespace App\Http\Controllers\DataManagement;

use App\Http\Controllers\Controller;
use App\Models\ProjectionColumn;
use App\Models\ProjectionCustomRow;
use App\Models\RowSortOrder;
use App\Models\Setting;
use App\Support\ActivityLogger;
use App\Support\DataSet;
use App\Support\ProjectionCalculator;
use App\Support\ProjectionMonth;
use App\Support\RowOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * TSD Data Management — Projections (explicit request, 2026-09-23: "create
 * new module TSD DATA MANAGEMENT... i want you to make all is editable...
 * like this [Google Sheet]... the blue highlight PROJECTIONS"). Replicates
 * that sheet's own live P&L + target-card calculator — see
 * ProjectionCalculator's own doc comment for the full formula chain and
 * how every default value was verified against the real source sheet.
 */
class ProjectionController extends Controller
{
    public function index(Request $request)
    {
        // Same "session, keyed per page" remembered-filter convention as
        // DateRangeFilter/ExpectedIncomeController::resolveSelectedTeam()
        // (explicit request, 2026-10-02: "add (add projection) button ...
        // pop up modal that can select month") — a fresh sidebar-link
        // navigation has no query string of its own, so without this the
        // month filter would silently reset to the current month every
        // time, same bug those two already got fixed for.
        $month = $this->resolveSelectedMonth($request);
        ProjectionMonth::set($month);

        // Self-heals this month's own 7 rows (seen in practice for the
        // single-month version of this table: a dev DB reset after a
        // migration already ran, so it never re-inserts its seed rows —
        // same failure mode, now per-month) — otherwise this page
        // silently renders with zero columns and no error. Also doubles
        // as "Add Projection"'s own real create path: a month with no
        // existing rows gets its blank/default 7 here, a month that
        // already has data is a safe no-op (explicit decisions,
        // 2026-10-02) — see ensureSeededForMonth()'s own doc comment.
        ProjectionColumn::ensureSeededForMonth($month);

        $columns = ProjectionColumn::where('month', $month)->orderBy('sort_order')->get();
        $rates   = ProjectionCalculator::allRates();

        // forAllColumns(), not a per-column map() — Telesales Department /
        // Individual TSA Monthly / Individual TSA Daily are now DERIVED
        // from Opening Shift's own P&L (×2 / ÷6 / ÷6÷24 — see
        // ProjectionCalculator's own doc comment for why), so they can't
        // be computed one at a time in isolation anymore.
        $computed = collect(ProjectionCalculator::forAllColumns($columns, $rates))
            ->sortBy(fn ($entry) => $entry['column']->sort_order)
            ->values();

        return view('data.projections', [
            'computed' => $computed,
            'rates'    => $rates,
            'month'    => $month,
            'existingMonths' => ProjectionColumn::existingMonths(),
        ]);
    }

    /** Resolution order: the URL's own ?month= (the user just picked a
     *  month in the picker, submitted "Add Projection", or followed a
     *  link/bookmark) always wins and gets saved to session; otherwise
     *  whatever was last saved; otherwise the current real calendar month
     *  on a brand-new session. An invalid month string falls back to the
     *  current month rather than a broken filter, same defensive pattern
     *  ExpectedIncomeController::resolveSelectedTeam() already uses for an
     *  invalid/stale team slug. */
    private function resolveSelectedMonth(Request $request): string
    {
        $month = $request->input('month');

        if ($month !== null) {
            session(['projections.month' => $month]);
        } else {
            $month = session('projections.month', now()->format('Y-m'));
        }

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? $month : now()->format('Y-m');
    }

    /** The same session-remembered month index() itself reads/writes, for
     *  the 3 AJAX endpoints below (updateRates/storeCustomRow/
     *  destroyCustomRow) — none of them receive a fresh ?month= of their
     *  own (they're field-level saves triggered from whichever month's
     *  page is already open, not a full page navigation), so this is the
     *  only month they can correctly scope their own 'computed' response
     *  to. Never writes to the session (only index()'s own
     *  resolveSelectedMonth() does that) — purely a read. */
    private function currentSessionMonth(): string
    {
        return session('projections.month', now()->format('Y-m'));
    }

    /** Auto-save (explicit request, 2026-09-23: "auto-save as you type") —
     *  one field at a time, same debounced-PATCH-per-field convention as
     *  every other inline-editable field in this app (e.g. TSA Management's
     *  own daily_lead_cap field). Returns the freshly recomputed figures
     *  for the SAME column, so the frontend can update on-screen totals
     *  without a full page reload. */
    public function updateColumn(Request $request, ProjectionColumn $projectionColumn)
    {
        // Parameter MUST be named $projectionColumn, matching the route's
        // {projectionColumn} segment exactly — implicit route-model binding
        // resolves by parameter name, and a mismatched name (this used to
        // be $column) silently binds null instead of erroring, which
        // TypeErrors deep inside ProjectionCalculator::forColumn() instead
        // of at the actual point of failure.
        $column = $projectionColumn;
        ProjectionMonth::set($column->month ?? $this->currentSessionMonth());
        $data = $request->validate([
            'roas'                       => ['sometimes', 'numeric', 'min:0'],
            'standard_cost_per_message'  => ['sometimes', 'numeric', 'min:0'],
            'actual_cost_per_lead'       => ['sometimes', 'numeric', 'min:0'],
            'net_income_target'   => ['sometimes', 'numeric', 'min:0'],
            'average_order_value' => ['sometimes', 'numeric', 'min:0'],
            // Nullable so clearing the field back to blank restores the
            // target-derived # of Orders instead of pinning it at 0 — see
            // the add_orders_override migration's own doc comment.
            'orders_override'      => ['sometimes', 'nullable', 'numeric', 'min:0'],
            // Same nullable-override convention, for Number of Leads/
            // Conversion Rate — see the add_leads_and_conversion_overrides
            // migration's own doc comment. conversion_rate_override is a
            // fraction (0.30 = 30%), not a percentage, same convention as
            // every shared rate elsewhere on this page.
            'leads_override'            => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'conversion_rate_override'  => ['sometimes', 'nullable', 'numeric', 'min:0'],
            // Same nullable-override convention, for Target Upselling Rate
            // — see the add_upselling_rate_override migration's own doc
            // comment.
            'upselling_rate_override' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'tsa_count'            => ['sometimes', 'integer', 'min:1'],
            'label'                => ['sometimes', 'string', 'max:255'],
            // Lock toggle (explicit request, 2026-10-02: "add lock icon ...
            // when it is lock it can't edit") — freezes every one of this
            // card's own editable fields as read-only, same as a derived
            // card already renders, without touching stored values. Only
            // meaningful on Opening/Closing Shift (the only 2 cards with
            // any real editable input in the first place — see
            // _column.blade.php's own $editable), but not restricted here
            // since locking an already-read-only derived card is harmless.
            'is_locked'            => ['sometimes', 'boolean'],
        ]);

        // Snapshot the OLD values before saving, logging one entry per
        // field actually sent this request (debounced autosave only ever
        // sends one at a time in practice, but this stays correct even if
        // that ever changes) — same "every activity recorded" request,
        // 2026-10-07 ("all activites in every page should be recorded ...
        // what she edited"). $isLocked is logged with a verb action
        // instead of the generic field_updated phrasing (reads as "Locked
        // Opening Shift" not "Updated Is locked from false to true").
        $old = $column->only(array_keys($data));
        // Last edit wins between the two ways of setting Orders (2026-12-01,
        // M&J: Leads edits were ignored behind an older typed Orders/Gross
        // Sales). Typing Leads or Conversion Rate drops the typed Orders;
        // typing Orders/Gross Sales drops the typed Leads (Conversion stays).
        if ((array_key_exists('leads_override', $data) && $data['leads_override'] !== null)
            || (array_key_exists('conversion_rate_override', $data) && $data['conversion_rate_override'] !== null)) {
            $data['orders_override'] ??= null;
            if (!array_key_exists('orders_override', $old)) {
                $old['orders_override'] = $column->orders_override;
            }
        } elseif (array_key_exists('orders_override', $data) && $data['orders_override'] !== null) {
            $column->leads_override = null;
        }
        $column->update($data);

        foreach ($data as $field => $newValue) {
            if ($field === 'is_locked') {
                ActivityLogger::log(
                    $newValue ? 'projection.locked' : 'projection.unlocked',
                    $column,
                    ($newValue ? 'Locked' : 'Unlocked') . " \"{$column->label}\"."
                );
                continue;
            }
            if ($old[$field] == $newValue) continue;
            // Every field here is a dollar/numeric figure except
            // tsa_count (a plain headcount, no decimals) and label
            // (free text) — 2-decimal money formatting for the rest,
            // same convention every other controller's own logging calls
            // use for their own numeric fields.
            $formatter = in_array($field, ['tsa_count', 'label'], true) ? null : fn ($v) => number_format((float) $v, 2);
            ActivityLogger::logFieldUpdate('projection.field_updated', $column, $field, $old[$field], $newValue, $column->label, $formatter);
        }

        $rates   = ProjectionCalculator::allRates();
        // Every column, not just this one — editing Opening Shift's own
        // orders_override/net_income_target/average_order_value cascades
        // into the 3 derived cards (×2/÷6/÷24), so the frontend needs all
        // 4 columns' fresh figures back, the same as a rate edit already
        // returns. See ProjectionCalculator's own doc comment.
        $columns = ProjectionColumn::where('month', $column->month)->orderBy('sort_order')->get();
        $all     = ProjectionCalculator::forAllColumns($columns, $rates);

        $response = [
            'success'  => true,
            'computed' => $all[$column->key] ?? null,
            'all'      => array_values($all),
        ];

        // The lock toggle swaps every field on this card between a real
        // <input> and a read-only <span> — a structural change applyComputed()
        // can't express (it only ever updates an EXISTING element's own
        // text/value, never swaps an element's tag). Rendering the card's
        // own partial server-side and returning it here lets the frontend
        // cross-fade the whole card in place (explicit request, 2026-10-02:
        // "make a smooth transition of lock ... like animation") instead of
        // a full page reload — only rendered when this request actually
        // touched is_locked, since every other per-field save still only
        // needs the cheap JSON path above.
        if (array_key_exists('is_locked', $data)) {
            // $rates isn't part of $entry — _column.blade.php reads it as
            // its own top-level view variable (implicitly inherited from
            // the parent data.projections view's own @include() calls on a
            // full page render), so it has to be passed explicitly here too.
            $response['cardHtml'] = view('data.projections._column', ['entry' => $response['computed'], 'rates' => $rates])->render();
        }

        return response()->json($response);
    }

    /** Same auto-save convention as updateColumn() above, for the shared
     *  rate settings instead — one PATCH per rate field, not a bulk form
     *  submit, so an admin editing several rates in a row never risks one
     *  slow field's request clobbering another's already-saved value the
     *  way a single "save everything" submit could if two requests raced.
     *  Recomputes and returns EVERY column's figures, since a shared rate
     *  changing affects all of them at once. */
    /** First manual Operating Cost edit on a partner card: store every row's
     *  current ₱ figure for that card/month, so the rows not typed yet stop
     *  following Gross Sales too (see ProjectionCalculator::operatingAmounts()). */
    private function freezeOperatingAmounts(string $shiftKey): void
    {
        $columns = ProjectionColumn::where('month', $this->currentSessionMonth())->orderBy('sort_order')->get();
        $lines = ProjectionCalculator::forAllColumns($columns, ProjectionCalculator::allRates())[$shiftKey]['pnl']['operating_lines'] ?? collect();
        $saved = ProjectionCalculator::operatingAmounts($shiftKey);
        foreach ($lines as $row => $amount) {
            if (!array_key_exists($row, $saved)) {
                Setting::set(ProjectionMonth::rateKey(ProjectionCalculator::operatingAmountKey($shiftKey, $row)), round((float) $amount, 2));
            }
        }
    }

    public function updateRates(Request $request)
    {
        ProjectionMonth::set($this->currentSessionMonth());
        // Whitelist includes every custom row's own key too (not just
        // DEFAULT_RATES) — a custom row's rate lives in Settings exactly
        // like a built-in one, see ProjectionCalculator::allRates()'s own
        // doc comment, so its PATCH has to pass this same validation.
        $data = $request->validate([
            'key'   => ['required', 'string', 'in:' . implode(',', array_keys(ProjectionCalculator::allRates()))],
            'value' => ['required', 'numeric'],
            // Tax Allocation only — saved for that one shift (see ProjectionCalculator::shiftTaxRate()).
            'shift' => ['nullable', 'string', 'in:' . implode(',', ProjectionColumn::shiftKeys())],
            // Partners' Operating Cost rows: value is a ₱ amount for that card.
            'amount' => ['nullable', 'boolean'],
        ]);
        $isOpexAmount = DataSet::isPartners() && !empty($data['amount']) && !empty($data['shift'])
            && array_key_exists($data['key'], ProjectionCalculator::operatingCostRows());
        if ($isOpexAmount) {
            $this->freezeOperatingAmounts($data['shift']);
            $settingKey = ProjectionCalculator::operatingAmountKey($data['shift'], $data['key']);
            $oldValue = Setting::get(ProjectionMonth::rateKey($settingKey));
            Setting::set(ProjectionMonth::rateKey($settingKey), (float) $data['value']);
            ActivityLogger::logFieldUpdate('projection.rate_updated', null, $settingKey, $oldValue, $data['value'], Carbon::createFromFormat('Y-m', ProjectionMonth::current())->format('F Y') . ' rates', fn ($v) => number_format((float) $v, 2));
            $rates = ProjectionCalculator::allRates();
            $columns = ProjectionColumn::where('month', $this->currentSessionMonth())->orderBy('sort_order')->get();

            return response()->json([
                'success'  => true,
                'rates'    => $rates,
                'computed' => array_values(ProjectionCalculator::forAllColumns($columns, $rates)),
            ]);
        }
        $settingKey = $data['key'] === 'tax_allocation' && !empty($data['shift'])
            ? (DataSet::isPartners()
                // Partners: value is the typed ₱ amount (see ProjectionCalculator::shiftTaxAmount()).
                ? ProjectionCalculator::shiftTaxAmountKey($data['shift'])
                : ProjectionCalculator::shiftTaxRateKey($data['shift']))
            : $data['key'];

        $oldValue = Setting::get(ProjectionMonth::rateKey($settingKey));
        Setting::set(ProjectionMonth::rateKey($settingKey), (float) $data['value']);
        ActivityLogger::logFieldUpdate('projection.rate_updated', null, $settingKey, $oldValue, $data['value'], Carbon::createFromFormat('Y-m', ProjectionMonth::current())->format('F Y') . ' rates', fn ($v) => number_format((float) $v, 4));

        $rates   = ProjectionCalculator::allRates();
        // Scoped to the session-remembered month (explicit decision,
        // 2026-10-02: rates stay GLOBAL across every month, but a live
        // rate-edit's own recomputed 'computed' payload still has to match
        // whichever month's own column INPUTS the page currently has
        // open, same session key index() itself reads/writes) — this is
        // an AJAX call, not a full page load, so there's no fresh ?month=
        // on this request to resolve from directly.
        $columns = ProjectionColumn::where('month', $this->currentSessionMonth())->orderBy('sort_order')->get();

        return response()->json([
            'success'  => true,
            'rates'    => $rates,
            'computed' => array_values(ProjectionCalculator::forAllColumns($columns, $rates)),
        ]);
    }

    /** Adds one custom row (explicit request, 2026-09-26: "add like + icon
     *  on Selling And Marketing and Operating Costs ... has modal ... if
     *  it is editable or fixed") — the + icon lives ONLY on Opening/Closing
     *  Shift's own view, but the row it creates is shared: every column's
     *  own P&L picks it up immediately via ProjectionCalculator::
     *  sellingCostRows()/operatingCostRows(), same as a built-in row.
     *  $initialValue is a dollar amount scoped to the column that added
     *  it, back-solved into the shared rate the same way every other
     *  dollar-mode row input already works (see pj.js's own saveRate()) —
     *  sent from THIS same request rather than a separate PATCH so the row
     *  never renders with a misleading 0.00 for even one page load. */
    public function storeCustomRow(Request $request)
    {
        ProjectionMonth::set($this->currentSessionMonth());
        $data = $request->validate([
            'section'        => ['required', 'string', 'in:selling,operating'],
            'label'          => ['required', 'string', 'max:255'],
            'is_fixed'       => ['sometimes', 'boolean'],
            'initial_value'  => ['sometimes', 'numeric', 'min:0'],
            'gross_sales'    => ['required_with:initial_value', 'numeric', 'min:0'],
        ]);

        $slug = Str::slug($data['label'], '_');
        $key  = 'custom_' . $slug;
        // Uniqueness guard — two rows named the same thing (or names that
        // collide once slugified, e.g. "Ad-Hoc" and "Ad Hoc") would
        // otherwise silently share one Settings rate under the hood.
        $suffix = 1;
        while (ProjectionCustomRow::where('key', $key)->exists()) {
            $key = 'custom_' . $slug . '_' . (++$suffix);
        }

        $row = ProjectionCustomRow::create([
            'key'        => $key,
            'section'    => $data['section'],
            'label'      => $data['label'],
            'is_fixed'   => $data['is_fixed'] ?? false,
            'sort_order' => ProjectionCustomRow::where('section', $data['section'])->max('sort_order') + 1,
        ]);

        if (($data['initial_value'] ?? 0) > 0 && ($data['gross_sales'] ?? 0) > 0) {
            Setting::set(ProjectionMonth::rateKey($key), $data['initial_value'] / $data['gross_sales']);
        }

        ActivityLogger::log('projection.custom_row_created', $row, "Added custom row \"{$data['label']}\" to " . ($data['section'] === 'selling' ? 'Selling And Marketing' : 'Operating Costs') . '.');

        $rates   = ProjectionCalculator::allRates();
        // Scoped to the session-remembered month — see updateRates()'s own
        // doc comment; the frontend reloads the page on success anyway
        // (window.location.reload()), so this 'computed' payload is
        // currently unused, but kept correct regardless.
        $columns = ProjectionColumn::where('month', $this->currentSessionMonth())->orderBy('sort_order')->get();

        return response()->json([
            'success'  => true,
            'row'      => $row,
            'rates'    => $rates,
            'computed' => array_values(ProjectionCalculator::forAllColumns($columns, $rates)),
        ]);
    }

    /** Removes one custom row everywhere at once (every column stops
     *  showing it immediately, same as it appeared everywhere the moment
     *  it was added) — also clears its Settings rate so a later row that
     *  happens to slugify to the same key never inherits a stale value. */
    public function destroyCustomRow(int $projectionCustomRow)
    {
        // This month's copy only (rows are per month, 2026-10-21).
        ProjectionMonth::set($this->currentSessionMonth());
        $projectionCustomRow = ProjectionCustomRow::findOrFail($projectionCustomRow);
        $label = $projectionCustomRow->label;
        Setting::where('key', ProjectionMonth::rateKey($projectionCustomRow->key))->delete();
        RowSortOrder::where('row_key', $projectionCustomRow->key)->delete();
        ActivityLogger::log('projection.custom_row_deleted', null, "Removed custom row \"{$label}\".");
        $projectionCustomRow->delete();

        $rates   = ProjectionCalculator::allRates();
        // Scoped to the session-remembered month — see updateRates()'s own
        // doc comment; same "frontend reloads on success anyway" caveat.
        $columns = ProjectionColumn::where('month', $this->currentSessionMonth())->orderBy('sort_order')->get();

        return response()->json([
            'success'  => true,
            'rates'    => $rates,
            'computed' => array_values(ProjectionCalculator::forAllColumns($columns, $rates)),
        ]);
    }

    /** Shared row drag-reorder (explicit request, 2026-10-02: "can you make
     *  the row can be draggable and can change the position by other row")
     *  — persists a row's new position via RowOrder::moveAfter(), the SAME
     *  ordering both this page's own sellingCostRows()/operatingCostRows()
     *  and Expected Income's identically-named methods read, so a drag on
     *  EITHER page reorders both (explicit decision, same day: "one shared
     *  order everywhere"). No full-page reload needed on success — the
     *  frontend already moved the dragged row's own DOM element
     *  optimistically on drop; this call only needs to persist that same
     *  move, not describe a new state for the page to re-render.
     *
     *  2026-10-06 (explicit follow-up: "is it possible that row in the
     *  Selling And Marketing can change ... drag to Operating Costs ...
     *  vise versa"): `section` is simply whichever section the drop
     *  TARGET row belongs to (read client-side from its own
     *  data-row-section) — it no longer has to match $row_key's own
     *  current section. moveAfter() itself decides whether that's a
     *  same-section reorder or a real cross-section move (and silently
     *  refuses the move for cod_fee/fulfillment_fee — see
     *  RowOrder::LOCKED_TO_SELLING). Returns the row's resolved
     *  'section' (which may differ from the request's if the lock
     *  applied) so the frontend can tell a genuine cross-section move
     *  from a refused one.
     *
     *  A genuine cross-section move changes which total the row feeds
     *  (Total Selling Costs vs Total Operating Costs), which cascades
     *  into Income Before OPEX/Net Income on EVERY card (Telesales
     *  Department / Opening+Closing Shift / every Individual TSA
     *  Monthly+Daily — all derived from Opening/Closing's own P&L, see
     *  ProjectionCalculator's own doc comment) — a same-section drag's
     *  plain position-only JSON response can't express that, so this
     *  additionally returns 'cardsHtml' (column key => freshly rendered
     *  _column partial, same per-card markup index() itself renders) ONLY
     *  when the move actually crossed sections, so the frontend can
     *  cross-fade every card in place instead of reloading the whole page
     *  (explicit follow-up, 2026-10-06: "when i drag to another row i want
     *  to make it it will not reload the whole page") — same "swap the
     *  card's own fresh partial" pattern updateColumn()'s own is_locked
     *  branch already established, just for every card instead of one. */
    public function reorderRows(Request $request)
    {
        ProjectionMonth::set($this->currentSessionMonth());
        $data = $request->validate([
            'row_key'        => ['required', 'string'],
            'after_row_key'  => ['nullable', 'string'],
            'section'        => ['required', 'string', 'in:selling,operating'],
        ]);

        $fromSection = RowSortOrder::where('row_key', $data['row_key'])->value('section');

        RowOrder::moveAfter($data['row_key'], $data['after_row_key'] ?? null, $data['section']);

        $resolvedSection = RowSortOrder::where('row_key', $data['row_key'])->value('section');

        $response = ['success' => true, 'section' => $resolvedSection];

        if ($fromSection !== null && $resolvedSection !== $fromSection) {
            $month   = $this->currentSessionMonth();
            $columns = ProjectionColumn::where('month', $month)->orderBy('sort_order')->get();
            $rates   = ProjectionCalculator::allRates();
            $all     = ProjectionCalculator::forAllColumns($columns, $rates);

            $response['cardsHtml'] = collect($all)
                ->mapWithKeys(fn ($entry, $key) => [$key => view('data.projections._column', ['entry' => $entry, 'rates' => $rates])->render()])
                ->all();
        }

        return response()->json($response);
    }
}
