<?php

namespace App\Support;

use App\Models\ProjectionColumn;
use App\Models\ProjectionCustomRow;
use App\Models\Setting;

/**
 * TSD Data Management — Projections' own single source of truth for the
 * whole P&L + target-card formula chain (explicit request, 2026-09-23,
 * replicating a real Google Sheet's "PROJECTIONS" tab).
 *
 * CROSS-CARD STRUCTURE (root-caused 2026-09-23 after the user showed a
 * screenshot of the sheet's own formula bar reading "=F39/6" on Individual
 * TSA Monthly's Manager's Allowance cell — the cards are NOT independently-
 * computed columns, confirmed by a full numeric audit of every row against
 * the live sheet):
 *
 *  - OPENING SHIFT and CLOSING SHIFT are the only two columns actually
 *    computed from Orders × AOV × rate, each independently editable — the
 *    real sheet has a full second shift block (explicit request,
 *    2026-09-23: "okay now in the downpart is the closing team") with its
 *    own genuinely different numbers (Opening's own NET INCOME 623,609.67
 *    vs. Closing's own 622,568.00 — confirmed during the same sheet audit
 *    that found the ×2/÷6 chain below).
 *  - TELESALES DEPARTMENT = Opening Shift + Closing Shift, EVERY line —
 *    a true sum, not a ×2 shortcut (explicit decision, 2026-09-23, asked
 *    directly once Closing Shift became independently editable: "×2 of
 *    Opening" only worked while the two shifts happened to be identical;
 *    a real sum stays correct once they diverge).
 *  - Each shift's own INDIVIDUAL TSA MONTHLY = that shift's own figures ÷
 *    that shift's own "Current TSAs" (tsa_count) — LIVE, not a hardcoded
 *    6 (root-caused 2026-09-23, second finding: the user asked "if i edit
 *    this like the tsa is 8 why the other individual tsa is not
 *    changing," and a follow-up sheet audit confirmed it — TWO
 *    independent shift blocks in the sheet, each with their OWN different
 *    NET INCOME total, both divide by exactly their own "Current TSAs: 6"
 *    to the cent; that only happens if Individual TSA Monthly's formula
 *    genuinely references the TSA-count cell, not two coincidentally-
 *    equal hardcoded 6s). Editing a shift's own tsa_count changes ONLY
 *    that shift's own Individual TSA Monthly/Daily divisor — the two
 *    shifts' derived pairs never cross into each other.
 *  - Each shift's own INDIVIDUAL TSA DAILY = that shift's own Individual
 *    TSA Monthly figures ÷ 24 for every dollar line — EXCEPT the sheet's
 *    own Daily columns disagree with themselves on two rows, and the
 *    explicit decision (2026-09-23, asked directly after finding this)
 *    was to replicate the inconsistency exactly rather than unify it:
 *      · # of Orders uses ÷25, not ÷24 (400 ÷ 25 = 16, the sheet's own
 *        stated Daily order count — ÷24 would give 16.67).
 *      · Fulfillment Fee is a flat 3.00% of DAILY's own Gross Sales, not
 *        Monthly's Fulfillment Fee ÷ 24 (10,000 ÷ 24 = 416.67 ≠ the
 *        sheet's actual 400; 13,333.33 × 3% = 400 — matches exactly).
 *      · Every other dollar line (Gross Sales, Salaries, Rent, Total
 *        Operating Costs, NET INCOME, ...) is a clean ÷24 of Monthly.
 *
 * Every one of Opening Shift's own %-of-Gross-Sales rates (Cancelled 5%,
 * Returns 25%, Salaries 11.95%, etc.) was independently recomputed from
 * the sheet's own real dollar figures ÷ its own real Gross Sales and
 * confirmed to 2-4 decimal places before being hardcoded as this class's
 * own DEFAULT_RATES — all editable afterward via Settings, and SHARED
 * between Opening Shift and Closing Shift (one set of rates drives both
 * base columns' own P&L, exactly like the source sheet's own two shift
 * blocks share the same cost-rate assumptions). Editing a rate changes
 * BOTH Opening's and Closing's own P&L, which then cascades through each
 * shift's own ×÷ chain into its own 2 derived cards, and through the
 * Opening+Closing sum into Telesales Department, automatically.
 *
 * The target card ABOVE each P&L table (Net Income Target, AOV, Total
 * Orders Needed, ...) is a SEPARATE calculation per column — the sheet's
 * own reverse "target → orders needed" formula, driven by the shared
 * Target Margin/Conversion/Pickup rates — and does NOT participate in the
 * cross-card chain; every column keeps its own independent target inputs,
 * exactly as before.
 */
