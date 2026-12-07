<?php

namespace App\Support;

use App\Models\Product;
use App\Models\RoundRobinState;
use App\Models\TsaShift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ported from call-tracker (merged into one app 2026-08-12): Tsa -> TsaShift.
 * No tsd-reports equivalent existed — this is a genuinely new capability.
 *
 * Picks the next TSA in a product's rotation and advances the pointer.
 * Rotation order is product_tsa.position (see the seed in
 * create_product_tsa_table); state is remembered per product in
 * round_robin_states so the "next" pick survives across requests/syncs.
 *
 * NOTE: TsaShift::STATUS_LOGIN doesn't exist on TsaShift until Phase 4's
 * schema-extending migration lands — next() errors at runtime until then.
 */
class RoundRobinAssigner
{
    /** The statuses that make a TSA eligible to receive a new round-robin
     *  lead — shared with DashboardController's "at risk" warning so the
     *  two can never disagree about who's actually available (a product
     *  flagged "no TSA logged in" here while next() below would still
     *  happily assign to a Calling/Wrap Up TSA would be a confusing, wrong
     *  warning). See next()'s own doc comment for why Calling/Wrap Up count
     *  as available alongside Login. Call Backs joins them (explicit
     *  request, 2026-09-22: "the leads is still continuous" — a TSA
     *  working the Callbacks/Unanswered Calls queue must keep receiving
     *  new round-robin leads too, same as Calling/Wrap Up already do; see
     *  TsaShift::STATUSES' own doc comment on that status). Ready to Call
     *  joins them (explicit request, 2026-09-24) — the status a TSA
     *  returns to after Login, functionally identical to Login for
     *  eligibility purposes (see TsaShift::STATUSES' own doc comment). */
    public const ELIGIBLE_STATUSES = [TsaShift::STATUS_LOGIN, TsaShift::STATUS_READY_TO_CALL, TsaShift::STATUS_CALLING, TsaShift::STATUS_WRAP_UP, TsaShift::STATUS_CALL_BACKS];

    /** How long a product's eligible roster must stay continuously
     *  non-empty before catchUpUnassignedLeads() will hand out that
     *  product's backlog — see trackRosterAvailability()'s own doc
     *  comment. Explicit request, 2026-09-17: "3 minutes." */
    public const GAP_BUFFER_MINUTES = 3;

    /** Returns the TsaShift to assign next, or null if this product has no
     *  active, currently-available TSAs configured (a real, surfaceable gap
     *  — see SyncPancakeLeads, which leaves the lead 'unassigned' rather
     *  than guessing). `active` alone isn't enough here anymore: a TSA on
     *  Break/DNA Huddle/Coaching/Logout (TsaShift::status, set via the
     *  topbar dropdown) is still `active` in the long-term admin sense but
     *  isn't actually available for a live call right now.
     *
     *  Calling and Wrap Up both count as available too (explicit request,
     *  2026-08-20) — a round-robin assignment just queues the lead for
     *  whenever the TSA gets to it, it doesn't require them to be idle this
     *  exact second, so being on another call already (or in after-call
     *  wrap-up right after one) shouldn't leave leads piling up unassigned.
     *  Worth knowing since Wrap Up's own auto-expiry back to Login was
     *  removed (2026-09-01, explicit request): a TSA who stays in Wrap Up
     *  indefinitely (rather than manually moving to Login/Break/etc.) keeps
     *  counting as eligible here for exactly as long as they do — this was
     *  already true while Wrap Up was capped at ~60s, just no longer bounded
     *  by that timer. */
    /** $hotLead: the lead came in this shift (AutoCall::isHot()) — an
     *  auto-call TSA holding only an earlier shift's leftovers can still
     *  take it (2026-12-07); an older lead needs one with nothing waiting. */
    public static function next(Product $product, bool $hotLead = true): ?TsaShift
    {
        $roster = self::eligibleRoster($product);
        if ($roster->isEmpty()) return null;

        // Auto-call (2026-10-26, one global switch): a Ready TSA with nothing waiting
        // gets the lead first — the one Ready the longest. Busy auto-call
        // TSAs get nothing pushed; they pull the next lead themselves once
        // Ready (AutoCall::next()). Everyone else keeps the rotation below.
        $autoReady = $roster->filter(fn (TsaShift $tsa) => AutoCall::canTakeNewLead($tsa, $hotLead))
            ->sortBy(fn (TsaShift $tsa) => $tsa->status_changed_at?->timestamp ?? 0)->values();
        if ($autoReady->isNotEmpty()) {
            return $autoReady->first();
        }
        $roster = $roster->reject(fn (TsaShift $tsa) => AutoCall::isOn($tsa))->values();
        if ($roster->isEmpty()) return null; // only busy auto-call TSAs — the lead waits in line

        // Fairness-by-count, not just fairness-by-turn (explicit request,
        // 2026-09-18: "angel, mariel, lika, kathleen is same online but why
        // is it not equal of the leads and why kathleen is leading for
        // counts of leads?" — confirmed live all four had near-identical
        // online TIME today (~107-113 min), yet plain rotation had handed
        // Kathleen 25 vs Lika's 9: round-robin is fair per-TURN, not per
        // unit of time, so whoever's position happens to line up with
        // however leads actually trickle in over a shift can accumulate
        // more picks than someone equally online just by timing luck —
        // with only a few dozen leads split across a roster in any given
        // stretch, that luck doesn't average out fast). Narrows to
        // whoever currently has the FEWEST leads assigned today among the
        // eligible roster, then applies the existing rotation pointer
        // ONLY within that tied subset — self-correcting toward equal
        // counts on every single pick, while still using rotation order
        // (not e.g. earliest-login) to break a tie, so two TSAs tied at
        // the current minimum don't always resolve to the same one.
        $minCount     = $roster->min(fn (TsaShift $tsa) => $tsa->leadsAssignedToday());
        $tiedForFewest = $roster->filter(fn (TsaShift $tsa) => $tsa->leadsAssignedToday() === $minCount)->values();

        $state = self::state($product);

        $currentIndex = $state->last_tsa_id
            ? $tiedForFewest->search(fn ($tsa) => $tsa->id === $state->last_tsa_id)
            : false;

        // Either this is the product's first-ever assignment (no state
        // yet), or the last-picked TSA isn't among today's current
        // fewest-leads group (they're no longer tied for last, or fell out
        // of the roster entirely) — either way, wrap to the start of the
        // tied subset rather than erroring.
        $nextIndex = $currentIndex === false ? 0 : ($currentIndex + 1) % $tiedForFewest->count();
        $next      = $tiedForFewest[$nextIndex];

        $state->update(['last_tsa_id' => $next->id]);

        return $next;
    }

