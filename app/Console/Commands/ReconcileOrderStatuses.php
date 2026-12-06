<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Corrects local orders whose status is stale because Pancake canceled/deleted
 * them after they were already synced. SyncTodayOrders' regular sync can never
 * catch this on its own, no matter how often or which date window it targets:
 * Pancake's list-orders endpoint excludes canceled/deleted orders by default
 * (confirmed live via the include_removed param — a plain query omits them
 * entirely), so once an order is removed there, no future date-scoped sync
 * query ever sees it again. The only way to learn its real current status is
 * to explicitly ask for removed orders via filter_status[]=6,7 +
 * include_removed=1, which this command does on a rolling window.
 *
 * This is a genuine, ongoing drift, not a one-off: confirmed live
 * (2026-07-25) that the first 100 of 522 Canceled/Deleted orders in just the
 * last 30 days already had 33 whose local status_code disagreed with
 * Pancake's real one — inflating Leads Report and other counts everywhere,
 * not just for one product on one day.
 *
 * Also clears is_upsell/is_cancelled_upsell/is_returned_upsell/
 * is_restocking_upsell on every order it corrects — status_code alone fixes
 * Leads Report/TSA Performance (they check DELETED_STATUSES directly), but
 * Dashboard's sales/revenue figures filter by these booleans, which
 * SyncTodayOrders' own convention already forces false for any void-status
 * order (Order::VOID_STATUSES, which includes Canceled/Deleted/Restocking).
 * A stale flag left over from before the order went void would otherwise
 * keep inflating gross sales or Total Restocking even after status_code
 * itself is corrected — e.g. an order sitting in Restocking (is_restocking_
 * upsell=true) that later actually gets Deleted in Pancake would keep
 * counting toward Total Restocking forever without this.
 *
 * Second, separate pass: reconcileStaleUpsellTags() below catches a related
 * but distinct kind of drift — an order still fully ACTIVE (never Canceled/
 * Deleted/Restocking at all) whose upsell add-on item was removed or never
 * added, leaving a stale upsell tag on an otherwise-ordinary order. See that
 * method's own docblock for why it needs its own live per-order lookups
 * rather than reusing this class's Cancelled/Deleted-status query above.
 *
 * Third, separate pass: reconcileUpsellAmounts() below re-verifies `amount`
 * itself (not just which orders count as upsells) against live Pancake
 * data for every order still is_upsell=true in the window — explicit
 * request (2026-08-10) that "Fix Now" also correct Dashboard's Total
 * Cross-Sell Sales number, not just which orders feed into it.
 */
class ReconcileOrderStatuses extends Command
{
    protected $signature = 'pancake:reconcile-statuses
        {--days=30 : How many past days to check, from today backward}
        {--from= : Explicit start date (Y-m-d) — overrides --days when given}
        {--to= : Explicit end date (Y-m-d), only used with --from — defaults to today}
        {--tags-only : Only re-add tags this app wrote that are missing in Pancake}';
    protected $description = 'Correct local orders whose status is stale because Pancake canceled/deleted them after syncing, or whose upsell tag is stale because the add-on item was removed';

