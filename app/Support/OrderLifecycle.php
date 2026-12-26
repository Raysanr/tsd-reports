<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Product;
use App\Models\TsaShift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * RTS / Delivered → Funnel, Per Product and Stuck Orders tabs (2026-12-26).
 * Same upsell orders, amounts and Delivered/RTS rules as the Per TSA tab
 * (ActualSplit), so the tabs always agree with each other. The one extra
 * split: ActualSplit's 'cancelled' covers Canceled AND Awaiting stock, which
 * are shown apart here — an order waiting for stock can still be saved.
 */
class OrderLifecycle
{
    /** Stage => label, in the order an order moves through them. */
    public const STAGES = [
        'unfulfilled'    => 'Not shipped yet',
        'awaiting_stock' => 'Awaiting stock',
        'cancelled'      => 'Canceled',
        'fulfilled'      => 'In transit',
        'returns'        => 'Returned (RTS)',
        'delivered'      => 'Delivered',
    ];

    /** Stages of an order that has left the warehouse. */
    private const SHIPPED_OUT = ['fulfilled', 'returns', 'delivered'];

    /** Stuck = no Pancake update for this many days while in these statuses. */
    public const STUCK_RULES = [
        ['label' => 'New / Waiting for confirmation', 'codes' => [0, 17],                 'days' => 2],
        ['label' => 'Confirmed, not shipped',         'codes' => [1, 20, 12, 13, 8, 9],   'days' => 3],
        ['label' => 'Awaiting stock',                 'codes' => [11],                    'days' => 5],
        ['label' => 'Shipped, not delivered',         'codes' => [2],                     'days' => 7],
        ['label' => 'Returning, not yet returned',    'codes' => [4],                     'days' => 14],
    ];

    /** Stuck Orders looks at orders from this many days back, whatever the date filter says. */
    public const STUCK_LOOKBACK_DAYS = 60;

    public static function stageOf(Order $order): string
    {
        return match ($order->status_code) {
            11      => 'awaiting_stock',
            6       => 'cancelled',
            default => ActualSplit::bucketOf($order),
        };
    }

    /** TSAs of every configured team — the roster the Per TSA tab shows. */
    public static function tsaNames(): Collection
    {
        return TsaShift::whereIn('team', collect(Teams::config())->pluck('order_team')->all())
            ->pluck('display_name', 'tsa_key');
    }

    /** @return Collection<int, Order> the real upsells of every team's TSAs in range */
    public static function orders(string $dateFrom, string $dateTo): Collection
    {
        return ActualSplit::realUpsells(ActualSplit::ordersFor(self::tsaNames()->keys(), $dateFrom, $dateTo));
    }

    /** Orders behind one clickable cell: a stage, 'all', or 'shipped_out'. */
    public static function inColumn(Collection $realUpsells, string $column): Collection
    {
        return match ($column) {
            'all'         => $realUpsells,
            'shipped_out' => $realUpsells->filter(fn (Order $o) => in_array(self::stageOf($o), self::SHIPPED_OUT, true)),
            default       => $realUpsells->filter(fn (Order $o) => self::stageOf($o) === $column),
        };
    }

    private static function totals(Collection $orders): array
    {
        return ['qty' => $orders->count(), 'amount' => (float) $orders->sum(fn (Order $o) => $o->realUpsellAmount())];
    }

    /** @return array{steps: array, stages: array} */
    public static function funnel(Collection $realUpsells): array
    {
        $cell = fn (string $column, string $label) => ['column' => $column, 'label' => $label]
            + self::totals(self::inColumn($realUpsells, $column));

        return [
            'steps'  => [$cell('all', 'Upsell orders'), $cell('shipped_out', 'Shipped out'), $cell('delivered', 'Delivered')],
            'stages' => collect(self::STAGES)->map(fn ($label, $stage) => $cell($stage, $label))->values()->all(),
        ];
    }