    /** Active TSAs on an eligible status, minus anyone who's hit their
     *  daily_lead_cap (Leads Setup page) — logged in and otherwise
     *  eligible, but shouldn't receive any more today, same "leave it
     *  unassigned rather than guess" fallback as an empty roster if
     *  everyone left is capped.
     *
     *  A same-day fix (b44cfc9, REVERTED here) briefly bypassed this cap
     *  entirely when a capped TSA was the ONLY one online, reasoning the
     *  cap shouldn't strand leads with nobody else to give them to. That
     *  bypass had a severe, unforeseen interaction with
     *  catchUpUnassignedLeads() (SyncPancakeLeads): that method sweeps the
     *  ENTIRE backlog of unassigned leads - no batch limit - in one run,
     *  calling next() once per lead. With the cap bypassed, nothing ever
     *  stopped that loop from giving a sole online TSA lead after lead
     *  after lead - real production incident, 2026-09-14: Gemma alone
     *  online absorbed 1336 leads in one sweep (cap 75), Katherine 359,
     *  Lika 268, Mariel 148, out of 10,257 leads backlogged since August.
     *  Explicit follow-up confirmed: "remove the bypass - cap is a hard
     *  limit again" - a capped TSA now simply gets no more leads today no
     *  matter what, same as before b44cfc9; a lead with nobody eligible
     *  (everyone capped or offline) stays unassigned until another TSA
     *  logs in or the cap naturally resets at midnight (leadsAssignedToday()
     *  is a rolling whereDate('assigned_at', today()) count, already 0
     *  again on a new day with no separate reset job needed). */
    public static function eligibleRoster(Product $product)
    {
        return SmartDistribution::rosterQuery($product)->where('active', true)
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->get()
            ->reject(fn (TsaShift $tsa) => $tsa->hasReachedDailyCap())
            ->values();
    }

