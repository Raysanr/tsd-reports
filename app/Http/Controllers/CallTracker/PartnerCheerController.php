<?php

namespace App\Http\Controllers\CallTracker;

use App\Http\Controllers\Controller;
use App\Models\PartnerCheer;
use App\Models\TsaShift;
use App\Support\DataSet;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Partner cheers (2026-12-07: "add cheer tsa button [to the Partners target
 * card] and it will pop up the cheer in partners"). Same as TsaCheerController,
 * but the TSA lives in a partner app: the cheer is stored here and the
 * partner app pulls it (api()) into its own tsa_cheers, where its bubble
 * plays it exactly like a cheer from its own admins.
 */
class PartnerCheerController extends Controller
{
    public function send(Request $request)
    {
        $data = $request->validate([
            'tsa_id'  => ['required', 'integer'],          // partners-DB tsa_shifts.id (card row id)
            'message' => ['required', 'string', 'max:80'],
        ]);

        [$tsa, $import] = DataSet::onPartners(fn () => [
            TsaShift::where('active', true)->find($data['tsa_id']),
            DB::table('partner_imports')->where(['resource' => 'tsa', 'local_id' => $data['tsa_id']])->first(['partner', 'source_id']),
        ]);
        if (!$tsa || !$import || !config("partners.partners.{$import->partner}")) {
            return response()->json(['message' => 'That TSA isn’t active.'], 422);
        }

        $user = Auth::user();
        $last = PartnerCheer::where('partners_tsa_id', $tsa->id)->where('sender_id', $user->id)
            ->where('created_at', '>', now()->subMinutes(TsaCheerController::COOLDOWN_MINUTES))->latest()->first();
        if ($last) {
            $wait = max(1, TsaCheerController::COOLDOWN_MINUTES - (int) $last->created_at->diffInMinutes(now()));

            return response()->json(['message' => "You cheered her already. Next cheer in {$wait} min."], 429);
        }

        $name = $tsa->display_name ?: Str::after($tsa->tsa_key, ':');
        PartnerCheer::create([
            'partner'         => $import->partner,
            'source_tsa_id'   => $import->source_id,
            'partners_tsa_id' => $tsa->id,
            'tsa_name'        => Str::limit($name, 120, ''),
            'sender_id'       => $user->id,
            'sender_name'     => Str::limit(trim(Str::before($user->name, ' ')) ?: $user->name, 60, ''),
            'message'         => trim($data['message']),
        ]);

        return response()->json(['ok' => true, 'name' => $name]);
    }

    /** Partners card: partners-DB tsa id => minutes until this admin can cheer her again. */
    public static function cooldownsFor(int $userId): array
    {
        return PartnerCheer::where('sender_id', $userId)->where('created_at', '>', now()->subMinutes(TsaCheerController::COOLDOWN_MINUTES))
            ->get(['partners_tsa_id', 'created_at'])
            ->mapWithKeys(fn ($c) => [$c->partners_tsa_id => max(1, TsaCheerController::COOLDOWN_MINUTES - (int) $c->created_at->diffInMinutes(now()))])
            ->all();
    }

    /**
     * GET /api/partner/v1/cheers?partner=<slug> — today's undelivered cheers
     * for that partner's TSAs, oldest first. The partner app stores them,
     * then confirms with ack(). Unacked ones come again on the next pull
     * (the partner side skips ids it already has).
     */
    public function pending(Request $request)
    {
        $data = $request->validate(['partner' => ['required', 'string', 'in:' . implode(',', array_keys(config('partners.partners', [])))]]);

        $cheers = PartnerCheer::where('partner', $data['partner'])->whereNull('delivered_at')
            ->whereBetween('created_at', [today(), today()->endOfDay()])->orderBy('id')->limit(50)->get()
            ->map(fn (PartnerCheer $c) => [
                'id'         => $c->id,
                'tsa_id'     => $c->source_tsa_id,
                'from'       => $c->sender_name,
                'message'    => $c->message,
                'created_at' => $c->created_at->toIso8601String(),
            ]);

        return response()->json(['cheers' => $cheers]);
    }

    /** POST /api/partner/v1/cheers/ack {partner, ids[]} — stored on the partner side. */
    public function ack(Request $request)
    {
        $data = $request->validate([
            'partner' => ['required', 'string', 'in:' . implode(',', array_keys(config('partners.partners', [])))],
            'ids'     => ['required', 'array', 'max:50'],
            'ids.*'   => ['integer'],
        ]);
        PartnerCheer::where('partner', $data['partner'])->whereIn('id', $data['ids'])->whereNull('delivered_at')
            ->update(['delivered_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