    public function handle(): int
    {
        $apiKey = Setting::get('pancake_api_key', env('PANCAKE_API_KEY', ''));
        $shopId = Setting::get('shop_id', '');

        if (empty($apiKey) || empty($shopId)) {
            $this->error('API key or shop ID not configured.');
            return self::FAILURE;
        }

        // Tag repair on its own short schedule (TSA feedback 2026-12-06):
        // as the last pass of the full run it never ran from Dec 4, because
        // the stale-upsell pass now outlasts the 9½-minute cap and the run is
        // killed first. TSA name tags queued while an order was being edited
        // (e.g. Carol's "Caroline") never reached Pancake, so other TSAs took
        // those orders as unclaimed.
        if ($this->option('tags-only')) {
            [$checked, $corrected] = $this->reconcileVanishedAppTags(app(\App\Support\PancakeOrderTagApi::class));
            Log::info('pancake:reconcile-statuses --tags-only', ['checked' => $checked, 'corrected' => $corrected]);
            $this->info("Tags: checked {$checked}, re-added on {$corrected}.");

            return self::SUCCESS;
        }

        // --from (Sync Health's "Fix Now" date-range picker, 2026-08-10) takes
        // an explicit calendar range instead of "N days back from today" —
        // the two aren't equivalent whenever the range doesn't end today, so
        // this can't be faked by converting a picked range into a day-count.
        if ($this->option('from')) {
            $from = Carbon::parse($this->option('from'), 'Asia/Manila')->startOfDay();
            $to   = $this->option('to')
                ? Carbon::parse($this->option('to'), 'Asia/Manila')->endOfDay()
                : Carbon::now('Asia/Manila')->endOfDay();
            $days = $from->diffInDays($to) + 1; // for the summary line below only
        } else {
            $days = max(1, (int) $this->option('days'));
            $from = Carbon::now('Asia/Manila')->subDays($days)->startOfDay();
            $to   = Carbon::now('Asia/Manila')->endOfDay();
        }

        $url = "https://pos.pages.fm/api/v1/shops/{$shopId}/orders";
        $baseParams = [
            'api_key'       => $apiKey,
            'page_size'     => 100,
            'updateStatus'  => 'updated_at',
            'startDateTime' => $from->timestamp,
            'endDateTime'   => $to->timestamp,
        ];
        // Laravel/Guzzle's default array-query encoding (filter_status[0]=6&
        // filter_status[1]=7) gets a bare 500 "Server internal error" from
        // Pancake's API — confirmed live it only accepts the literal repeated
        // filter_status[]=6&filter_status[]=7 form, so this is built by hand
        // instead of passed as a query array.
        $statusQuery = collect(Order::DELETED_STATUSES)
            ->map(fn ($s) => "filter_status[]={$s}")
            ->implode('&');

        $checkedCount   = 0;
        $correctedCount = 0;
        $page           = 1;
        $apiError       = null;

        // Per-pass timing (Railway cost audit, 2026-11-11): the scheduled run
        // is cut off by ScheduleRuntimeCap's 570 s timeout before the summary
        // below ever prints, so each pass logs its own duration as soon as it
        // finishes. A cut-off run's last line then shows which pass was still
        // running. Logging only, nothing about what the passes do changes.
        $runStarted = microtime(true);
        $passStarted = $runStarted;
        $logPass = function (string $pass, int $checked, int $corrected) use (&$passStarted, $runStarted, $from, $to) {
            $now = microtime(true);
            Log::info('pancake:reconcile-statuses pass', [
                'pass'      => $pass,
                'seconds'   => round($now - $passStarted, 1),
                'total'     => round($now - $runStarted, 1),
                'checked'   => $checked,
                'corrected' => $corrected,
                'from'      => $from->toDateString(),
                'to'        => $to->toDateString(),
            ]);
            $passStarted = $now;
        };

        while ($page <= 500) {
            $query = http_build_query($baseParams + ['page_number' => $page]) . '&' . $statusQuery . '&include_removed=1';

            // try/catch, not just ->successful(): a connection-level failure
            // (timeout, DNS blip) THROWS instead of returning a response at
            // all — confirmed live (2026-08-10), an uncaught ConnectionException
            // here crashed the whole "Fix Now" run as a fatal 500 instead of
            // resolving through the $apiError/FAILURE path below like any
            // other API error already does. Same fix, same reasoning as
            // SyncTodayOrders::safeGet().
            try {
                $response = Http::withHeaders(['Accept' => 'application/json'])->timeout(30)->get("{$url}?{$query}");
            } catch (\Throwable $e) {
                $apiError = "API error on page {$page}: " . $e->getMessage();
                $this->error($apiError);
                break;
            }

            if (!$response->successful()) {
                $apiError = "API error on page {$page}: " . $response->status();
                $this->error($apiError);
                break;
            }

            $orders = $response->json()['data'] ?? [];
            if (empty($orders)) break;

            foreach ($orders as $raw) {
                $id     = (string) ($raw['id'] ?? '');
                $status = (int) ($raw['status'] ?? -1);
                if ($id === '' || !in_array($status, Order::DELETED_STATUSES, true)) continue;

                $checkedCount++;
                $local = Order::where('pancake_order_id', $id)->first();
                if (!$local) continue;

                // A void status (SyncTodayOrders' own convention — see its
                // $isExcludedStatus check) never counts as a live cross-sell, no
                // matter what it looked like before Pancake canceled/deleted it.
                // Fixing status_code alone corrects Leads Report/TSA Performance
                // (they check DELETED_STATUSES directly) but NOT Dashboard's sales
                // figures, which filter by is_upsell — a stale is_upsell=true from
                // before the order went void would keep inflating gross sales/
                // upsell revenue even after status_code itself is corrected.
                //
                // is_cancelled_upsell is RECOMPUTED here, not blanked (bug
                // fix, 2026-10-14, explicit report on order #1375218:
                // "the cancelled is this it should be not included because
                // there's no real upsell product"). Blanking it re-armed
                // Order::isBroadRealUpsell()'s tag-fallback branch
                // (`!is_cancelled_upsell && hasUpsellTag(raw_tags)`), so a
                // Cancelled order whose upsell add-on was never actually on
                // it counted as a real upsell again — in Expected Income's
                // Cancelled row and everywhere else tally() is used. Same
                // expression SyncTodayOrders uses (its $isCancelledUpsell);
                // is_upsell_on_voided_order is cleared alongside it, same
                // `!$isCancelledUpsell` gate sync applies to that flag.
                $tagNames = array_map(fn ($t) => \is_array($t) ? ($t['name'] ?? '') : (string) $t, $raw['tags'] ?? []);
                $hasUpsellTag = Order::hasUpsellTag($tagNames) || Order::hasSeparateParcelTag($tagNames);
                $isCancelledUpsell = ($hasUpsellTag && Order::remainingItemIsJustTheBase($raw)
                        && !Order::hasSeparateParcelTag($tagNames))
                    || ($hasUpsellTag && Order::noteSaysCancelledUpsell($raw));

                $needsStatusFix = (int) $local->status_code !== $status;
                $needsUpsellFix = $local->is_upsell || $local->is_returned_upsell || $local->is_restocking_upsell
                    || (bool) $local->is_cancelled_upsell !== $isCancelledUpsell
                    || ($isCancelledUpsell && $local->is_upsell_on_voided_order);
                if (!$needsStatusFix && !$needsUpsellFix) continue;

                $oldStatus = $local->status_code;
                $local->update(array_merge([
                    'status_code'              => $status,
                    'is_upsell'                => false,
                    'is_cancelled_upsell'      => $isCancelledUpsell,
                    'is_returned_upsell'       => false,
                    'is_restocking_upsell'     => false,
                    'restocking_upsell_amount' => 0,
                ], $isCancelledUpsell ? ['is_upsell_on_voided_order' => false] : []));
                $correctedCount++;
                $this->line("  Corrected #{$id}: status {$oldStatus} -> {$status}" . ($needsUpsellFix ? ' (also cleared stale upsell flag)' : ''));
            }

            if (count($orders) < 100) break;
            $page++;
        }
        $logPass('removed-orders', $checkedCount, $correctedCount);

        [$upsellChecked, $upsellCorrected] = $apiError === null
            ? $this->reconcileStaleUpsellTags($apiKey, $shopId, $from, $to)
            : [0, 0];
        $logPass('stale-upsell-tags', $upsellChecked, $upsellCorrected);

        [$amountChecked, $amountCorrected] = $apiError === null
            ? $this->reconcileUpsellAmounts($apiKey, $shopId, $from, $to)
            : [0, 0];
        $logPass('upsell-amounts', $amountChecked, $amountCorrected);

        [$voidedFlagChecked, $voidedFlagCorrected] = $apiError === null
            ? $this->reconcileMissingUpsellOnVoidedFlags($apiKey, $shopId, $from, $to)
            : [0, 0];
        $logPass('voided-upsell-flags', $voidedFlagChecked, $voidedFlagCorrected);

        [$tagsChecked, $tagsCorrected] = $apiError === null
            ? $this->reconcileVanishedAppTags(app(\App\Support\PancakeOrderTagApi::class))
            : [0, 0];
        $logPass('vanished-app-tags', $tagsChecked, $tagsCorrected);

        Setting::set('order_status_reconcile_last_run', now()->toIso8601String());
        Setting::set('order_status_reconcile_last_checked', $checkedCount + $upsellChecked + $amountChecked + $voidedFlagChecked + $tagsChecked);
        Setting::set('order_status_reconcile_last_corrected', $correctedCount + $upsellCorrected + $amountCorrected + $voidedFlagCorrected + $tagsCorrected);
        Setting::set('order_status_reconcile_last_amount_corrected', $amountCorrected + $voidedFlagCorrected);

        if ($apiError !== null) {
            Log::error('pancake:reconcile-statuses failed', ['message' => $apiError]);
            return self::FAILURE;
        }

        $this->info("Checked {$checkedCount} Pancake-removed order(s) from the last {$days} day(s); corrected {$correctedCount} stale local record(s).");
        $this->info("Checked {$upsellChecked} still-active order(s) tagged as upsells; corrected {$upsellCorrected} whose add-on item was actually removed.");
        $this->info("Checked {$amountChecked} still-active upsell(s) against live Pancake data; corrected {$amountCorrected} whose amount had drifted.");
        $this->info("Checked {$voidedFlagChecked} Cancelled/Restocking order(s) with a real upsell tag; corrected {$voidedFlagCorrected} whose amount was never isolated to just the add-on.");
        $this->info("Checked {$tagsChecked} order(s) with app-added tags; re-applied {$tagsCorrected} tag(s) lost to an external Pancake edit.");
        return self::SUCCESS;
    }

