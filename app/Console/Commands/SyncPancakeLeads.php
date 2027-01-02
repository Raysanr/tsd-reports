<?php

namespace App\Console\Commands;

use App\Http\Controllers\CallTracker\LeadController;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSyncRun;
use App\Models\Order;
use App\Models\PendingAssigneeOrder;
use App\Models\Product;
use App\Models\Setting;
use App\Models\TsaShift;
use App\Support\LeadAutoText;
use App\Support\LeadCallResults;
use App\Support\PancakeOrderTagApi;
use App\Models\LeadSyncSkip;
use App\Support\RoundRobinAssigner;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ported from call-tracker (merged into one app 2026-08-12). Pulls recent
 * Pancake orders that have no TSA claim on them yet and assigns each one to
 * the next TSA in its product's round-robin queue — a purely local
 * assignment, no tag written back to Pancake for it. Only a TSA's own
 * logged Outcome writes real tags to Pancake (see
 * CallTracker\LeadController::tagOutcomeInPancake()).
 *
 * An order already carrying ANY known TSA's tag is someone else's claim
 * (worked directly in Pancake, bypassing this tool) and is left alone —
 * this only ever touches genuinely unclaimed leads.
 */
class SyncPancakeLeads extends Command
{
    protected $signature = 'pancake:sync-leads {--hours=24 : How many past hours of orders to check}';
    protected $description = 'Pull unclaimed Pancake orders and round-robin assign each to a TSA';

    public function handle(): int
    {
        // Self-contained overlap lock (explicit request, 2026-09-12: "make
        // it like realtime... i want dont have to wait minutes") — this
        // command used to rely ENTIRELY on Schedule::withoutOverlapping(10)
        // in routes/console.php, a lock that only applies when invoked
        // through schedule:run. To get assignment faster than Laravel's own
        // scheduler (which cannot express anything below one-minute
        // resolution — there is no ->everySeconds()), CronController::run()
        // now also fires this command directly on every /cron/run hit,
        // independent of schedule:run's once-a-minute cadence, so the
        // external pinger's own interval becomes the real ceiling instead.
        // That bypasses the scheduler-level lock entirely, so without a
        // lock of its own here, a pinger interval shorter than one full
        // run's real duration (multi-page Pancake pagination, up to 100
        // pages) could launch two genuinely overlapping runs. Same
        // Setting-flag-plus-staleness-fallback pattern SyncCallRecordings
        // already uses for the identical problem (see that class's own
        // runningFlagIsStale()) — staleness matters here too: a container
        // killed mid-run never reaches the finally block, which would
        // otherwise leave this flag stuck at '1' forever.
        if (Setting::get('pancake_sync_leads_running') === '1' && !$this->runningFlagIsStale()) {
            $this->info('A sync is already running — skipping to avoid running two at once.');
            return self::SUCCESS;
        }
        Setting::set('pancake_sync_leads_running', '1');
        Setting::set('pancake_sync_leads_last_run', now()->toIso8601String());

        $runStart = now();
        try {
            return $this->doSync();
        } catch (\Throwable $e) {
            // Without this a crash left no run on Sync Health at all.
            $this->recordRun($runStart, 0, 0, 0, false, \App\Support\SyncHealth::crashMessage($e));
            throw $e;
        } finally {
            Setting::set('pancake_sync_leads_running', '');
        }
    }

    /** A real run has taken a few seconds to low tens of seconds in
     *  practice (single-shop Pancake pagination, not a heavy Drive
     *  download loop like SyncCallRecordings) — 5 minutes is generous
     *  headroom over that.
     *
     *  Briefly lowered to 2 minutes, same day, then reverted back to 5
     *  (2026-09-22) — the 2-minute value was sized against the fetch
     *  loop's own 10s-per-page timeout (~440-450 orders/24h = 5 pages,
     *  ~50s pathological worst case), but that 10s timeout was ITSELF
     *  reverted back to 30s the same day (see the fetch loop's own doc
     *  comment for the full story — Pancake's real response time settled
     *  right at ~10s, so the shorter timeout was failing nearly every
     *  run outright instead of ever letting a real page finish). With 30s
     *  pages back, a real run's own worst case is ~2.5 minutes (5 pages
     *  × up to 30s each) — comfortably OVER a 2-minute stale threshold,
     *  which would then misfire and treat a still-genuinely-running
     *  healthy sync as orphaned, letting a second overlapping run start
     *  on top of it. 5 minutes restores the original, correct headroom
     *  ratio for a 30s-per-page timeout.
     *
     *  (The scenario that motivated 2 minutes in the first place — a
     *  deploy's container restart orphaning this flag for the full stale
     *  window until it self-heals — is still real and will still take up
     *  to 5 minutes to recover from now; that tradeoff was accepted
     *  explicitly when reverting, in favor of correctness against a
     *  30s-per-page real run over faster deploy-restart recovery.)
     *
     *  No timestamp at all can't be a genuinely in-progress run, so treat
     *  it as stale too rather than block forever on a flag with nothing
     *  to measure staleness against. */
    private function runningFlagIsStale(): bool
    {
        $lastRun = Setting::get('pancake_sync_leads_last_run');
        return !$lastRun || Carbon::parse($lastRun)->diffInMinutes(now()) > 5;
    }

    /** Default minutes an order with no Pancake Assignee waits before it's
     *  distributed — see assigneeWaitReleaseAt(). Overridable via the
     *  lead_unassigned_wait_minutes setting. */
    private const UNASSIGNED_WAIT_MINUTES = 5;

    /** When an order with no Assignee (assigning_seller) in Pancake may be
     *  distributed, or null if it isn't held at all (has an Assignee, no
     *  inserted_at to time it by, or the wait has already passed).
     *  inserted_at is UTC with no offset marker, same parse as the Lead's
     *  own created_at below. */
    private function assigneeWaitReleaseAt(array $raw): ?Carbon
    {
        if (!empty($raw['assigning_seller']) || !empty($raw['assigning_seller_id']) || empty($raw['inserted_at'])) {
            return null;
        }

        $wait      = (int) Setting::get('lead_unassigned_wait_minutes', self::UNASSIGNED_WAIT_MINUTES);
        $releaseAt = Carbon::parse($raw['inserted_at'], 'UTC')->addMinutes($wait);
        return $wait > 0 && $releaseAt->isFuture() ? $releaseAt : null;
    }

    /** Max Pancake history reads per run for LeadCallResults. */
    private const RESULT_REFRESHES_PER_RUN = 25;

