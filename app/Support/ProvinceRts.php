<?php

namespace App\Support;

use App\Models\Order;
use App\Models\TsaShift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * RTS / Delivered → Heatmap: returned and delivered upsells per province,
 * product and week, over the last 12 finished weeks (Monday to Sunday). Same
 * orders, amounts and RTS % formula as the other tabs (OrderLifecycle).
 */
class ProvinceRts
{
    public const WEEKS = 12;

    /** Monday the 12-week period starts on. */
    public static function firstDay(): Carbon
    {
        return now()->startOfWeek(Carbon::MONDAY)->subWeeks(self::WEEKS);
    }

    private static function cacheKey(): string
    {
        return 'rts.heatmap.v1.' . self::firstDay()->toDateString();
    }

    /** What the page reads. Normally already worked out by refresh(). */
    public static function data(): array
    {
        return Cache::store('shared')->get(self::cacheKey()) ?? self::refresh();
    }

    /** Matching 12 weeks of orders to products takes several seconds, so the
     *  scheduler does it every 30 minutes and nobody waits for it on the page. */
    public static function refresh(): array
    {
        $data = self::build() + ['built' => now()->timestamp];
        Cache::store('shared')->put(self::cacheKey(), $data, 7200);

        return $data;
    }

    /** Due for a refresh: every 30 minutes, or 10 while provinces are still being filled in. */
    public static function isStale(): bool
    {
        $data = Cache::store('shared')->get(self::cacheKey());

        return !isset($data['built']) || now()->timestamp - $data['built'] >= ($data['unchecked'] ? 600 : 1800);
    }

    /**
     * cells: [province, product id, week 0-11, returned qty, delivered qty, returned ₱, delivered ₱].
     * province '' = Pancake has none. open/all = orders per week still moving / in total.
     */
    private static function build(): array
    {
        $first = self::firstDay();
        $from = $first->toDateString();
        $to = $first->copy()->addWeeks(self::WEEKS)->subDay()->toDateString();
        TsaShift::showDeletedFrom($from, $to);

        $products = OrderLifecycle::products();
        $cells = [];
        $open = $all = array_fill(0, self::WEEKS, 0);
        $unchecked = 0;

        // In pieces: 12 weeks of orders at once would not fit the web server's memory limit.
        Order::whereRaw('DATE(COALESCE(pancake_inserted_at, pancake_created_at)) BETWEEN ? AND ?', [$from, $to])
            ->whereIn('tsa_name', OrderLifecycle::tsaNames()->keys()->all())
            ->whereNotIn('status_code', [6, 7])
            ->chunkById(1000, function ($orders) use ($first, $products, &$cells, &$open, &$all, &$unchecked) {
                $real = ActualSplit::realUpsells($orders);
                $productIds = OrderLifecycle::productIds($real, $products);

                foreach ($real as $order) {
                    $week = intdiv((int) $first->diffInDays(Carbon::parse(ActualSplit::dateOf($order))), 7);
                    $stage = OrderLifecycle::stageOf($order);
                    $all[$week]++;
                    if ($stage !== 'returns' && $stage !== 'delivered') {
                        $open[$week]++;
                        continue;
                    }
                    if ($order->province === null) {
                        $unchecked++;
                    }
                    $province = (string) $order->province;
                    $key = $province . '|' . $productIds[$order->id] . '|' . $week;
                    $cells[$key] ??= [$province, $productIds[$order->id], $week, 0, 0, 0.0, 0.0];
                    $offset = $stage === 'returns' ? 0 : 1;
                    $cells[$key][3 + $offset]++;
                    $cells[$key][5 + $offset] += $order->realUpsellAmount();
                }
            });

        $used = collect($cells)->pluck(1)->unique();

        return [
            'from'      => $from,
            'weeks'     => self::WEEKS,
            'cells'     => array_values($cells),
            'open'      => $open,
            'all'       => $all,
            'unchecked' => $unchecked,
            'products'  => $products->whereIn('id', $used)->map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name])->values()->all(),
        ];
    }
}