class ProjectionCalculator
{
    /** Every rate this calculator reads from Settings, with the exact
     *  default value independently verified against the real source sheet
     *  (see this class's own doc comment) — used both to seed Settings on
     *  first use and as the editable-rates form's own field list, so a new
     *  rate only ever needs adding in ONE place. Values are fractions
     *  (0.05 = 5%), not whole percents — matches how every formula below
     *  multiplies them directly against Gross Sales. */
    public const DEFAULT_RATES = [
        // Target-card assumptions (explicit request, 2026-09-23: "make all
        // 3 rates editable") — drive Total Orders Needed / Total Leads
        // Needed / Target Pick-up Rate for every column uniformly.
        'target_margin'      => 0.3125,   // Net Income % assumed when back-solving Orders Needed from a target
        'conversion_rate'    => 0.30,     // Orders ÷ this = Leads Needed
        'pickup_rate'        => 0.50,     // Leads Needed × this = Target Pick-up Rate

        // P&L table rates — all %-of-Gross-Sales.
        'cancelled'                   => 0.05,
        'returns'                     => 0.25,
        'delivered'                   => 0.70,
        'tax_allocation'              => 0.026042,
        'product_cost'                => 0.09,

        'advertising_cost'            => 0.0,
        'ads_vat'                     => 0.0,
        'ai_expense'                  => 0.0,
        // ad_account_rental_fee removed (explicit request, 2026-09-28, a
        // full row-by-row scan against the real template) — it doesn't
        // appear anywhere in the template's own Selling And Marketing
        // section. cod_fee/fulfillment_fee removed earlier (2026-09-24) —
        // both are now computed formulas (Delivered × 2.24%, Orders × ₱25
        // flat), not settable %-of-Gross-Sales rates — see
        // COD_FEE_RATE_OF_DELIVERED/FULFILLMENT_FEE_PER_ORDER and
        // pnlFromOrders()'s own doc comment.
        'shipping_fee'                => 0.0,

        'salaries'                    => 0.119526,
        'communication_allowance'     => 0.002604,
        'thirteenth_month_allowance'  => 0.009961,
        'sil'                         => 0.004582,
        'government_benefits'         => 0.009065,
        // Moved here from Selling & Marketing (explicit request, 2026-09-28,
        // real template screenshot).
        'product_research'            => 0.001302,
        'miscellaneous_expenses'      => 0.000781,
        'magic_fund'                  => 0.000868,
        'company_assets'              => 0.005256,
        'executive_benefits'          => 0.005035,
        'office_miscellaneous'        => 0.002535,
        'maintenance_expenses'        => 0.004670,
        'consultants'                 => 0.001345,
        'managers_allowance'          => 0.002604,
        'birthday_cake_allowance'     => 0.000156,
        'water_bill'                  => 0.000053,
        'internet'                    => 0.001180,
        'rent'                        => 0.009805,
        'electricity'                 => 0.009375,
        'geniusmakers_management_fee' => 0.008681,
        'business_development_fund'   => 0.006510,
        'hmo_expense'                 => 0.006337,
    ];

    /** Row keys that make up "Selling And Marketing", in the source
     *  sheet's own display order — shared by the calculator (to sum Total
     *  Selling Costs) and the view (to render each row without hand-typing
     *  the list twice, same "one definition, not two hand-kept-in-sync
     *  copies" convention as ProductPerformance::DISPOSITION_KEYWORDS). */
    public const SELLING_COST_ROWS = [
        // Advertising Cost, Ads VAT, and AI Expense restored (explicit
        // request, 2026-09-23: "the ad cost can you put it back? make it
        // same as in the sheets") — reversing the earlier removal from the
        // same day. Every one of them is 0.00 by DEFAULT in the source
        // sheet's own columns, but the rows themselves are real, editable
        // line items there, same as every other Selling And Marketing row.
        //
        // Ad Account Rental Fee removed (explicit request, 2026-09-28, a
        // full row-by-row scan against the real template): it doesn't
        // appear anywhere in the template's own Selling And Marketing
        // section — same fix already applied to Expected Income's own
        // identical row list that same day. Product Research MOVED to
        // Operating Costs below (also confirmed against the template — it
        // sits right after Government Benefits there, not here).
        'advertising_cost'      => 'Advertising Cost',
        'ads_vat'                => 'Ads VAT',
        'ai_expense'             => 'Projected Botcake AI Expense',
        'shipping_fee'           => 'Shipping Fee',
        'cod_fee'                => 'COD Fee',
        'fulfillment_fee'        => 'Fulfillment Fee',
    ];

    /** COD Fee and Fulfillment Fee are computed formulas, not settable
     *  %-of-Gross-Sales rates like every other SELLING_COST_ROWS entry —
     *  confirmed via the real sheet's own formula-view (2026-09-24). Kept
     *  in SELLING_COST_ROWS above (still real line items, still summed
     *  into Total Selling Costs) but excluded from Opening Shift's own
     *  editable-$ treatment in _column.blade.php. */
    public const NON_EDITABLE_SELLING_ROWS = ['cod_fee', 'fulfillment_fee'];

    /** COD Fee = Delivered Sales × this rate (confirmed via the real
     *  sheet's own formula-view, 2026-09-24) — NOT a %-of-Gross-Sales
     *  rate like every other selling-cost line. Produces the same dollar
     *  figure as the old gross-sales-based shortcut only because
     *  Delivered is always exactly 70% of Gross here (2.24% × 70% =
     *  1.568%, the old rate) — kept as its own named constant, not
     *  folded into DEFAULT_RATES, since it's applied against a different
     *  base than every rate in that array. */
    public const COD_FEE_RATE_OF_DELIVERED = 0.0224;