    /**
     * Fourth, separate pass: restores whatever THIS app successfully
     * wrote to a real Pancake order — tags (Order::app_added_tags), the
     * Notes fields (app_note/app_note_print), and the Delivery/shipping
     * address (app_shipping_address) — whenever a fresh live read shows
     * Pancake no longer matches. Root-caused via /systematic-debugging,
     * explicit report 2026-09-18: "hannah just added upsell tsd tag but
     * it is not reflecting to the pos ... when reloads the page it is
     * gone again" — confirmed live against real order #1369280: this
     * app's own addTag() correctly wrote "UPSELL TSD - 1 Haplunas
     * Healing Eye Cream" (its own editor_id matching this app's known
     * service account), but ~8 minutes later a DIFFERENT editor_id —
     * resolved via PancakeOrderTagApi::listStaff() to "Ascano", Hannah's
     * own real Pancake POS login — made a direct edit to the SAME order
     * (shipping_address + amount_owed_to_customer changed in the same
     * write) from what must have been a stale GET-then-save round trip
     * that never saw this app's tag, silently overwriting the tags array
     * and losing it. This app has no way to prevent a human editing
     * Pancake POS directly, but it can detect and repair the result.
     *
     * Extended to Notes/Delivery, explicit follow-up 2026-09-18: "even
     * notes and the address when they edit or add it should be reflect
     * to the pos" — updateNotes()/updateShippingAddress() use the
     * identical GET-then-PUT-whole-order pattern as the tag write that
     * was confirmed to lose data, so the same race applies. Unlike tags
     * (a merge), these are whole-value OVERWRITE fields — this app's own
     * last-saved value is restored verbatim, not merged with whatever
     * Pancake currently has.
     *
     * A single live GET per candidate order covers all three checks
     * together (not one GET per field) — same cost-control reasoning as
     * addUpsellItem() doing its item-add and tag-add in one GET/PUT
     * cycle rather than two.
     *
     * NOTES/ADDRESS RESTORE REMOVED (2026-10-20, root-caused from live
     * Pancake history): restoring whole-value fields reverted legitimate
     * later edits by staff — e.g. #1380806, Alconera added the barangay at
     * 13:17 and this pass ("API (For TSD)") put the old address back at
     * 13:18; #1380173/#1380141, staff-added internal notes deleted. The
     * pass can't tell "lost to a race" from "deliberately changed by a
     * person", and the lead modal's single Save sent address + notes even
     * when the TSA never touched them, so every saved lead's address/note
     * was guarded FOREVER. Tags stay (a merge that only ever ADDS a
     * missing tag, so it can't undo anyone's work).
     *
     * Deliberately takes no date window, unlike the other passes above —
     * the candidate query itself is already narrow (only orders THIS
     * app has actually written something trackable to), so there's no
     * cost-control reason to also require the order be recently created.
     */
    private function reconcileVanishedAppTags(\App\Support\PancakeOrderTagApi $api): array
    {
        // whereJsonLength(), not ->where('app_added_tags', '!=', '[]') (bug
        // fix, 2026-10-13) — the string-comparison form silently crashed
        // every run on Postgres production (SQLSTATE[42883]: "operator
        // does not exist: json <> unknown" — Postgres's `json` column type
        // has no comparison operators at all, unlike SQLite's TEXT-backed
        // JSON storage, which is why this passed in local tests but fatally
        // errored on every real scheduled run since this pass was added,
        // 2026-09-18 — caught live while verifying an unrelated same-day
        // fix). whereJsonLength() compiles to the correct native JSON
        // function for either driver.
        //
        // Only recent orders whose tracked tag is actually missing from the
        // locally-synced tags (bug fix, 2026-10-25): this used to re-check
        // EVERY order the app ever tagged (6,699 and growing) with one
        // Pancake call each, which ran past the job's 9½-minute cap and was
        // killed every run from Oct 24 — so TSA name tags queued by the
        // catch-up assigner (deferred because the order had just been
        // edited) were never added. Local raw_tags is kept fresh by the
        // order sync, so an order whose tags are all there locally needs no
        // Pancake call at all.
        // Only orders that came in after this fix was deployed — past
        // orders are left exactly as they are (2026-10-25).
        $repairFrom = \Illuminate\Support\Carbon::parse(Setting::get('app_tag_repair_from') ?? now());
        $candidates = Order::whereJsonLength('app_added_tags', '>', 0)
            ->where('synced_at', '>=', now()->subDays(3))
            ->whereRaw('COALESCE(pancake_inserted_at, pancake_created_at) >= ?', [$repairFrom])
            ->get()
            ->filter(function (Order $o) {
                $local = collect($o->raw_tags ?? [])->map(fn ($t) => strtolower(trim((string) $t)));

                return collect($o->app_added_tags ?? [])->filter()
                    ->contains(fn ($t) => ! $local->contains(strtolower(trim((string) $t))));
            });

        $checked   = 0;
        $corrected = 0;

        foreach ($candidates as $local) {
            $checked++;
            $live = $api->getOrderDetail($local->pancake_order_id);
            if ($live === null) continue; // Pancake unreachable or order gone — try again next run

            $repaired = [];

            // Tags — merge in whatever's missing, never touch anything
            // else already on the order (same convention addTagsToOrder()
            // itself already follows).
            $tracked = collect($local->app_added_tags ?? [])->filter();
            if ($tracked->isNotEmpty()) {
                $liveTagNames = collect($live['tags'] ?? [])->pluck('name')->map(fn ($n) => strtolower(trim($n)));
                $missingTags  = $tracked->reject(fn ($t) => $liveTagNames->contains(strtolower(trim($t))))->values();

                if ($missingTags->isNotEmpty()) {
                    $results   = $api->addTagsToOrder($local->pancake_order_id, $missingTags->all(), 180);
                    $reapplied = collect($results)->filter()->keys();
                    if ($reapplied->isNotEmpty()) {
                        $repaired[] = 'tag(s) "' . $reapplied->implode('", "') . '"';
                    }
                }
            }

            if (!empty($repaired)) {
                $corrected++;
                $lead = \App\Models\Lead::where('pancake_order_id', $local->pancake_order_id)->first();
                if ($lead) {
                    \App\Models\LeadActivity::log(
                        $lead, 'tag_reconciled',
                        'Restored ' . implode(' and ', $repaired) . ' lost to a direct Pancake edit.',
                        null
                    );
                }
                $this->line("  Restored on #{$local->pancake_order_id}: " . implode(', ', $repaired));
            }
        }

        return [$checked, $corrected];
    }