    private function doSync(): int
    {
        $runStart = now();
        $resultRefreshes = 0;
        $apiKey   = Setting::get('pancake_api_key', env('PANCAKE_API_KEY', ''));
        $shopId   = Setting::get('shop_id', '');

        if (empty($apiKey) || empty($shopId)) {
            $this->error('API key or shop ID not configured. Go to Settings first.');
            $this->recordRun($runStart, 0, 0, 0, false, 'API key or shop ID not configured.');
            return self::FAILURE;
        }

        // Every name a TSA's tag can carry in Pancake: tsa_key plus each
        // tag_keywords alias (2026-12-06: Carol tags orders "Caroline", Kath
        // tags "KATH" — neither is a tsa_key, so a claim made under an alias
        // was never recognized).
        $tsaTagMap = self::tsaTagMap();
        $tsaKeys   = array_keys($tsaTagMap);
        $products = Product::all();

        // Stamps/clears round_robin_states.roster_available_since for every
        // product on this tick, BEFORE any assignment below — see
        // RoundRobinAssigner::trackRosterAvailability()'s own doc comment.
        // Runs every minute (this command's own schedule), so a login is
        // reflected within a minute of it actually happening.
        foreach ($products as $product) {
            RoundRobinAssigner::trackRosterAvailability($product);
        }

        $hours = max(1, (int) $this->option('hours'));
        $from  = Carbon::now('Asia/Manila')->subHours($hours);
        $to    = Carbon::now('Asia/Manila');

        $url          = "https://pos.pages.fm/api/v1/shops/{$shopId}/orders";
        $page         = 1;
        $totalFetched = 0;
        $synced       = 0;
        $skipped      = 0;
        $waiting      = 0;
        $waitingIds   = [];
        $errorMessage = null;

        while ($page <= 100) {
            // 30s (reverted 2026-09-22, same day as the 10s attempt below
            // that replaced it) — root-caused live: dropping this to 10s
            // to stop a slow page eating the 1-minute scheduler gap
            // (see that incident's own history below) backfired once
            // Pancake's real response time for this endpoint settled
            // right around 10s itself — confirmed live via a direct timed
            // fetch (9.96s for a normal page) AND via SyncTodayOrders (a
            // completely separate, untouched command, still on its
            // original 30s timeout) failing MOST of its own runs too over
            // the same window, its failures showing only 5-15 KB/s
            // received in a full 30 seconds — proof this is Pancake's own
            // API being broadly slow right now, not something a shorter
            // timeout on this one command could route around. 30 of 30
            // consecutive lead-sync runs failed outright at the 10s cutoff
            // before this revert. 30s gives a real page a real chance to
            // finish instead of guaranteed-failing at a threshold sitting
            // right on top of Pancake's own current baseline latency.
            //
            // Original 10s reasoning, for whenever Pancake's own latency
            // profile changes again and this tradeoff is worth revisiting:
            // Sync Health showed "stale — last synced 4 minutes ago" —
            // Pancake was responding at ~18 KB/s that day, and a 30s
            // timeout let ONE slow page eat half the 1-minute scheduler
            // gap, so a run that hit 2-3 slow pages in a row took 60-94+
            // seconds — longer than the gap before the NEXT scheduled
            // tick, which then found $running still '1' and skipped,
            // compounding into the visible "stale" state. A page that
            // times out isn't lost either way — this loop's own 24-hour
            // lookback window means the NEXT tick, one minute later,
            // re-fetches the exact same page's orders again.
            //
            // try/catch stays regardless of the timeout value (unrelated
            // fix, keep on revert) — previously Http::timeout() throwing a
            // ConnectionException on an actual cURL timeout, as opposed to
            // a non-2xx response, propagated straight past this loop's own
            // `if (!$response->successful())` check, uncaught, all the way
            // out of doSync() — the outer handle()'s bare try{}finally{}
            // still reset $running correctly on that path, but recordRun()
            // never ran, so a timed-out tick left NO LeadSyncRun row at
            // all, silently invisible to Sync Health's own "last synced"
            // readout instead of showing up as a real failed run.
            try {
                $response = Http::withHeaders(['Accept' => 'application/json'])->timeout(30)->get($url, [
                    'api_key'       => $apiKey,
                    'page_size'     => 100,
                    'page_number'   => $page,
                    'updateStatus'  => 'inserted_at',
                    'startDateTime' => $from->timestamp,
                    'endDateTime'   => $to->timestamp,
                ]);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $errorMessage = "Connection error on page {$page}: " . $e->getMessage();
                $this->error($errorMessage);
                Log::error('pancake:sync-leads connection failed', ['page' => $page, 'message' => $e->getMessage()]);
                break;
            }

            if (!$response->successful()) {
                $errorMessage = "API error on page {$page}: HTTP " . $response->status() . ' — ' . $response->body();
                $this->error($errorMessage);
                Log::error('pancake:sync-leads failed', ['status' => $response->status()]);
                break;
            }

            $orders = $response->json()['data'] ?? [];
            if (empty($orders)) break;

            $totalFetched += count($orders);

            foreach ($orders as $raw) {
                $id = (string) ($raw['id'] ?? '');
                if ($id === '') continue;

                // Already pulled in before (assigned or otherwise) — never
                // re-process into a NEW lead, this command is not a re-sync.
                // Its EXISTING row's disposition/callback_at can still catch
                // up to a real Pancake tag added since it was pulled in
                // though — see backfillCallbackFromTags()'s own comment.
                $existing = Lead::where('pancake_order_id', $id)->first();
                if ($existing) {
                    // Exact call-result record for Analytics' follow-up
                    // (LeadCallResults) — before the backfills below, which
                    // can reassign the lead. Capped per run so a burst of
                    // tag changes never stalls the sync; the rest catch up
                    // next tick.
                    if ($resultRefreshes < self::RESULT_REFRESHES_PER_RUN
                        && LeadCallResults::refreshIfChanged($existing, $raw, app(PancakeOrderTagApi::class))) {
                        $resultRefreshes++;
                    }
                    $this->moveToPancakeTagger($existing, $raw, $tsaTagMap);
                    $this->backfillCallbackFromTags($existing, $raw);
                    $this->backfillUnansweredDispositionFromTags($existing, $raw);
                    $this->pullBackIfMarkedHighRts($existing, $raw);
                    $skipped++;
                    continue;
                }

                $tagNames = collect($raw['tags'] ?? [])->pluck('name')->filter()->map(fn ($t) => strtoupper(trim($t)));

                // Someone (a TSA, an admin) already claimed this in Pancake
                // directly — not this tool's lead to hand out.
                if ($tagNames->contains(fn ($t) => in_array($t, $tsaKeys, true))) {
                    LeadSyncSkip::record($raw, 'tsa_tag', 'Tag: ' . $tagNames->first(fn ($t) => in_array($t, $tsaKeys, true)));
                    $skipped++;
                    continue;
                }

                // A warehouse/logistics duplicate of an already-real order —
                // explicit report, 2026-09-19 ("is it possible that can be
                // not distribute the leads that is duplicated from
                // logistics? like from AJ DELA CRUZ and RALPH CRUZ" — two
                // separate real orders, each already carrying Pancake's own
                // "DUPLICATED BY LOGISTICS" note, both still got created as
                // Leads and round-robin assigned to a TSA to call). This is
                // the exact same live-note check Order::isDuplicatedByLogistics()
                // already applies at Order-sync time (SyncTodayOrders) and
                // at reporting time (BackfillDuplicatedByLogistics) — this
                // command just never applied it before creating/distributing
                // a Lead, since it's a separate sync pipeline over the same
                // raw Pancake order shape. Skipped, not silently dropped —
                // still counted so a run's own "skipped" total accounts for
                // it, same as an already-claimed order above.
                if (Order::isDuplicatedByLogistics($raw)) {
                    LeadSyncSkip::record($raw, 'logistics_note');
                    $skipped++;
                    continue;
                }

                // Same logistics-duplicate exclusion as above, keyed off
                // WHO created the order instead of its note text — explicit
                // report, 2026-09-28, real orders #1373293/#1373292/
                // #1373288/#1373287, all created by AJ Dela Cruz, none of
                // which contained the literal "DUPLICATED BY LOGISTIC"
                // phrase the check above requires (see
                // Order::isCreatedByLogisticsStaff()'s own doc comment for
                // the full root cause). Checked separately, not merged into
                // isDuplicatedByLogistics() itself, since SyncTodayOrders'
                // own is_duplicated_by_logistics reporting flag is a
                // different concept (an already-counted real order some
                // TSA still worked) from "never a real lead to distribute
                // at all" — conflating them would risk changing that
                // report's own numbers for orders this new check catches.
                if (Order::isCreatedByLogisticsStaff($raw)) {
                    LeadSyncSkip::record($raw, 'logistics_creator', 'Created by ' . ($raw['creator']['name'] ?? ''));
                    $skipped++;
                    continue;
                }

                // Quick-add orders are never distributed — explicit request,
                // 2026-10-29. See Order::isQuickAdd().
                if (Order::isQuickAdd($raw)) {
                    LeadSyncSkip::record($raw, 'quick_add');
                    $skipped++;
                    continue;
                }

                // ID match first, same priority ProductPerformance::matchingOrders()
                // already gives reports (see that method's own doc comment) — exact
                // Pancake product_id comparison is authoritative and immune to the
                // wording drift substring matching is exposed to (e.g. a POS rename,
                // or a genuinely different product that happens to share a word).
                // Falls through to the existing text-matching path whenever this
                // order's own item(s) carry no product_id, or no product has any
                // pancake_product_ids configured yet — same "don't go blank pending
                // migration" fallback ProductPerformance already relies on.
                $orderProductIds = collect($raw['items'] ?? [])->pluck('product_id')->filter()->unique()->values();
                $itemName = $raw['items'][0]['variation_info']['name'] ?? $raw['items'][0]['product_name'] ?? null;
                $product  = $orderProductIds->isNotEmpty()
                    ? $products->first(fn (Product $p) => collect($p->pancake_product_ids ?? [])->intersect($orderProductIds)->isNotEmpty())
                    : null;
                $product ??= $products->first(fn (Product $p) => $p->matchesText($itemName) || $tagNames->contains(fn ($t) => $p->matchesText($t)));

                $rawPhone = $raw['bill_phone_number'] ?? ($raw['customer']['phone_numbers'][0] ?? null);
                $rawCreatedAt = isset($raw['inserted_at'])
                    ? Carbon::parse($raw['inserted_at'], 'UTC')->setTimezone('Asia/Manila')
                    : null;

                // Duplicate-order exclusion (explicit request, 2026-09-22:
                // "is it possible in the leads all of the leads that is
                // duplicate orders like double order is will not be in the
                // leads... it should be 1 order right? that is the first
                // one that is created from the pos... it should be the has
                // duplicate will not appear in any leads") — a full
                // reversal of the 2026-08-26 behavior just below
                // (findLikelyDuplicateLead()'s own doc comment): that
                // version still created a Lead for the duplicate order,
                // just auto-routed it to the SAME TSA as the original
                // instead of a fresh round-robin pick. Confirmed via real
                // production orders #1371023 (the original, created
                // 20:24, already tagged/assigned/worked by Margallo) and
                // #1371025 (created 20:25, one minute later, same
                // customer/phone/product — Pancake's own UI already flags
                // it "Duplicate") that a second order for the same
                // customer+product+day is never a second real thing to
                // call, just a re-order/accidental resubmit — Margallo
                // already has the conversation. No Lead is created at all
                // for it now (same "skip, don't create, still counted"
                // treatment as the DUPLICATED BY LOGISTICS check above),
                // and — explicit follow-up confirming scope — the
                // duplicate order itself is NOT tagged in Pancake either;
                // it's purely ignored, not silently claimed on someone's
                // behalf. Checked BEFORE building $lead at all (unlike the
                // old auto-route version, which needed a real $lead object
                // to route) since there's nothing left to construct once
                // this decides to skip. Deliberately still checked even
                // when the "original" itself has no tsa_id yet (unlike the
                // old version's `$duplicateOf->tsa_id` guard) — "1 order,
                // the first one created" means the duplicate is excluded
                // regardless of whether the original has been picked up
                // yet, not only once someone's already claimed it.
                if ($product && $rawPhone && $rawCreatedAt && ($original = $this->findLikelyDuplicateLead($rawPhone, $product->id, $rawCreatedAt))) {
                    LeadSyncSkip::record($raw, 'duplicate', "Duplicate of #{$original->pancake_order_id}" . ($original->tsa ? " ({$original->tsa->display_name})" : ' (not assigned yet)'));
                    $skipped++;
                    continue;
                }

                // No Assignee in Pancake yet — held back until it's 5
                // minutes old (explicit request, 2026-10-29:
                // "if theres no assignee it is like they wait 5 mins to
                // cater that"), then round-robins to whoever's free as
                // usual. Getting an Assignee releases it right away. Not
                // recorded as a skip: the 24h lookback re-fetches it next
                // minute, so it's only waiting, not excluded. Checked after
                // every exclusion above so only orders that will really
                // become leads are listed as waiting on Monitor TSA.
                if ($releaseAt = $this->assigneeWaitReleaseAt($raw)) {
                    PendingAssigneeOrder::updateOrCreate(['pancake_order_id' => $id], [
                        'customer_name'      => $raw['bill_full_name'] ?? $raw['customer']['name'] ?? null,
                        'product_id'         => $product?->id,
                        'pancake_created_at' => $rawCreatedAt,
                        'release_at'         => $releaseAt,
                    ]);
                    $waitingIds[] = $id;
                    $waiting++;
                    continue;
                }

                $lead = new Lead([
                    'pancake_order_id'   => $id,
                    // bill_full_name/bill_phone_number are the real top-level
                    // fields on a Pancake order; customer.phone_numbers is a
                    // plural array fallback.
                    'customer_name'      => $raw['bill_full_name'] ?? $raw['customer']['name'] ?? null,
                    // For the auto-text {address} placeholder (2026-10-23).
                    'customer_address'   => self::shippingAddressText($raw),
                    'phone_number'       => $rawPhone,
                    'conversation_link'  => $raw['customer']['conversation_link'] ?? null,
                    'pancake_page_id'         => isset($raw['page_id']) ? (string) $raw['page_id'] : null,
                    'pancake_conversation_id' => $raw['conversation_id'] ?? null,
                    'product_id'         => $product?->id,
                    // Bug fix, 2026-09-18 ("why is it like no leads
                    // distributed in the leads page?", reported ~7:41 AM
                    // Manila) — Pancake stores inserted_at as UTC with NO
                    // offset marker (same real behavior SyncTodayOrders::
                    // flushOrders() already documents as "Fix 1: Pancake
                    // stores UTC without TZ marker — parse as UTC, convert
                    // to Manila"), but this line only ever did the first
                    // half: Carbon::parse(..., 'UTC') correctly READS it as
                    // UTC, but never converted it to Manila time before
                    // saving, so the raw UTC clock-time got stored as-is.
                    // Every Manila morning before 8:00 AM, a genuinely-today
                    // order's pancake_created_at was still stamped with
                    // YESTERDAY's date (UTC is 8 hours behind Manila) —
                    // invisible to every view that filters pancake_created_at
                    // to "today" (Leads, Overdue, Callbacks, the sidebar
                    // badge, Monitor, Dashboard, Analytics). Confirmed live
                    // against production: the SAME order's Order.
                    // pancake_created_at (SyncTodayOrders' own, already-
                    // correct conversion) read 07:41:56 while this
                    // command's own Lead.pancake_created_at read 23:41:56
                    // the PREVIOUS day for the identical real timestamp.
                    'pancake_created_at' => $rawCreatedAt,
                    'synced_at'          => now(),
                ]);
                // HIGH RTS customers are never auto-assigned (2026-10-26).
                $lead->high_rts = \App\Support\HighRts::inRawOrder($raw);

                if ($product && !$lead->high_rts) {
                    $tsa = RoundRobinAssigner::next($product);
                    if ($tsa) {
                        $lead->tsa_id      = $tsa->id;
                        $lead->assigned_at = now();
                        $lead->status      = 'assigned';
                    } else {
                        // Product exists but has no active TSA roster — a real
                        // config gap, surfaced (not silently skipped) so an
                        // admin notices and fixes product_tsa.
                        $lead->status = 'unassigned';
                    }
                } else {
                    $lead->status = 'unassigned';
                }

                $lead->save();
                $synced++;
                LeadSyncSkip::where('pancake_order_id', $id)->delete();

                LeadActivity::log($lead, 'created', "Lead pulled in from Pancake order #{$id}.");
                if ($lead->high_rts) {
                    LeadActivity::log($lead, 'high_rts_held', 'Not auto-assigned — HIGH RTS customer. Left Unassigned for a supervisor to decide.');
                }

                if ($lead->tsa) {
                    LeadActivity::log($lead, 'assigned', "Round-robin assigned to {$lead->tsa->display_name}.");
                }

                // Tag the new owner's own POS name onto the real order right
                // away (explicit follow-up request, 2026-09-03: "when there's
                // new leads it is auto tagging ... because it is their
                // leads") — previously this was local-only until the TSA
                // logged a call outcome (see LeadController::
                // tagTsaOnPancakeOrder()'s own doc comment).
                if ($lead->tsa_id) {
                    LeadController::tagTsaOnPancakeOrder($lead, app(PancakeOrderTagApi::class), [], true);
                    // Auto-text from the TSA's own phone (2026-10-23).
                    LeadAutoText::sendForNewLead($lead);
                }
            }

            if (count($orders) < 100) break;
            $page++;
        }

        // Anything held last tick but not this one has become a lead, been
        // excluded, or dropped out of Pancake — no longer waiting. Only
        // after a complete fetch: a failed page would wrongly clear orders
        // it never got to.
        if ($errorMessage === null) {
            PendingAssigneeOrder::whereNotIn('pancake_order_id', $waitingIds)->delete();
        }

        $this->recordRun($runStart, $totalFetched, $synced, $skipped, $errorMessage === null, $errorMessage);

        if ($errorMessage !== null) {
            return self::FAILURE;
        }

        $this->info("Synced {$synced} new lead(s), skipped {$skipped} (already claimed or already pulled in), {$waiting} waiting for an assignee.");

        $backfilled = $this->backfillMissingProductIds();
        if ($backfilled > 0) {
            $this->info("Backfilled product match for {$backfilled} previously-unmatched lead(s).");
        }

        $caughtUp = $this->catchUpUnassignedLeads();
        if ($caughtUp > 0) {
            $this->info("Caught up {$caughtUp} previously-unassigned lead(s) now that a TSA is available.");
        }

        return self::SUCCESS;
    }

