<?php

namespace App\Support;

use App\Models\ProjectionCustomRow;

/**
 * TSD Data Management — Expected Income 2026's own derived-figure math
 * (explicit request, 2026-09-26). Gross Profit/COD Fee/Fulfillment Fee
 * below are the same confirmed-real formulas as ProjectionCalculator,
 * reused as-is since those are shared, already-verified P&L mechanics, not
 * sheet-specific numbers.
 *
 * Gross Sales, Cancelled, Projected Returns, and Projected Delivered used
 * to all be derived — Gross Sales = Orders × AOV, then Cancelled/Returns/
 * Delivered as fixed 5%/25%/70% rates of that. Changed to plain manual
 * inputs (explicit request, 2026-09-28: "in the expected i want you to
 * make all is manually input"), then PARTIALLY reverted (explicit
 * correction, 2026-10-01, confirmed against the real sheet's own live
 * formulas: "the only auto is Projected Returns / Projected Delivered") —
 * Gross Sales and Cancelled stay plain manual inputs, but Projected
 * Returns (Gross Sales × 25%) and Projected Delivered (Gross Sales −
 * Cancelled − Returns) are derived again, same rates as before. Tax
 * Allocation/Product Cost/ROAS/Actual Cost Per Lead/every Selling &
 * Marketing & Operating Costs row stay manual.
 *
 * Gross Sales and Number of Orders were BOTH separately automated
 * 2026-10-10 (real per-item Pancake assignee revenue/order-count basis,
 * via ExpectedIncomeController::grossSalesByProductAndDate()) — once both
 * were real automated figures rather than independently-typed numbers,
 * Average Order Value stopped being a "plain display-only stat with
 * nothing downstream reading it" and became derive()'s own Gross Sales ÷
 * Number of Orders instead (explicit request, same day: "the average
 * order value (AOV) i want to make it automated too"), the exact inverse
 * of the OLD "Gross Sales = Orders × AOV" relationship this comment's own
 * history above describes — same real-ratio basis Summary Sales Report's
 * own AOV automation already uses (TsaSalesReportController::
 * withAutomatedAov(), upsell_sales ÷ upsell_confirmation).
 *
 * Takes a plain array of raw fields (not an ExpectedIncomeEntry model
 * directly) so the same math works for a single product row AND a summed
 * "TEAM" row (Team Eyecare = sum of its own products), which is never a
 * real persisted entry — see sum() below, same convention as
 * DsPprCalculator::sum().
 */
class ExpectedIncomeCalculator
{
    /** Same row list as ProjectionCalculator — cod_fee/fulfillment_fee
     *  INCLUDED here too as of 2026-10-02 (explicit request: "can you make
     *  the row can be draggable" — confirmed to cover every row including
     *  these 2, so they needed to join the same orderable list instead of
     *  rendering as 2 permanently-last hardcoded rows outside it). Their
     *  own VALUE is still always computed (Delivered × 2.24%, Orders ×
     *  ₱25 flat — see COD_FEE_RATE_OF_DELIVERED/FULFILLMENT_FEE_PER_ORDER
     *  below), never a manual entry — nonEditableRows() below is what
     *  keeps them non-editable now that they're inside the same loop as
     *  every real manual-rate row. */
    public const SELLING_COST_ROWS = [
        'advertising_cost'      => 'Advertising Cost',
        'ads_vat'                => 'Ads VAT',
        'ai_expense'             => 'Projected Botcake AI Expense',
        'shipping_fee'           => 'Shipping Fee',
        'cod_fee'                => 'COD Fee',
        'fulfillment_fee'        => 'Fulfillment Fee',
    ];

    /** cod_fee/fulfillment_fee are computed formulas, never a manual $
     *  input — same meaning as ProjectionCalculator::NON_EDITABLE_SELLING_ROWS,
     *  duplicated here rather than shared since the two classes' own
     *  $d['selling_lines'] are independently computed (see this class's
     *  own doc comment on why COD_FEE_RATE_OF_DELIVERED/
     *  FULFILLMENT_FEE_PER_ORDER are reused as CONSTANTS but not as a
     *  shared code path). */
    public const NON_EDITABLE_SELLING_ROWS = ['cod_fee', 'fulfillment_fee'];