    /** Fulfillment Fee = Total Orders × this flat peso amount (confirmed
     *  via the real sheet's own formula-view, 2026-09-24) — NOT a
     *  %-of-Gross-Sales rate. Diverges from the old gross-sales-based
     *  shortcut whenever a column's own AOV isn't exactly ₱800 (the one
     *  value where orders×25 and gross×3.125% happen to agree). */
    public const FULFILLMENT_FEE_PER_ORDER = 25.0;

    /** Same idea, for "Operating Costs". */
    public const OPERATING_COST_ROWS = [
        'salaries'                    => 'Salaries',
        'communication_allowance'     => 'Communication Allowance',
        'thirteenth_month_allowance'  => '13th Month Allowance',
        'sil'                         => 'SIL',
        'government_benefits'         => 'Government Benefits',
        // Moved here from Selling & Marketing (explicit request, 2026-09-28,
        // real template screenshot) — sits right after Government Benefits,
        // same fix already applied to Expected Income's own identical row.
        'product_research'            => 'Product Research',
        'miscellaneous_expenses'      => 'Miscellaneous expenses',
        'magic_fund'                  => 'Magic Fund',
        'company_assets'              => 'Company Assets',
        'executive_benefits'          => 'Executive Benefits',
        'office_miscellaneous'        => 'Office Miscellaneous',
        'maintenance_expenses'        => 'Maintenance Expenses',
        'consultants'                 => 'Consultants',
        'managers_allowance'          => "Manager's Allowance",
        'birthday_cake_allowance'     => 'Birthday Cake Allowance',
        'water_bill'                  => 'Water Bill',
        'internet'                    => 'Internet',
        'rent'                        => 'Rent',
        'electricity'                 => 'Electricity',
        'geniusmakers_management_fee' => 'Geniusmakers Management Fee',
        'business_development_fund'   => 'Business Development Fund',
        'hmo_expense'                 => 'HMO Expense',
    ];

    /** Reads one rate from Settings, seeding it from DEFAULT_RATES the
     *  first time it's ever asked for — so a fresh row in DEFAULT_RATES
     *  (a rate added later) still works immediately without a separate
     *  migration/seeder to backfill Settings for it. A custom row (see
     *  customSellingRows()'s own doc comment) has no DEFAULT_RATES entry
     *  at all — Settings is the only place its rate ever lives, defaulting
     *  to 0.0 (no cost) until the add/edit modal sets it. */
    public static function rate(string $key): float
    {
        $stored = Setting::get(ProjectionMonth::rateKey($key));
        return $stored !== null ? (float) $stored : (self::DEFAULT_RATES[$key] ?? 0.0);
    }

    /** Every rate at once, keyed the same as DEFAULT_RATES plus every
     *  custom row's own key — what the Rates settings form reads to
     *  pre-fill its own inputs, and what forColumn() below uses so a
     *  single page render only touches Settings once per rate, not once
     *  per rate PER column. */
    public static function allRates(): array
    {
        $keys = array_merge(array_keys(self::DEFAULT_RATES), array_keys(self::customRowKeys()));

        return collect($keys)
            ->mapWithKeys(fn ($key) => [$key => self::rate($key)])
            ->all();
    }

    /** Every user-added row (explicit request, 2026-09-26: "add like +
     *  icon on Selling And Marketing and Operating Costs ... if user wants
     *  to add"), keyed by its own stable `key` column — see
     *  create_projection_custom_rows_table's own doc comment for why this
     *  is a row DEFINITION only (label/section/is_fixed), never a value:
     *  each column's own figure for it is a %-of-Gross-Sales Settings rate,
     *  exactly like a built-in row. Deliberately NOT cached on a static
     *  property — this table is tiny (a handful of admin-added rows) and a
     *  static cache would go stale within the SAME request/process the
     *  instant a row is added or removed (root-caused 2026-09-26 in
     *  ProjectionsTest: a freshly-created row's own key was missing from
     *  selling_lines because an earlier call in the same test run had
     *  already cached the row list without it). */
    private static function customRows(): \Illuminate\Support\Collection
    {
        // RequestMemo (2026-10-15) — flushed on any write in the same
        // request, so the freshly-created-row case above stays correct.
        return RequestMemo::remember('projection_custom_rows.ordered|' . ProjectionMonth::current(), fn () => ProjectionCustomRow::orderBy('sort_order')->get());
    }

    private static function customRowKeys(): array
    {
        return self::customRows()->mapWithKeys(fn (ProjectionCustomRow $row) => [$row->key => $row->label])->all();
    }

    /** Row keys that always count toward Total Selling Costs regardless of
     *  where RowOrder's own row_sort_orders.section currently says they
     *  are — see RowOrder::LOCKED_TO_SELLING's own doc comment (defined
     *  there, not here, so both calculators read the one real list). */
    public const LOCKED_TO_SELLING = RowOrder::LOCKED_TO_SELLING;

