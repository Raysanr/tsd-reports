<?php

namespace App\Models;

use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected $fillable = [
        'pancake_order_id',
        'customer_phone',
        'province',
        'returned_reason',
        'courier_reason',
        'failed_days',
        'team',
        'tsa_name',
        'disposition',
        'product',
        'base_product',
        'bundle_description',
        'pancake_product_ids',
        'amount',
        'raw_tags',
        'app_added_tags',
        'app_note',
        'app_note_print',
        'app_shipping_address',
        'is_upsell',
        'is_cancelled_upsell',
        'cancelled_upsell_amount',
        'is_returned_upsell',
        'returned_upsell_amount',
        'is_restocking_upsell',
        'restocking_upsell_amount',
        'excluded_upsell_seller',
        'note',
        'note_print',
        'is_duplicated_by_logistics',
        'is_upsell_on_voided_order',
        'status_code',
        'pancake_created_at',
        'pancake_inserted_at',
        'pancake_updated_at',
        'synced_at',
    ];

    protected $casts = [
        'raw_tags'                => 'array',
        'app_added_tags'          => 'array',
        'app_shipping_address'    => 'array',
        'pancake_product_ids'     => 'array',
        'is_upsell'               => 'boolean',
        'is_cancelled_upsell'     => 'boolean',
        'is_returned_upsell'      => 'boolean',
        'is_restocking_upsell'    => 'boolean',
        'excluded_upsell_seller'  => 'boolean',
        'is_duplicated_by_logistics' => 'boolean',
        'is_upsell_on_voided_order' => 'boolean',
        'amount'                  => 'decimal:2',
        'cancelled_upsell_amount' => 'decimal:2',
        'returned_upsell_amount'  => 'decimal:2',
        'restocking_upsell_amount' => 'decimal:2',
        'pancake_created_at'      => 'datetime',
        'pancake_inserted_at'     => 'datetime',
        'pancake_updated_at'      => 'datetime',
        'synced_at'               => 'datetime',
    ];

    /**
     * Records that THIS app successfully wrote $tagNames to the real
     * Pancake order — a durable local record, separate from raw_tags
     * (which just mirrors Pancake's current live state and gets
     * overwritten by every sync run). Root-caused via /systematic-
     * debugging, explicit report 2026-09-18: "hannah just added upsell
     * tsd tag but it is not reflecting to the pos ... when reloads the
     * page it is gone again" — confirmed live that a tag this app
     * correctly wrote can later be silently lost when someone edits the
     * same order directly in Pancake POS from a stale snapshot. This
     * app can't prevent that human edit, but SyncTodayOrders::
     * reconcileAppAddedTags() (see its own doc comment) uses this record
     * to detect the loss and re-apply the tag automatically. Called from
     * every successful tag-write path: LeadController::addTag(),
     * addUpsell() (via PancakeOrderTagApi::addUpsellItem()'s own upsell
     * tag), and tagTsaOnPancakeOrder() (disposition/TSA tags). Never
     * removes a tag from this record on its own — see
     * untrackAppAddedTag() for the deliberate removal path (a TSA
     * explicitly clicking "×" on a tag), so an untracked external
     * removal doesn't get silently re-added forever.
     */
    public function trackAppAddedTags(array $tagNames): void
    {
        $tagNames = array_values(array_filter($tagNames, fn ($t) => trim((string) $t) !== ''));
        if (empty($tagNames)) {
            return;
        }

        $this->update(['app_added_tags' => collect($this->app_added_tags ?? [])
            ->merge($tagNames)
            ->unique(fn ($t) => strtolower($t))
            ->values()
            ->all()]);
    }

    /** Removes $tagName from the app_added_tags record — called when a TSA
     *  explicitly removes a tag via removeTag() (LeadController), so
     *  reconcileAppAddedTags() never re-applies a tag someone deliberately
     *  took off, only one that vanished WITHOUT this app's own knowledge. */
    public function untrackAppAddedTag(string $tagName): void
    {
        $remaining = collect($this->app_added_tags ?? [])
            ->reject(fn ($t) => strcasecmp(trim($t), trim($tagName)) === 0)
            ->values()
            ->all();

        if ($remaining !== ($this->app_added_tags ?? [])) {
            $this->update(['app_added_tags' => $remaining]);
        }
    }

    /** Pancake's numeric order status → display label. Source: api-docs.pancake.vn/openapi.json,
     *  components.schemas.Order.properties.status (enum / x-enum-descriptions). */
    public const STATUS_LABELS = [
        0  => 'New',
        17 => 'Waiting for confirmation',
        11 => 'Restocking',
        12 => 'Wait for printing',
        13 => 'Printed',
        20 => 'Purchased',
        1  => 'Confirmed',
        8  => 'Packaging',
        9  => 'Waiting for pick up',
        2  => 'Shipped',
        3  => 'Received',
        16 => 'Collected money',
        4  => 'Returning',
        15 => 'Partial return',
        5  => 'Returned',
        6  => 'Canceled',
        7  => 'Deleted recently',
    ];

    /** Statuses treated as terminal/void — never counted as a confirmed sale. */
    public const VOID_STATUSES = [4, 15, 5, 6, 7, 11];

    /** 6 = Canceled, 7 = Deleted recently — the order no longer exists in Pancake
     *  at all (unlike Restocking/Returning/Returned, which Pancake still lists as
     *  real orders). A synced row can go stale here: TSD Reports only re-syncs an
     *  order when its own updated_at falls inside a later sync window, so a row
     *  deleted in Pancake after being synced keeps its last-known live status
     *  forever unless something re-fetches it. Counting these as leads produced
     *  phantom leads that inflated the Leads Report above Pancake's own order
     *  count (confirmed live: orders 1332068/1332209/1332122 showed status 7 in
     *  Pancake's API while still sitting as Restocking/New locally) — see
     *  ProductPerformance::tally(), which excludes these before counting anything. */
    public const DELETED_STATUSES = [6, 7];

    /** Statuses where the order has already reached its final real-world outcome —
     *  delivered, returned, or canceled — so there's nothing left for a TSA to call
     *  about. Root-caused 2026-08-26: LogoutLeadRedistributor was handing a logged-
     *  out TSA's ENTIRE uncalled backlog to teammates, including leads whose real
     *  Pancake order had already resolved on its own days earlier (e.g. #1347621,
     *  #1347619 — RECEIVED/RETURNED/RETURNING/CANCELED) — the redistribution reset
     *  their assigned_at to "now," which made them reappear at the top of the
     *  receiving TSA's Overdue queue looking urgent, even though calling them back
     *  would accomplish nothing. Deliberately NOT the same set as VOID_STATUSES:
     *  that one is scoped to revenue counting and includes Awaiting stock (11),
     *  which is still very much worth a TSA's call — this one is scoped to "is
     *  there any reason left to hand this lead to someone," which Awaiting stock
     *  still has and Received/Returned/Canceled/etc. don't.
     *
     *  20 (Purchased) added 2026-09-15: root-caused live from a real report
     *  ("look at this it is catered but it is redistributed to marsha") — Gemma
     *  De Guzman fully worked order #1368220 (added a real upsell, updated
     *  delivery, tagged it, and moved its Pancake status to "Ordered") but never
     *  logged a Lead-level disposition, so Lead.status stayed 'assigned'; when
     *  she logged out an hour later, LogoutLeadRedistributor treated it as
     *  untouched backlog and handed it to Marsha because status_code 20 wasn't
     *  in this list. Same logic as the others here: once an order is Purchased,
     *  there's nothing left for anyone else to call about. */
    public const RESOLVED_STATUSES = [3, 4, 15, 5, 6, 7, 16, 20];

    /** Legacy disposition value for a swept, never-claimed lead — the tag Pancake's
     *  nightly sweep applied through 2026-07-17. The team stopped applying any
     *  replacement tag starting 2026-07-21 (confirmed with the supervisor): an
     *  unprocessed lead is now identified the same way Pancake's own order-tag
     *  filter finds one — by having NO tag at all — rather than by a specific tag
     *  name. This constant only still matters for old rows that already have
     *  'UNCATERED LEADS' stored as their disposition, so that history doesn't
     *  silently change; see ProductPerformance::tally()'s excess count, which
     *  counts a TSA-less order as Excess when EITHER this legacy disposition is
     *  set OR raw_tags is completely empty. */
    public const EXCESS_DISPOSITIONS = ['UNCATERED LEADS'];

    /** Not-yet-a-sale statuses: 0 = New, 17 = Waiting for confirmation. Still a raw/open
     *  lead the customer hasn't committed to — excluded from "realized sales" alongside
     *  VOID_STATUSES. Everything else (Confirmed, Purchased, Packaging, Shipped, Received,
     *  Collected money, …) counts as a sold order. */
    public const PENDING_STATUSES = [0, 17];

    /** Statuses that are NOT a realized sale (open leads + voided/returned). */
    public const NON_SALE_STATUSES = [0, 17, 4, 15, 5, 6, 7, 11];

    public function getStatusLabelAttribute(): ?string
    {
        return self::STATUS_LABELS[$this->status_code] ?? null;
    }

    /** Every status_code this app knows about, rendered as a colored pill — used by
     *  Call Tracker's Leads tab Status column (explicit request, 2026-08-22: mirror
     *  Pancake POS's own Status control) to show whatever the order's CURRENT status
     *  actually is, which can be any of these, not just the assignable subset below.
     *  'color' is a Tailwind color name resolved to bg-*-100/dark:bg-*-900 text-*-700/
     *  dark:text-*-400 classes by the view, same badge convention already used
     *  throughout this app (e.g. leads/_table.blade.php's own called/assigned/
     *  unassigned pills). */
    public const STATUS_PILL = [
        0  => ['label' => 'New',                     'color' => 'slate'],
        17 => ['label' => 'Waiting for confirmation', 'color' => 'amber'],
        11 => ['label' => 'Awaiting stock',           'color' => 'amber'],
        12 => ['label' => 'Awaiting print',           'color' => 'sky'],
        13 => ['label' => 'Printed',                  'color' => 'sky'],
        20 => ['label' => 'Ordered',                  'color' => 'indigo'],
        1  => ['label' => 'Confirmed',                'color' => 'blue'],
        8  => ['label' => 'Packing',                  'color' => 'purple'],
        9  => ['label' => 'Pending shipment',          'color' => 'violet'],
        2  => ['label' => 'Shipped',                  'color' => 'teal'],
        3  => ['label' => 'Received',                 'color' => 'emerald'],
        16 => ['label' => 'Collected money',          'color' => 'emerald'],
        4  => ['label' => 'Returning',                'color' => 'orange'],
        15 => ['label' => 'Partial return',           'color' => 'orange'],
        5  => ['label' => 'Returned',                 'color' => 'red'],
        6  => ['label' => 'Canceled',                 'color' => 'red'],
        7  => ['label' => 'Deleted recently',         'color' => 'slate'],
    ];

    /** The exact set of statuses a TSA can change an order TO from Call Tracker's Leads
     *  tab, in the same order Pancake POS's own Status dropdown showed them (screenshot,
     *  2026-08-22). Deliberately NOT every code STATUS_PILL knows about: Pancake's own
     *  dropdown only offered this subset for a New order (not Received/Collected money/
     *  Returning/Partial return/Returned), and New (0) itself is Pancake's own starting
     *  state, never something a TSA picks TO. Two rows from that screenshot are left out
     *  entirely — "Prioritize order" and "Create duplicate" aren't order statuses at all
     *  (no status_code maps to either), they're separate actions on Pancake's own order
     *  detail page. */
    public const STATUS_ASSIGNABLE = [11, 12, 13, 20, 1, 8, 9, 2, 6, 7];

    /**
     * True when a warehouse/logistics duplicate created a second order for
     * the same real lead — confirmed live (2026-08-22): Pancake staff flag
     * these by writing "DUPLICATED BY LOGISTICS" into the order's note_print
     * ("For printing") field (215 such orders found in the shop's recent
     * history, all counted as real leads despite being a duplicate of an
     * already-counted order). Checks note too, not just note_print — same
     * phrase confirmed to sometimes land in whichever free-text field a
     * staff member happened to type into, and checking both costs nothing.
     * Single source of truth for both SyncTodayOrders (sync-time) and
     * BackfillDuplicatedByLogistics (a one-off reconcile pass over orders
     * already synced before this check existed) — same "one shared check,
     * not hand-copied" reasoning as hasUpsellTag() below.
     */
    public static function isDuplicatedByLogistics(array $raw): bool
    {
        $text = strtoupper(($raw['note'] ?? '') . ' ' . ($raw['note_print'] ?? ''));
        // Whitespace collapsed before matching — root-caused live, 2026-09-16,
        // real order #1367841: its note read "HIGH RTS \r\nDUPLICATED BY
        // LOGISTICS" with a line break before the phrase and two spaces
        // between "BY" and "LOGISTICS", both of which broke the old exact
        // single-space match, so a genuinely-duplicated order kept counting
        // toward Excess Leads. Same "don't trust a human-typed field to use
        // exactly one space everywhere" lesson as PancakeOrderTagApi's own
        // trim() fix for tag names.
        $text = preg_replace('/\s+/', ' ', $text);
        return str_contains($text, 'DUPLICATED BY LOGISTIC');
    }

    /** Logistics staff whose own orders are re-created duplicates/cancels of
     *  a customer's real order, never a real new lead to call — explicit
     *  report, 2026-09-28, real production orders #1373293/#1373292/
     *  #1373288/#1373287, all created by AJ Dela Cruz. Confirmed live via
     *  #1373292's own Pancake detail: "creator" is AJ Dela Cruz, its Note
     *  reads "9-28- Nacancel ni encoder kya na duplicate" (Tagalog: "the
     *  encoder cancelled it because it's already a duplicate"), and its
     *  Customers panel already shows Pancake's own "Duplicate" flag — a
     *  genuine duplicate, just never caught by isDuplicatedByLogistics()
     *  above because that only matches the literal note phrase "DUPLICATED
     *  BY LOGISTIC", which this order's own informal note never contains.
     *  Matching the order's *creator* instead of note text is more direct
     *  for this specific case (these two logistics staff's own orders are
     *  never real leads regardless of exactly how they happened to phrase
     *  the note that day) and doesn't depend on a free-text phrase being
     *  typed consistently. Ralph Cruz included per the same 2026-09-19
     *  report that first named both of them (see isDuplicatedByLogistics()
     *  above's own history) — same two logistics staff, same reasoning.
     *  Matched case-insensitively against creator.name, not creator_id —
     *  no staff id was available to key off at the time this was written;
     *  revisit with an id-based match if a name ever collides or changes. */
    private const LOGISTICS_STAFF_NAMES = ['AJ DELA CRUZ', 'RALPH CRUZ'];

    public static function isCreatedByLogisticsStaff(array $raw): bool
    {
        $creatorName = strtoupper(trim($raw['creator']['name'] ?? ''));
        return $creatorName !== '' && in_array($creatorName, self::LOGISTICS_STAFF_NAMES, true);
    }

    /** Orders whose Pancake order source is "Quick add" are never a lead to
     *  distribute — explicit request, 2026-10-29. Read from the order's own
     *  source name (order_sources_name, or order_sources as a list of
     *  {name}, the shape Pancake's order history uses); matched with spaces,
     *  dashes and case stripped so "Quick add" / "Quick-Add" / "QUICKADD"
     *  all count — same "don't trust exact spacing" lesson as
     *  isDuplicatedByLogistics() above. */
    public static function isQuickAdd(array $raw): bool
    {
        $names = [$raw['order_sources_name'] ?? null];
        if (is_array($raw['order_sources'] ?? null)) {
            foreach ($raw['order_sources'] as $source) {
                $names[] = is_array($source) ? ($source['name'] ?? null) : $source;
            }
        }

        foreach ($names as $name) {
            if (is_string($name) && str_contains(preg_replace('/[^A-Z]/', '', strtoupper($name)), 'QUICKADD')) {
                return true;
            }
        }

        // A "Quick add" product line (typed in by hand in POS, not picked
        // from the catalog) on an otherwise normal-source order — real
        // production order #1385734, source "Online", 2026-10-29. Such a
        // line carries product_id/variation_id keys but both are empty;
        // only counted when Pancake actually sent the keys, so an item
        // payload that just omits them isn't mistaken for one.
        foreach ($raw['items'] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (!empty($item['is_quick_add']) || !empty($item['quick_add'])) {
                return true;
            }
            if (array_key_exists('product_id', $item) && array_key_exists('variation_id', $item)
                && empty($item['product_id']) && empty($item['variation_id'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Root-caused 2026-09-11, real production order #1366186: a TSA typed
     * "cancelled upsell" directly into Pancake's Note field for an order
     * whose upsell tag literally names the BASE product ("TSD UPSELL -
     * GINSENG SERUM" on an order whose only remaining line item IS Ginseng
     * Serum) — remainingItemIsJustTheBase()'s single-name-dash branch reads
     * that as "the addon is still here" (tag name matches the item name),
     * so the structural is_cancelled_upsell detection below can never catch
     * it: nothing about the item list, tags, or status_code ever changes
     * for this exact mistagging shape. Confirmed still counting toward her
     * upsell total after a full manual Sync Health reconcile — resyncing
     * re-derives the same structural "not stale" answer every time, since
     * the underlying live Pancake data genuinely has no structural signal
     * of cancellation. Only the human-typed note carries that fact.
     *
     * This was already the DOCUMENTED example for is_cancelled_upsell
     * itself (see DashboardController's own "Cancelled Upsells" KPI
     * comment, order #1362700 — "internal note literally reads 'cancelled
     * upsell'") — the note was long known to be the human signal, but
     * nothing ever actually read it as an input; isDuplicatedByLogistics()
     * above is the only other place this app reads note text at all, same
     * pattern reused here. Tolerant of "CANCELLED"/"CANCELED" the same way
     * hasSeparateParcelTag()'s SEP[EA]RATE regex tolerates that spelling
     * split — a plain literal match would silently miss the single-L
     * spelling.
     */
    public static function noteSaysCancelledUpsell(array $raw): bool
    {
        $text = strtoupper(($raw['note'] ?? '') . ' ' . ($raw['note_print'] ?? ''));

        if (!preg_match('/CANCEL(?:L)?ED\s+UPSELL/', $text, $match, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        // Root-caused 2026-10-13, real production order #1377777: ops staff
        // typed "cancelled upsell" in the note, then a LATER line from a
        // different staff member (added as a follow-up, same note field)
        // retracted it — "I-DISREGARD NA ITO DAHIL NA PROCEED NA ANG ORDER
        // NI CS W/ UPSELL" ("disregard this, the order with the upsell did
        // proceed after all"). Since this flag is recomputed fresh from
        // Pancake's live note text on every sync, the stale cancellation
        // phrase kept re-matching forever with no way for the correction to
        // ever take effect. Only a disregard phrase appearing AFTER the
        // cancellation phrase counts — a disregard typed BEFORE it would
        // read backwards (disregarding something not yet mentioned).
        $afterCancelText = substr($text, $match[0][1] + strlen($match[0][0]));
        if (preg_match('/\bDISREGARD\b/', $afterCancelText)) {
            return false;
        }

        return true;
    }

    /** SH Naturals' own per-product upsell-trigger tag names that don't
     *  satisfy hasUpsellTag()'s "UPSELL"+"TSD" adjacency regex below —
     *  either word missing entirely, or (like "CANPRO OIL UPSELL") one
     *  present without the other. Explicit request, 2026-08-24, after two
     *  real confirmed gaps: Mariel's SINUXYL "Relief Bundle" upsells
     *  (tagged "Sinuxyl Relief Bundle Instructions" in production) and a
     *  real CanPro Guyabano Oil upsell tagged plain "CANPRO OIL UPSELL" —
     *  neither ever counted. Each tag alone means "TSD upsold this," same
     *  intent as every UPSELL-TSD-prefixed tag, just a different naming
     *  convention Pancake/the TSA team happened to use for that product
     *  line. Matched as a normalized (uppercase, non-alphanumeric
     *  stripped) substring in hasUpsellTag() below so real-world
     *  punctuation/suffix drift never breaks it — only the core phrase has
     *  to be present. Kept short and product-specific on purpose: a bare
     *  product name (e.g. "SINUXYL INHALER") is deliberately NOT listed
     *  here even though the TSA lead's own list mentions it, because that
     *  one's real tag ("TSD UPSELL SINUXYL INHALER") already matches the
     *  regex below — adding it again as a bare substring would just add
     *  false-positive risk (matching a plain "Sinuxyl Inhaler" product tag
     *  on a non-upsell order) for zero gain in what it actually catches. */
    private const NAMED_UPSELL_TAG_PHRASES = [
        'SINUXYL RELIEF BUNDLE',
        'CANPRO OIL UPSELL',
    ];

    /** True if any tag matches "UPSELL TSD"/"TSD UPSELL" (case-insensitive)
     *  or one of NAMED_UPSELL_TAG_PHRASES above — the tag marking a real
     *  upsell/cross-sell add-on, distinct from "Follow up - Upsell" (a
     *  disposition, not a new upsell). Single source of truth for
     *  SyncTodayOrders' is_upsell detection at sync time AND
     *  ProductPerformance::tally()'s catered-count check — the latter reads
     *  raw tag text directly instead of trusting the stored is_upsell
     *  column alone, because that column is deliberately forced false for a
     *  Restocking/void-status order even when it genuinely carries this
     *  tag (confirmed in production: an AudiCure order sitting in
     *  Restocking, tagged "Upsell TSD (Ear Relief Balm)", counted as
     *  neither a real disposition nor an upsell — invisible as Catered
     *  work that clearly happened). */
    /** Which Expected Income TikTok card (ExpectedIncomeTiktokEntry::CARDS
     *  key) an order belongs to, from its "TIKTOK UPSELL -NATUREVA" /
     *  "TIKTOK UPSELL -SH NATURALS" POS tag, or null for a regular order
     *  (explicit request, 2026-10-14: "when there's tiktok upsell it the
     *  tiktok filter will be fall of data / so the tiktok will be automated
     *  too"). Spacing/dash-insensitive — compared alphanumerics only. */
    public static function tiktokCardKey(array $tagNames): ?string
    {
        foreach ($tagNames as $tag) {
            $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $tag));
            if (!str_starts_with($normalized, 'TIKTOKUPSELL')) continue;
            if (str_contains($normalized, 'NATUREVA')) return ExpectedIncomeTiktokEntry::CARD_NATUREVA;
            if (str_contains($normalized, 'SHNATURALS')) return ExpectedIncomeTiktokEntry::CARD_SH_NATURALS;
        }

        return null;
    }

    public static function isTiktokUpsell(self $order): bool
    {
        return self::tiktokCardKey($order->raw_tags ?? []) !== null;
    }

    /** Drops TikTok-tagged orders from a regular (non-TikTok) order set —
     *  every Data Management page counts them on the TikTok cards instead,
     *  never on a real product/team/TSA figure, so they're never counted
     *  twice. */
    public static function withoutTiktokUpsells(\Illuminate\Support\Collection $orders): \Illuminate\Support\Collection
    {
        return $orders->reject(fn (self $o) => self::isTiktokUpsell($o))->values();
    }

    /** The product an upsell tag names — "TSD UPSELL - X" / "UPSELL TSD -
     *  BASE + ADDON" give X / BASE (an add-on's revenue belongs on its
     *  base product's column, same rule as ProductPerformance::
     *  matchingOrders()), "UPSELL TSD (X)" gives X. Null when no such tag. */
    public static function upsellTagProductName(array $tagNames): ?string
    {
        foreach ($tagNames as $tag) {
            if (preg_match('/(?:UPSELL\s+TSD|TSD\s+UPSELL)\s*-\s*(.+)/i', (string) $tag, $m)) {
                $first = trim(explode('+', $m[1])[0]);
                if ($first !== '') return $first;
            }
            if (preg_match('/UPSELL\s+TSD\s*\(([^)]+)\)/i', (string) $tag, $m)) {
                return trim($m[1]);
            }
        }

        return null;
    }

    public static function hasUpsellTag(array $tagNames): bool
    {
        foreach ($tagNames as $tag) {
            if (preg_match('/\bUPSELL\s+TSD\b|\bTSD\s+UPSELL\b/i', $tag)) {
                return true;
            }

            $normalizedTag = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $tag));
            foreach (self::NAMED_UPSELL_TAG_PHRASES as $phrase) {
                $normalizedPhrase = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $phrase));
                if ($normalizedPhrase !== '' && str_contains($normalizedTag, $normalizedPhrase)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Explicit request (2026-08-13): a real Pancake tag (not the free-text
     *  "note" field some orders already carry a version of, e.g. "SEPERATE
     *  PARCEL TSD") marking an order as one of several parcels from the same
     *  customer/same call — e.g. a base product and an upsell add-on that
     *  had to ship as two separate Pancake orders. Tolerates the
     *  SEPARATE/SEPERATE misspelling already seen in production notes, same
     *  spirit as hasUpsellTag()'s own word-order tolerance. See
     *  LinkSeparateParcelOrders, which uses this to find sibling orders (same
     *  customer_phone, same calendar day) and fill in a missing tsa_name/team
     *  from whichever sibling DOES have one — never overwrites an order that
     *  already has its own attribution. */
    public static function hasSeparateParcelTag(array $tagNames): bool
    {
        foreach ($tagNames as $tag) {
            if (preg_match('/\bSEP[EA]RATE\s+PARCEL\b/i', $tag)) {
                return true;
            }
        }
        return false;
    }

    /** SEPARATE PARCEL by tag OR by the order's own note (explicit request,
     *  2026-10-15, order #1381155, Marisol: "separate parcel" typed only in
     *  the Internal note, tags MARISOL / NUTRILAY / "UPSELL TSD - NUTRILAY +
     *  NUTRIGAIN" — it landed on no product column at all). Used for
     *  PRODUCT ATTRIBUTION only (ProductPerformance, Tally Checker); the
     *  sync's upsell/amount logic still keys off the tag alone, so a note
     *  never turns a non-upsell order into an upsell. */
    public static function isSeparateParcel($order): bool
    {
        return self::hasSeparateParcelTag($order->raw_tags ?? [])
            || (bool) preg_match('/\bSEP[EA]RATE\s+PARCEL\b/i', ($order->note ?? '') . ' ' . ($order->note_print ?? ''));
    }

    /** is_upsell alone undercounts: SyncTodayOrders resets it to false once a
     *  genuine upsell is later returned/cancelled in Pancake (is_returned_upsell
     *  is set instead, preserving that it WAS a real upsell — see that flag's own
     *  doc comment). Confirmed live (2026-08-07): Gemma showed 18 upsells on the
     *  Dashboard's TSA Leaderboard for a date real Pancake POS and the logistics
     *  system both counted as 20 — the 3-order gap was exactly her returned
     *  upsells that day. TsaPerformanceController::buildRow() and
     *  ProductPerformance::tally() already had this right; this is the single
     *  shared definition every other "how many/how much did this TSA/team
     *  upsell" query should use instead of re-deriving its own is_upsell-only
     *  version and quietly drifting out of sync with Pancake again. Deliberately
     *  does NOT also fold in ProductPerformance's tag-fallback branch (catches a
     *  genuinely different, rarer case — an order with an upsell tag but neither
     *  flag set — and that fallback has its own known edge case letting a
     *  Restocking-status order slip through, so it isn't safe to blindly copy
     *  here). Use realUpsell()/scopeRealUpsell() for a query builder, this for
     *  an already-fetched Order/Collection.
     *
     *  Also includes is_upsell_on_voided_order (2026-08-22) — a Canceled-
     *  status order (Pancake status_code 6) whose upsell genuinely happened,
     *  confirmed live on order #1353632. Deliberately scoped to Canceled
     *  only, not every VOID_STATUSES code: Deleted-recently (7) means the
     *  order no longer exists in Pancake at all (see VOID_STATUSES' own doc
     *  comment), and Partial-return (15) has no confirmed real-world case
     *  yet — extend this the same evidence-first way if one turns up. */
    public static function isRealUpsell(self $order): bool
    {
        return $order->is_upsell || $order->is_returned_upsell || $order->is_upsell_on_voided_order;
    }

    /** Query-builder counterpart to isRealUpsell() above — same definition,
     *  usable directly in a ->where()/->sum()/->count() chain instead of having
     *  to ->get() first just to filter in PHP. */
    public function scopeRealUpsell($query)
    {
        return $query->where(fn ($q) => $q->where('is_upsell', true)
            ->orWhere('is_returned_upsell', true)
            ->orWhere('is_upsell_on_voided_order', true));
    }

    /**
     * The "broad" real-upsell definition isRealUpsell()'s own doc comment
     * deliberately excludes — is_upsell OR is_returned_upsell, PLUS a bare
     * Order::hasUpsellTag($raw_tags) tag-text fallback for an order whose
     * is_upsell was forced false purely by VOID_STATUSES (e.g. a genuinely
     * tagged upsell sitting in Restocking status). Centralized here
     * (2026-08-21) — this exact closure used to be hand-copied in
     * ProductPerformance::tally(), ProductPerformance::ordersForColumn(),
     * and TsaPerformanceController's per-TSA breakdown, each commented
     * "kept in sync by hand"; the excluded_upsell_seller gate below
     * (root-caused same day, order #1352836 — an "UPSELL TSD - ..." tag
     * applied under a known non-TSA account, see
     * config/excluded_upsell_sellers.php) needed adding to all three at
     * once, which is exactly the drift risk those comments warned about.
     */
    public static function isBroadRealUpsell(self $order): bool
    {
        if ($order->excluded_upsell_seller) return false;

        // is_restocking_upsell (bug fix, 2026-10-14, explicit report on
        // order #1380343: Anne, Oct 13, Awaiting Stock, tagged only
        // "TIKTOK UPSELL -NATUREVA" + "SEPARATE PARCEL") — sync already
        // sets it with its full upsell-tag check (SEPARATE PARCEL included),
        // but this method only ever recovered a Restocking upsell through
        // the bare hasUpsellTag() fallback below, which doesn't recognize a
        // SEPARATE PARCEL tag — so every Awaiting Stock separate parcel was
        // invisible everywhere (Gross Sales, Cancelled, Number of Orders).
        return $order->is_upsell
            || $order->is_returned_upsell
            || $order->is_upsell_on_voided_order
            || $order->is_restocking_upsell
            // SEPARATE PARCEL counts as an upsell tag here too — same as
            // sync's own $hasUpsellTag — so a separate parcel in ANY void
            // status (Partial return 15 has no dedicated flag at all) isn't
            // silently dropped ("fix all", 2026-10-14).
            || (!$order->is_cancelled_upsell && (self::hasUpsellTag($order->raw_tags ?? []) || self::hasSeparateParcelTag($order->raw_tags ?? [])));
    }

    /** The correct isolated add-on price for a row ProductPerformance::tally()'s
     *  (and TsaPerformanceController::buildRow()'s identical) $isRealUpsell
     *  fallback branch recovers — the "known edge case" flagged in isRealUpsell()'s
     *  own doc comment above, now actually fixed. 'amount' already holds the
     *  isolated add-on price for is_upsell/is_returned_upsell rows (see
     *  SyncTodayOrders::flushOrders()), but a Restocking-status order recovered
     *  only via the bare hasUpsellTag() fallback has 'amount' sitting at the raw
     *  order total instead — the isolated figure lives in restocking_upsell_amount
     *  instead (see SyncTodayOrders' $isRestockingUpsell branch). Confirmed live
     *  (2026-08-13, order #1348150, Julie): a ₱1,800 Clear Sight + Lumicare Oil/
     *  Haplunas order in Restocking status showed ₱1,800 upsell revenue in the
     *  Per-Product Hourly Breakdown instead of the real ₱1,000 add-on value,
     *  already sitting correctly in restocking_upsell_amount the whole time. */
    public function realUpsellAmount(): float
    {
        return $this->is_restocking_upsell ? (float) $this->restocking_upsell_amount : (float) $this->amount;
    }

    /**
     * True when an order's tags say it's an upsell but only ONE item remains on
     * it — the add-on was removed (upsell cancelled), and that sole item is NOT
     * itself the add-on. Shared by SyncTodayOrders (applied at sync time) and
     * ReconcileOrderStatuses (re-checks orders already marked is_upsell=true
     * against Pancake's current live data, catching cases synced before this
     * detection existed or before a later edit removed the add-on).
     *
     * Handles every upsell-tag naming convention seen in production:
     *   "UPSELL TSD - Base + Addon"  — sole item matching the named BASE proves
     *                                  the add-on half was removed.
     *   "UPSELL TSD - Addon"         — that name IS the add-on (no base named);
     *   "Upsell TSD (Addon)"           sole item NOT matching it means the
     *                                  add-on itself is missing.
     *
     * Confirmed in production (order #1341487): most real upsell tags use the
     * single-name forms, not the "Base + Addon" one — a ₱500 order whose only
     * remaining item was the base "Sinuxyl", tagged "UPSELL TSD - Sinuxyl
     * Inhaler" (the add-on), kept counting as a live upsell for months before
     * this handled that format too.
     */
    public static function remainingItemIsJustTheBase(array $raw): bool
    {
        $items = $raw['items'] ?? [];
        if (count($items) !== 1) return false;

        $tags     = $raw['tags'] ?? [];
        $tagNames = array_map(fn($t) => \is_array($t) ? ($t['name'] ?? '') : (string)$t, $tags);

        $vi   = $items[0]['variation_info'] ?? [];
        $name = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $vi['name'] ?? $items[0]['product_name'] ?? ''));
        if ($name === '') return false;

        foreach ($tagNames as $tag) {
            // Dash form, or no separator at all ("TSD UPSELL ROSE BODY OIL",
            // order #1377944, 2026-12-10) — both name the add-on the same way.
            // A "(" right after the phrase is left to the bracket form below.
            if (preg_match('/(?:UPSELL\s+TSD|TSD\s+UPSELL)(?:\s*-\s*|\s+(?=[A-Z0-9]))(.+)/i', $tag, $m)) {
                $parts = array_map('trim', explode('+', $m[1]));

                if (count($parts) >= 2) {
                    $base = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $parts[0]));
                    if ($base !== '' && str_contains($name, $base)) {
                        return true;
                    }
                    continue;
                }

                $addon = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $parts[0]));
                if ($addon !== '' && !str_contains($name, $addon)) {
                    return true;
                }
                continue;
            }

            if (preg_match('/UPSELL\s+TSD\s*\(([^)]+)\)/i', $tag, $m)) {
                $addon = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $m[1]));
                if ($addon !== '' && !str_contains($name, $addon)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The order's isolated upsell add-on price — NEVER total_price, which
     * includes the customer's original item too (Fix #2, moved here
     * 2026-08-10 from SyncTodayOrders so ReconcileOrderStatuses' amount-
     * refresh pass — reconcileUpsellAmounts() — computes the exact same
     * value sync time did, not a reimplementation that could drift from it).
     *
     * A single remaining item (base was voided) IS the add-on, unless
     * remainingItemIsJustTheBase() proves it's actually the reverse (the
     * add-on itself was removed, leaving the original — see that method's
     * own docblock, Fix #8). Multiple items: a "(Product Name)" tag names
     * the exact add-on by name (Fix #7 — Pancake doesn't guarantee the
     * add-on is listed last); failing that, a "UPSELL TSD - Base + Addon..."
     * tag names the BASE instead (Fix #9, see findBaseItemIndexByDashTag()),
     * so every OTHER item is summed as the upsell; only when neither tag
     * shape is present does it fall back to assuming positional order
     * (item 0 = base) — see findItemIndexByTagHint()'s own docblock for when
     * that last-resort fallback is genuinely ambiguous.
     *
     * Explicit request (2026-08-12), confirmed live on order #1347336
     * (Joana): remainingItemIsJustTheBase() is deliberately skipped here
     * when the order carries the SEPARATE PARCEL tag — same reasoning as
     * SyncTodayOrders' is_cancelled_upsell check (see that assignment's own
     * comment). This is the single source of truth for is_upsell's amount
     * at BOTH sync time and ReconcileOrderStatuses::reconcileUpsellAmounts()
     * (per the "moved here" note above), so fixing it here alone keeps a
     * split-parcel order's amount from being zeroed at sync, or from
     * drifting back to 0 on the next amount-reconcile pass.
     *
     * Fix #9 (2026-08-27, order #1358116, Katherine Chua): a 2-item order
     * tagged "UPSELL TSD - PTERYGIUM + LUMICARE + HAPLUNAS" — dash format,
     * no parens — named PTERYGIUM (₱800) as the base and the Lumicare +
     * Haplunas bundle (₱1,000) as the addon. findItemIndexByTagHint() only
     * recognizes the parens form, so it returned null and the code fell
     * back to raw array position, which happened to list the ₱1,000 bundle
     * at index 0 — recording it as "the base" and the ₱800 Pterygium item as
     * "the upsell," undercounting by ₱200. findBaseItemIndexByDashTag() below
     * now reads the dash tag's own named base before ever trusting position.
     */
    public static function extractUpsellAmount(array $raw, ?array $sellerKeywords = null): float
    {
        $items = $raw['items'] ?? [];

        if (count($items) < 2) {
            $tags     = $raw['tags'] ?? [];
            $tagNames = array_map(fn ($t) => \is_array($t) ? ($t['name'] ?? '') : (string) $t, $tags);

            if (self::remainingItemIsJustTheBase($raw) && !self::hasSeparateParcelTag($tagNames)) {
                return 0.0;
            }
            $vi = $items[0]['variation_info'] ?? [];
            return (float) ($vi['retail_price'] ?? $raw['total_price'] ?? $raw['cod'] ?? 0);
        }

        // Which item(s) are the add-on: upsellItemIndexes() (2026-12-03) —
        // assigned staff first, then tags, then position.
        $upsellAmount = 0.0;
        foreach (self::upsellItemIndexes($raw, $sellerKeywords) as $i) {
            $vi    = $items[$i]['variation_info'] ?? [];
            $price = (float) ($vi['retail_price'] ?? 0);
            $qty   = (int) ($items[$i]['quantity'] ?? 1);
            $upsellAmount += $price * $qty;
        }

        // Never fall back to total_price — that includes item 0 (original
        // product). If retail_price is missing/zero on every upsell item,
        // return 0 rather than inflating the total with the base's value.
        return $upsellAmount;
    }

    /**
     * Index(es) of the TSA's add-on item(s) on a 2+ item order. Single source
     * of truth for the upsell amount (extractUpsellAmount()), the upsell
     * product name and the TSA credit (SyncTodayOrders).
     *
     * 2026-12-03, order #1401259 (Mariel): Sinuxyl Nasal Inhaler ₱500 (her
     * add-on, assigned to her) listed FIRST, base Sinuxyl ₱1,000 second,
     * tagged "UPSELL TSD - Sinuxyl Inhaler". The old rule took item 0 as the
     * base whenever no tag shape named an item, so it counted the ₱1,000 base
     * as her upsell. Pancake doesn't keep the add-on last, so in order:
     *   1. Assigned staff — the item(s) whose own assigning_seller is a TSA
     *      account, when some other item isn't (a TSA on every item says
     *      nothing about which one was the add-on).
     *   2. "UPSELL TSD (Addon)" — names the add-on.
     *   3. "UPSELL TSD - Base + Addon" — names the base; the rest is add-on.
     *   4. Position: item 0 is the base, the rest is add-on.
     * The one-name dash form ("UPSELL TSD - X") is NOT used to pick an item:
     * in production X is sometimes the add-on and sometimes the base (e.g.
     * "UPSELL TSD - GINSENG SERUM" on Ginseng Serum + Scar Cream, see
     * ReconcileOrderStatusesTest), so it can't be trusted either way.
     *
     * $sellerKeywords: lowercase TSA seller keywords (SyncTodayOrders passes
     * its roster for the order's date); null loads every TSA's, only when an
     * item actually has an assigned seller.
     *
     * @return int[]
     */
    public static function upsellItemIndexes(array $raw, ?array $sellerKeywords = null): array
    {
        $items = array_values($raw['items'] ?? []);
        $n = count($items);
        if ($n < 2) {
            return $n === 1 ? [0] : [];
        }

        $sellers = array_map(fn ($item) => strtolower(trim($item['assigning_seller']['name'] ?? '')), $items);
        if (array_filter($sellers)) {
            $keywords = $sellerKeywords ?? self::tsaSellerKeywords();
            $tsaItems = [];
            foreach ($sellers as $i => $seller) {
                if ($seller === '') continue;
                foreach ($keywords as $kw) {
                    if ($kw !== '' && str_contains($seller, strtolower($kw))) {
                        $tsaItems[] = $i;
                        break;
                    }
                }
            }
            if ($tsaItems && count($tsaItems) < $n) {
                return $tsaItems;
            }
        }

        $hint = self::findItemIndexByTagHint($raw);
        if ($hint !== null) return [$hint];

        $base = self::findBaseItemIndexByDashTag($raw);
        if ($base !== null) {
            return array_values(array_diff(range(0, $n - 1), [$base]));
        }

        return range(1, $n - 1);
    }

    /** Every TSA's seller-account keywords (removed TSAs too, so older orders
     *  still resolve), lowercase. Cached 5 minutes per process. */
    private static array $tsaSellerKeywordCache = ['at' => 0, 'list' => []];

    public static function tsaSellerKeywords(): array
    {
        if (time() - self::$tsaSellerKeywordCache['at'] > 300) {
            $list = TsaShift::withTrashed()->get()
                ->flatMap(fn (TsaShift $s) => $s->seller_keywords_array)
                ->map(fn ($kw) => strtolower(trim((string) $kw)))
                ->filter()->unique()->values()->all();
            self::$tsaSellerKeywordCache = ['at' => time(), 'list' => $list];
        }

        return self::$tsaSellerKeywordCache['list'];
    }

    /**
     * "Upsell TSD (Product Name)" tags name one exact product — find the
     * item whose name matches it rather than trusting item array order
     * (order #1325787 had the customer's original repeat item listed AFTER
     * the actual TSA upsell, which a bare index-1 assumption records
     * backwards). Returns null when no such tag exists, in which case
     * extractUpsellAmount() falls back to findBaseItemIndexByDashTag(), then
     * finally its positional assumption.
     */
    public static function findItemIndexByTagHint(array $raw): ?int
    {
        $tags     = $raw['tags'] ?? [];
        $tagNames = array_map(fn ($t) => \is_array($t) ? ($t['name'] ?? '') : (string) $t, $tags);

        $hint = null;
        foreach ($tagNames as $tag) {
            if (preg_match('/UPSELL\s+TSD\s*\(([^)]+)\)/i', $tag, $m)) {
                $hint = trim($m[1]);
                break;
            }
        }
        if ($hint === null) return null;

        $items    = $raw['items'] ?? [];
        $hintNorm = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $hint));

        foreach ($items as $i => $item) {
            $vi       = $item['variation_info'] ?? [];
            $name     = $vi['name'] ?? $item['product_name'] ?? '';
            $nameNorm = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $name));
            if ($nameNorm !== '' && str_contains($nameNorm, $hintNorm)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * "UPSELL TSD - Base + Addon" (and "- Base + Addon1 + Addon2 + ...") tags
     * name the BASE product first, unlike the parens form findItemIndexByTagHint()
     * handles (which names the addon). Used by extractUpsellAmount() as its
     * second-choice hint — before ever trusting raw array position — so a
     * multi-item order isn't silently mis-split just because Pancake happened
     * to list the addon before the base (Fix #9, order #1358116). Mirrors
     * remainingItemIsJustTheBase()'s own dash-tag parsing, which already
     * treats parts[0] as the base name for the exact same tag shape.
     *
     * Deliberately ignores the single-name dash form ("UPSELL TSD - Addon",
     * no "+") — there the dash name IS the addon, not a base, so it carries
     * no information about which of 2+ items is the base; positional
     * fallback is the only option left for that shape.
     */
    public static function findBaseItemIndexByDashTag(array $raw): ?int
    {
        $tags     = $raw['tags'] ?? [];
        $tagNames = array_map(fn ($t) => \is_array($t) ? ($t['name'] ?? '') : (string) $t, $tags);

        $baseName = null;
        foreach ($tagNames as $tag) {
            if (preg_match('/(?:UPSELL\s+TSD|TSD\s+UPSELL)\s*-\s*(.+)/i', $tag, $m)) {
                $parts = array_map('trim', explode('+', $m[1]));
                if (count($parts) >= 2 && $parts[0] !== '') {
                    $baseName = $parts[0];
                    break;
                }
            }
        }
        if ($baseName === null) return null;

        $items        = $raw['items'] ?? [];
        $baseNameNorm = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $baseName));

        foreach ($items as $i => $item) {
            $vi       = $item['variation_info'] ?? [];
            $name     = $vi['name'] ?? $item['product_name'] ?? '';
            $nameNorm = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $name));
            if ($nameNorm !== '' && str_contains($nameNorm, $baseNameNorm)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * True when Pancake's own histories log shows this order's item list has
     * only ever contained one DISTINCT product, ever — not just currently.
     * remainingItemIsJustTheBase() above only recognizes two specific tag
     * phrasings ("UPSELL TSD - Base + Addon" and "Upsell TSD (Addon)"); a tag
     * like "TSD UPSELL SCAR CREAM" (no dash, no parens) names a product that,
     * for a genuine remains-after-void order, is definitionally identical to
     * the sole remaining item's own name — so no name-based check can ever
     * tell that case apart from an order that was simply mistagged despite
     * never having a real base-plus-addon relationship at all. History can:
     * a genuine void leaves a removed item whose variation_id never resurfaces;
     * a same-item price/edit correction does not. Confirmed live (order
     * #1341759, 2026-08-07): tagged "TSD UPSELL SCAR CREAM", sole item "Scar
     * Cream" — the only items history entry is that exact variation_id being
     * removed and re-added at a corrected price (₱499 -> ₱500), never a
     * different product. Counted as a live ₱500 upsell for days despite never
     * being one. Only meaningful with a live per-order lookup (needs
     * `histories`, which the regular per-page sync never fetches) — see
     * ReconcileOrderStatuses::reconcileStaleUpsellTags(), which already pulls
     * the full order for its own check and can reuse the same response here.
     */
    public static function historyShowsOnlyOneDistinctItemEverExisted(array $raw): bool
    {
        $ids = collect($raw['items'] ?? [])->pluck('variation_id')->filter()->values()->all();

        foreach ($raw['histories'] ?? [] as $history) {
            foreach ($history['items'] ?? [] as $change) {
                if (($change['old']['variation_info'] ?? null) !== null) {
                    $ids[] = $change['variation_id'] ?? null;
                }
            }
        }

        return count(array_unique(array_filter($ids))) <= 1;
    }

    /**
     * True when Pancake's items history shows a DIFFERENT product (not the
     * current sole item) was genuinely added and later fully removed, while
     * the current sole item's own variation_id was never touched at all —
     * meaning it's been on the order since creation (the real base), and the
     * add-then-removed item was the genuine upsell add-on that got
     * cancelled. Distinct from historyShowsOnlyOneDistinctItemEverExisted()
     * above, which catches the OPPOSITE failure (no second product ever
     * existed at all) — this one catches a genuine base+addon relationship
     * whose tag just doesn't fit either phrasing remainingItemIsJustTheBase()
     * recognizes. Confirmed live (order #1342174, 2026-08-07): tagged "TSD
     * UPSELL - GINSENG SERUM", naming the BASE product in the slot that
     * phrasing normally reserves for the addon (a tagging mistake, not a
     * parsing gap) — so the name-based check concluded the genuinely-base
     * "Ginseng Serum" that remained WAS the addon, when the real addon (Belo
     * Set, ₱1200, added then fully removed) is what the history shows.
     */
    public static function historyShowsADifferentItemWasAddedThenRemoved(array $raw): bool
    {
        $items = $raw['items'] ?? [];
        if (count($items) !== 1) return false;

        $currentId = $items[0]['variation_id'] ?? null;
        if ($currentId === null) return false;

        $currentItemTouched = false;
        $otherAdded   = false;
        $otherRemoved = false;

        foreach ($raw['histories'] ?? [] as $history) {
            foreach ($history['items'] ?? [] as $change) {
                if (($change['variation_id'] ?? null) === $currentId) {
                    $currentItemTouched = true;
                    continue;
                }
                if (($change['old']['variation_info'] ?? null) === null && ($change['new']['variation_info'] ?? null) !== null) {
                    $otherAdded = true;
                }
                if (($change['old']['variation_info'] ?? null) !== null && ($change['new']['variation_info'] ?? null) === null) {
                    $otherRemoved = true;
                }
            }
        }

        return !$currentItemTouched && $otherAdded && $otherRemoved;
    }

    public function getIsVoidStatusAttribute(): bool
    {
        return in_array($this->status_code, self::VOID_STATUSES, true);
    }

    /** Pancake's real order-creation date when we have it, falling back to the
     *  business-adjusted "worked at" timestamp for older rows synced before
     *  pancake_inserted_at existed (see that column's migration). Leads Report
     *  uses this so its per-day totals match what POS's own Created-At filter
     *  would show; TSA Performance/Charts intentionally keep reading
     *  pancake_created_at directly instead — see SyncTodayOrders::resolveWorkedAt(). */
    public function getEffectiveCreatedAtAttribute(): ?\Illuminate\Support\Carbon
    {
        return $this->pancake_inserted_at ?? $this->pancake_created_at;
    }
}