    /**
     * Surfaces a lead on the Callbacks tab when Pancake ITSELF already
     * carries a "Call Back" tag on the order — not just when a TSA logs
     * that outcome through this app's own Log Outcome flow. Originally
     * (explicit request, 2026-09-08: "all of the leads in the pos that has
     * unattended and not answering tag is should be display in the
     * callbacks page") this matched Not Answering/Unattended instead — see
     * LeadController::CALLBACK_TRIGGER_KEYWORDS' own doc comment for the
     * 2026-09-22 reversal: those two (plus Invalid Number) now get their
     * own dedicated Unanswered Calls page, so this method's job is now
     * "Call Back" ONLY, matching CALLBACK_TRIGGER_KEYWORDS' current value —
     * same single-source-of-truth list, just a different set of keywords
     * in it than when this comment was first written. Before this method
     * existed at all, a lead someone tagged directly in Pancake (or that
     * arrived already tagged, e.g. from an earlier sync this app never
     * ran) sat with a blank disposition and no callback_at forever —
     * updateDisposition()'s own auto-callback logic only ever runs when a
     * TSA submits the Log Outcome form here.
     *
     * See backfillUnansweredDispositionFromTags() just below for this
     * method's sibling — the 2026-09-22 reversal above initially left NO
     * mechanism backfilling disposition for Not Answering/Unattended/
     * Invalid Number at all (a real gap, caught live the same day: "why
     * the unanswered is in tsd report leads is this much but it is only
     * displaying in unanswered calls is only 1"), which that method now
     * covers independently — same "re-check every sync tick" pattern,
     * disposition only, never touching callback_at.
     *
     * Runs every minute (this command's own schedule, see routes/
     * console.php) over EVERY already-synced lead this run's date window
     * touches, not just brand-new ones — so a tag added in Pancake well
     * after the lead first arrived here still gets picked up on the very
     * next sync tick, not just at creation time.
     *
     * Deliberately does NOT touch a lead already status='called' — that
     * means a TSA has already logged a real, human outcome for it through
     * this app (see updateDisposition()), which is a more informed record
     * than a bare Pancake tag and must never be silently overwritten OR
     * cleared by it. This is also exactly the signal used below to tell a
     * backfill-set callback apart from a TSA's own: updateDisposition()
     * always sets status='called' in the SAME write as callback_at, so a
     * callback still sitting on a NON-'called' lead can only ever have come
     * from this method — safe to auto-clear, never a human's own choice.
     *
     * callback_at = now(), NOT now()->addDay() (root-caused 2026-09-08, real
     * production check the same day: 99 leads backfilled with +1 day showed
     * ZERO of them on the Callbacks page, since that view only ever shows
     * callback_at <= now() — "due now or already past due", see
     * LeadController::index()'s own comment). now()->addDay() is the right
     * default for a TSA who genuinely just hasn't decided WHEN to call back
     * yet (updateDisposition()'s own fallback, a real but different case) —
     * a lead Pancake itself already flagged Call Back needs calling today,
     * not tomorrow, which is the entire point of this fix.
     *
     * Auto-CLEARS a backfill-set callback too (root-caused 2026-09-08, same
     * day: order #1365830 was tagged "Not Answering" — correctly triggered
     * a callback under the keyword set at the time — then someone called
     * it directly in Pancake and it's now tagged "Confirmed Via Call"
     * instead; the lead sat stuck showing as a
     * due callback forever, since nothing ever re-checked it once the real
     * tag moved on). Every sync tick, a lead whose callback_at is still set
     * from THIS method (status !== 'called', see above) gets re-checked
     * against its CURRENT real tags — if none of them match a trigger
     * keyword anymore, the callback is cleared, same as it would be if a
     * TSA had logged a real Outcome on it.
     */
    /** Upper-cased tag name => TSA, for tsa_key and every tag_keywords
     *  alias. A name two TSAs share is left out: it can't say who. */
    public static function tsaTagMap(): array
    {
        $map = [];
        $shared = [];
        foreach (TsaShift::all() as $tsa) {
            $names = collect([$tsa->tsa_key, ...$tsa->tag_keywords_array])
                ->map(fn ($n) => strtoupper(trim((string) $n)))->filter()->unique();
            foreach ($names as $name) {
                if (isset($map[$name]) && $map[$name]->id !== $tsa->id) {
                    $shared[$name] = true;
                }
                $map[$name] ??= $tsa;
            }
        }

        return array_diff_key($map, $shared);
    }