    /** SELLING_COST_ROWS plus every user-added Selling And Marketing row,
     *  in the same key => label shape — the view and every sum/cascade
     *  below use this instead of the bare constant so a custom row
     *  automatically participates in Total Selling Costs / Net Income on
     *  every column, with zero other code changes (same "one definition,
     *  every consumer reads it fresh" reasoning as the constant itself).
     *
     *  Ordering delegated to RowOrder (explicit request, 2026-10-02: "can
     *  you make the row can be draggable and can change the position by
     *  other row") — the SAME shared order Expected Income's own
     *  sellingCostRows() reads, instead of built-ins always sorting before
     *  every custom row via a plain array_merge like before this feature.
     *
     *  2026-10-02 passes OPERATING_COST_ROWS as $otherBuiltinRows
     *  (explicit follow-up, 2026-10-06: "is it possible that row in the
     *  Selling And Marketing can change ... drag to Operating Costs ...
     *  vise versa") — RowOrder::rows() now decides a built-in's CURRENT
     *  section from row_sort_orders, not from which constant it's
     *  hardcoded into, so a row dragged in from Operating needs its label
     *  available here too. */
    public static function sellingCostRows(): array
    {
        $rows = RowOrder::rows(self::SELLING_COST_ROWS, 'selling', self::OPERATING_COST_ROWS);

        // Partners Data Management has no Fulfillment Fee (explicit request,
        // 2026-11-04) — same as the partners' own Income Statements.
        return DataSet::isPartners() ? array_diff_key($rows, ['fulfillment_fee' => true]) : $rows;
    }

    public static function operatingCostRows(): array
    {
        return RowOrder::rows(self::OPERATING_COST_ROWS, 'operating', self::SELLING_COST_ROWS);
    }

    /** NON_EDITABLE_SELLING_ROWS plus every custom row marked is_fixed —
     *  same meaning as the constant (never a $ input on Opening/Closing
     *  Shift, even though it's still summed and still shown everywhere). */
    public static function nonEditableRows(): array
    {
        $fixedCustom = self::customRows()->where('is_fixed', true)->pluck('key')->all();

        return array_merge(self::NON_EDITABLE_SELLING_ROWS, $fixedCustom);
    }

    /** Which base (independently-editable) shift column each derived
     *  Individual TSA Monthly/Daily pair belongs to — 'opening_shift' and
     *  'closing_shift' are absent because they're the bases, never
     *  derived from themselves. See this class's own doc comment. */
    public const DERIVED_FROM_SHIFT = [
        'opening_individual_tsa_monthly' => 'opening_shift',
        'opening_individual_tsa_daily'   => 'opening_shift',
        'closing_individual_tsa_monthly' => 'closing_shift',
        'closing_individual_tsa_daily'   => 'closing_shift',
    ];

    /** DERIVED_FROM_SHIFT for whichever shift columns are in use
     *  (ProjectionColumn::shiftKeys() — partners have one per partner). */
    public static function derivedFromShift(): array
    {
        $map = [];
        foreach (ProjectionColumn::shiftKeys() as $shiftKey) {
            [, $monthly, $daily] = ProjectionColumn::shiftRowKeys($shiftKey);
            $map[$monthly] = $map[$daily] = $shiftKey;
        }

        return $map;
    }

    /** Individual TSA Daily = Individual TSA Monthly ÷ this many working
     *  days/month, for every dollar line — confirmed against the sheet
     *  (320,000 ÷ 24 = 13,333.33, the sheet's own real Daily Gross Sales).
     *  Unlike the Monthly ÷ tsa_count divisor above, no sheet evidence
     *  linked this to any OTHER editable cell, so it stays a constant. */
    public const DAILY_WORKING_DAYS = 24;

    /** # of Orders specifically uses a DIFFERENT divisor for the Daily
     *  column than every other dollar line (25, not 24) — confirmed
     *  against the sheet's own stated Daily order count (400 ÷ 25 = 16)
     *  and kept as the sheet's own inconsistency rather than unified
     *  (explicit decision, 2026-09-23, asked directly after finding it). */
    public const DAILY_ORDERS_DIVISOR = 25;

    /** Fulfillment Fee on the Daily column is a flat rate against DAILY's
     *  OWN Gross Sales, not Monthly's Fulfillment Fee ÷ 24 like every
     *  other cost line — same sheet-inconsistency-preserved reasoning as
     *  DAILY_ORDERS_DIVISOR above; verified exact (13,333.33 × 3% = 400,
     *  the sheet's own real Daily Fulfillment Fee). */
    public const DAILY_FULFILLMENT_FEE_RATE = 0.03;

