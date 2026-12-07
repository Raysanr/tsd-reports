<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\TargetReward;
use App\Models\TargetRewardClaim;
use App\Models\TsaShift;
use Illuminate\Support\Carbon;

/**
 * Daily Target rewards (explicit request, 2026-12-02: "admins can set their
 * mini reward ... tsa can pick their reward when they hit it ... when admin
 * did not set that up it is only normal"). Admins keep a list of choices on
 * Call Tracker → Target Rewards; a TSA who hits today's target picks one in
 * the bubble. Off, or no active choice for the TSA → the bubble is as before.
 *
 * Streak rewards (2026-12-07: "add streak reward that can be edited by the
 * admin like 3 streak or 5 ... and can be on and off of that two"): a reward
 * can instead be for an N-day streak. On the day her streak (days in a row on
 * target, today included) reaches exactly N, she picks one of the N-day
 * choices, on top of her daily pick. Each kind has its own on/off switch.
 */
class TargetRewards
{
    public const ENABLED_KEY = 'target_rewards_enabled';

    public const STREAK_ENABLED_KEY = 'target_rewards_streak_enabled';

    /** Streaks the admin set up on the page (JSON list of days), so a streak
     *  can exist before it has a reward (2026-12-07). */
    public const STREAK_DAYS_KEY = 'target_rewards_streak_days';

    /** Every streak set up: the saved list plus any day count a reward uses, ascending. */
    public static function streakDays(): array
    {
        $saved = json_decode((string) Setting::get(self::STREAK_DAYS_KEY, '[]'), true);
        $days = collect(is_array($saved) ? $saved : [])
            ->merge(TargetReward::where('kind', TargetReward::STREAK)->whereNotNull('streak_days')->pluck('streak_days'))
            ->map(fn ($d) => (int) $d)->filter(fn ($d) => $d >= 2)->unique()->sort()->values()->all();

        return $days;
    }

    public static function saveStreakDays(array $days): void
    {
        Setting::set(self::STREAK_DAYS_KEY, json_encode(collect($days)->map(fn ($d) => (int) $d)->unique()->sort()->values()->all()));
    }

    public static function enabled(): bool
    {
        return Setting::get(self::ENABLED_KEY, '1') === '1';
    }

    public static function streakEnabled(): bool
    {
        return Setting::get(self::STREAK_ENABLED_KEY, '1') === '1';
    }

