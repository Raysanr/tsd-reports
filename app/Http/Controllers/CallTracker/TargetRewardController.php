<?php

namespace App\Http\Controllers\CallTracker;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\TargetReward;
use App\Models\TargetRewardClaim;
use App\Support\ActivityLogger;
use App\Support\TargetRewards;
use App\Support\Teams;
use App\Support\TsaDailyTarget;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Call Tracker → Target Rewards (2026-12-02), see App\Support\TargetRewards. */
class TargetRewardController extends Controller
{
    public function index()
    {
        $claims = TargetRewardClaim::with(['reward', 'tsa', 'giver'])
            ->whereDate('claim_date', '>=', today()->subDays(6))
            ->orderByDesc('claim_date')->orderByDesc('created_at')->get();

        $all = TargetReward::orderBy('sort_order')->orderBy('id')->get();

        return view('calls.target-rewards', [
            'enabled'  => TargetRewards::enabled(),
            'streakEnabled' => TargetRewards::streakEnabled(),
            'rewards'  => $all->where('kind', TargetReward::DAILY)->values(),
            // Streak rewards (2026-12-07): every streak set up, each with its rewards.
            'streaks'  => collect(TargetRewards::streakDays())->mapWithKeys(fn ($d) => [$d => $all->where('kind', TargetReward::STREAK)->where('streak_days', $d)->values()]),
            'teams'    => collect(Teams::config())->mapWithKeys(fn ($t) => [$t['order_team'] => $t['name']])->all(),
            'today'    => $claims->filter(fn ($c) => $c->claim_date->isToday())->values(),
            'earlier'  => $claims->reject(fn ($c) => $c->claim_date->isToday())->values(),
            'taken'    => TargetRewardClaim::whereDate('claim_date', today())->selectRaw('target_reward_id, count(*) c')->groupBy('target_reward_id')->pluck('c', 'target_reward_id'),
        ]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:80'],
            'note'        => ['nullable', 'string', 'max:160'],
            'daily_stock' => ['nullable', 'integer', 'min:1', 'max:999'],
            'team'        => ['nullable', 'string', 'in:' . implode(',', collect(Teams::config())->pluck('order_team')->all())],
            'kind'        => ['nullable', 'in:' . TargetReward::DAILY . ',' . TargetReward::STREAK],
            'streak_days' => ['nullable', 'required_if:kind,' . TargetReward::STREAK, 'integer', 'min:2', 'max:60'],
        ], ['streak_days.required_if' => 'Set how many days in a row.']);
        // A blank optional field clears it (edit form sends every field).
        $data += ['note' => null, 'daily_stock' => null, 'team' => null];
        $data['team'] = $data['team'] ?: null;
        // Kind is fixed once created (edit leaves it), streak days only on streak rewards.
        unset($data['kind'], $data['streak_days']);
        if ($request->input('kind') === TargetReward::STREAK) {
            $data['kind'] = TargetReward::STREAK;
            $data['streak_days'] = (int) $request->input('streak_days');
        }