    /** The target card (Net Income Target, AOV, Total Orders Needed, ...)
     *  for one column — independent per column, NOT part of the ×2/÷6/÷24
     *  chain (see this class's own doc comment). Every column, including
     *  the 3 derived ones, keeps its own separate target inputs. */
    private static function targetCard(ProjectionColumn $column, array $rates): array
    {
        $target = (float) $column->net_income_target;
        $aov    = (float) $column->average_order_value;

        // Total Orders Needed = Net Income Target ÷ (AOV × Target Margin
        // %) — verified exact against the real sheet for every column.
        $ordersNeeded = ($aov > 0 && $rates['target_margin'] > 0)
            ? $target / ($aov * $rates['target_margin'])
            : 0.0;

        // Number of Leads / Conversion Rate overrides (explicit request,
        // 2026-09-28: "make editable this Number of Leads, Conversion
        // Rate") — displayed here so the top-of-card stats block and this
        // target card never disagree; the SAME overrides also drive
        // Number of Orders in basePnl() above, for the 2 base shifts.
        $leadsNeeded = $column->leads_override
            ?? ($rates['conversion_rate'] > 0 ? $ordersNeeded / $rates['conversion_rate'] : 0.0);
        $conversionRate = $column->conversion_rate_override ?? $rates['conversion_rate'];
        $pickupRate  = $leadsNeeded * $rates['pickup_rate'];

        return [
            'net_income_target' => $target,
            'average_order_value' => $aov,
            'tsa_count' => $column->tsa_count,
            'orders_needed' => $ordersNeeded,
            'leads_needed' => $leadsNeeded,
            'pickup_rate' => $pickupRate,
            'conversion_rate' => $conversionRate,
            // 1:1 with Orders Needed by default, but directly editable per
            // column (explicit request, 2026-09-24) via upselling_rate_override.
            'upselling_rate' => $column->upselling_rate_override ?? $ordersNeeded,
        ];
    }

    /** One base shift's own P&L (Opening OR Closing — both are
     *  independently computed from Orders × AOV × rate, see this class's
     *  own doc comment); every derived column's P&L comes FROM one of
     *  these two, never computed this way itself. orders_override lives
     *  here too (explicit request, 2026-09-23: "the Gross Sales is
     *  editable and the number of orders") — overriding a shift's own #
     *  of Orders cascades into its own 2 derived cards AND into Telesales
     *  Department's own sum, exactly like editing a rate does, matching
     *  how the real sheet's own formulas would recalculate downstream
     *  cells from an upstream one. */
    private static function basePnl(ProjectionColumn $shift, array $rates): array
    {
        $aov = (float) $shift->average_order_value;
        $target = (float) $shift->net_income_target;

        $ordersNeeded = ($aov > 0 && $rates['target_margin'] > 0)
            ? $target / ($aov * $rates['target_margin'])
            : 0.0;

        // Leads × Conversion Rate override takes precedence over
        // orders_override (explicit request, 2026-09-28: "make editable
        // this Number of Leads, Conversion Rate" — confirmed typing BOTH
        // recalculates Number of Orders as Leads × Conversion Rate). Only
        // applies when BOTH are set — a lone leads_override with no
        // matching conversion rate has no way to produce an Orders number,
        // so it falls through to orders_override/target-derived instead,
        // same "partial override does nothing" convention as everywhere
        // else in this chain.
        //
        // A typed Number of Leads with no typed Conversion Rate uses the
        // default rate the card shows (2026-12-01: M&J's Leads edit did
        // nothing because only Leads was typed). Only when orders_override
        // is empty, so existing saved cards keep their figures; editing
        // Leads/Conversion now clears orders_override (updateColumn()).
        $conversion = $shift->conversion_rate_override ?? $rates['conversion_rate'];
        $orders = ($shift->leads_override !== null && ($shift->conversion_rate_override !== null || $shift->orders_override === null))
            ? $shift->leads_override * $conversion
            : ($shift->orders_override ?? $ordersNeeded);
        $grossSales = $orders * $aov;
        $rates['tax_allocation'] = self::shiftTaxRate($shift->key, $rates);
        if (DataSet::isPartners()) {
            $rates['tax_allocation_amount'] = self::shiftTaxAmount($shift->key);
            $rates['operating_amounts'] = self::operatingAmounts($shift->key);
        }

        return self::pnlFromOrders($orders, $grossSales, $rates);
    }

    /** Partners Data Management only (explicit request, 2026-11-03: "the
     *  tax allocation editable not auto") — each partner's Tax Allocation
     *  is a typed ₱ amount for that month, not Gross Sales × a rate, so it
     *  holds even while the partner's Gross Sales is still 0. */
    public static function shiftTaxAmountKey(string $shiftKey): string
    {
        return 'tax_allocation_amount.' . $shiftKey;
    }

    public static function shiftTaxAmount(string $shiftKey): float
    {
        return (float) (Setting::get(ProjectionMonth::rateKey(self::shiftTaxAmountKey($shiftKey))) ?? 0);
    }

    /** Partners Data Management only (explicit request, 2026-12-01: "make
     *  it this like can be manual ... not depend what gross sales") — each
     *  Operating Cost row is a typed ₱ amount per partner card per month,
     *  like Tax Allocation above. A row with no amount saved yet still
     *  shows Gross Sales × its rate; the first edit on a card stores every
     *  row (see ProjectionController::updateRates()), so from then on none
     *  of that card's Operating Costs follow Gross Sales. */
    public static function operatingAmountKey(string $shiftKey, string $rowKey): string
    {
        return 'opex_amount.' . $shiftKey . '.' . $rowKey;
    }

    /** rowKey => saved ₱ amount, only for rows that have one. */
    public static function operatingAmounts(string $shiftKey): array
    {
        $amounts = [];
        foreach (array_keys(self::operatingCostRows()) as $row) {
            $stored = Setting::get(ProjectionMonth::rateKey(self::operatingAmountKey($shiftKey, $row)));
            if ($stored !== null && $stored !== '') {
                $amounts[$row] = (float) $stored;
            }
        }

        return $amounts;
    }

