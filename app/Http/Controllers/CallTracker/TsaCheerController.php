<?php

namespace App\Http\Controllers\CallTracker;

use App\Http\Controllers\Controller;
use App\Models\TsaCheer;
use App\Models\TsaShift;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Admin cheers (explicit request, 2026-12-03: "cheer specific tsa ... when
 * they go back they will see it ... make it bigger and has animation").
 * An admin cheers one TSA from the bubble's team card; the cheer is stored
 * and plays on her screen the next time she is in the system that day,
 * then is marked seen. Cheers expire at the end of the day.
 */
class TsaCheerController extends Controller
{
    /** One cheer per admin per TSA per this many minutes, so they stay special. */
    public const COOLDOWN_MINUTES = 30;

    public function send(Request $request)
    {
        $data = $request->validate([
            'tsa_id'  => ['required', 'integer'],
            'message' => ['required', 'string', 'max:80'],
        ]);
        $tsa = TsaShift::where('active', true)->find($data['tsa_id']);
        if (!$tsa) {
            return response()->json(['message' => 'That TSA isn’t active.'], 422);
        }
        $user = Auth::user();
        $last = TsaCheer::where('tsa_shift_id', $tsa->id)->where('sender_id', $user->id)
            ->where('created_at', '>', now()->subMinutes(self::COOLDOWN_MINUTES))->latest()->first();
        if ($last) {
            $wait = max(1, self::COOLDOWN_MINUTES - (int) $last->created_at->diffInMinutes(now()));

            return response()->json(['message' => "You cheered her already. Next cheer in {$wait} min."], 429);
        }

        TsaCheer::create([
            'tsa_shift_id' => $tsa->id,
            'sender_id'    => $user->id,
            'sender_name'  => Str::limit(trim(Str::before($user->name, ' ')) ?: $user->name, 60, ''),
            'message'      => trim($data['message']),
        ]);

        return response()->json(['ok' => true, 'name' => $tsa->display_name ?: $tsa->tsa_key]);
    }

    /** The TSA's bubble marks cheers seen once they have played. */
    public function seen(Request $request)
    {
        $tsa = Auth::user()->tsa;
        abort_unless($tsa, 403);
        $ids = $request->validate(['ids' => ['required', 'array', 'max:50'], 'ids.*' => ['integer']])['ids'];
        TsaCheer::where('tsa_shift_id', $tsa->id)->whereIn('id', $ids)->whereNull('seen_at')->update(['seen_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /** Today's unseen cheers for her bubble, oldest first. */
    public static function unseenFor(TsaShift $tsa): array
    {
        return TsaCheer::where('tsa_shift_id', $tsa->id)->whereNull('seen_at')
            ->whereBetween('created_at', [today(), today()->endOfDay()])->orderBy('id')->limit(20)->get()
            ->map(fn (TsaCheer $c) => ['id' => $c->id, 'from' => $c->sender_name, 'message' => $c->message, 'at' => $c->created_at->format('g:i A')])
            ->all();
    }

    /** When each TSA can next be cheered by this admin (team card), id => minutes left. */
    public static function cooldownsFor(int $userId): array
    {
        return TsaCheer::where('sender_id', $userId)->where('created_at', '>', now()->subMinutes(self::COOLDOWN_MINUTES))
            ->get(['tsa_shift_id', 'created_at'])
            ->mapWithKeys(fn ($c) => [$c->tsa_shift_id => max(1, self::COOLDOWN_MINUTES - (int) $c->created_at->diffInMinutes(now()))])
            ->all();
    }
}
