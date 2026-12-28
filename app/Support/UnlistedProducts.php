<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Products selling in Pancake that Product Management doesn't know yet
 * (explicit request, 2026-12-28). Their leads get no product_id, so nobody
 * is ever assigned them — 1,130 leads in the 8 days before this was added.
 *
 * Listed once a product reaches MIN_ORDERS_A_DAY on any one of the last
 * DAYS days (today included), not on its average, so a newly launched
 * product shows up on its first busy day.
 */
class UnlistedProducts
{
    public const MIN_ORDERS_A_DAY = 10;

    public const DAYS = 7;

    /** @return Collection<int, array{name: string, pos_id: ?string, today: int, best: int, best_date: string, total: int}> */
    public static function list(): Collection
    {
        $today = Carbon::today()->toDateString();

        // ids cast to text: Postgres can't GROUP BY a json column.
        $rows = Order::query()->toBase()
            ->where('pancake_inserted_at', '>=', Carbon::today()->subDays(self::DAYS - 1)->toDateTimeString())
            ->selectRaw('COALESCE(base_product, product) AS name, CAST(pancake_product_ids AS TEXT) AS ids, DATE(pancake_inserted_at) AS day, COUNT(*) AS orders')
            ->groupByRaw('COALESCE(base_product, product), CAST(pancake_product_ids AS TEXT), DATE(pancake_inserted_at)')
            ->get();

        // Removed products count as known: someone took them out on purpose,
        // and they can be restored from the page's own Removed list.
        $products  = Product::withTrashed()->get();
        $linkedIds = $products->flatMap(fn (Product $p) => $p->pancake_product_ids ?? [])->flip();

        $found = [];
        foreach ($rows as $row) {
            $name = trim((string) $row->name);
            $key  = Product::normalizeForMatch($name);
            if ($key === '') continue;

            // Same ID-then-name matching as SyncPancakeLeads.
            $ids = json_decode((string) $row->ids, true) ?: [];
            if (collect($ids)->contains(fn ($id) => $linkedIds->has($id))) continue;
            if ($products->contains(fn (Product $p) => $p->matchesText($name))) continue;

            $found[$key]['name'] ??= $name;
            $found[$key]['days'][$row->day] = ($found[$key]['days'][$row->day] ?? 0) + (int) $row->orders;
            // Only single-item orders say for sure which ID is this product's.
            if (count($ids) === 1) {
                $found[$key]['ids'][$ids[0]] = ($found[$key]['ids'][$ids[0]] ?? 0) + (int) $row->orders;
            }
        }

        return collect($found)
            ->map(function (array $p) use ($today) {
                $best = max($p['days']);
                $ids  = $p['ids'] ?? [];
                arsort($ids);

                return [
                    'name'      => $p['name'],
                    'pos_id'    => $ids === [] ? null : (string) array_key_first($ids),
                    'today'     => $p['days'][$today] ?? 0,
                    'best'      => $best,
                    'best_date' => (string) array_search($best, $p['days'], true),
                    'total'     => array_sum($p['days']),
                ];
            })
            ->filter(fn (array $p) => $p['best'] >= self::MIN_ORDERS_A_DAY)
            ->sortByDesc('total')
            ->values();
    }
}