    /** Tax Allocation is per shift (explicit request, 2026-11-03: Opening
     *  ₱15,000 / Closing ₱10,000 kept collapsing into one shared rate) —
     *  falls back to the shared rate until that shift's own is saved. */
    public static function shiftTaxRateKey(string $shiftKey): string
    {
        return 'tax_allocation.' . $shiftKey;
    }

    public static function shiftTaxRate(string $shiftKey, array $rates): float
    {
        $stored = Setting::get(ProjectionMonth::rateKey(self::shiftTaxRateKey($shiftKey)));

        return $stored !== null ? (float) $stored : $rates['tax_allocation'];
    }

    /** Telesales Department = Opening Shift's own P&L + Closing Shift's
     *  own P&L, every line (see this class's own doc comment — a true
     *  sum, not a ×2 shortcut, since the two shifts can independently
     *  diverge now that Closing is editable). Percentages are recomputed
     *  from the SUMMED dollar lines, not averaged — a weighted result,
     *  same as how NET INCOME % is derived everywhere else in this class
     *  (net_income ÷ gross_sales, never a naive average of two %s). */
    public static function sumPnl(array $a, array $b): array
    {
        $grossSales = $a['gross_sales'] + $b['gross_sales'];
        $totalSellingCosts = $a['total_selling_costs'] + $b['total_selling_costs'];
        $totalOperatingCosts = $a['total_operating_costs'] + $b['total_operating_costs'];
        $grossProfit = $a['gross_profit'] + $b['gross_profit'];
        $incomeBeforeOpex = ($a['income_before_opex'] ?? 0) + ($b['income_before_opex'] ?? 0);
        $netIncome = $a['net_income'] + $b['net_income'];

        return [
            'orders' => $a['orders'] + $b['orders'],
            'gross_sales' => $grossSales,
            'cancelled' => $a['cancelled'] + $b['cancelled'],
            'returns' => $a['returns'] + $b['returns'],
            'delivered' => $a['delivered'] + $b['delivered'],
            'tax_allocation' => $a['tax_allocation'] + $b['tax_allocation'],
            'product_cost' => $a['product_cost'] + $b['product_cost'],
            'gross_profit' => $grossProfit,
            'gross_profit_pct' => $grossSales > 0 ? $grossProfit / $grossSales : 0.0,
            'selling_lines' => collect(array_keys(self::sellingCostRows()))
                ->mapWithKeys(fn ($key) => [$key => ($a['selling_lines'][$key] ?? 0) + ($b['selling_lines'][$key] ?? 0)]),
            'total_selling_costs' => $totalSellingCosts,
            'total_selling_costs_pct' => $grossSales > 0 ? $totalSellingCosts / $grossSales : 0.0,
            'income_before_opex' => $incomeBeforeOpex,
            'income_before_opex_pct' => $grossSales > 0 ? $incomeBeforeOpex / $grossSales : 0.0,
            'operating_lines' => collect(array_keys(self::operatingCostRows()))
                ->mapWithKeys(fn ($key) => [$key => ($a['operating_lines'][$key] ?? 0) + ($b['operating_lines'][$key] ?? 0)]),
            'total_operating_costs' => $totalOperatingCosts,
            'total_operating_costs_pct' => $grossSales > 0 ? $totalOperatingCosts / $grossSales : 0.0,
            'net_income' => $netIncome,
            'net_income_pct' => $grossSales > 0 ? $netIncome / $grossSales : 0.0,
        ];
    }

