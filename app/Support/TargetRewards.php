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
 */
class TargetRewards
{
    public const ENABLED_KEY = 'target_rewards_enabled';

    public static function enabled(): bool
    {
        return Setting::get(self::ENABLED_KEY, '1') === '1';
    }

    /** Active choices this TSA can see (all teams, or her own team). */
    public static function choicesFor(TsaShift $tsa)
    {
        return TargetReward::where('active', true)
            ->where(fn ($q) => $q->whereNull('team')->orWhere('team', $tsa->team))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /** How many of a reward are already picked today, by anyone but $exceptTsa. */
    public static function takenToday(TargetReward $reward, Carbon $date, ?int $exceptTsa = null): int
    {
        return TargetRewardClaim::where('target_reward_id', $reward->id)->whereDate('claim_date', $date)
            ->when($exceptTsa, fn ($q) => $q->where('tsa_shift_id', '!=', $exceptTsa))->count();
    }

    /** Today's picks for the admin bubble: id, TSA name, reward, time, given. */
    public static function picksToday(): array
    {
        return TargetRewardClaim::with(['reward', 'tsa'])->whereDate('claim_date', today())->get()
            ->map(fn (TargetRewardClaim $c) => [
                'id'     => $c->id,
                'name'   => $c->tsa?->display_name ?: ($c->tsa?->tsa_key ?? 'A TSA'),
                'reward' => $c->reward?->name ?? 'a reward',
                'at'     => $c->updated_at->format('g:i A'),
                'given'  => $c->given_at !== null,
            ])->values()->all();
    }

    /** Picks still waiting to be handed over (menu badge). */
    public static function waitingCount(): int
    {
        return TargetRewardClaim::whereNull('given_at')->whereDate('claim_date', '>=', today()->subDays(6))->count();
    }

    /** The bubble's reward block, or null when rewards don't apply to her. */
    public static function forBubble(TsaShift $tsa, ?Carbon $date = null): ?array
    {
        $date ??= today();
        if (!self::enabled()) {
            return null;
        }
        $choices = self::choicesFor($tsa);
        $claim = TargetRewardClaim::with('reward')->where('tsa_shift_id', $tsa->id)->whereDate('claim_date', $date)->first();
        if ($choices->isEmpty() && !$claim) {
            return null;
        }

        return [
            'options' => $choices->map(function (TargetReward $r) use ($date, $tsa) {
                $left = $r->daily_stock === null ? null : max(0, $r->daily_stock - self::takenToday($r, $date, $tsa->id));

                return ['id' => $r->id, 'name' => $r->name, 'note' => $r->note, 'left' => $left, 'soldOut' => $left === 0];
            })->values(),
            'claim' => $claim ? [
                'reward_id' => $claim->target_reward_id,
                'name'      => $claim->reward?->name,
                'given'     => $claim->given_at !== null,
            ] : null,
        ];
    }
}