    /**
     * A TSA tagged the order in Pancake after the lead was pulled in
     * (TSA feedback 2026-12-06): Carol tagged #1402947 "Caroline" at 12:49,
     * yet auto-call gave it to Gemma at 13:39; Kath worked six Sinuxyl
     * orders in Pancake that the Call Tracker still listed under Carol.
     * The tag is the claim, so the lead moves to that TSA, and auto-call and
     * round-robin stop handing it out.
     *
     * Only while nobody has dialed or logged a call on it in the Call
     * Tracker; after that it stays with whoever called. Tags this app wrote
     * itself (Order::app_added_tags, e.g. a previous owner's name tag) are
     * not a claim. Nothing happens when tags of two different TSAs point
     * elsewhere, or when the owner's own hand-added tag is also there.
     */
    private function moveToPancakeTagger(Lead $lead, array $raw, array $tsaTagMap): void
    {
        if ($lead->dialed_at || $lead->called_at || $lead->status === 'called' || $lead->high_rts) {
            return;
        }

        $order = Order::where('pancake_order_id', $lead->pancake_order_id)->first();
        $appAdded = collect($order?->app_added_tags ?? [])->map(fn ($t) => strtoupper(trim((string) $t)));

        $claimers = collect($raw['tags'] ?? [])->pluck('name')->filter()
            ->map(fn ($t) => strtoupper(trim((string) $t)))
            ->reject(fn ($t) => $appAdded->contains($t))
            ->map(fn ($t) => $tsaTagMap[$t] ?? null)->filter()
            ->unique('id')->values();

        if ($claimers->count() !== 1 || $claimers->first()->id === $lead->tsa_id) {
            return;
        }

        $tsa = $claimers->first();
        $fromLabel = $lead->tsa?->display_name ?? 'Unassigned';

        // The previous owner's name tag, if this app queued it, must not be
        // re-added by the tag repair (ReconcileOrderStatuses --tags-only)
        // onto an order someone else now owns.
        if ($order && $lead->tsa) {
            foreach ([$lead->tsa->tsa_key, ...$lead->tsa->tag_keywords_array] as $alias) {
                $order->untrackAppAddedTag((string) $alias);
            }
        }

        $lead->update(['tsa_id' => $tsa->id, 'assigned_at' => now(), 'status' => 'assigned']);
        $lead->unsetRelation('tsa');
        LeadActivity::log($lead, 'assigned', "Tagged in Pancake by {$tsa->display_name} — moved from {$fromLabel} so nobody else calls it.");
    }