    /** The actual %-of-Gross-Sales P&L math, factored out so both
     *  basePnl() (Opening Shift) and the Daily column's own
     *  Fulfillment-Fee exception (which needs this against a DIFFERENT
     *  Gross Sales than the one its other lines derive from) can share
     *  it without duplicating the cost-line loop. */
    private static function pnlFromOrders(float $orders, float $grossSales, array $rates): array
    {
        $cancelled   = $grossSales * $rates['cancelled'];
        $returns     = $grossSales * $rates['returns'];
        $delivered   = $grossSales * $rates['delivered']; // informational only — never subtracted
        $tax         = $rates['tax_allocation_amount'] ?? $grossSales * $rates['tax_allocation'];
        $productCost = $grossSales * $rates['product_cost'];
        $grossProfit = $grossSales - $cancelled - $returns - $tax - $productCost;

        // Safe to unconditionally ->put() these 2 keys below regardless of
        // whatever sellingCostRows() actually returned: RowOrder::moveAfter()
        // refuses to let cod_fee/fulfillment_fee (LOCKED_TO_SELLING) cross
        // into 'operating', so they're always among sellingCostRows()'s own
        // keys — see that constant's own doc comment for what breaks if
        // that ever stops being true.
        $sellingLines = collect(array_keys(self::sellingCostRows()))
            ->mapWithKeys(fn ($key) => [$key => $grossSales * ($rates[$key] ?? 0)])
            // COD Fee = Delivered Sales × 2.24% (confirmed via the real
            // sheet's own formula-view, 2026-09-24), not Gross Sales ×
            // a rate — same number in every scenario seen so far since
            // Delivered is always exactly 70% of Gross here, but this is
            // the actual formula, not a coincidentally-equal shortcut.
            ->put('cod_fee', $delivered * self::COD_FEE_RATE_OF_DELIVERED)
            // Fulfillment Fee = Total Orders × ₱25 flat (confirmed via
            // the same sheet formula-view) — NOT a %-of-Gross-Sales rate.
            // Diverges from the old gross-sales-percentage shortcut
            // whenever AOV isn't exactly ₱800 (the one value where
            // orders×25 and gross×3.125% happen to agree).
            // (Not on Partners — see sellingCostRows().)
            ->when(!DataSet::isPartners(), fn ($lines) => $lines->put('fulfillment_fee', $orders * self::FULFILLMENT_FEE_PER_ORDER));
        $totalSellingCosts = $sellingLines->sum();

        $operatingLines = collect(array_keys(self::operatingCostRows()))
            ->mapWithKeys(fn ($key) => [$key => array_key_exists($key, $rates['operating_amounts'] ?? [])
                ? $rates['operating_amounts'][$key]
                : $grossSales * ($rates[$key] ?? 0)]);
        $totalOperatingCosts = $operatingLines->sum();

        // Income Before OPEX — explicit request, 2026-09-28 (real template
        // screenshot): Gross Profit minus Selling & Marketing costs only,
        // before Operating Costs are subtracted.
        $incomeBeforeOpex = $grossProfit - $totalSellingCosts;
        $netIncome = $incomeBeforeOpex - $totalOperatingCosts;

        return [
            'orders' => $orders,
            'gross_sales' => $grossSales,
            'cancelled' => $cancelled,
            'returns' => $returns,
            'delivered' => $delivered,
            'tax_allocation' => $tax,
            'product_cost' => $productCost,
            'gross_profit' => $grossProfit,
            'gross_profit_pct' => $grossSales > 0 ? $grossProfit / $grossSales : 0.0,
            'selling_lines' => $sellingLines,
            'total_selling_costs' => $totalSellingCosts,
            'total_selling_costs_pct' => $grossSales > 0 ? $totalSellingCosts / $grossSales : 0.0,
            'income_before_opex' => $incomeBeforeOpex,
            'income_before_opex_pct' => $grossSales > 0 ? $incomeBeforeOpex / $grossSales : 0.0,
            'operating_lines' => $operatingLines,
            'total_operating_costs' => $totalOperatingCosts,
            'total_operating_costs_pct' => $grossSales > 0 ? $totalOperatingCosts / $grossSales : 0.0,
            'net_income' => $netIncome,
            'net_income_pct' => $grossSales > 0 ? $netIncome / $grossSales : 0.0,
        ];
    }

    /** Multiplies every dollar line in a P&L array by a flat factor — the
     *  ×2 (Telesales) / ÷6 (Individual Monthly) derivation. Percentages
     *  are untouched (multiplying numerator and denominator by the same
     *  factor leaves a ratio unchanged) and 'orders' scales right along
     *  with every dollar line since it's ALSO fixed to that same
     *  multiplier for these two columns (only Daily's own # of Orders
     *  breaks from its P&L's own multiplier — handled separately in
     *  forAllColumns()). */
    private static function scalePnl(array $pnl, float $factor): array
    {
        return [
            'orders' => $pnl['orders'] * $factor,
            'gross_sales' => $pnl['gross_sales'] * $factor,
            'cancelled' => $pnl['cancelled'] * $factor,
            'returns' => $pnl['returns'] * $factor,
            'delivered' => $pnl['delivered'] * $factor,
            'tax_allocation' => $pnl['tax_allocation'] * $factor,
            'product_cost' => $pnl['product_cost'] * $factor,
            'gross_profit' => $pnl['gross_profit'] * $factor,
            'gross_profit_pct' => $pnl['gross_profit_pct'],
            'selling_lines' => $pnl['selling_lines']->map(fn ($v) => $v * $factor),
            'total_selling_costs' => $pnl['total_selling_costs'] * $factor,
            'total_selling_costs_pct' => $pnl['total_selling_costs_pct'],
            'income_before_opex' => $pnl['income_before_opex'] * $factor,
            'income_before_opex_pct' => $pnl['income_before_opex_pct'],
            'operating_lines' => $pnl['operating_lines']->map(fn ($v) => $v * $factor),
            'total_operating_costs' => $pnl['total_operating_costs'] * $factor,
            'total_operating_costs_pct' => $pnl['total_operating_costs_pct'],
            'net_income' => $pnl['net_income'] * $factor,
            'net_income_pct' => $pnl['net_income_pct'],
        ];
    }