    /** Each order goes to ONE product (the first that matches), so rows add up
     *  to the total. @return Collection<int, int> order id => product id, 0 = no match */
    public static function productIds(Collection $orders, Collection $products): Collection
    {
        $map = [];
        $left = $orders;
        foreach ($products->where('is_hidden', false) as $product) {
            foreach (ProductPerformance::matchingOrders($product, $left, $products) as $o) {
                $map[$o->id] = $product->id;
            }
            // Matched orders are done: no need to test them against the rest.
            $left = $left->reject(fn (Order $o) => isset($map[$o->id]));
        }

        return $orders->mapWithKeys(fn (Order $o) => [$o->id => $map[$o->id] ?? 0]);
    }

    public static function products(): Collection
    {
        return Product::orderBy('sort_order')->get();
    }

    public static function forProduct(Collection $realUpsells, int $productId): Collection
    {
        $ids = self::productIds($realUpsells, self::products());

        return $realUpsells->filter(fn (Order $o) => $ids[$o->id] === $productId);
    }

    /** One row per product with orders, biggest returned amount first. */
    public static function productRows(Collection $realUpsells): Collection
    {
        $products = self::products();
        $names = $products->pluck('display_name', 'id');
        $ids = self::productIds($realUpsells, $products);

        return $realUpsells->groupBy(fn (Order $o) => $ids[$o->id])
            ->map(fn (Collection $orders, $id) => ['product_id' => (int) $id, 'name' => $names[$id] ?? 'Other / no product match'] + self::row($orders))
            ->sortByDesc(fn ($r) => $r['returns']['amount'])->values();
    }

    /** Every stage's qty + amount, plus RTS % (same formula as the Per TSA tab) and Cancel %. */
    public static function row(Collection $orders): array
    {
        $row = ['all' => self::totals($orders)];
        foreach (array_keys(self::STAGES) as $stage) {
            $row[$stage] = self::totals(self::inColumn($orders, $stage));
        }
        $settled = $row['returns']['amount'] + $row['delivered']['amount'];
        $row['rts_pct'] = $settled > 0 ? $row['returns']['amount'] / $settled * 100 : null;
        $row['cancel_pct'] = $row['all']['amount'] > 0 ? $row['cancelled']['amount'] / $row['all']['amount'] * 100 : null;

        return $row;
    }

    /** STUCK_RULES groups with their orders, longest without an update first. */
    public static function stuck(): Collection
    {
        $now = now();
        $from = $now->copy()->subDays(self::STUCK_LOOKBACK_DAYS)->toDateString();
        TsaShift::showDeletedFrom($from, $now->toDateString());
        $names = self::tsaNames();
        $lastUpdate = 'COALESCE(pancake_updated_at, pancake_inserted_at, pancake_created_at)';

        $orders = ActualSplit::realUpsells(
            Order::whereIn('tsa_name', $names->keys()->all())
                ->whereRaw('DATE(COALESCE(pancake_inserted_at, pancake_created_at)) >= ?', [$from])
                ->where(function ($q) use ($now, $lastUpdate) {
                    foreach (self::STUCK_RULES as $rule) {
                        $q->orWhere(fn ($w) => $w->whereIn('status_code', $rule['codes'])
                            ->whereRaw("$lastUpdate <= ?", [$now->copy()->subDays($rule['days'])->toDateTimeString()]));
                    }
                })->get()
        );

        return collect(self::STUCK_RULES)->map(function ($rule) use ($orders, $names, $now) {
            $rows = $orders->whereIn('status_code', $rule['codes'])->map(function (Order $o) use ($names, $now) {
                $ordered = Carbon::parse($o->pancake_inserted_at ?? $o->pancake_created_at);

                return [
                    'id'      => $o->pancake_order_id,
                    'tsa'     => $names[$o->tsa_name] ?? $o->tsa_name,
                    'product' => $o->base_product ?: $o->product,
                    'status'  => $o->status_label,
                    'amount'  => $o->realUpsellAmount(),
                    'ordered' => $ordered,
                    'days'    => (int) floor(Carbon::parse($o->pancake_updated_at ?? $ordered)->diffInDays($now, true)),
                ];
            })->sortByDesc('days')->values();

            return $rule + ['rows' => $rows, 'amount' => (float) $rows->sum('amount')];
        });
    }
}
