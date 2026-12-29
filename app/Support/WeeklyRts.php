<?php

namespace App\Support;

use App\Models\Order;
use App\Models\TsaShift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * RTS / Delivered → Weekly: one week (Monday to Sunday, by the date ordered)
 * against the week before (2026-12-29). Orders take a week or more to come
 * back, so the newest week always looks better than it will end up. The page
 * and the notice therefore use the latest week that is nearly finished.
 */
class WeeklyRts
{
    /** Weeks in the trend table, and in the week list. */
    public const TREND_WEEKS = 6;
    public const PICK_WEEKS = 12;

    /** Nearly finished: at most this share of the week's orders is still open. */
    private const OPEN_LIMIT = 0.10;

    private const TOP = 5;

    /** Mondays of the last finished weeks, newest first. @return Collection<int, string> */
    public static function weeks(int $count = self::PICK_WEEKS): Collection
    {
        $monday = now()->startOfWeek(Carbon::MONDAY);

        return collect(range(1, $count))->map(fn (int $i) => $monday->copy()->subWeeks($i)->toDateString());
    }

    public static function label(string $monday): string
    {
        $from = Carbon::parse($monday);
        $to = $from->copy()->addDays(6);

        return $from->format('M j') . ' – ' . $to->format($from->month === $to->month ? 'j' : 'M j');
    }

    /** Everything the tab shows. $pick: a day of the wanted week, or null for the usual one. */
    public static function data(?string $pick = null): array
    {
        $trend = self::weeks(self::TREND_WEEKS)->map(fn (string $monday) => self::week($monday));
        $usual = ($trend->firstWhere('ready', true) ?? $trend->first())['monday'];
        $monday = $pick !== null && Carbon::hasFormat($pick, 'Y-m-d')
            ? Carbon::parse($pick)->startOfWeek(Carbon::MONDAY)->toDateString() : $usual;
        if (!self::weeks()->contains($monday)) {
            $monday = $usual;
        }

        return [
            'week'   => self::week($monday),
            'before' => self::week(Carbon::parse($monday)->subWeek()->toDateString()),
            'trend'  => $trend->all(),
        ];
    }

    /** One week's numbers, kept ten minutes: matching orders to products is the slow part. */
    public static function week(string $monday): array
    {
        return Cache::store('shared')->remember("rts.week.v1.$monday", 600, fn () => self::build($monday));
    }

    private static function build(string $monday): array
    {
        $to = Carbon::parse($monday)->addDays(6)->toDateString();
        // Each week has its own roster; put the page's back afterwards.
        [$rosterFrom, $rosterTo] = [TsaShift::rosterFrom(), TsaShift::rosterTo()];
        TsaShift::showDeletedFrom($monday, $to);
        try {
            $orders = OrderLifecycle::orders($monday, $to);
            $row = OrderLifecycle::row($orders);
            $open = $row['unfulfilled']['qty'] + $row['awaiting_stock']['qty'] + $row['fulfilled']['qty'];

            return [
                'monday'    => $monday,
                'to'        => $to,
                'label'     => self::label($monday),
                'orders'    => $row['all']['qty'],
                'delivered' => $row['delivered']['qty'],
                'returned'  => $row['returns']['qty'],
                'amount'    => $row['returns']['amount'],
                'canceled'  => $row['cancelled']['qty'],
                'open'      => $open,
                'ready'     => $row['all']['qty'] > 0 && $open / $row['all']['qty'] <= self::OPEN_LIMIT,
                'rts_pct'   => $row['rts_pct'],
                'reasons'   => ReturnReason::rows(OrderLifecycle::inColumn($orders, 'returns'))
                    ->map(fn (array $r) => ['key' => $r['key'], 'name' => $r['label'], 'returned' => $r['qty'], 'share' => $r['share']])->all(),
                'tsas'      => TsaReturns::table($orders),
                'products'  => OrderLifecycle::productRows($orders)
                    ->map(fn (array $r) => self::line($r['product_id'], $r['name'], $r))->all(),
                'provinces' => $orders->groupBy(fn (Order $o) => (string) $o->province)
                    ->map(fn (Collection $os, $name) => self::line((string) $name, (string) $name === '' ? 'No province in Pancake' : (string) $name, OrderLifecycle::row($os)))
                    ->values()->all(),
            ];
        } finally {
            request()->attributes->set('tsa_roster_from', $rosterFrom);
            request()->attributes->set('tsa_roster_to', $rosterTo);
        }
    }

    private static function line(int|string $key, string $name, array $row): array
    {
        return ['key' => $key, 'name' => $name, 'returned' => $row['returns']['qty'],
            'finished' => $row['returns']['qty'] + $row['delivered']['qty'], 'rts_pct' => $row['rts_pct']];
    }

    /** The lines with the most returned orders, each with the week before's count. */
    public static function top(array $week, array $before, string $list): Collection
    {
        $was = collect($before[$list])->pluck('returned', 'key');

        return collect($week[$list])->where('returned', '>', 0)
            ->sortByDesc(fn (array $l) => [$l['returned'], $l['rts_pct'] ?? 0])->take(self::TOP)
            ->map(fn (array $l) => $l + ['was' => (int) ($was[$l['key']] ?? 0)])->values();
    }

    /** "down 3.5 points", or null when either week has no finished orders. */
    public static function change(array $week, array $before): ?string
    {
        if ($week['rts_pct'] === null || $before['rts_pct'] === null) {
            return null;
        }
        $diff = round($week['rts_pct'], 1) - round($before['rts_pct'], 1);

        return abs($diff) < 0.05 ? 'no change' : ($diff > 0 ? 'up ' : 'down ') . number_format(abs($diff), 1) . ' points';
    }

    /** The admins' notice in the announcement bar: new every Monday, there
     *  until dismissed. Null when there is nothing to report. No product
     *  names: the bar can't mask them. */
    public static function notice(): ?array
    {
        $monday = now()->startOfWeek(Carbon::MONDAY)->toDateString();
        $item = Cache::store('shared')->remember("rts.week.notice.v1.$monday", 3600, function () use ($monday) {
            ['week' => $week, 'before' => $before] = self::data();
            if ($week['rts_pct'] === null) {
                return ['none' => true];
            }
            $change = self::change($week, $before);
            $pct = number_format($week['rts_pct'], 1) . '% RTS';
            $lines = [
                "$pct for orders placed {$week['label']}" . ($change ? ", $change from {$before['label']}." : '.'),
                number_format($week['returned']) . ' ' . ($week['returned'] === 1 ? 'order' : 'orders') . ' returned, ₱' . number_format($week['amount']) . ' in upsells.',
            ];
            if ($top = self::top($week, $before, 'reasons')->first()) {
                $lines[] = "Top reason: {$top['name']} ({$top['returned']}).";
            }
            $high = collect($week['tsas']['rows'])->where('high', true);
            if ($high->isNotEmpty()) {
                $lines[] = 'Above-average RTS: ' . $high->map(fn (array $r) => $r['name'] . ' ' . number_format($r['rts_pct'], 1) . '%')->implode(', ') . '.';
            }

            return [
                'id'        => "rts-week-$monday",
                'title'     => 'Weekly RTS summary',
                'preview'   => $pct . ' for ' . $week['label'] . ($change ? ", $change" : ''),
                'body'      => implode("\n", $lines),
                'important' => false,
                'meta'      => 'RTS / Delivered · Week of ' . Carbon::parse($monday)->format('M j'),
                'link'      => 'Open the weekly summary',
            ];
        });

        return isset($item['none']) ? null : $item + ['url' => route('rts-report', ['tab' => 'weekly'])];
    }
}