    /** HIGH RTS added in Pancake AFTER the lead was already handed out —
     *  real order #1385832 (2026-10-29): assigned 21:18, the seller's
     *  "HIGH RTS" note landed the same minute, just after. Flag it and, if
     *  the TSA hasn't dialed/called/dispositioned it yet, pull it back to
     *  Unassigned for a supervisor, same as a lead flagged on arrival. */
    private function pullBackIfMarkedHighRts(Lead $lead, array $raw): void
    {
        if ($lead->high_rts || !\App\Support\HighRts::inRawOrder($raw)) {
            return;
        }

        $lead->high_rts = true;
        $untouched = $lead->status === 'assigned' && !$lead->called_at && !$lead->dialed_at && !$lead->disposition;
        $fromLabel = $lead->tsa?->display_name;
        if ($untouched) {
            $lead->tsa_id      = null;
            $lead->assigned_at = null;
            $lead->status      = 'unassigned';
        }
        $lead->save();

        LeadActivity::log($lead, 'high_rts_held', $untouched
            ? "Marked HIGH RTS in Pancake after assignment — taken back from {$fromLabel}, left Unassigned for a supervisor to decide."
            : 'Marked HIGH RTS in Pancake after the TSA already started on it — left with them.');
    }

    private function backfillCallbackFromTags(Lead $lead, array $raw): void
    {
        if ($lead->status === 'called') {
            return;
        }

        $tagNames = collect($raw['tags'] ?? [])->pluck('name')->filter();
        $matchedTag = $tagNames->first(
            fn ($tag) => collect(LeadController::CALLBACK_TRIGGER_KEYWORDS)->contains(fn ($kw) => stripos($tag, $kw) !== false)
        );

        if ($lead->callback_at !== null) {
            // Already has a (backfill-set, per the status check above)
            // callback — only act if the real tags no longer justify it.
            if ($matchedTag === null) {
                $lead->update(['disposition' => null, 'callback_at' => null]);
                LeadActivity::log($lead, 'callback_scheduled', 'Callback cleared — Pancake tags no longer include Not Answering/Unattended.');
            }
            return;
        }

        if ($matchedTag === null) {
            return;
        }

        $lead->update([
            'disposition' => $matchedTag,
            'callback_at' => now(),
        ]);

        LeadActivity::log($lead, 'callback_scheduled', 'Callback due now (Pancake tag "' . $matchedTag . '", not a logged Outcome).');
    }

