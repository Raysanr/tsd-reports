<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\TsaShift;
use App\Support\OrderLifecycle;
use App\Support\ProvinceRts;
use App\Support\Teams;
use Illuminate\Support\Carbon;

class RtsReportController extends Controller
{
    /** Pancake status counted as Delivered: 3 = Received by the customer. */
    private const DELIVERED_STATUS = 3;

    public function index(string $tab = 'tsa')
    {
        $dateFrom = request('date_from', session('filters.rts_report.date_from', now()->format('Y-m-d')));
        $dateTo   = request('date_to',   session('filters.rts_report.date_to', $dateFrom));
        \App\Models\TsaShift::showDeletedFrom($dateFrom, $dateTo); // removed TSAs still show for days up to their removal

        // The Heatmap's and Weekly's dates are their own: weeks, not the other tabs' day or two.
        if (!in_array($tab, ['heatmap', 'weekly'], true)) {
            session([
                'filters.rts_report.date_from' => $dateFrom,
                'filters.rts_report.date_to'   => $dateTo,
            ]);
        }

        // Weekly / Funnel / Per Product / Heatmap / Stuck Orders tabs — only the open tab is computed.
        if ($tab !== 'tsa') {
            $orders = in_array($tab, ['weekly', 'stuck', 'heatmap'], true) ? null : OrderLifecycle::orders($dateFrom, $dateTo);

            return view('rts-report', compact('tab', 'dateFrom', 'dateTo') + match ($tab) {
                'weekly'   => ['weekly' => \App\Support\WeeklyRts::data(is_string(request('week')) ? request('week') : null)],
                'funnel'   => ['funnel' => OrderLifecycle::funnel($orders)],
                'products' => ['productRows' => OrderLifecycle::productRows($orders), 'productTotal' => OrderLifecycle::row($orders)],
                'reasons'  => self::reasons($orders),
                'heatmap'  => ['heat' => ProvinceRts::data() + ['pick' => self::pickedDays()]],
                'stuck'    => ['stuckGroups' => OrderLifecycle::stuck()],
            });
        }

        $from = Carbon::parse($dateFrom)->startOfDay();
        $to   = Carbon::parse($dateTo)->endOfDay();

        // Both teams shown side by side (matches the source report), not filtered to
        // one team at a time like Leads Report / TSA Performance.
        $teamTables = collect(Teams::config())->map(function ($teamConfig) use ($from, $to) {
            $shifts = TsaShift::where('team', $teamConfig['order_team'])
                ->orderBy('sort_order')->get();

            // Same order set and status rules as Actual Income (ActualSplit,
            // 2026-10-21 "make it all accurate"): every order of this team's
            // TSAs, RTS = Returning/Partial return/Returned, Delivered =
            // Received + Collected money.
            $byTsa = \App\Support\ActualSplit::ordersFor($shifts->pluck('tsa_key'), $from->toDateString(), $to->toDateString())->groupBy('tsa_name');
            $rows = $shifts->map(function ($shift) use ($byTsa) {
                $split = \App\Support\ActualSplit::fromOrders($byTsa->get($shift->tsa_key, collect()));
                $rtsAmount = $split['returns'];
                $deliveredAmount = $split['delivered'];
                $shippedOrders = \App\Support\ActualSplit::ordersInBucket($byTsa->get($shift->tsa_key, collect()), 'fulfilled');
                return [
                    'tsa_key'          => $shift->tsa_key,
                    'display_name'     => $shift->display_name,
                    'rts_amount'       => $rtsAmount,
                    'delivered_amount' => $deliveredAmount,
                    'shipped_qty'      => $shippedOrders->count(),
                    'shipped_amount'   => $split['fulfilled'],
                ];
            })->values();

            return [
                'team_key'        => $teamConfig['order_team'],
                // Dated (explicit follow-up request, 2026-09-04: "backtrack
                // the data like yesterday it is sh naturals and eyecare") —
                // scoped to $from/$to above.
                'name'            => Teams::nameForOrderTeamRange($teamConfig['order_team'], $from, $to),
                'rows'            => $rows,
                'total_rts'       => $rows->sum('rts_amount'),
                'total_delivered' => $rows->sum('delivered_amount'),
                'total_shipped_qty'    => $rows->sum('shipped_qty'),
                'total_shipped_amount' => $rows->sum('shipped_amount'),
            ];
        })->values();

        $grandTotalRts       = $teamTables->sum('total_rts');
        $grandTotalDelivered = $teamTables->sum('total_delivered');
        $grandShippedQty     = $teamTables->sum('total_shipped_qty');
        $grandShippedAmount  = $teamTables->sum('total_shipped_amount');

        $tsaReturns = \App\Support\TsaReturns::table(OrderLifecycle::orders($dateFrom, $dateTo));

        return view('rts-report', compact(
            'tab', 'tsaReturns', 'dateFrom', 'dateTo', 'teamTables', 'grandTotalRts', 'grandTotalDelivered', 'grandShippedQty', 'grandShippedAmount'
        ));
    }