    /**
     * Second pass, separate from the Cancelled/Deleted-status sweep above: an
     * order can carry a stale upsell tag while still very much ACTIVE (not
     * void at all) — the add-on item itself was removed or never added, while
     * the order kept shipping normally. SyncTodayOrders' own sync only
     * re-examines an order when Pancake's updated_at for it falls in whatever
     * window that sync run targets; an old, closed order whose updated_at
     * never changes again would otherwise stay wrong forever once its window
     * has passed (confirmed in production: 87 such orders going back to April,
     * ₱68,389 of overcounted upsell revenue, none of them Cancelled/Deleted —
     * "Fix Now"'s existing pass above would never have touched any of them).
     *
     * Bounded to a small, precise local candidate set first (is_upsell=true,
     * product and base_product identical — the structural signature this bug
     * always leaves, see Order::remainingItemIsJustTheBase()'s docblock) so
     * this stays cheap enough to run as part of the daily schedule, not just
     * a one-off manual pass: only genuine suspects get an individual live
     * Pancake lookup, not every upsell order in the window.
     *
     * is_returned_upsell candidates included (2026-08-11, corrected — this
     * pass originally only checked is_upsell/is_restocking_upsell). Real
     * production case, Mariel/Aug 1, order #1340590: tagged "Upsell TSD
     * (Ear Relief Balm)" but the live order's sole remaining item is
     * "AudiCure" (the base) — the exact remainingItemIsJustTheBase() stale-
     * tag pattern this pass already catches for is_upsell rows, just never
     * checked for is_returned_upsell ones, so an order that was NEVER a
     * genuine surviving upsell stayed counted as one indefinitely. Same
     * root cause as the is_restocking_upsell fix above (2026-08-07,
     * order #1342174) — a third structural bucket sharing this exact bug,
     * just not caught until specifically dug into.
     */
    private function reconcileStaleUpsellTags(string $apiKey, string $shopId, Carbon $from, Carbon $to): array
    {
        // is_restocking_upsell/is_returned_upsell candidates alongside
        // is_upsell ones: the same stale-tag bug hits a Restocking or
        // Returned/Returning order just as easily (each has its own
        // isolated amount column — restocking_upsell_amount/
        // returned_upsell_amount — instead of amount, but the structural
        // signature, and the fix, are the same). Confirmed live, order
        // #1342174 (2026-08-07, restocking) and #1340590 (2026-08-11,
        // returned): both had their only items-history event be a genuine
        // addon being added then removed, tagged in a way
        // remainingItemIsJustTheBase() alone couldn't recognize (see that
        // check's own call site below).
        // whereColumn('product', 'base_product') OR a note that says so
        // (2026-09-11, real production order #1366186) — the structural
        // product===base_product filter is a cost-control narrowing (this
        // pass runs on a schedule; only genuine suspects get an individual
        // live Pancake lookup below), but a note-only cancellation can leave
        // `product` correctly naming a real add-on with `base_product`
        // untouched — the item list itself never changed, only a human
        // typed "cancelled upsell" into the Note field. Filtering on
        // note/note_print being non-null is free (local columns, no extra
        // API cost at this stage) and catches that shape too, still without
        // scanning every upsell order in the window.
        $activeCandidates = Order::where(fn ($q) => $q->where('is_upsell', true)
                ->orWhere('is_restocking_upsell', true)
                ->orWhere('is_returned_upsell', true))
            ->where('is_cancelled_upsell', false)
            ->where(fn ($q) => $q->whereColumn('product', 'base_product')
                ->orWhereNotNull('note')
                ->orWhereNotNull('note_print'))
            ->whereNotNull('product')
            ->whereBetween('pancake_created_at', [$from, $to])
            ->get();

        // Canceled orders (explicit follow-up request, 2026-09-03: "TSA
        // added product like their upsell and then later on the upsell will
        // be deleted but the order will be proceed like that") — a Canceled
        // order's is_upsell/is_restocking_upsell/is_returned_upsell are
        // ALWAYS false (SyncTodayOrders forces them false for any
        // VOID_STATUSES row, Canceled included), so the query above can
        // structurally never find one — confirmed live, 2026-09-03: 319 real
        // Canceled orders carry a genuine upsell tag with every upsell flag
        // false, meaning they've never once been checked by this
        // reconciliation and would count at FULL order value toward
        // Dashboard's Total Cancelled Orders even when the real story is "an
        // add-on was added then removed, the base order proceeded" — exactly
        // what is_cancelled_upsell/Order::isBroadRealUpsell() exists to
        // exclude. is_upsell false is enough here (no need to also check the
        // other two flags — a Canceled order can never have them true at
        // all), and there is no product===base_product precondition on this
        // branch: a Canceled order's `product`/`base_product` were computed
        // AS IF it were never an upsell at all (see extractUpsellProduct()'s
        // own $index=0 default), so requiring them to match here would
        // exclude every genuine candidate rather than narrow to real ones —
        // the tag check plus $isStale below is what actually decides.
        $cancelledCandidates = Order::where('status_code', 6)
            ->where('is_upsell', false)
            ->where('is_cancelled_upsell', false)
            ->whereBetween('pancake_created_at', [$from, $to])
            ->get()
            ->filter(fn (Order $o) => Order::hasUpsellTag($o->raw_tags ?? []));

        $candidates = $activeCandidates->merge($cancelledCandidates);

        $checked   = 0;
        $corrected = 0;

        foreach ($candidates as $local) {
            $checked++;

            // try/catch, not just ->successful(): a connection-level failure
            // (timeout, DNS blip) THROWS instead of returning a response —
            // confirmed live (2026-08-10), an uncaught ConnectionException
            // for ONE candidate (order #1341832, cURL error 28 after 15s)
            // crashed this entire "Fix Now" run as a fatal 500, discarding
            // every other candidate's correction along with it. Each
            // candidate is independent (unlike the sequential page-fetch
            // above, where a failure genuinely does invalidate the rest of
            // that pass) — so the correct recovery here is skip-and-continue,
            // not abort-everything: this one stays uncorrected, safe to
            // pick up again next run, while every other candidate still
            // gets checked.
            try {
                $response = Http::withHeaders(['Accept' => 'application/json'])->timeout(15)
                    ->get("https://pos.pages.fm/api/v1/shops/{$shopId}/orders/{$local->pancake_order_id}", ['api_key' => $apiKey]);
            } catch (\Throwable $e) {
                $this->warn("  Skipped #{$local->pancake_order_id}: " . $e->getMessage());
                continue;
            }

            if (!$response->successful()) continue;
            $raw = $response->json()['data'] ?? $response->json();
            if (!is_array($raw) || !isset($raw['items'])) continue;

            $tagNames = array_map(
                fn ($t) => \is_array($t) ? ($t['name'] ?? '') : (string) $t,
                $raw['tags'] ?? []
            );

            // Four independent signals catch four different shapes of the same
            // underlying bug — see each method's own doc comment for why no
            // single one covers all of them. The history-based ones only apply
            // to a currently-single-item order (same precondition the first
            // one's single-item branch already uses) — irrelevant otherwise.
            // noteSaysCancelledUpsell() is the odd one out (2026-09-11, real
            // production order #1366186): a human-typed note is authoritative
            // regardless of item shape, so it's OR'd in unconditionally rather
            // than folded into remainingItemIsJustTheBase()'s own structural
            // rule — that order's tag ("TSD UPSELL - GINSENG SERUM") literally
            // names the base product, so the single remaining GINSENG SERUM
            // item reads as "the addon is still here" to every structural
            // check, and no items-history event exists to catch either (the
            // add-on may never have been a real line item at all).
            //
            // !hasSeparateParcelTag() bug fix (2026-09-11, real production
            // order #1366269, Katherine Chua): a genuine SEPARATE PARCEL
            // order's own history NORMALLY shows only one distinct item ever
            // existed — the add-on shipped as its OWN sibling Pancake order,
            // so this order's own history never had a second item to lose in
            // the first place. historyShowsOnlyOneDistinctItemEverExisted()
            // read that as "no addon ever existed here" and wrongly flagged
            // it stale, wiping a real ₱1,550 upsell to ₱0 (is_upsell false,
            // is_cancelled_upsell true) — exactly the false-positive
            // remainingItemIsJustTheBase() was ALREADY guarded against at its
            // own call sites (SyncTodayOrders' is_cancelled_upsell,
            // extractUpsellAmount()'s own doc comment, order #1347336), but
            // this reconcile pass's two history-based checks never inherited
            // that same guard. noteSaysCancelledUpsell() is deliberately
            // EXCLUDED from this guard — an explicit "cancelled upsell" note
            // must still win even on a SEPARATE PARCEL order (a human
            // overriding the tag), the false-positive risk is specific to the
            // two structural history checks reading an expected absence as a
            // cancellation.
            $isStale = (!Order::hasSeparateParcelTag($tagNames) && (
                    Order::remainingItemIsJustTheBase($raw)
                    || (count($raw['items']) === 1 && (
                        Order::historyShowsOnlyOneDistinctItemEverExisted($raw)
                        || Order::historyShowsADifferentItemWasAddedThenRemoved($raw)
                    ))
                ))
                || Order::noteSaysCancelledUpsell($raw);
            if (!$isStale) continue;

            // A restocking/returned candidate's isolated amount lives in its
            // own column (restocking_upsell_amount/returned_upsell_amount),
            // not amount — preserve whichever one actually held it.
            $preservedAmount = match (true) {
                $local->is_restocking_upsell => (float) $local->restocking_upsell_amount,
                $local->is_returned_upsell   => (float) $local->returned_upsell_amount,
                default                       => (float) $local->amount,
            };

            $local->update([
                'is_upsell'                => false,
                'is_restocking_upsell'     => false,
                'restocking_upsell_amount' => 0,
                'is_returned_upsell'       => false,
                'returned_upsell_amount'   => 0,
                'is_cancelled_upsell'      => true,
                'cancelled_upsell_amount'  => $preservedAmount,
                'amount'                   => (float) ($raw['total_price'] ?? $raw['cod'] ?? 0),
            ]);
            $corrected++;
            $this->line("  Corrected #{$local->pancake_order_id}: stale upsell tag, add-on item was removed");
        }

        return [$checked, $corrected];
    }