    /**
     * Sibling of backfillCallbackFromTags() above, added 2026-09-22 — real
     * production gap found the same day the Unanswered Calls page shipped:
     * "why the unanswered is in tsd report leads is this much but it is
     * only displaying in unanswered calls is only 1". Root cause: before
     * this method existed, NOTHING ever copied a Not Answering/Unattended/
     * Invalid Number Pancake tag into Lead::disposition unless a TSA
     * manually logged that exact outcome through this app's own Log
     * Outcome flow — backfillCallbackFromTags() used to do it as a side
     * effect of scheduling a callback, back when those 3 keywords were
     * still part of CALLBACK_TRIGGER_KEYWORDS, but the 2026-09-22 reversal
     * that narrowed that constant to "Call Back" only silently removed the
     * ONLY thing that ever wrote these 3 tags into disposition at all.
     * Confirmed live: 65 of 66 leads tagged one of these 3 in Pancake
     * today had disposition still null, while the real TSD Report (which
     * reads Order::raw_tags directly, not Lead::disposition) correctly
     * showed the true count — the two pages were reading two different,
     * silently-diverged sources of truth for the same real-world tag.
     *
     * Deliberately does NOT touch callback_at at all — that's
     * backfillCallbackFromTags()'s own job now, and Unanswered Calls
     * doesn't depend on callback_at (see LeadController::index()'s own
     * 'unanswered' branch doc comment). Only ever fills in disposition,
     * never overwrites one that's already set — a lead a TSA already
     * logged an outcome for (status='called') or that already picked up
     * ANY disposition (including from backfillCallbackFromTags() itself,
     * e.g. "Call Back") keeps that value; this only fills in a genuinely
     * blank one.
     *
     * Auto-clears too, same "re-checked every sync tick" convention as
     * backfillCallbackFromTags() — a lead this method backfilled
     * (still status !== 'called', still carrying the disposition THIS
     * method set) whose current real tags no longer include any of these
     * 3 keywords gets its disposition cleared back to null, so a
     * resolved-in-Pancake lead doesn't sit stuck on the Unanswered Calls
     * page forever. Never touches a disposition a TSA logged herself or
     * that backfillCallbackFromTags() itself set (e.g. "Call Back") —
     * status='called' or a disposition outside these 3 keywords both mean
     * "not this method's to manage", same ownership boundary
     * backfillCallbackFromTags() already draws for callback_at.
     */
    private function backfillUnansweredDispositionFromTags(Lead $lead, array $raw): void
    {
        if ($lead->status === 'called') {
            return;
        }

        $tagNames = collect($raw['tags'] ?? [])->pluck('name')->filter();
        $matchedTag = $tagNames->first(
            fn ($tag) => collect(LeadController::UNANSWERED_CALLS_TRIGGER_KEYWORDS)->contains(fn ($kw) => stripos($tag, $kw) !== false)
        );

        $dispositionIsOwnedByThisMethod = $lead->disposition !== null
            && collect(LeadController::UNANSWERED_CALLS_TRIGGER_KEYWORDS)->contains(fn ($kw) => stripos($lead->disposition, $kw) !== false);

        if ($dispositionIsOwnedByThisMethod) {
            if ($matchedTag === null) {
                // Someone resolved this directly in Pancake, not through
                // this app's own Log Outcome flow — reassign to whoever
                // actually cleared the tag (explicit request, 2026-10-09:
                // "the assignee will change to the one who call that"),
                // not left on the original TSA who never touched it.
                $newTsa = $this->resolveUnansweredTagRemover($lead);

                $update = ['disposition' => null];
                $activityNote = 'Unanswered Calls tag cleared — Pancake tags no longer include Not Answering/Unattended/Invalid Number.';
                if ($newTsa && $newTsa->id !== $lead->tsa_id) {
                    $fromLabel = $lead->tsa?->display_name ?? 'Unassigned';
                    $update['tsa_id'] = $newTsa->id;
                    $update['assigned_at'] = now();
                    $activityNote = "Unanswered Calls tag cleared in Pancake by {$newTsa->display_name} — reassigned from {$fromLabel}.";
                }

                $lead->update($update);
                LeadActivity::log($lead, 'callback_scheduled', $activityNote);
            }
            return;
        }

        if ($lead->disposition !== null || $matchedTag === null) {
            return;
        }

        $lead->update(['disposition' => $matchedTag]);

        LeadActivity::log($lead, 'callback_scheduled', 'Tagged for Unanswered Calls (Pancake tag "' . $matchedTag . '", not a logged Outcome).');
    }

    /**
     * Who actually removed this lead's Unanswered Calls trigger tag
     * (Not Answering/Unattended/Invalid Number) directly in Pancake — the
     * bulk /orders list endpoint this command otherwise polls carries no
     * per-change editor identity, only the CURRENT tag list, so finding out
     * who cleared it needs one extra live call to the order's own detail
     * endpoint (histories is a field-level diff log with editor_id per
     * entry — see PancakeOrderTagApi::getOrderDetail()/
     * PancakeOrderHistoryFormatter's own doc comments for the full shape).
     * Deliberately only called from the one call site above that already
     * knows a trigger tag just disappeared — never per-lead on every sync
     * tick — so this stays a handful of extra requests a minute at most,
     * not one per already-synced lead.
     *
     * Matches the most recent 'tags' diff entry whose OLD list contained a
     * trigger keyword and whose NEW list doesn't (i.e. the actual removal,
     * not some earlier add/edit) and resolves its editor_id back to a TSA
     * via TsaShift::pos_user_id — the same Pancake-POS-user identity link
     * already used elsewhere to attribute POS-side actions to a TSA
     * record. Returns null (no reassignment) when the order can't be
     * fetched, no matching removal is found, or the editor isn't a known
     * TSA (e.g. an admin or a genuine API actor) — the disposition still
     * clears either way, same as before this fix, just without a guessed
     * reassignment.
     */
    private function resolveUnansweredTagRemover(Lead $lead): ?TsaShift
    {
        $detail = app(PancakeOrderTagApi::class)->getOrderDetail($lead->pancake_order_id);
        if ($detail === null) return null;

        $keywords = LeadController::UNANSWERED_CALLS_TRIGGER_KEYWORDS;
        $hasTriggerTag = fn ($tags) => collect($tags)->pluck('name')->filter()
            ->contains(fn ($name) => collect($keywords)->contains(fn ($kw) => stripos($name, $kw) !== false));

        $removalEntry = collect($detail['histories'] ?? [])
            ->filter(fn ($entry) => isset($entry['tags']['old'], $entry['tags']['new']))
            ->filter(fn ($entry) => $hasTriggerTag($entry['tags']['old']) && !$hasTriggerTag($entry['tags']['new']))
            ->sortByDesc('updated_at')
            ->first();

        $editorId = $removalEntry['editor_id'] ?? null;
        if (!$editorId) return null;

        return TsaShift::where('pos_user_id', $editorId)->first();
    }

    /**
     * A likely duplicate of the order about to become a brand-new lead —
     * originally (explicit request, 2026-08-26) Pancake sometimes creates
     * two separate orders for what's really the same customer inquiry
     * (confirmed live: orders #1357483 and #1357480, same phone number,
     * same SINUXYL product, both landing on Gemma De Guzman purely by
     * round-robin coincidence, not because they were meant to go
     * together). Today nothing catches this until a TSA notices and
     * manually tags the call "DFR" (Duplicate) after the fact — by which
     * point a round-robin slot, and possibly a second TSA's time, is
     * already spent.
     *
     * Reversed 2026-09-22 (see this method's own call site's doc comment
     * for the full story) from "still create a Lead, just auto-route it
     * to the original's TSA" to "no Lead at all" — confirmed via real
     * production orders #1371023/#1371025 (Pancake's own UI already
     * flags the second one "Duplicate") that a same customer+product+day
     * repeat is never a second real thing to call.
     *
     * Matched on last-9-digits phone number (same "different formatting,
     * same real PH mobile number" reasoning CallTracker\LeadController::
     * matchingRecordingFiles() already uses) + same matched product + same
     * calendar day in Asia/Manila. Filters candidates by product/day in the
     * query first (normally a small set), then compares phone numbers in
     * PHP rather than a DB-specific regex function — this app runs on
     * different SQL drivers locally vs. in production, so a raw SQL regex
     * expression risks silently behaving differently (or erroring outright)
     * between them.
     */
    private function findLikelyDuplicateLead(string $phoneNumber, int $productId, Carbon $createdAt): ?Lead
    {
        $digits = preg_replace('/[^0-9]/', '', $phoneNumber);
        $last9  = substr($digits, -9);
        if (strlen($last9) < 9) {
            return null;
        }

        $dayStart = $createdAt->copy()->timezone('Asia/Manila')->startOfDay();
        $dayEnd   = $createdAt->copy()->timezone('Asia/Manila')->endOfDay();

        return Lead::where('product_id', $productId)
            ->whereBetween('pancake_created_at', [$dayStart, $dayEnd])
            ->whereNotNull('phone_number')
            ->get()
            ->first(fn (Lead $existing) => substr(preg_replace('/[^0-9]/', '', $existing->phone_number), -9) === $last9);
    }

