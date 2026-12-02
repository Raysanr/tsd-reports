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

        return view('calls.target-rewards', [
            'enabled'  => TargetRewards::enabled(),
            'rewards'  => TargetReward::orderBy('sort_order')->orderBy('id')->get(),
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
        ]);
        // A blank optional field clears it (edit form sends every field).
        $data += ['note' => null, 'daily_stock' => null, 'team' => null];
        $data['team'] = $data['team'] ?: null;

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

    public function toggle(Request $request)
    {
        Setting::set(TargetRewards::ENABLED_KEY, $request->boolean('enabled') ? '1' : '0');

        return response()->json(['enabled' => TargetRewards::enabled()]);
    }

    public function markGiven(Request $request, TargetRewardClaim $claim)
    {
        $given = $request->boolean('given', true);
        $claim->update(['given_at' => $given ? now() : null, 'given_by' => $given ? Auth::id() : null]);

        return back()->with('success', $given ? 'Marked as given.' : 'Marked as not given.');
    }

    /** TSA picks (or changes) today's reward — only once she has hit the target. */
    public function claim(Request $request)
    {
        $tsa = Auth::user()->tsa;
        abort_unless($tsa, 403);
        $data = $request->validate(['reward_id' => ['required', 'integer']]);

        if (!TargetRewards::enabled()) {
            return response()->json(['message' => 'Rewards are switched off.'], 422);
        }
        if (!(TsaDailyTarget::for($tsa)['hit'] ?? false)) {
            return response()->json(['message' => 'Hit today’s target first.'], 422);
        }
        $reward = TargetRewards::choicesFor($tsa)->firstWhere('id', $data['reward_id']);
        if (!$reward) {
            return response()->json(['message' => 'That reward isn’t available.'], 422);
        }

        return DB::transaction(function () use ($tsa, $reward) {
            $existing = TargetRewardClaim::where('tsa_shift_id', $tsa->id)->whereDate('claim_date', today())->lockForUpdate()->first();
            if ($existing?->given_at) {
                return response()->json(['message' => 'Your reward was already given.'], 422);
            }
            if ($reward->daily_stock !== null && TargetRewards::takenToday($reward, today(), $tsa->id) >= $reward->daily_stock) {
                return response()->json(['message' => "Sorry, “{$reward->name}” is all taken for today."], 422);
            }
            $existing
                ? $existing->update(['target_reward_id' => $reward->id])
                : TargetRewardClaim::create(['tsa_shift_id' => $tsa->id, 'claim_date' => today(), 'target_reward_id' => $reward->id]);

            return response()->json(['rewards' => TargetRewards::forBubble($tsa)]);
        });
    }
}