    /**
     * Third pass, separate from both above — explicit request (2026-08-10):
     * "Fix Now" should also correct Total Cross-Sell Sales' actual number,
     * not just which orders count toward it. Re-verifies `amount` (the
     * isolated upsell add-on price, Order::extractUpsellAmount() — see that
     * method's own docblock for why it's never total_price) against live
     * Pancake data for every order that still counts as revenue under
     * Order::scopeRealUpsell() (is_upsell OR is_returned_upsell) in the
     * window — broader than reconcileStaleUpsellTags()'s narrow candidate
     * shape above (product===base_product), since amount drift (a price
     * edit, quantity change) can happen to any upsell, not just ones
     * matching that one structural bug signature.
     *
     * is_returned_upsell IS included here (2026-08-11, corrected from this
     * pass's original scope) — confirmed live, Mariel/Aug 1: order #1340544
     * had amount=1300 (the WHOLE order's total_price) instead of 500 (the
     * real add-on value), a genuine ₱800 overcount inherited from before
     * SyncTodayOrders::handle() computed amount correctly for a Returned/
     * Returning row at sync time (see that method's own comment on the same
     * date). This pass is what retroactively corrects orders that were
     * already synced under the old, wrong logic — the sync-time fix alone
     * only protects future syncs.
     *
     * Checks every current real-upsell order in range (this can be hundreds
     * of orders, unlike the narrow candidate set above), so this fetches
     * concurrently — same Http::pool() pattern as SyncTodayOrders' own
     * page-fetch, for the same reason: one-at-a-time here made an already-
     * slow "Fix Now" meaningfully slower for close to zero benefit, and
     * pool() already returns a failed request as a Throwable in its results
     * array instead of throwing, which is the exact resilience this loop
     * needs anyway.
     */
    private function reconcileUpsellAmounts(string $apiKey, string $shopId, Carbon $from, Carbon $to): array
    {
        $candidates = Order::where(fn ($q) => $q->where('is_upsell', true)->orWhere('is_returned_upsell', true))
            ->whereBetween('pancake_created_at', [$from, $to])
            ->get(['id', 'pancake_order_id', 'amount']);

        $checked     = 0;
        $corrected   = 0;
        $concurrency = 5;

        foreach ($candidates->chunk($concurrency) as $batch) {
            $responses = Http::pool(fn ($pool) => $batch->map(
                fn ($order) => $pool->as($order->pancake_order_id)
                    ->withHeaders(['Accept' => 'application/json'])->timeout(15)
                    ->get("https://pos.pages.fm/api/v1/shops/{$shopId}/orders/{$order->pancake_order_id}", ['api_key' => $apiKey])
            )->all());

            foreach ($batch as $local) {
                $checked++;
                $response = $responses[$local->pancake_order_id] ?? null;

                if ($response instanceof \Throwable || $response === null || !$response->successful()) {
                    $reason = $response instanceof \Throwable ? $response->getMessage() : ($response?->status() ?? 'no response');
                    $this->warn("  Skipped #{$local->pancake_order_id} (amount check): {$reason}");
                    continue;
                }

                $raw = $response->json()['data'] ?? $response->json();
                if (!is_array($raw) || !isset($raw['items'])) continue;

                $liveAmount = Order::extractUpsellAmount($raw);
                if (abs($liveAmount - (float) $local->amount) < 0.01) continue;

                $oldAmount = (float) $local->amount;
                $local->update(['amount' => $liveAmount]);
                $corrected++;
                $this->line(sprintf('  Corrected #%s amount: ₱%.2f -> ₱%.2f', $local->pancake_order_id, $oldAmount, $liveAmount));
            }
        }

        return [$checked, $corrected];
    }