    /** Reasons tab: returned orders by why they came back, for one TSA and/or
     *  product. The two choices are remembered so new dates keep them. */
    private static function reasons(\Illuminate\Support\Collection $orders): array
    {
        $choice = function (string $name) {
            $key = "filters.rts_report.reason_{$name}";
            if (request()->has($name)) {
                session([$key => is_string(request($name)) ? request($name) : null]);
            }

            return session($key);
        };
        $tsas = OrderLifecycle::tsaNames()->sort();
        $tsa = $tsas->has($choice('tsa') ?? '') ? $choice('tsa') : null;

        $returned = OrderLifecycle::inColumn($orders, 'returns')->values();
        $catalog = OrderLifecycle::products();
        $ids = OrderLifecycle::productIds($returned, $catalog);
        $names = $catalog->pluck('display_name', 'id');
        $products = $ids->unique()->mapWithKeys(fn ($id) => [$id => $names[$id] ?? 'Other / no product match'])
            ->sortBy(fn ($name, $id) => [$id === 0 ? 1 : 0, $name]);
        // A remembered product with no returns on these dates stays in the list, so it can be seen and cleared.
        $product = ctype_digit((string) $choice('product')) ? (int) $choice('product') : null;
        if ($product !== null && !$products->has($product)) {
            $names->has($product) ? $products->put($product, $names[$product]) : $product = null;
        }

        $shown = $returned
            ->when($tsa !== null, fn ($os) => $os->where('tsa_name', $tsa))
            ->when($product !== null, fn ($os) => $os->filter(fn (Order $o) => $ids[$o->id] === $product));

        return [
            'reasonRows' => \App\Support\ReturnReason::rows($shown),
            'reasonTsas' => $tsas, 'reasonTsa' => $tsa, 'reasonProducts' => $products, 'reasonProduct' => $product,
        ];
    }

    /** The Heatmap's date range from the URL, or null for its usual four-week view. */
    private static function pickedDays(): ?array
    {
        $days = [request('date_from'), request('date_to', request('date_from'))];
        foreach ($days as $day) {
            if (!is_string($day) || !Carbon::hasFormat($day, 'Y-m-d')) {
                return null;
            }
        }
        sort($days);

        return $days;
    }

    /** Order IDs behind one RTS/Delivered cell — click-to-see popover. */
    public function drilldown(\Illuminate\Http\Request $request)
    {
        $dateFrom = $request->query('date_from');
        abort_if(!$dateFrom, 422);
        $dateTo = $request->query('date_to', $dateFrom);
        TsaShift::showDeletedFrom($dateFrom, $dateTo); // same roster as index(), so removed TSAs' orders still list
        $column = (string) $request->query('column');
        $bucket = match ($column) {
            'rts'     => 'returns',
            'shipped' => 'fulfilled',
            default   => 'delivered',
        };

        $shifts = TsaShift::query();
        if ($tsa = $request->query('tsa')) {
            $shifts->where('tsa_key', $tsa);
        } elseif (($team = $request->query('team')) && $team !== 'all') {
            $shifts->where('team', $team);
        } else {
            $shifts->whereIn('team', collect(Teams::config())->pluck('order_team')->all());
        }

        $orders = \App\Support\ActualSplit::ordersFor($shifts->pluck('tsa_key'), $dateFrom, $dateTo);

        // The Funnel / Per Product tabs prefix their columns with "life-".
        if (str_starts_with($column, 'life-')) {
            $matched = \App\Support\ActualSplit::realUpsells($orders);
            if (ctype_digit((string) $request->query('product'))) {
                $matched = OrderLifecycle::forProduct($matched, (int) $request->query('product'));
            }
            $matched = str_starts_with($column, 'life-reason-')
                ? \App\Support\ReturnReason::filter(OrderLifecycle::inColumn($matched, 'returns'), substr($column, 12))
                : OrderLifecycle::inColumn($matched, substr($column, 5));
        } else {
            $matched = \App\Support\ActualSplit::ordersInBucket($orders, $bucket);
        }

        return $matched
            ->sortByDesc(fn ($o) => $o->pancake_inserted_at ?? $o->pancake_created_at)
            ->values()
            ->map(fn ($o) => [
                'id'     => $o->pancake_order_id,
                'status' => ($o->status_label ?? "Unknown ({$o->status_code})") . ' · ₱' . number_format($o->realUpsellAmount(), 2),
                'time'   => Carbon::parse($o->pancake_inserted_at ?? $o->pancake_created_at)->format('M j, g:i A'),
                'reason' => $o->returned_reason && \App\Support\ReturnReason::isReturned($o->status_code) ? \App\Support\ReturnReason::text($o->returned_reason) : null,
                'courier' => \App\Support\ReturnReason::isReturned($o->status_code) ? \App\Support\CourierNotes::text($o->courier_reason, $o->failed_days) : null,
            ]);
    }
}