    /**
     * Catch-up pass (explicit request, 2026-08-21): a lead that lands as
     * Unassigned because nobody was logged in yet at the time it arrived
     * used to sit that way FOREVER — the loop above only ever looks at each
     * Pancake order once, the moment it first sees it (line ~88's exists()
     * check), so a TSA logging in later never triggered a retry for
     * anything already pulled in. This re-attempts round-robin for every
     * still-unassigned local lead with a matched product, oldest first,
     * every run — the moment ANY TSA logs in for that product, whatever
     * piled up overnight gets swept up and FAIRLY DIVIDED across however
     * many TSAs are now eligible, via the exact same per-product
     * RoundRobinAssigner::next() rotation a brand-new lead already uses:
     * each call advances that product's own round_robin_states pointer, so
     * e.g. 6 backlog leads with 2 TSAs now online split 3/3 via the normal
     * rotation, not all landing on whichever TSA happened to log in first
     * (explicit follow-up, 2026-09-14: "i want in all tsa when they are
     * login and has same product it should be like equally divided of
     * leads" — confirmed this is exactly what the rotation already does;
     * BATCH_LIMIT below only bounds how MANY leads get processed per run,
     * never changes the turn-by-turn fairness of who receives each one).
     *
     * A lead with no matched product (product_id null) is skipped — there's
     * no rotation to retry it against; that's a separate, pre-existing gap
     * (see the main loop's own "$product ? ... : 'unassigned'" branch),
     * unrelated to the login-timing problem this catch-up fixes.
     *
     * Bounded to BATCH_LIMIT oldest leads per run (regression fix,
     * 2026-09-14: "why mariel is currently online today but no leads" —
     * root-caused: this method used to process the ENTIRE unassigned
     * backlog every run with no limit; after the sub-minute leads loop
     * (2026-09-12) started running it every ~15s, and a mass-dump
     * incident (2026-09-14, see RoundRobinAssigner's own comment) grew the
     * backlog to 6,940 unassigned leads, a single run's real cost —
     * dominated by tagTsaOnPancakeOrder()'s live Pancake API call per
     * SUCCESSFUL assignment, not the cheap DB filtering of the rest —
     * started taking minutes. Confirmed live via leads-loop.log: every
     * tick after the first showed "A sync is already running — skipping,"
     * for 3+ minutes straight, so Mariel (correctly eligible, confirmed
     * directly via RoundRobinAssigner::next()) simply hadn't been reached
     * by the one giant slow-running sweep yet. Processing oldest-first in
     * bounded batches means each run finishes well within the loop's own
     * interval, and the backlog clears gradually over many ticks instead
     * of blocking every product's assignment behind one massive run.
     */
    private const CATCH_UP_BATCH_LIMIT = 200;

    /** How far back backfillMissingProductIds() will look — deliberately
     *  NOT unbounded (explicit scoping decision, 2026-10-09: "the leads
     *  should be only today"): a one-off investigation into 2 stuck orders
     *  (#1378403/#1378467) surfaced 6,352 leads system-wide stuck at
     *  product_id NULL going back to August 11 — this method's own
     *  matching logic can resolve every one of them, but letting them ALL
     *  flow into catchUpUnassignedLeads() on deploy would dump months of
     *  old leads into today's round-robin alongside genuinely new ones,
     *  the opposite of what was asked ("redistribute that right once the
     *  tsa is online" meant TODAY's gap, not a surprise historical
     *  flood). Today only (Asia/Manila, same calendar-day convention as
     *  every other "today" cutoff in this app) leaves the pre-existing
     *  6,352 for a separate, deliberate decision rather than an automatic
     *  one. */
    private static function productBackfillCutoff(): Carbon
    {
        return Carbon::now('Asia/Manila')->startOfDay();
    }

    /**
     * Fills in product_id for a lead that was created with NONE — a real,
     * confirmed gap (explicit report, 2026-10-09: 2 of 17 "unassigned"
     * orders, #1378403/#1378467, turned out stuck for this reason while the
     * other 15 were fine or already manually fixed) rather than a TSA/
     * roster problem. Root cause: this command polls Pancake by
     * inserted_at, so it can catch an order within seconds of its own
     * creation — before Pancake has finished attaching item/product_id data
     * to it. Both stuck orders' own item/product data WAS correct minutes
     * later (confirmed via the `orders` table, kept fresh by the separate
     * SyncTodayOrders job polling by updated_at instead) — this command's
     * own main loop just never got a second look, since the very next tick
     * finds the Lead row already exists and skips straight to backfilling
     * dispositions (see the main loop's `if ($existing) { ...; continue; }`
     * above), never re-attempting product matching.
     *
     * Runs every tick, before catchUpUnassignedLeads() — once this fills in
     * product_id, that call's own `whereNotNull('product_id')` filter picks
     * the lead up immediately and assigns it the moment a TSA for that
     * product is online, same as any other backlog lead (explicit request:
     * "it should be redistribute that right once the tsa is online" — no
     * separate assignment path needed here, just unblocking the existing
     * one).
     *
     * Scoped to today only — see productBackfillCutoff()'s own doc comment
     * for why the much larger pre-existing backlog is deliberately
     * excluded here.
     *
     * Re-reads the CURRENT `orders` row (not the original Pancake payload
     * this command saw at creation time) since that's exactly the fresher
     * data that was missing the first time — same ID-then-text matching
     * priority as the main loop's own product resolution above, just
     * sourced from Order::pancake_product_ids/product/raw_tags instead of
     * a raw API payload.
     */
    private function backfillMissingProductIds(): int
    {
        $leads = Lead::whereNull('product_id')
            ->where('pancake_created_at', '>=', self::productBackfillCutoff())
            ->orderBy('pancake_created_at')
            ->limit(self::CATCH_UP_BATCH_LIMIT)
            ->get();
        if ($leads->isEmpty()) return 0;

        $orders = Order::whereIn('pancake_order_id', $leads->pluck('pancake_order_id'))
            ->get()
            ->keyBy('pancake_order_id');
        $products = Product::all();

        $backfilled = 0;
        foreach ($leads as $lead) {
            $order = $orders->get($lead->pancake_order_id);
            if (!$order) continue; // not pulled into `orders` yet either — try again next run

            $orderProductIds = collect($order->pancake_product_ids ?? []);
            $tagNames = collect($order->raw_tags ?? [])->map(fn ($t) => strtoupper($t));
            $product = $orderProductIds->isNotEmpty()
                ? $products->first(fn (Product $p) => collect($p->pancake_product_ids ?? [])->intersect($orderProductIds)->isNotEmpty())
                : null;
            $product ??= $products->first(fn (Product $p) => $p->matchesText($order->product) || $tagNames->contains(fn ($t) => $p->matchesText($t)));
            if (!$product) continue; // still no match — order's own data genuinely has nothing to go on yet

            // Same duplicate-order exclusion doSync() applies to a brand-new
            // lead — it could never run there for this lead, since it needs
            // a product. Root-caused 2026-10-29: Lika's "Deleted recently"
            // pile (#1385511, #1385647, #1385493, #1385573, …) were second
            // Rooster Medallion 2.0 orders from customers whose first order
            // was already with Gemma/Julie/Jhun; all matched their product
            // together on retry hours later and catchUpUnassignedLeads()
            // handed them all to her, then logistics deleted them in
            // Pancake. Removed and recorded as a skip instead — same outcome
            // as if the sync had caught it up front (lead_activities cascade).
            $original = $lead->phone_number && $lead->pancake_created_at
                ? $this->findLikelyDuplicateLead($lead->phone_number, $product->id, $lead->pancake_created_at)
                : null;
            if ($original && $lead->status === 'unassigned') {
                LeadSyncSkip::record([
                    'id'                => $lead->pancake_order_id,
                    'bill_full_name'    => $lead->customer_name,
                    'bill_phone_number' => $lead->phone_number,
                    'items'             => [['product_name' => $order->product]],
                    'inserted_at'       => $lead->pancake_created_at->copy()->utc()->format('Y-m-d\TH:i:s'),
                ], 'duplicate', "Duplicate of #{$original->pancake_order_id}" . ($original->tsa ? " ({$original->tsa->display_name})" : ' (not assigned yet)'));
                $lead->delete();
                continue;
            }

            $lead->update(['product_id' => $product->id]);
            LeadActivity::log($lead, 'product_matched', "Product matched to {$product->display_name} on retry (was unmatched since creation).");
            $backfilled++;
        }

        return $backfilled;
    }