    /**
     * Fifth, separate pass — root-caused live 2026-10-13, order #1375008/
     * #1375013 (Marsha Arnecilla): a Cancelled(6)/Restocking(11) order
     * carrying a genuine upsell tag whose add-on item is STILL genuinely
     * present (unlike reconcileStaleUpsellTags() above, which only fires
     * when the add-on was actually removed) can still have the wrong
     * `amount` stored — the FULL order total instead of
     * Order::extractUpsellAmount()'s isolated add-on price — whenever
     * SyncTodayOrders' own $hasUpsellTag never recognized the tag at sync
     * time in the first place. Confirmed live: both orders are flagged
     * "DUPLICATED BY LOGISTICS" in their Pancake note — SyncTodayOrders'
     * $hasUpsellTag was gated on `!$isDuplicatedByLogistics` until this
     * same date (see that file's own matching 2026-10-13 doc comment,
     * reversed alongside this pass), so neither order's
     * is_upsell_on_voided_order/is_restocking_upsell ever got set true,
     * and `amount` fell back to the raw order total (949/1,500) instead of
     * the real isolated add-on value (500 each — Rose Body Oil/Haplunas
     * Balm). Expected Income's automated Cancelled row (2026-10-13) reads
     * exactly this amount via Order::realUpsellAmount(), so this drift
     * directly inflated that figure (confirmed live: Marsha's card showed
     * 2,449.00 instead of the real 1,000.00). Scanned production: 218 real
     * orders affected in the last 90 days alone, not a one-off — the
     * sync-time fix only protects FUTURE syncs, this pass retroactively
     * corrects what's already stored, same "two-part fix" pattern as
     * reconcileUpsellAmounts() above.
     *
     * SAME-DAY FOLLOW-UP, order #1375218 (Mariel): the mirror-image bug —
     * $hasUpsellTag being false also blocked SyncTodayOrders'
     * $isCancelledUpsell from ever evaluating true (it's gated on the SAME
     * $hasUpsellTag, see that file's own $isCancelledUpsell computation),
     * so a duplicated-by-logistics order whose add-on was NEVER actually
     * present (remainingItemIsJustTheBase()=true — this order's sole
     * remaining item IS the tag's named base, "NutriLay") was ALSO never
     * flagged is_cancelled_upsell, and was instead silently counted as a
     * real ₱798 upsell. This pass now checks that FIRST, same two-
     * condition logic SyncTodayOrders itself uses — an order whose add-on
     * was never added/was removed gets excluded via is_cancelled_upsell,
     * never "corrected" into a real-upsell-worth-₱0 by the amount-isolation
     * branch below (extractUpsellAmount() itself would silently return 0.0
     * for this exact shape, which is the WRONG outcome — not a real upsell
     * at all, not a real upsell worth nothing).
     *
     * Deliberately narrower than reconcileUpsellAmounts()'s own candidate
     * set — that pass only ever looks at orders CURRENTLY flagged
     * is_upsell/is_returned_upsell=true; this pass's whole premise is
     * orders that were NEVER flagged is_upsell_on_voided_order/
     * is_restocking_upsell=true at all despite genuinely qualifying, so it
     * has to scan by status_code + a live upsell-tag check instead.
     */
    private function reconcileMissingUpsellOnVoidedFlags(string $apiKey, string $shopId, Carbon $from, Carbon $to): array
    {
        $candidates = Order::whereIn('status_code', [6, 11])
            ->where('is_upsell_on_voided_order', false)
            ->where('is_restocking_upsell', false)
            ->where('is_cancelled_upsell', false)
            ->whereBetween('pancake_created_at', [$from, $to])
            ->get(['id', 'pancake_order_id', 'status_code', 'amount', 'raw_tags'])
            ->filter(fn (Order $o) => Order::hasUpsellTag($o->raw_tags ?? []));

        $checked     = 0;
        $corrected   = 0;
        $concurrency = 5;

        foreach ($candidates->chunk($concurrency) as $batch) {
            $responses = Http::pool(fn ($pool) => $batch->map(
                fn ($order) => $pool->as($order->pancake_order_id)
                    ->withHeaders(['Accept' => 'application/json'])->timeout(15)
                    ->get("https://pos.pages.fm/api/v1/shops/{$shopId}/orders/{$order->pancake_order_id}", ['api_key' => $apiKey])
            )->all());

            foreach ($batch as $local) {
                $checked++;
                $response = $responses[$local->pancake_order_id] ?? null;

                if ($response instanceof \Throwable || $response === null || !$response->successful()) {
                    $reason = $response instanceof \Throwable ? $response->getMessage() : ($response?->status() ?? 'no response');
                    $this->warn("  Skipped #{$local->pancake_order_id} (voided-upsell check): {$reason}");
                    continue;
                }

                $raw = $response->json()['data'] ?? $response->json();
                if (!is_array($raw) || !isset($raw['items'])) continue;

                // A current live status mismatch means this order already
                // got handled (or will be) by a different pass — stay
                // scoped to exactly the shape this pass exists for.
                $liveStatus = (int) ($raw['status'] ?? -1);
                if (!in_array($liveStatus, [6, 11], true)) continue;

                // Same two-condition check SyncTodayOrders' own
                // $isCancelledUpsell computation uses (bug fix, 2026-10-13,
                // order #1375218/Mariel — the exact same sync-time gap as
                // this pass's own headline fix, just the OTHER branch of
                // the same `||` expression: $hasUpsellTag was false, so
                // $isCancelledUpsell could never evaluate true either, not
                // just is_upsell_on_voided_order). An order whose remaining
                // item IS the tag's named base (the add-on was never added
                // or was removed) is NOT a real upsell at all — it must be
                // excluded via is_cancelled_upsell, never treated as a real
                // upsell that merely needs its amount isolated (which
                // extractUpsellAmount() itself would silently return 0.0
                // for here, still leaving is_upsell_on_voided_order=true —
                // "a real upsell worth ₱0" instead of "not a real upsell
                // at all", the wrong outcome for a Cancelled row that must
                // never count it).
                $tagNames = array_map(fn ($t) => \is_array($t) ? ($t['name'] ?? '') : (string) $t, $raw['tags'] ?? []);
                $isStaleCancelledUpsell = (Order::remainingItemIsJustTheBase($raw) && !Order::hasSeparateParcelTag($tagNames))
                    || Order::noteSaysCancelledUpsell($raw);

                if ($isStaleCancelledUpsell) {
                    $local->update([
                        'is_cancelled_upsell' => true,
                        'is_upsell' => false,
                        'is_upsell_on_voided_order' => false,
                        'is_restocking_upsell' => false,
                        'restocking_upsell_amount' => 0,
                    ]);
                    $corrected++;
                    $this->line("  Corrected #{$local->pancake_order_id}: not a real upsell (add-on never present/removed), excluded via is_cancelled_upsell");
                    continue;
                }

                $isolatedAmount = Order::extractUpsellAmount($raw);
                $oldAmount = (float) $local->amount;
                if (abs($isolatedAmount - $oldAmount) < 0.01) continue;

                $local->update(array_merge(
                    ['amount' => $isolatedAmount],
                    $liveStatus === 11
                        ? ['is_restocking_upsell' => true, 'restocking_upsell_amount' => $isolatedAmount]
                        : ['is_upsell_on_voided_order' => true]
                ));
                $corrected++;
                $this->line(sprintf('  Corrected #%s amount: ₱%.2f -> ₱%.2f (isolated the upsold add-on)', $local->pancake_order_id, $oldAmount, $isolatedAmount));
            }
        }

        return [$checked, $corrected];
    }
}