    /** Active choices this TSA can see (all teams, or her own team). */
    public static function choicesFor(TsaShift $tsa, string $kind = TargetReward::DAILY, ?int $streakDays = null)
    {
        return TargetReward::where('active', true)->where('kind', $kind)
            ->when($streakDays !== null, fn ($q) => $q->where('streak_days', $streakDays))
            ->where(fn ($q) => $q->whereNull('team')->orWhere('team', $tsa->team))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /** How many of a reward are already picked today, by anyone but $exceptTsa. */
    public static function takenToday(TargetReward $reward, Carbon $date, ?int $exceptTsa = null): int
    {
        return TargetRewardClaim::where('target_reward_id', $reward->id)->whereDate('claim_date', $date)
            ->when($exceptTsa, fn ($q) => $q->where('tsa_shift_id', '!=', $exceptTsa))->count();
    }

    /** Days in a row on target, today counted once she has hit it. */
    public static function streakToday(TsaShift $tsa, bool $hitToday, ?Carbon $date = null): int
    {
        return TsaDailyTarget::streakBefore($tsa, $date) + ($hitToday ? 1 : 0);
    }

    /** Today's picks for the admin bubble: id, TSA name, reward, time, given. */
    public static function picksToday(): array
    {
        return TargetRewardClaim::with(['reward', 'tsa'])->whereDate('claim_date', today())->get()
            ->map(fn (TargetRewardClaim $c) => [
                'id'     => $c->id,
                'name'   => $c->tsa?->display_name ?: ($c->tsa?->tsa_key ?? 'A TSA'),
                'reward' => self::label($c),
                'at'     => $c->updated_at->format('g:i A'),
                'given'  => $c->given_at !== null,
            ])->values()->all();
    }

    /** "Milk tea", or "🔥 3-day streak: Milk tea" for a streak pick. */
    public static function label(TargetRewardClaim $c): string
    {
        $name = $c->reward?->name ?? 'a reward';

        return $c->kind === TargetReward::STREAK ? "🔥 {$c->reward?->streak_days}-day streak: {$name}" : $name;
    }

    /** Picks still waiting to be handed over (menu badge). */
    public static function waitingCount(): int
    {
        return TargetRewardClaim::whereNull('given_at')->whereDate('claim_date', '>=', today()->subDays(6))->count();
    }

    private static function options($choices, Carbon $date, TsaShift $tsa)
    {
        return $choices->map(function (TargetReward $r) use ($date, $tsa) {
            $left = $r->daily_stock === null ? null : max(0, $r->daily_stock - self::takenToday($r, $date, $tsa->id));

            return ['id' => $r->id, 'name' => $r->name, 'note' => $r->note, 'left' => $left, 'soldOut' => $left === 0];
        })->values();
    }

    private static function claimRow(?TargetRewardClaim $claim): ?array
    {
        return $claim ? [
            'reward_id' => $claim->target_reward_id,
            'name'      => $claim->reward?->name,
            'given'     => $claim->given_at !== null,
        ] : null;
    }

    /**
     * The bubble's reward block, or null when rewards don't apply to her.
     * options/claim = today's-target reward; streak = the streak reward
     * (null when off or none set for her).
     */
    public static function forBubble(TsaShift $tsa, ?Carbon $date = null): ?array
    {
        $date ??= today();
        $claims = TargetRewardClaim::with('reward')->where('tsa_shift_id', $tsa->id)->whereDate('claim_date', $date)->get()->keyBy('kind');

        $options = collect();
        $claim = null;
        if (self::enabled()) {
            $options = self::options(self::choicesFor($tsa), $date, $tsa);
            $claim = self::claimRow($claims->get(TargetReward::DAILY));
        }

        $streak = self::streakEnabled() ? self::streakBlock($tsa, $date, $claims->get(TargetReward::STREAK)) : null;

        if ($options->isEmpty() && !$claim && !$streak) {
            return null;
        }

        return ['options' => $options, 'claim' => $claim, 'streak' => $streak];
    }

    /**
     * days    — the streak this block is about (reached today, or reached
     *           if she hits today)
     * reached — true once today's hit makes her streak = days: she can pick
     * options — that milestone's choices; empty while it's only a tease
     * next   — {days, in}: the next milestone, when none is reached today
     */
    private static function streakBlock(TsaShift $tsa, Carbon $date, ?TargetRewardClaim $claim): ?array
    {
        $all = self::choicesFor($tsa, TargetReward::STREAK)->filter(fn ($r) => $r->streak_days > 0);
        if ($all->isEmpty() && !$claim) {
            return null;
        }
        $hit = (bool) ((($date->isToday() ? TsaDailyTarget::cachedFor($tsa) : TsaDailyTarget::for($tsa, $date)) ?? [])['hit'] ?? false);
        $now = self::streakToday($tsa, $hit, $date);

        if ($claim) {
            $days = (int) $claim->reward?->streak_days;

            return ['days' => $days, 'reached' => true, 'options' => self::options($all->where('streak_days', $days), $date, $tsa),
                'claim' => self::claimRow($claim), 'next' => null];
        }
        if ($hit && $all->contains('streak_days', $now)) {
            return ['days' => $now, 'reached' => true, 'options' => self::options($all->where('streak_days', $now), $date, $tsa), 'claim' => null, 'next' => null];
        }
        $nextDays = $all->pluck('streak_days')->filter(fn ($d) => $d > $now)->min();

        return $nextDays === null ? null : [
            'days' => (int) $nextDays, 'reached' => false, 'options' => [], 'claim' => null,
            // Days still to hit, today included while she hasn't hit it yet.
            'next' => ['days' => (int) $nextDays, 'in' => (int) $nextDays - $now],
        ];
    }
}
