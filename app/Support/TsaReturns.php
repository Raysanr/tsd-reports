<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * Each TSA's return rate and main reasons (2026-12-29), for RTS / Delivered →
 * Per TSA and Weekly. Same orders and RTS % as the other tabs (OrderLifecycle).
 */
class TsaReturns
{
    /** Reasons that get their own column; the rest are added up in "All other reasons". */
    private const COLUMNS = 3;

    /** Marked high: this many points above everyone's RTS %... */
    public const HIGH_POINTS = 3;

    /** ...with at least this many finished orders, so a few returns can't do it. */
    public const HIGH_MIN_FINISHED = 30;

    /**
     * @return array{reasons: array<string, string>, rows: array, total: array}
     *         rows: highest RTS % first, only TSAs with a returned or delivered order
     */
    public static function table(Collection $orders): array
    {
        $names = OrderLifecycle::tsaNames();
        $reasons = ReturnReason::rows(OrderLifecycle::inColumn($orders, 'returns'))
            ->reject(fn (array $r) => in_array($r['key'], ['small', 'none', 'unchecked'], true))
            ->take(self::COLUMNS)->pluck('label', 'key')->all();
        $total = self::row($orders, $reasons);

        return [
            'reasons' => $reasons,
            'total'   => $total,
            'rows'    => $orders->groupBy('tsa_name')
                ->map(fn (Collection $own, $key) => ['key' => (string) $key, 'name' => $names[$key] ?? (string) $key] + self::row($own, $reasons))
                ->filter(fn (array $r) => $r['finished'] > 0)
                ->map(fn (array $r) => $r + ['high' => $r['finished'] >= self::HIGH_MIN_FINISHED && $r['rts_pct'] !== null
                    && $r['rts_pct'] >= $total['rts_pct'] + self::HIGH_POINTS])
                ->sortByDesc(fn (array $r) => [$r['rts_pct'] ?? -1, $r['returned']])->values()->all(),
        ];
    }

    private static function row(Collection $orders, array $reasons): array
    {
        $row = OrderLifecycle::row($orders);
        $returned = OrderLifecycle::inColumn($orders, 'returns');
        $counts = $returned->countBy(fn (Order $o) => ReturnReason::groupOf($o->returned_reason));
        $why = collect($reasons)->map(fn ($label, $key) => (int) ($counts[$key] ?? 0))->all();

        return [
            'returned'  => $row['returns']['qty'],
            'amount'    => $row['returns']['amount'],
            'finished'  => $row['returns']['qty'] + $row['delivered']['qty'],
            'rts_pct'   => $row['rts_pct'],
            'why'       => $why,
            'other'     => $row['returns']['qty'] - array_sum($why),
        ];
    }
}
