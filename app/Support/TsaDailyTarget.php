<?php

namespace App\Support;

use App\Models\LeadActivity;
use App\Models\Order;
use App\Models\ProjectionColumn;
use App\Models\TsaShift;
use App\Models\TsaStatusLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Daily Target countdown for one TSA (explicit request, 2026-11-27: "the TSA
 * target everyday gross sales is for example 14,000 ... every add upsell
 * product it will be subtract"). Decisions, same day: the TSA's OWN gross
 * sales, the target is Projections' "Individual TSA: Daily Target" Gross
 * Sales for her shift, an upsell counts at once ("pending") and is replaced
 * by the synced figure once Pancake confirms it.
 *
 * - confirmed: today's Gross Sales from synced orders — the same order set
 *   and tally() figure as the Summary Sales Report (LiveTsaBoard::
 *   salesAndNetIncome(), TikTok left out), so a cancelled/returned order
 *   drops out of it by itself and the remaining amount goes back up.
 * - pending: in-app upsells added today whose order has not been synced
 *   since (orders.synced_at earlier than the upsell, or not synced at all).
 */
class TsaDailyTarget
{
    public const CACHE_SECONDS = 30;

    public static function cacheKey(TsaShift $tsa): string
    {
        // Dataset in the key: TSD and Partners TSA ids overlap (2026-12-01).
        return 'tsa_daily_target.' . (DataSet::isPartners() ? 'partners.' : '') . "{$tsa->id}." . today()->toDateString();
    }

    /** for(), cached CACHE_SECONDS — the bubble's page-load/poll read. A
     *  null (no target) is cached too, as ['none' => true]. */
    public static function cachedFor(TsaShift $tsa): ?array
    {
        $value = Cache::remember(self::cacheKey($tsa), self::CACHE_SECONDS, fn () => self::for($tsa) ?? ['none' => true]);

        return isset($value['none']) ? null : $value;
    }

    /** Fresh figures, written back to the cache (after an upsell). */
    public static function refresh(TsaShift $tsa): ?array
    {
        $value = self::for($tsa);
        Cache::put(self::cacheKey($tsa), $value ?? ['none' => true], self::CACHE_SECONDS);

        return $value;
    }

    /** Team total for the admin bubble (explicit request, 2026-12-01: "do
     *  team total"): every active TSA working today (rest day left out) who
     *  has a Daily Target, their targets and sales summed. Cached
     *  CACHE_SECONDS, one key for all admins. null when nobody has a target. */
    public static function cachedTeamTotal(): ?array
    {
        $key = 'tsa_daily_target.team.' . (DataSet::isPartners() ? 'partners.' : '') . today()->toDateString();
        $value = Cache::remember($key, self::CACHE_SECONDS, fn () => self::teamTotal() ?? ['none' => true]);

        return isset($value['none']) ? null : $value;
    }

    /** Adds each TSA's status right now, and whether they came in today, to a
     *  team total (2026-12-28). Not cached with it: a status is only useful
     *  live. TSD only — partner TSAs don't use Call Tracker statuses here. */
    public static function withStatus(?array $total): ?array
    {
        if (empty($total['rows'])) {
            return $total;
        }
        $ids    = array_column($total['rows'], 'id');
        $shifts = TsaShift::whereIn('id', $ids)->get(['id', 'status', 'status_changed_at'])->keyBy('id');
        $away   = [TsaShift::STATUS_LOGOUT, TsaShift::STATUS_LOCKED];
        $cameIn = TsaStatusLog::whereIn('tsa_id', $ids)->whereNotIn('status', $away)
            ->whereBetween('created_at', [today(), today()->endOfDay()])->distinct()->pluck('tsa_id')->flip();

        foreach ($total['rows'] as &$row) {
            $tsa    = $shifts->get($row['id']);
            $status = $tsa?->status ?? TsaShift::STATUS_LOGOUT;
            $on     = ! in_array($status, $away, true);
            $row['status'] = [
                'key'   => $status,
                'label' => match ($status) {
                    TsaShift::STATUS_LOGOUT => 'Logged out',
                    TsaShift::STATUS_LOCKED => 'Locked',
                    default => TsaShift::STATUSES[$status]['label'] ?? ucfirst(str_replace('_', ' ', $status)),
                },
                'since' => $tsa?->status_changed_at?->toIso8601String(),
                'on'    => $on,
            ];
            // A sale counts too, so nobody with a figure is ever hidden.
            $row['in_today'] = $on || $cameIn->has($row['id']) || $row['achieved'] > 0;
        }

        return $total;
    }

    public static function teamTotal(?Carbon $date = null): ?array
    {
        $date ??= today();
        $target = $confirmed = $pending = 0.0;
        $count = 0;
        $rows = [];
        $noTarget = [];

        $tsas = TsaShift::with('restDays')->where('active', true)
            // Partners: only TSAs of a real partner (the partners database
            // can still hold TSD's seed rows before its first sync).
            ->when(DataSet::isPartners(), fn ($q) => $q->whereIn('team', collect(config('teams', []))->pluck('order_team'))->orderBy('team'))
            ->orderBy('sort_order')->get();
        foreach ($tsas as $tsa) {
            if ($tsa->isOffOn($date)) {
                continue;
            }
            $name = $tsa->display_name ?: $tsa->tsa_key;
            $one = self::for($tsa, $date);
            if ($one === null) {
                // Shown by name in the admin card so a missing Projections
                // target is visible instead of silently shrinking the total.
                $noTarget[] = $name;
                continue;
            }
            // group: the partner's name on Partners (card groups its list by it).
            $rows[] = ['id' => $tsa->id, 'name' => $name, 'group' => DataSet::isPartners() ? $tsa->team : null, 'team' => $tsa->team, 'achieved' => $one['achieved'], 'target' => $one['target'], 'hit' => $one['hit'], 'hit_at' => $one['hit_at'], 'first' => false];
            $target    += $one['target'];
            $confirmed += $one['confirmed'];
            $pending   += $one['pending'];
            $count++;
        }
        if ($count === 0 || $target <= 0) {
            return $noTarget ? ['team' => true, 'empty' => true, 'no_target' => $noTarget] : null;
        }

        // First to hit today, per team (2026-12-03, 👑): earliest hit_at;
        // a tie in the same minute goes to the first in roster order.
        $firstByTeam = [];
        foreach ($rows as $i => $r) {
            if (!$r['hit'] || !$r['hit_at']) {
                continue;
            }
            $at = Carbon::createFromFormat('g:i A', $r['hit_at'], config('app.timezone'))->setDateFrom($date);
            $prev = $firstByTeam[$r['team']] ?? null;
            if ($prev === null || $at->lt($prev[1])) {
                $firstByTeam[$r['team']] = [$i, $at];
            }
        }
        foreach ($firstByTeam as [$i]) {
            $rows[$i]['first'] = true;
        }

        $achieved = $confirmed + $pending;

        return [
            'team'      => true,
            'tsas'      => $count,
            'rows'      => $rows,
            'no_target' => $noTarget,
            'target'    => round($target, 2),
            'confirmed' => round($confirmed, 2),
            'pending'   => round($pending, 2),
            'achieved'  => round($achieved, 2),
            'remaining' => round(max(0, $target - $achieved), 2),
            'over'      => round(max(0, $achieved - $target), 2),
            'percent'   => (int) min(100, floor($achieved / $target * 100)),
            'hit'       => $achieved >= $target,
        ];
    }

    /** null when this TSA has no Daily Target set for this month. */
    public static function for(TsaShift $tsa, ?Carbon $date = null): ?array
    {
        $date ??= today();
        $target = self::targetFor($tsa, $date);
        if ($target === null || $target <= 0) {
            return null;
        }
        // Rounded UP to the next ₱1,000 (explicit request, 2026-12-01:
        // "roundoff like 14,000" for Projections' ₱13,333.33).
        $target = ceil(round($target, 2) / 1000) * 1000;

        $confirmed = self::confirmedSales($tsa, $date);
        $pending   = self::pendingSales($tsa, $date);
        $achieved  = $confirmed + $pending;
        $hitAt     = $achieved >= $target ? self::markHit($tsa, $date) : null;

        return [
            'target'    => round($target, 2),
            'confirmed' => round($confirmed, 2),
            'pending'   => round($pending, 2),
            'achieved'  => round($achieved, 2),
            'remaining' => round(max(0, $target - $achieved), 2),
            'over'      => round(max(0, $achieved - $target), 2),
            'percent'   => (int) min(100, floor($achieved / $target * 100)),
            'hit'       => $achieved >= $target,
            'hit_at'    => $hitAt,
        ];
    }

    /** When this TSA first reached today's target ("2:15 PM"), kept for the
     *  day (2026-12-02: the bubble's "hit her target at 2:15 PM" shout-outs).
     *  The first calculation that sees the target reached sets it, within the
     *  30 s figure cache of the real moment. Only for today's figures. */
    private static function markHit(TsaShift $tsa, Carbon $date): ?string
    {
        if (!$date->isSameDay(today())) {
            return null;
        }
        $key = 'tsa_daily_target.hit_at.' . (DataSet::isPartners() ? 'partners.' : '') . "{$tsa->id}." . $date->toDateString();
        Cache::add($key, now()->format('g:i A'), now()->endOfDay());

        return Cache::get($key);
    }

    /** Her latest sale today (2026-12-03, slow-stretch nudge): the newest
     *  in-app upsell or synced order of hers, or null. */
    public static function lastSaleAt(TsaShift $tsa): ?Carbon
    {
        $upsell = LeadActivity::where('type', 'upsell_added')
            ->whereBetween('created_at', [today(), today()->endOfDay()])
            ->whereHas('lead', fn ($q) => $q->where('tsa_id', $tsa->id))->max('created_at');
        $order = Order::whereRaw('DATE(COALESCE(pancake_inserted_at, pancake_created_at)) = ?', [today()->toDateString()])
            ->where('tsa_name', $tsa->tsa_key)->selectRaw('MAX(COALESCE(pancake_inserted_at, pancake_created_at)) as at')->value('at');
        $times = array_filter([$upsell, $order]);

        return $times ? collect($times)->map(fn ($t) => Carbon::parse($t))->max() : null;
    }

    /** Hours in a TSA's working day, for the bubble's pace line (2026-12-03). */
    public const SHIFT_HOURS = 9;

    /** When this TSA's working day started (2026-12-03, pace line): her first
     *  status change today other than Logout, else her scheduled shift_start
     *  ("08:01"), else null. A real start is cached for the day. */
    public static function shiftStartedAt(TsaShift $tsa): ?Carbon
    {
        $key = 'tsa_daily_target.start.' . (DataSet::isPartners() ? 'partners.' : '') . "{$tsa->id}." . today()->toDateString();
        $cached = Cache::get($key);
        if ($cached) {
            return Carbon::parse($cached);
        }
        $first = TsaStatusLog::where('tsa_id', $tsa->id)->where('status', '!=', TsaShift::STATUS_LOGOUT)
            ->whereBetween('created_at', [today(), today()->endOfDay()])->min('created_at');
        if ($first) {
            $at = Carbon::parse($first);
            Cache::put($key, $at->toIso8601String(), now()->endOfDay());

            return $at;
        }
        if ($tsa->shift_start && preg_match('/^(\d{1,2}):(\d{2})/', $tsa->shift_start, $m)) {
            return today()->setTime((int) $m[1], (int) $m[2]);
        }

        return null;
    }

    /** Working days in a row BEFORE today on which this TSA hit her daily
     *  target (2026-12-03, streaks). Rest days and days she didn't work (no
     *  status change, no sales) are skipped, not breaks; a worked day below
     *  target, or one without a Projections target, ends it. Today is left
     *  out: the bubble adds 1 once today is hit. Cached for the day. */
    public static function streakBefore(TsaShift $tsa, ?Carbon $date = null, int $maxDays = 60): int
    {
        $date ??= today();
        $key = 'tsa_daily_target.streak.' . (DataSet::isPartners() ? 'partners.' : '') . "{$tsa->id}." . $date->toDateString();

        return Cache::remember($key, now()->endOfDay(), function () use ($tsa, $date, $maxDays) {
            $tsa->loadMissing('restDays');
            $streak = 0;
            for ($i = 1; $i <= $maxDays; $i++) {
                $day = $date->copy()->subDays($i);
                if ($tsa->first_day && $day->lt($tsa->first_day)) {
                    break;
                }
                if ($tsa->isOffOn($day)) {
                    continue;
                }
                $one = self::for($tsa, $day);
                if ($one === null) {
                    break;
                }
                $worked = $one['achieved'] > 0 || TsaStatusLog::where('tsa_id', $tsa->id)
                    ->where('status', '!=', TsaShift::STATUS_LOGOUT)
                    ->whereBetween('created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])->exists();
                if (!$worked) {
                    continue;
                }
                if (!$one['hit']) {
                    break;
                }
                $streak++;
            }

            return $streak;
        });
    }

    /** Projections' Gross Sales for "<shift> — Individual TSA: Daily Target"
     *  of $date's month. Team → shift by position: the first configured team
     *  (TEAM OPENING) is the Opening shift, the second (TEAM CLOSING) Closing. */
    public static function targetFor(TsaShift $tsa, Carbon $date): ?float
    {
        $shiftKey = self::shiftKeyFor($tsa);
        $own = $shiftKey === null ? null : self::targetForShiftKey($shiftKey, $date);
        if ($own !== null && $own > 0) {
            return $own;
        }

        // Fallback (2026-12-01, "it is not included the all tsa"): when her
        // own shift has no Daily Target this month, or her team maps to no
        // shift, use the first shift that has one, so no TSA drops out of
        // the team total or loses her bubble. TSD only: on Partners each
        // partner has its own target, never another partner's.
        if (DataSet::isPartners()) {
            return $own;
        }
        foreach (ProjectionColumn::shiftKeys() as $key) {
            $other = $key === $shiftKey ? null : self::targetForShiftKey($key, $date);
            if ($other !== null && $other > 0) {
                return $other;
            }
        }

        return $own;
    }

    /** Gross Sales of $shiftKey's "Individual TSA: Daily Target" column for
     *  $date's month, on whichever data set is active (TSD, or Partners —
     *  PartnerDailyTargetController). */
    public static function targetForShiftKey(string $shiftKey, Carbon $date): ?float
    {
        [, , $dailyKey] = ProjectionColumn::shiftRowKeys($shiftKey);
        $month = $date->format('Y-m');

        return RequestMemo::remember("tsa_daily_target.{$month}.{$dailyKey}", function () use ($month, $dailyKey) {
            $columns = ProjectionColumn::where('month', $month)->orderBy('sort_order')->get();
            if ($columns->isEmpty()) {
                return null;
            }

            return ProjectionMonth::with($month, function () use ($columns, $dailyKey) {
                $all = ProjectionCalculator::forAllColumns($columns, ProjectionCalculator::allRates());

                return isset($all[$dailyKey]) ? (float) $all[$dailyKey]['pnl']['gross_sales'] : null;
            });
        });
    }

    private static function shiftKeyFor(TsaShift $tsa): ?string
    {
        $slug = $tsa->team ? Teams::slugForOrderTeam($tsa->team) : null;
        if ($slug === null) {
            return null;
        }
        $index = array_search($slug, array_keys(config('teams', [])), true);

        return ProjectionColumn::shiftKeys()[$index] ?? null;
    }

    private static function confirmedSales(TsaShift $tsa, Carbon $date): float
    {
        $orders = Order::whereRaw('DATE(COALESCE(pancake_inserted_at, pancake_created_at)) = ?', [$date->toDateString()])
            ->where('tsa_name', $tsa->tsa_key)->get()
            ->pipe(fn ($o) => ProductPerformance::withoutHiddenProductOrders(Order::withoutTiktokUpsells($o)));

        return (float) ProductPerformance::tally($orders)['upsell_sales'];
    }

    private static function pendingSales(TsaShift $tsa, Carbon $date): float
    {
        $activities = LeadActivity::with('lead:id,tsa_id,pancake_order_id')
            ->where('type', 'upsell_added')->whereNotNull('amount')
            ->whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->whereHas('lead', fn ($q) => $q->where('tsa_id', $tsa->id))
            ->get();
        if ($activities->isEmpty()) {
            return 0.0;
        }

        $syncedAt = Order::whereIn('pancake_order_id', $activities->pluck('lead.pancake_order_id')->filter()->unique())
            ->pluck('synced_at', 'pancake_order_id');

        return (float) $activities->filter(function (LeadActivity $a) use ($syncedAt) {
            $synced = $syncedAt->get($a->lead?->pancake_order_id);

            return $synced === null || Carbon::parse($synced)->lt($a->created_at);
        })->sum(fn (LeadActivity $a) => (float) $a->amount);
    }
}