    /**
     * Shift-handover fairness (explicit request, 2026-09-17: "it should not
     * be bulk all redistribute to the one tsa that got first login") —
     * stamps round_robin_states.roster_available_since the moment a
     * product's eligible roster goes from empty to non-empty, and clears it
     * again once the roster goes back to empty. Called on every sync tick
     * (SyncPancakeLeads::doSync(), ahead of both the per-order assignment
     * loop and catchUpUnassignedLeads()) so the timestamp reflects real
     * login timing, not just whenever a lead happened to need assigning.
     *
     * catchUpUnassignedLeads() reads this back to hold off handing out a
     * gap's backlog until GAP_BUFFER_MINUTES have passed since the first
     * TSA showed up — giving the rest of a closing/opening team a few
     * minutes to log in too, so the backlog splits across whoever's online
     * by then instead of 100% landing on whoever logged in first. A brand
     * new lead assigned via next() (not the catch-up path) is NOT held back
     * by this — only already-stuck backlog waits; a lead arriving fresh
     * while at least one TSA is already past the buffer assigns immediately
     * same as today.
     *
     * Anchored to shift_start, not an early login (explicit request,
     * 2026-09-22: "even tsa login... before 6am like 5:40... i want even
     * when she is login the leads still distribute around 6:03... the
     * current behavior is right but i want to make it like when tsa login
     * before 6 it should always start 6am the backlog") — a TSA logging in
     * early for a 6:00 shift must NOT start the 3-minute countdown at
     * 5:40; that would hand the whole backlog to her alone at 5:43, before
     * the rest of the 6:00 team has had any real chance to log in, which
     * is exactly the "bulk all redistribute to the one tsa that got first
     * login" problem this buffer exists to prevent in the first place —
     * just triggered by an early login instead of the timing race
     * GAP_BUFFER_MINUTES was originally built for. Only pulls the anchor
     * FORWARD to a future shift_start, never backward — a normal on-time
     * or late login (shift_start already in the past, or none set) keeps
     * anchoring to now(), unchanged ("the current behavior is right"
     * outside this specific early-login case).
     *
     * Per-TSA, not a single global cutoff: a product's roster genuinely
     * mixes both shift teams (confirmed live — e.g. SINUXYL's roster spans
     * Gemma/Marisol/Hannah's 06:00 shift AND Kathleen/Mariel/Joana's 15:00
     * one), so "the shift start" has no one fixed value per product — only
     * per TSA. Takes the EARLIEST upcoming shift_start among the
     * currently-eligible roster (not just whoever triggered this specific
     * tick) — if Gemma (06:00) and Hannah (06:15, hypothetically) both
     * happen to already be logged in when this first evaluates, the
     * buffer should still anchor to 06:00, the earliest of the two, not
     * whichever one's status change happened to flip the roster
     * empty→non-empty on this particular tick.
     */
    public static function trackRosterAvailability(Product $product): void
    {
        $state      = self::state($product);
        $roster     = self::eligibleRoster($product);
        $hasRoster  = $roster->isNotEmpty();

        // Someone on the roster whose shift has already started (or has no
        // shift time) means the shift is on now — no reason to wait for a
        // later shift's start.
        $someoneOnShift = $roster->contains(fn (TsaShift $tsa) => ! $tsa->shift_start || ! Carbon::parse($tsa->shift_start)->isFuture());
        if ($hasRoster && !$state->roster_available_since) {
            $anchor = $someoneOnShift ? now() : (self::earliestUpcomingShiftStart($roster) ?? now());
            $state->update(['roster_available_since' => $anchor]);
        } elseif ($hasRoster && $state->roster_available_since->isFuture() && $someoneOnShift) {
            // Bug fix, 2026-10-25 (Rooster Medallion 2.0 backlog held until
            // 10:03): an early login for a LATER shift (Jhun, 10:00 shift,
            // logged in 6:01) set the anchor to 10:00, and it was never
            // pulled back when the 6:00 team came online right after — so
            // the backlog waited 4 hours. Once anyone whose shift has
            // already started is on the roster, the countdown starts now.
            $state->update(['roster_available_since' => now()]);
        } elseif (!$hasRoster && $state->roster_available_since) {
            $state->update(['roster_available_since' => null]);
        }
    }

    /** The earliest currently-eligible TSA's shift_start that's still in
     *  the FUTURE relative to now — i.e. someone logging in ahead of their
     *  own scheduled shift. Returns null when every eligible TSA's
     *  shift_start is already in the past (or unset) — a normal on-time
     *  roster, where trackRosterAvailability() should keep anchoring to
     *  now() same as before this method existed. A bare "HH:MM" parses to
     *  TODAY at that time (Carbon::parse(), same convention already
     *  established for a bare-time callback_at — see LeadController::
     *  updateDisposition()'s own comment on that). */
    private static function earliestUpcomingShiftStart(Collection $roster): ?Carbon
    {
        return $roster
            ->filter(fn (TsaShift $tsa) => $tsa->shift_start)
            ->map(fn (TsaShift $tsa) => Carbon::parse($tsa->shift_start))
            ->filter(fn (Carbon $start) => $start->isFuture())
            ->sort()
            ->first();
    }

    /** True once a product's roster has been continuously non-empty for at
     *  least GAP_BUFFER_MINUTES — i.e. it's safe to hand out THIS product's
     *  stuck backlog now, per trackRosterAvailability()'s own doc comment.
     *  A product whose round_robin_states row doesn't exist yet, or whose
     *  roster_available_since is null (currently empty, or never tracked —
     *  e.g. before this migration ran), is NOT past the buffer: no known
     *  "first login" moment to measure from, so catchUpUnassignedLeads()
     *  simply tries again next run once tracking has a timestamp to check. */
    public static function isPastHandoverBuffer(Product $product): bool
    {
        $since = self::state($product)->roster_available_since;
        return $since !== null && $since->lte(now()->subMinutes(self::GAP_BUFFER_MINUTES));
    }

    private static function state(Product $product): RoundRobinState
    {
        return RoundRobinState::firstOrCreate(['product_id' => $product->id]);
    }
}