    /** The full computed P&L + target card for EVERY column at once — the
     *  cross-card chain (see this class's own doc comment) means the 3
     *  derived columns can't be computed one at a time in isolation
     *  anymore; Opening Shift's own P&L has to exist first. $columns is
     *  every ProjectionColumn keyed by its own `key` column. Returns the
     *  same shape keyed the same way, each entry shaped exactly like the
     *  old forColumn()'s own return value (so the view/controller layer
     *  didn't need to change). */
    public static function forAllColumns(\Illuminate\Support\Collection $columns, array $rates): array
    {
        $byKey = $columns->keyBy('key');

        $shiftKeys = ProjectionColumn::shiftKeys();
        $derivedFromShift = self::derivedFromShift();
        $shiftBasePnl = [];
        foreach ($shiftKeys as $shiftKey) {
            $shiftColumn = $byKey->get($shiftKey);
            $shiftBasePnl[$shiftKey] = $shiftColumn ? self::basePnl($shiftColumn, $rates) : self::pnlFromOrders(0, 0, $rates);
        }

        $telesalesPnl = array_reduce(array_slice($shiftBasePnl, 1), fn ($sum, $pnl) => self::sumPnl($sum, $pnl), reset($shiftBasePnl));

        return $byKey->mapWithKeys(function (ProjectionColumn $column, string $key) use ($byKey, $shiftBasePnl, $telesalesPnl, $rates, $shiftKeys, $derivedFromShift) {
            if ($key === 'telesales_department') {
                $pnl = $telesalesPnl;
            } elseif (in_array($key, $shiftKeys, true)) {
                $pnl = $shiftBasePnl[$key];
            } elseif (isset($derivedFromShift[$key])) {
                $shiftKey = $derivedFromShift[$key];
                $shiftColumn = $byKey->get($shiftKey);
                $basePnl = $shiftBasePnl[$shiftKey];

                // Individual TSA Monthly's own divisor is ITS OWN shift's
                // LIVE tsa_count (see this class's own doc comment for
                // the evidence), not a hardcoded 6 — falls back to 1
                // (no-op divide) only in the pathological case of
                // tsa_count being 0/missing.
                $tsaCount = ($shiftColumn?->tsa_count ?? 0) > 0 ? $shiftColumn->tsa_count : 1;
                $isDaily = str_ends_with($key, '_daily');
                $factor = $isDaily ? 1 / $tsaCount / self::DAILY_WORKING_DAYS : 1 / $tsaCount;

                $pnl = self::scalePnl($basePnl, $factor);

                // The Daily column's own two sheet-inconsistencies (see
                // this class's own doc comment) — applied AFTER the
                // uniform ÷tsaCount÷24 scale above, overwriting just these
                // two lines rather than folding them into scalePnl()'s own
                // flat multiplier, since they don't follow it.
                if ($isDaily) {
                    $pnl['orders'] = $basePnl['orders'] / $tsaCount / self::DAILY_ORDERS_DIVISOR;
                }
                if ($isDaily && !DataSet::isPartners()) {

                    $fulfillmentFee = $pnl['gross_sales'] * self::DAILY_FULFILLMENT_FEE_RATE;
                    $delta = $fulfillmentFee - ($pnl['selling_lines']['fulfillment_fee'] ?? 0.0);
                    $pnl['selling_lines'] = $pnl['selling_lines']->put('fulfillment_fee', $fulfillmentFee);
                    $pnl['total_selling_costs'] += $delta;
                    $pnl['total_selling_costs_pct'] = $pnl['gross_sales'] > 0 ? $pnl['total_selling_costs'] / $pnl['gross_sales'] : 0.0;
                    // Income Before OPEX sits between Total Selling Costs
                    // and Net Income in the same chain — the Fulfillment
                    // Fee delta above has to flow through it too, or Net
                    // Income (still Income Before OPEX - Total Operating
                    // Costs, unchanged below) would silently disagree with
                    // its own Income Before OPEX figure on this one column.
                    $pnl['income_before_opex'] = ($pnl['income_before_opex'] ?? 0) - $delta;
                    $pnl['income_before_opex_pct'] = $pnl['gross_sales'] > 0 ? $pnl['income_before_opex'] / $pnl['gross_sales'] : 0.0;
                    $pnl['net_income'] -= $delta;
                    $pnl['net_income_pct'] = $pnl['gross_sales'] > 0 ? $pnl['net_income'] / $pnl['gross_sales'] : 0.0;
                }
            } else {
                $pnl = self::pnlFromOrders(0, 0, $rates);
            }

            return [$key => [
                'column' => $column,
                'target_card' => self::targetCard($column, $rates),
                'pnl' => $pnl,
            ]];
        })->all();
    }

    /** Back-compat single-column accessor — used where only one column's
     *  figures are needed (e.g. updateColumn()'s own JSON response after
     *  a single field edit). Recomputes ALL columns internally (the chain
     *  means there's no way to get one column's true figures without
     *  Opening Shift's own base P&L existing first) and returns just the
     *  requested one. */
    public static function forColumn(ProjectionColumn $column, array $rates, ?\Illuminate\Support\Collection $allColumns = null): array
    {
        // Scoped to $column's OWN month (explicit request, 2026-10-02:
        // Projections became per-month) — querying every month's rows
        // together here would mix two different months' own "opening_shift"
        // etc. rows into the same forAllColumns() call, which keys purely
        // by $key and would silently collide across months.
        $columns = $allColumns ?? ProjectionColumn::where('month', $column->month)->orderBy('sort_order')->get();
        $all = self::forAllColumns($columns, $rates);

        return $all[$column->key] ?? [
            'column' => $column,
            'target_card' => self::targetCard($column, $rates),
            'pnl' => self::pnlFromOrders(0, 0, $rates),
        ];
    }
}