    /** Root-caused live, 2026-10-12 (order #1379785, product Clear Sight —
     *  sat unassigned for 108 minutes/108 consecutive successful sync runs
     *  despite its own eligible roster, Julie Francisco/Joana Caluag,
     *  being continuously online the ENTIRE time). Every PER-LEAD gate
     *  (RoundRobinAssigner::isPastHandoverBuffer(), eligibleRoster()
     *  emptiness) was individually ruled out via a production data
     *  investigation — the real cause was the query's own scope: oldest
     *  200 unassigned leads SYSTEM-WIDE (no per-product split), confirmed
     *  live via a production query that 145 leads dating back to
     *  2026-08-24 (7 weeks old) occupied the ENTIRE batch continuously
     *  between 13:23 and 15:06, so #1379785 (and 2 sibling leads) never
     *  even made it into $leads at all — not a per-lead gate failing, the
     *  lead was never considered in the first place. Confirmed the exact
     *  same root-cause SHAPE as the 2026-09-14 incident this method's own
     *  CATCH_UP_BATCH_LIMIT doc comment already describes ("why mariel is
     *  currently online today but no leads") — that fix bounded total
     *  RUN TIME but never addressed one product's old backlog crowding
     *  out every OTHER product's own new leads from the batch.
     *
     *  Fixed the same way backfillMissingProductIds() already scopes
     *  itself (explicit decision, 2026-10-09, see that method's own doc
     *  comment — "the leads should be only today"): restricted to TODAY's
     *  own leads only (reuses the same productBackfillCutoff()). A lead
     *  from a prior day that's still genuinely stuck (an empty-roster
     *  product like Sinuxyl 2.0, or a product nobody's ever online for)
     *  is a real config gap to fix directly, not something this sweep
     *  should keep silently trying to clear forever — and critically, it
     *  must never again be allowed to sit in the query ahead of today's
     *  genuinely-ready leads. This also makes CATCH_UP_BATCH_LIMIT's own
     *  200-cap far less likely to ever bind again in practice (a single
     *  day's own backlog is a small fraction of the multi-week pileup
     *  that caused this incident), though the cap itself is left in
     *  place unchanged as a real safety bound against a single-day
     *  backlog genuinely growing that large. */
    private function catchUpUnassignedLeads(): int
    {
        $leads = Lead::where('status', 'unassigned')
            ->whereNotNull('product_id')
            ->where('pancake_created_at', '>=', self::productBackfillCutoff())
            ->with('product')
            // Auto-call on: this shift's leads before an earlier shift's
            // leftovers (AutoCall::hotLeadsFirst(), 2026-11-12).
            ->when(\App\Support\AutoCall::enabled(), fn ($q) => \App\Support\AutoCall::hotLeadsFirst($q), fn ($q) => $q->orderBy('pancake_created_at'))
            ->limit(self::CATCH_UP_BATCH_LIMIT)
            ->get();

        $caughtUp = 0;
        foreach ($leads as $lead) {
            if (!$lead->product) continue; // product deleted since — nothing to rotate against
            if (\App\Support\HighRts::lead($lead)) continue; // HIGH RTS — supervisor decides (2026-10-26)

            // Handover buffer (explicit request, 2026-09-17) — hold off on
            // THIS product's backlog until its roster has been continuously
            // non-empty for RoundRobinAssigner::GAP_BUFFER_MINUTES, so the
            // rest of a closing/opening team has a few minutes to log in
            // too instead of the whole backlog landing on whoever logged in
            // first. Checked per-lead (not once per product up front) since
            // $leads spans every product in one query — a product past its
            // buffer shouldn't wait on a different product still inside it.
            if (!RoundRobinAssigner::isPastHandoverBuffer($lead->product)) continue;

            $tsa = RoundRobinAssigner::next($lead->product, \App\Support\AutoCall::isHot($lead));
            if (!$tsa) continue; // still nobody eligible for this product — try again next run

            // assigned_at = now(), not backdated to when the order actually
            // came in — same reasoning LeadController::transfer() already
            // uses: the TSA is only just now receiving this lead, so their
            // own overdue-threshold clock (and today's TSA
            // Performance/Dashboard attribution, both anchored on
            // assigned_at) should start from THIS moment, not however many
            // hours it sat unassigned overnight.
            // Conditional claim, same as AutoCall::next() — $leads was read
            // at the start of this loop, and each lead before this one can
            // take seconds (Pancake tag + auto-text), so auto-call may have
            // claimed this one meanwhile. Overwriting it handed one lead to
            // two TSAs (2026-10-28: one calling it, the other's auto-call
            // modal showing it).
            $claimed = Lead::whereKey($lead->id)->where('status', 'unassigned')->update([
                'tsa_id'      => $tsa->id,
                'assigned_at' => now(),
                'status'      => 'assigned',
            ]);
            if (!$claimed) continue;
            $lead->refresh();
            LeadActivity::log(
                $lead,
                'assigned',
                "Round-robin assigned to {$tsa->display_name} (was unassigned since "
                    . ($lead->pancake_created_at?->format('M j, g:i A') ?? 'an earlier sync') . ').'
            );

            // Same immediate POS name tag as a brand-new lead gets above —
            // see LeadController::tagTsaOnPancakeOrder()'s own doc comment.
            LeadController::tagTsaOnPancakeOrder($lead, app(PancakeOrderTagApi::class), [], true);
            // First TSA this lead ever got — same auto-text as a new lead.
            LeadAutoText::sendForNewLead($lead);

            $caughtUp++;
        }

        return $caughtUp;
    }

    private function recordRun(Carbon $runStart, int $totalFetched, int $newLeads, int $skipped, bool $success, ?string $errorMessage): void
    {
        LeadSyncRun::create([
            'ran_at'         => $runStart,
            'total_fetched'  => $totalFetched,
            'new_leads'      => $newLeads,
            'skipped'        => $skipped,
            'duration_ms'    => (int) round($runStart->diffInMilliseconds(now())),
            'success'        => $success,
            'error_message'  => $errorMessage,
        ]);
    }

    /** One-line shipping address from a raw Pancake order — full_address
     *  when Pancake built one, else its parts joined. */
    private static function shippingAddressText(array $raw): ?string
    {
        $a = $raw['shipping_address'] ?? null;
        if (!is_array($a)) {
            return null;
        }
        $text = trim((string) ($a['full_address'] ?? ''));
        if ($text === '') {
            $text = collect([$a['address'] ?? null, $a['commune_name'] ?? null, $a['district_name'] ?? null, $a['province_name'] ?? null])
                ->filter(fn ($v) => filled($v))->implode(', ');
        }

        return $text !== '' ? $text : null;
    }
}