        return $data;
    }

    public function store(Request $request)
    {
        $reward = TargetReward::create($this->validated($request) + ['sort_order' => (int) TargetReward::max('sort_order') + 1]);
        ActivityLogger::log('target_reward.created', $reward, "Added target reward \"{$reward->name}\".");

        return back()->with('success', "Added “{$reward->name}”.");
    }

    public function update(Request $request, TargetReward $targetReward)
    {
        if ($request->has('active') && !$request->has('name')) {
            $targetReward->update(['active' => $request->boolean('active')]);

            return response()->json(['active' => $targetReward->active]);
        }
        $request->merge(['kind' => $targetReward->kind]);
        $targetReward->update($this->validated($request));
        ActivityLogger::log('target_reward.updated', $targetReward, "Edited target reward \"{$targetReward->name}\".");

        return back()->with('success', "Saved “{$targetReward->name}”.");
    }

    public function destroy(TargetReward $targetReward)
    {
        $targetReward->delete();
        ActivityLogger::log('target_reward.removed', $targetReward, "Removed target reward \"{$targetReward->name}\".");

        return back()->with('success', "Removed “{$targetReward->name}”.");
    }

    /** Set up an N-day streak on the page; its rewards are added under it. */
    public function addStreak(Request $request)
    {
        $days = (int) $request->validate(['days' => ['required', 'integer', 'min:2', 'max:60']], ['days.min' => 'A streak is at least 2 days.'])['days'];
        if (in_array($days, TargetRewards::streakDays(), true)) {
            return back()->with('success', "{$days}-day streak is already set up.");
        }
        TargetRewards::saveStreakDays([...TargetRewards::streakDays(), $days]);
        ActivityLogger::log('target_reward.streak_added', null, "Added a {$days}-day streak reward.");

        return back()->with('success', "Added a {$days}-day streak. Now add its rewards.");
    }

    /** Change a streak's days; its rewards move with it (merging into an existing streak). */
    public function updateStreak(Request $request, int $days)
    {
        $to = (int) $request->validate(['days' => ['required', 'integer', 'min:2', 'max:60']], ['days.min' => 'A streak is at least 2 days.'])['days'];
        if ($to !== $days) {
            TargetReward::where('kind', TargetReward::STREAK)->where('streak_days', $days)->update(['streak_days' => $to]);
            TargetRewards::saveStreakDays([...array_diff(TargetRewards::streakDays(), [$days]), $to]);
            ActivityLogger::log('target_reward.streak_changed', null, "Changed the {$days}-day streak to {$to} days.");
        }

        return back()->with('success', "Saved: {$to} days in a row.");
    }

    /** Remove a streak and its rewards (past picks stay in the history). */
    public function removeStreak(int $days)
    {
        TargetReward::where('kind', TargetReward::STREAK)->where('streak_days', $days)->get()->each->delete();
        TargetRewards::saveStreakDays(array_diff(TargetRewards::streakDays(), [$days]));
        ActivityLogger::log('target_reward.streak_removed', null, "Removed the {$days}-day streak and its rewards.");

        return back()->with('success', "Removed the {$days}-day streak.");
    }

    /** Master switches: daily (default) or streak (type=streak, 2026-12-07). */
    public function toggle(Request $request)
    {
        $streak = $request->input('type') === TargetReward::STREAK;
        Setting::set($streak ? TargetRewards::STREAK_ENABLED_KEY : TargetRewards::ENABLED_KEY, $request->boolean('enabled') ? '1' : '0');

        return response()->json(['enabled' => $streak ? TargetRewards::streakEnabled() : TargetRewards::enabled()]);
    }

    public function markGiven(Request $request, TargetRewardClaim $claim)
    {
        $given = $request->boolean('given', true);
        $claim->update(['given_at' => $given ? now() : null, 'given_by' => $given ? Auth::id() : null]);

        return back()->with('success', $given ? 'Marked as given.' : 'Marked as not given.');
    }

    /** TSA picks (or changes) today's reward — only once she has hit the
     *  target. kind=streak (2026-12-07): her streak reward, only on the day
     *  her streak reaches that reward's number of days. */
    public function claim(Request $request)
    {
        $tsa = Auth::user()->tsa;
        abort_unless($tsa, 403);
        $data = $request->validate(['reward_id' => ['required', 'integer'], 'kind' => ['nullable', 'in:' . TargetReward::DAILY . ',' . TargetReward::STREAK]]);
        $kind = $data['kind'] ?? TargetReward::DAILY;
        $isStreak = $kind === TargetReward::STREAK;

        if (!($isStreak ? TargetRewards::streakEnabled() : TargetRewards::enabled())) {
            return response()->json(['message' => $isStreak ? 'Streak rewards are switched off.' : 'Rewards are switched off.'], 422);
        }
        if (!(TsaDailyTarget::for($tsa)['hit'] ?? false)) {
            return response()->json(['message' => 'Hit today’s target first.'], 422);
        }
        $reward = TargetRewards::choicesFor($tsa, $kind)->firstWhere('id', $data['reward_id']);
        if (!$reward) {
            return response()->json(['message' => 'That reward isn’t available.'], 422);
        }
        if ($isStreak && TargetRewards::streakToday($tsa, true) !== $reward->streak_days) {
            return response()->json(['message' => "That’s for a {$reward->streak_days}-day streak."], 422);
        }

        return DB::transaction(function () use ($tsa, $reward, $kind) {
            $existing = TargetRewardClaim::where('tsa_shift_id', $tsa->id)->whereDate('claim_date', today())->where('kind', $kind)->lockForUpdate()->first();
            if ($existing?->given_at) {
                return response()->json(['message' => 'Your reward was already given.'], 422);
            }
            if ($reward->daily_stock !== null && TargetRewards::takenToday($reward, today(), $tsa->id) >= $reward->daily_stock) {
                return response()->json(['message' => "Sorry, “{$reward->name}” is all taken for today."], 422);
            }
            $existing
                ? $existing->update(['target_reward_id' => $reward->id])
                : TargetRewardClaim::create(['tsa_shift_id' => $tsa->id, 'claim_date' => today(), 'target_reward_id' => $reward->id, 'kind' => $kind]);

            return response()->json(['rewards' => TargetRewards::forBubble($tsa)]);
        });
    }
}