    public const OPERATING_COST_ROWS = [
        'salaries'                    => 'Salaries',
        'communication_allowance'     => 'Communication Allowance',
        'thirteenth_month_allowance'  => '13th Month Allowance',
        'sil'                         => 'SIL',
        'government_benefits'         => 'Government Benefits',
        // Moved here from Selling & Marketing (explicit request, 2026-09-28,
        // real template screenshot) — sits right after Government Benefits.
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

    /** Same two confirmed real formulas as ProjectionCalculator — see that
     *  class's own COD_FEE_RATE_OF_DELIVERED/FULFILLMENT_FEE_PER_ORDER doc
     *  comments. Reused as-is per explicit decision (courier/logistics
     *  fees, not product-specific costs, so unlikely to differ per page). */
    public const COD_FEE_RATE_OF_DELIVERED = 0.0224;
    public const FULFILLMENT_FEE_PER_ORDER = 25.0;

    /** Projected Returns' own confirmed-exact rate — the real sheet's own
     *  J306 formula ('=J304*K306', K306=0.25). Projected Delivered has no
     *  rate of its own; it's Gross Sales − Cancelled − Returns (a plain
     *  subtraction, confirmed J307='=J304-J305-J306'). */
    public const PROJECTED_RETURNS_RATE = 0.25;

    /** Actual Income (explicit request, 2026-10-21: "same as … expected
     *  income but it is all actual income") — the revenue side split by each
     *  real upsell order's CURRENT Pancake status instead of projected
     *  rates. Cancelled stays its existing [6 Canceled, 11 Restocking]
     *  basis (ProductPerformance::tally()'s cancelled_upsell_sales);
     *  Delivered (3 Received, 16 Collected money) is the remainder, so the
     *  five lines always add back up to Gross Sales, same as the IS Report
     *  sheet (Delivered = Gross − Cancelled − Unfulfilled − Fulfilled −
     *  Returns). */
    public const ACTUAL_STATUS_BUCKETS = [
        'unfulfilled'    => [0, 17, 1, 20, 12, 13, 8, 9], // new/waiting … waiting for pick up
        'fulfilled'      => [2],                          // shipped, not yet received
        'actual_returns' => [4, 15, 5],                   // returning / partial return / returned
    ];

    /** Every per-status amount threaded through Expected Income's raw rows. */
    public const STATUS_AMOUNT_KEYS = ['cancelled', 'unfulfilled', 'fulfilled', 'actual_returns'];

    /** true only while ActualIncomeController renders — derive() then uses
     *  the real status amounts above instead of the projected 25% Returns.
     *  Always set and reset in a try/finally around one request's render
     *  (Octane worker mode keeps statics alive between requests). */
    public static bool $actual = false;

    /** Partners Data Management's own P&L shape (explicit request,
     *  2026-10-31, real "TELESALES EXPECTED PERFORMANCE" sheet): Tax
     *  Allocation moves out of Gross Profit to below a new "Expected Shared
     *  Income from Partnership" row = Income Before OPEX × this rate, and
     *  Net Income = Shared Income − Tax Allocation − Total Operating Costs.
     *  One rate for the whole partners dataset (Setting, partners DB);
     *  100% by default, which keeps Net Income equal to the old formula.
     *  null = main TSD dataset, old formula unchanged. */
    public const PARTNERSHIP_SHARE_RATE_SETTING = 'partnership_share_rate';

    public static function partnershipShareRate(): ?float
    {
        if (!DataSet::isPartners()) {
            return null;
        }

        return (float) \App\Models\Setting::get(self::PARTNERSHIP_SHARE_RATE_SETTING, 1.0);
    }

    /** Net Income from an already-derived row's figures — the one place
     *  both P&L shapes (see partnershipShareRate()) are spelled out for the
     *  override helpers below. */
    public static function netIncomeFrom(float $incomeBeforeOpex, float $taxAllocation, float $totalOperatingCosts): float
    {
        $rate = self::partnershipShareRate();

        return $rate === null
            ? $incomeBeforeOpex - $totalOperatingCosts
            : $incomeBeforeOpex * $rate - $taxAllocation - $totalOperatingCosts;
    }

    /** Every row added via the + icon on Projections (projection_custom_rows
     *  — a SHARED definition table, not scoped to that page) — explicit
     *  request, 2026-09-28: "when i add in the + icon in the projections it
     *  should be automatically added to the expected income rows." Reads
     *  the identical table ProjectionCalculator::sellingCostRows()/
     *  operatingCostRows() already read, so a row created on Projections
     *  shows up here automatically with zero extra step. Deliberately just
     *  the row's NAME/section (its label, merged into the same key=>label
     *  shape as the built-in constants) — its actual dollar VALUE here is
     *  a separate manual per-product-per-day entry
     *  (ExpectedIncomeCustomValue), never synced from Projections' own
     *  %-of-Gross-Sales rate, since the two pages' value models are
     *  fundamentally different (a shared rate vs. a typed-in amount per
     *  product per day) — explicit decision confirmed with the user rather
     *  than guessing a conversion between the two.
     *
     *  Not cached on a static property, same reasoning as
     *  ProjectionCalculator::customRows()'s own doc comment — this table
     *  is tiny and a stale cache would risk a freshly-added row missing
     *  from a summed row within the same request. */
    private static function customRows(): \Illuminate\Support\Collection
    {
        // RequestMemo (2026-10-15) — safe now: flushed on any write in the
        // same request, so a freshly-added row is never missed.
        return RequestMemo::remember('projection_custom_rows.ordered|' . ProjectionMonth::current(), fn () => ProjectionCustomRow::orderBy('sort_order')->get());
    }

    /** Same meaning as ProjectionCalculator::LOCKED_TO_SELLING — defined
     *  once on RowOrder, delegated here so both calculators read the one
     *  real list. */
    public const LOCKED_TO_SELLING = RowOrder::LOCKED_TO_SELLING;

    /** SELLING_COST_ROWS plus every custom row from Projections, in the
     *  same key => label shape — the view and every derive()/sum() call
     *  below use this instead of the bare constant so a custom row
     *  automatically participates in Total Selling Costs / Net Income,
     *  with zero other code changes (same "one definition, every consumer
     *  reads it fresh" reasoning as ProjectionCalculator's own
     *  sellingCostRows()).
     *
     *  Ordering delegated to RowOrder (explicit request, 2026-10-02: "can
     *  you make the row can be draggable and can change the position by
     *  other row") — the SAME shared order ProjectionCalculator's own
     *  sellingCostRows() reads, so dragging a row on either page reorders
     *  both.
     *
     *  2026-10-06 passes OPERATING_COST_ROWS as $otherBuiltinRows — same
     *  reasoning as ProjectionCalculator's own identical change, see that
     *  method's own doc comment. */
    /** SELLING_COST_ROWS' keys — minus Fulfillment Fee on Partners (see sellingCostRows()). */
    private static function defaultSellingKeys(): array
    {
        $keys = array_keys(self::SELLING_COST_ROWS);

        return DataSet::isPartners() ? array_values(array_diff($keys, ['fulfillment_fee'])) : $keys;
    }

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
     *  same meaning/shape as ProjectionCalculator::nonEditableRows(). */
    public static function nonEditableRows(): array
    {
        $fixedCustom = self::customRows()->where('is_fixed', true)->pluck('key')->all();

        return array_merge(self::NON_EDITABLE_SELLING_ROWS, $fixedCustom);
    }

    /** Every custom row's own key, both sections combined — used by
     *  ExpectedIncomeController to know which extra fields to merge an
     *  ExpectedIncomeCustomValue onto a raw entry array for before it
     *  reaches derive()/sum(), same idea as ProjectionCalculator's own
     *  customRowKeys(). */
    public static function customRowKeys(): array
    {
        return self::customRows()->pluck('key')->all();
    }

    /** One row's full set of derived figures from its manual inputs.
     *
     *  $sellingKeys/$operatingKeys default to the plain built-in constants
     *  — deliberately NOT sellingCostRows()/operatingCostRows() (which
     *  query ProjectionCustomRow) called from inside this method itself.
     *  derive()/sum() are pure functions with no DB access by design (see
     *  ExpectedIncomeCalculatorTest, a plain PHPUnit\Framework\TestCase
     *  with zero framework/DB bootstrap on purpose, verifying this math
     *  against real spreadsheet numbers) — a caller that needs custom rows
     *  included (ExpectedIncomeController) computes sellingCostRows()/
     *  operatingCostRows() ONCE itself (it already has DB access) and
     *  passes the resulting key lists in explicitly, same "controller
     *  fetches, calculator only computes" separation the rest of this
     *  class already follows for row VALUES. */
    public static function derive(array $row, ?array $sellingKeys = null, ?array $operatingKeys = null): array
    {
        $sellingKeys ??= self::defaultSellingKeys();
        $operatingKeys ??= array_keys(self::OPERATING_COST_ROWS);

        $roas               = (float) ($row['roas'] ?? 0);
        $standardCostPerMessage = (float) ($row['standard_cost_per_message'] ?? 0);
        $actualCostPerLead  = (float) ($row['actual_cost_per_lead'] ?? 0);
        $leads              = (float) ($row['number_of_leads'] ?? 0);
        // *_adj: Actual Income's typed overrides as deltas on the automated
        // value (2026-11-17, see ActualIncomeOverrides) — absent elsewhere.
        $orders             = (float) ($row['number_of_orders'] ?? 0) + (float) ($row['number_of_orders_adj'] ?? 0);
        $taxAllocation      = (float) ($row['tax_allocation'] ?? 0);
        $productCost        = (float) ($row['product_cost'] ?? 0) + (float) ($row['product_cost_adj'] ?? 0);

        // Gross Sales and Cancelled are plain manual inputs (explicit
        // request, 2026-09-28: "in the expected i want you to make all is
        // manually input"). Projected Returns and Projected Delivered are
        // back to being DERIVED from Gross Sales (explicit correction,
        // 2026-10-01, confirmed against the real sheet's own formulas:
        // "the only auto is Projected Returns / Projected Delivered") —
        // Returns = Gross Sales × 25%, Delivered = Gross Sales − Cancelled
        // − Returns (= Gross Sales × 70% when Cancelled is also at its own
        // 5%-of-Gross-Sales rate, but Delivered's own formula is a plain
        // subtraction, not its own independent rate — confirmed exact
        // against the real "TEAM CLOSING SHIFT" tab's own cell formulas,
        // J306='=J304*K306' (25%), J307='=J304-J305-J306'). See this
        // class's own doc comment for the confirmed-exact 5%/25% rates.
        $conversionRate = $leads > 0 ? $orders / $leads : 0.0;
        $grossSales     = (float) ($row['gross_sales'] ?? 0);
        // Average Order Value is no longer a manual field (explicit
        // request, 2026-10-10: "the average order value (AOV) i want to
        // make it automated too in the expected income") — same real
        // Gross Sales ÷ Number of Orders basis Summary Sales Report's own
        // AOV already uses (TsaSalesReportController::withAutomatedAov(),
        // upsell_sales ÷ upsell_confirmation — the identical two real,
        // already-automated figures, Gross Sales/Number of Orders, both
        // automated here on this page 2026-10-10 earlier the same day via
        // ExpectedIncomeController::grossSalesByProductAndDate()). Reads
        // straight off $grossSales/$orders, both already real/automated
        // by the time this runs — no new data source needed. sum()'s own
        // $totals passthrough means a pooled row's AOV is recomputed from
        // SUMMED Gross Sales/Orders here too, same "recompute the ratio
        // from summed raw numbers, never average a ratio" convention
        // every other page's own AOV automation already follows (see
        // sum()'s own doc comment, which no longer special-cases this
        // field as a plain per-row average).
        $aov            = $orders > 0 ? $grossSales / $orders : 0.0;
        $cancelled      = (float) ($row['cancelled'] ?? 0);
        $unfulfilled    = self::$actual ? (float) ($row['unfulfilled'] ?? 0) : 0.0;
        $fulfilled      = self::$actual ? (float) ($row['fulfilled'] ?? 0) : 0.0;
        $returns        = self::$actual ? (float) ($row['actual_returns'] ?? 0) : $grossSales * self::PROJECTED_RETURNS_RATE;
        $delivered      = $grossSales - $cancelled - $unfulfilled - $fulfilled - $returns;
        $shareRate      = self::partnershipShareRate();
        $grossProfit    = $delivered - ($shareRate === null ? $taxAllocation : 0.0) - $productCost;

        // Safe to unconditionally ->put() these 2 keys below regardless of
        // $sellingKeys' actual contents — same reasoning as
        // ProjectionCalculator::pnlFromOrders()'s identical comment:
        // RowOrder::moveAfter() refuses to let cod_fee/fulfillment_fee
        // (LOCKED_TO_SELLING) cross into 'operating', so they're always
        // among sellingCostRows()'s own keys (and SELLING_COST_ROWS' own,
        // the default $sellingKeys falls back to below).
        $sellingLines = collect($sellingKeys)
            ->mapWithKeys(fn ($key) => [$key => (float) ($row[$key] ?? 0)])
            ->put('cod_fee', $delivered * self::COD_FEE_RATE_OF_DELIVERED)
            ->when(!DataSet::isPartners() && in_array('fulfillment_fee', $sellingKeys, true), fn ($lines) => $lines->put('fulfillment_fee', $orders * self::FULFILLMENT_FEE_PER_ORDER + (float) ($row['fulfillment_fee_adj'] ?? 0)));
        $totalSellingCosts = $sellingLines->sum();

        $operatingLines = collect($operatingKeys)
            ->mapWithKeys(fn ($key) => [$key => (float) ($row[$key] ?? 0)]);
        $totalOperatingCosts = $operatingLines->sum();

        // Explicit request, 2026-09-28 (real template screenshot): a
        // subtotal between Total Selling Costs and Operating Costs —
        // Gross Profit minus Selling & Marketing costs only, before
        // Operating Costs are subtracted.
        $incomeBeforeOpex = $grossProfit - $totalSellingCosts;

        $sharedIncome = $incomeBeforeOpex * ($shareRate ?? 1.0);
        $netIncome = self::netIncomeFrom($incomeBeforeOpex, $taxAllocation, $totalOperatingCosts);

        return [
            'roas' => $roas,
            'standard_cost_per_message' => $standardCostPerMessage,
            'actual_cost_per_lead' => $actualCostPerLead,
            'number_of_leads' => $leads,
            'conversion_rate' => $conversionRate,
            'number_of_orders' => $orders,
            'average_order_value' => $aov,

            'gross_sales' => $grossSales,
            'gross_sales_pct' => $grossSales > 0 ? 1.0 : 0.0,
            'cancelled' => $cancelled,
            'cancelled_pct' => $grossSales > 0 ? $cancelled / $grossSales : 0.0,
            'unfulfilled' => $unfulfilled,
            'unfulfilled_pct' => $grossSales > 0 ? $unfulfilled / $grossSales : 0.0,
            'fulfilled' => $fulfilled,
            'fulfilled_pct' => $grossSales > 0 ? $fulfilled / $grossSales : 0.0,
            'actual_returns' => self::$actual ? $returns : 0.0,
            'returns' => $returns,
            'returns_pct' => $grossSales > 0 ? $returns / $grossSales : 0.0,
            'delivered' => $delivered,
            'delivered_pct' => $grossSales > 0 ? $delivered / $grossSales : 0.0,
            'tax_allocation' => $taxAllocation,
            'tax_allocation_pct' => $grossSales > 0 ? $taxAllocation / $grossSales : 0.0,
            'product_cost' => $productCost,
            'product_cost_pct' => $grossSales > 0 ? $productCost / $grossSales : 0.0,
            'gross_profit' => $grossProfit,
            'gross_profit_pct' => $grossSales > 0 ? $grossProfit / $grossSales : 0.0,

            'selling_lines' => $sellingLines,
            'total_selling_costs' => $totalSellingCosts,
            'total_selling_costs_pct' => $grossSales > 0 ? $totalSellingCosts / $grossSales : 0.0,
            'income_before_opex' => $incomeBeforeOpex,
            'income_before_opex_pct' => $grossSales > 0 ? $incomeBeforeOpex / $grossSales : 0.0,
            'shared_income' => $sharedIncome,
            'shared_income_pct' => $grossSales > 0 ? $sharedIncome / $grossSales : 0.0,
            'operating_lines' => $operatingLines,
            'total_operating_costs' => $totalOperatingCosts,
            'total_operating_costs_pct' => $grossSales > 0 ? $totalOperatingCosts / $grossSales : 0.0,

            'net_income' => $netIncome,
            'net_income_pct' => $grossSales > 0 ? $netIncome / $grossSales : 0.0,
        ];
    }

    /** Combines two already-derive()d/sum()d rows into one, as if every raw
     *  row behind both had been summed together from the start — used to
     *  fold TikTok's own site-wide total into TELESALES' overall total
     *  (explicit request, 2026-10-06: "it will be remove this card TIKTOK
     *  TOTAL because the overall total is will be TELESALES" — TikTok no
     *  longer gets its own separate TOTAL card; TELESALES becomes the
     *  true site-wide figure, real products + TikTok combined).
     *
     *  Can't just pass $a/$b straight into sum() — sum()'s own
     *  $row[$key] ?? 0 lookups only find Selling/Operating lines as
     *  TOP-LEVEL keys, but a derive()d row nests those under
     *  selling_lines/operating_lines instead (same root cause
     *  buildSummaryRow()'s own doc comment already documents for an
     *  identical bug) — so each row's own lines are flattened back to
     *  top-level first. */
    public static function addDerivedTotals(array $a, array $b, ?array $sellingKeys = null, ?array $operatingKeys = null): array
    {
        $sellingKeys ??= self::defaultSellingKeys();
        $operatingKeys ??= array_keys(self::OPERATING_COST_ROWS);

        // selling_lines/operating_lines are Collections on a derive()d row
        // (not plain arrays) — ->toArray() first or array_merge() blows up.
        // fulfillment_fee_adj keeps a typed Actual Income Fulfillment Fee
        // (2026-11-17) — derive() would otherwise recompute it from orders.
        $flatten = fn (array $row) => array_merge(
            $row,
            collect($row['selling_lines'] ?? [])->toArray(),
            collect($row['operating_lines'] ?? [])->toArray(),
            isset($row['selling_lines']['fulfillment_fee'])
                ? ['fulfillment_fee_adj' => (float) $row['selling_lines']['fulfillment_fee'] - (float) ($row['number_of_orders'] ?? 0) * self::FULFILLMENT_FEE_PER_ORDER]
                : []
        );

        return self::sum([$flatten($a), $flatten($b)], $sellingKeys, $operatingKeys);
    }

    /** Overrides an already-derived row's own Operating Costs lines with
     *  figures computed elsewhere (Cost Breakdown's own per-TSA Daily Rate
     *  / Product for Salaries, and its "Daily Cost per product" mini-table
     *  for every other shared-pool row — explicit request, 2026-09-30:
     *  "the salaries row is based to the Daily Rate / Product", then
     *  "the daily cost is it is this [Communication Allowance, 13th Month
     *  Allowance, SIL, ...]"), then recomputes every figure that cascades
     *  from Total Operating Costs: Net Income and every affected _pct
     *  (Income Before OPEX and the Selling side of the P&L are unaffected
     *  — Operating Costs sits entirely downstream of those). Takes an
     *  already-derive()d/sum()d row rather than re-deriving from raw
     *  inputs, same "controller overrides, calculator only recomputes the
     *  cascade" separation as the rest of this class.
     *
     *  $overrides: ['operating_key' => value, ...] — any subset of
     *  operating_lines' own keys; a key not present here keeps its
     *  existing (manually-entered) value untouched. Keys in $overrides
     *  that AREN'T already one of operating_lines' own keys are silently
     *  ignored (e.g. a caller passing through CostBreakdownCalculator::
     *  dailyCostRow()'s own 'total' key by mistake) rather than injecting
     *  a bogus new line into the P&L. */
    public static function withOverriddenOperatingCosts(array $derived, array $overrides): array
    {
        $operatingLines = collect($derived['operating_lines']);
        $overrides = array_intersect_key($overrides, $operatingLines->all());
        $operatingLines = $operatingLines->merge($overrides);
        $totalOperatingCosts = $operatingLines->sum();

        $grossSales = $derived['gross_sales'];
        $netIncome = self::netIncomeFrom($derived['income_before_opex'], $derived['tax_allocation'], $totalOperatingCosts);

        return array_merge($derived, [
            'operating_lines' => $operatingLines,
            'total_operating_costs' => $totalOperatingCosts,
            'total_operating_costs_pct' => $grossSales > 0 ? $totalOperatingCosts / $grossSales : 0.0,
            'net_income' => $netIncome,
            'net_income_pct' => $grossSales > 0 ? $netIncome / $grossSales : 0.0,
        ]);
    }

    /** Overrides an already-derived row's own Tax Allocation with a figure
     *  computed elsewhere (Cost Breakdown's own per-TSA Daily Tax —
     *  explicit request, 2026-10-02: "the tax allocation in tsa cards is
     *  should be not editable" — same lock Salaries/the 20 shared pools
     *  already have on a TSA-scoped card), then recomputes every figure
     *  that cascades from it: Gross Profit, Income Before OPEX, Net Income,
     *  and each one's own _pct (unlike Operating Costs, which sits
     *  downstream of Income Before OPEX and never touches it, Tax
     *  Allocation sits UPSTREAM, inside Gross Profit itself, so overriding
     *  it has to walk the WHOLE rest of the chain, not just Net Income).
     *  Total Selling Costs/Operating Costs themselves are unaffected (both
     *  are independent of Tax Allocation). Same "controller overrides,
     *  calculator only recomputes the cascade" separation as
     *  withOverriddenOperatingCosts() above. */
    public static function withOverriddenTaxAllocation(array $derived, float $taxAllocation): array
    {
        $grossSales = $derived['gross_sales'];
        $shareRate = self::partnershipShareRate();
        $grossProfit = $derived['delivered'] - ($shareRate === null ? $taxAllocation : 0.0) - $derived['product_cost'];
        $incomeBeforeOpex = $grossProfit - $derived['total_selling_costs'];
        $sharedIncome = $incomeBeforeOpex * ($shareRate ?? 1.0);
        $netIncome = self::netIncomeFrom($incomeBeforeOpex, $taxAllocation, $derived['total_operating_costs']);

        return array_merge($derived, [
            'tax_allocation' => $taxAllocation,
            'tax_allocation_pct' => $grossSales > 0 ? $taxAllocation / $grossSales : 0.0,
            'gross_profit' => $grossProfit,
            'gross_profit_pct' => $grossSales > 0 ? $grossProfit / $grossSales : 0.0,
            'income_before_opex' => $incomeBeforeOpex,
            'income_before_opex_pct' => $grossSales > 0 ? $incomeBeforeOpex / $grossSales : 0.0,
            'shared_income' => $sharedIncome,
            'shared_income_pct' => $grossSales > 0 ? $sharedIncome / $grossSales : 0.0,
            'net_income' => $netIncome,
            'net_income_pct' => $grossSales > 0 ? $netIncome / $grossSales : 0.0,
        ]);
    }

    /** Actual Income's typed lines (2026-12-09, "automated but editable"
     *  from Gross Sales to every Operating Cost) as additive deltas on an
     *  already-derived row, then the whole cascade recomputed. $adj is
     *  [line key => delta]: gross_sales, cancelled, unfulfilled, fulfilled,
     *  returns, tax_allocation, any Selling/Operating line key, plus
     *  delivered (on top of the remainder) and cod_fee (on top of
     *  Delivered × rate). Deltas, not values, so a rollup adds up the
     *  deltas of every card under it and stays equal to its cards. */
    public static function withAdjustments(array $derived, array $adj): array
    {
        $adj = array_filter($adj, fn ($v) => abs((float) $v) > 0.000001);
        if ($adj === []) {
            return $derived;
        }
        $a = fn (string $key) => (float) ($adj[$key] ?? 0);

        $grossSales  = $derived['gross_sales'] + $a('gross_sales');
        $cancelled   = $derived['cancelled'] + $a('cancelled');
        $unfulfilled = $derived['unfulfilled'] + $a('unfulfilled');
        $fulfilled   = $derived['fulfilled'] + $a('fulfilled');
        $returns     = $derived['returns'] + $a('returns');
        $delivered   = $grossSales - $cancelled - $unfulfilled - $fulfilled - $returns + $a('delivered');
        $taxAllocation = $derived['tax_allocation'] + $a('tax_allocation');
        $productCost = $derived['product_cost'];
        $shareRate   = self::partnershipShareRate();
        $grossProfit = $delivered - ($shareRate === null ? $taxAllocation : 0.0) - $productCost;

        $sellingLines = collect($derived['selling_lines'])->map(fn ($v, $key) => (float) $v + $a($key));
        if ($sellingLines->has('cod_fee')) {
            $sellingLines->put('cod_fee', $delivered * self::COD_FEE_RATE_OF_DELIVERED + $a('cod_fee'));
        }
        $operatingLines = collect($derived['operating_lines'])->map(fn ($v, $key) => (float) $v + $a($key));
        $totalSellingCosts = $sellingLines->sum();
        $totalOperatingCosts = $operatingLines->sum();
        $incomeBeforeOpex = $grossProfit - $totalSellingCosts;
        $sharedIncome = $incomeBeforeOpex * ($shareRate ?? 1.0);
        $netIncome = self::netIncomeFrom($incomeBeforeOpex, $taxAllocation, $totalOperatingCosts);
        $orders = (float) $derived['number_of_orders'];
        $pct = fn (float $v) => $grossSales > 0 ? $v / $grossSales : 0.0;

        return array_merge($derived, [
            'average_order_value' => $orders > 0 ? $grossSales / $orders : 0.0,
            'gross_sales' => $grossSales,
            'gross_sales_pct' => $grossSales > 0 ? 1.0 : 0.0,
            'cancelled' => $cancelled,
            'cancelled_pct' => $pct($cancelled),
            'unfulfilled' => $unfulfilled,
            'unfulfilled_pct' => $pct($unfulfilled),
            'fulfilled' => $fulfilled,
            'fulfilled_pct' => $pct($fulfilled),
            'actual_returns' => self::$actual ? $returns : ($derived['actual_returns'] ?? 0.0),
            'returns' => $returns,
            'returns_pct' => $pct($returns),
            'delivered' => $delivered,
            'delivered_pct' => $pct($delivered),
            'tax_allocation' => $taxAllocation,
            'tax_allocation_pct' => $pct($taxAllocation),
            'product_cost_pct' => $pct($productCost),
            'gross_profit' => $grossProfit,
            'gross_profit_pct' => $pct($grossProfit),
            'selling_lines' => $sellingLines,
            'total_selling_costs' => $totalSellingCosts,
            'total_selling_costs_pct' => $pct($totalSellingCosts),
            'income_before_opex' => $incomeBeforeOpex,
            'income_before_opex_pct' => $pct($incomeBeforeOpex),
            'shared_income' => $sharedIncome,
            'shared_income_pct' => $pct($sharedIncome),
            'operating_lines' => $operatingLines,
            'total_operating_costs' => $totalOperatingCosts,
            'total_operating_costs_pct' => $pct($totalOperatingCosts),
            'net_income' => $netIncome,
            'net_income_pct' => $pct($netIncome),
        ]);
    }

    /** Sums N raw rows' own inputs, then derives the summed row's own
     *  figures fresh from those totals — confirmed-exact "recompute the
     *  ratio from summed dollars" convention, same as
     *  ProjectionCalculator::sumPnl() / DsPprCalculator::sum(). Used for a
     *  TEAM row (e.g. Team Eyecare = Clearsight + Pterygium + every other
     *  Eyecare product), verified exact against the real sheet (Team
     *  Eyecare's Gross Sales/Tax Allocation both matched the sum of its own
     *  3 real products to the cent).
     *
     *  ROAS, Actual Cost Per Lead, and Conversion Rate are the exception —
     *  plain averages of each row's own value, not a ratio recomputed from
     *  summed totals, same reasoning as DsPprCalculator::sum()'s own
     *  pickup_rate/conversion_rate/upselling_rate handling (these 3 aren't
     *  meaningfully "summed", only averaged).
     *
     *  $sellingKeys/$operatingKeys: same optional pure-function override as
     *  derive()'s own — see that method's own doc comment for why this
     *  never queries ProjectionCustomRow itself. */
    public static function sum(array $rows, ?array $sellingKeys = null, ?array $operatingKeys = null): array
    {
        $sellingKeys ??= self::defaultSellingKeys();
        $operatingKeys ??= array_keys(self::OPERATING_COST_ROWS);

        $sumKeys = array_merge(
            ['number_of_leads', 'number_of_orders', 'gross_sales', 'cancelled', 'unfulfilled', 'fulfilled', 'actual_returns', 'returns', 'delivered', 'tax_allocation', 'product_cost',
                'number_of_orders_adj', 'product_cost_adj', 'fulfillment_fee_adj'],
            $sellingKeys,
            $operatingKeys
        );

        $totals = array_fill_keys($sumKeys, 0.0);
        foreach ($rows as $row) {
            foreach ($sumKeys as $key) {
                $totals[$key] += (float) ($row[$key] ?? 0);
            }
        }

        // Average Order Value is no longer a plain display-only stat
        // (automated 2026-10-10 — see derive()'s own doc comment) — it's
        // now a real ratio of two summed dollar/count totals, so
        // self::derive($totals, ...) below already recomputes it
        // correctly from the SUMMED gross_sales/number_of_orders, same
        // "recompute the ratio from summed raw numbers" convention as
        // every other real ratio on this page (ni_pct, cancelled_pct,
        // etc.) — no longer averaged per-row alongside ROAS/Actual Cost
        // Per Lead below, which genuinely have no summed denominator to
        // recompute against.
        $summed = self::derive($totals, $sellingKeys, $operatingKeys);

        $rowCount = count($rows);
        if ($rowCount > 0) {
            $perRow = array_map(fn ($row) => self::derive($row, $sellingKeys, $operatingKeys), $rows);
            $summed['roas'] = array_sum(array_column($perRow, 'roas')) / $rowCount;
            $summed['standard_cost_per_message'] = array_sum(array_column($perRow, 'standard_cost_per_message')) / $rowCount;
            $summed['actual_cost_per_lead'] = array_sum(array_column($perRow, 'actual_cost_per_lead')) / $rowCount;
        }

        return $summed;
    }
}
