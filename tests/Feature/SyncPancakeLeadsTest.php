<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSyncRun;
use App\Models\Order;
use App\Models\Product;
use App\Models\RoundRobinState;
use App\Models\Setting;
use App\Models\TsaShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ported from call-tracker (merged into one app 2026-08-12) — unmodified
 * (no Tsa/route references beyond Lead::tsa relation, which already points
 * at TsaShift).
 *
 * NOTE (adapted, not verbatim): SyncPancakeLeads round-robin-assigns via
 * RoundRobinAssigner::next(), which reads Product::tsas() (product_tsa).
 * Unlike call-tracker's original migrations (which seeded that table
 * directly), the merged app's product_tsa is deliberately NOT seeded by any
 * migration — it's wired up by the one-time `calltracker:reconcile-roster`
 * command (Phase 4). Added to setUp() below so every test still gets the
 * same "Gemma is first in SINUXYL's rotation" seeded assignment order the
 * original tests assumed.
 */
class SyncPancakeLeadsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('pancake_api_key', 'test-key');
        Setting::set('shop_id', '30037101');
        // No 5-minute Assignee wait here — see the dedicated wait tests.
        Setting::set('lead_unassigned_wait_minutes', '0');
        Setting::set('pancake_access_token', 'fake-user-access-token');
        $this->artisan('calltracker:reconcile-roster');
    }

    private function fakePancake(array $orders, array $overrides = []): void
    {
        Http::fake(array_merge([
            'pos.pages.fm/api/v1/shops/*/orders?*' => Http::response(['data' => $orders], 200),
        ], $overrides));
    }

    public function test_an_unclaimed_order_gets_pulled_in_and_round_robin_assigned(): void
    {
        $this->fakePancake([[
            'id'               => 9001,
            // Real Pancake shape (confirmed against a live order fetched
            // during this session): no top-level 'name'/'phone_number' at
            // all — bill_full_name/bill_phone_number are the real fields.
            'bill_full_name'   => 'Juan Dela Cruz',
            'bill_phone_number' => '09171234567',
            'tags'        => [],
            'items'       => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
            'customer'    => ['conversation_link' => 'https://pancake.vn/123456789?customer_id=abc-123'],
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9001')->first();
        $this->assertNotNull($lead);
        $this->assertSame('Juan Dela Cruz', $lead->customer_name);
        $this->assertSame('09171234567', $lead->phone_number);
        $this->assertSame('https://pancake.vn/123456789?customer_id=abc-123', $lead->conversation_link);
        $this->assertSame('assigned', $lead->status);
        $this->assertSame('Gemma', $lead->tsa->tsa_key); // first in SINUXYL's rotation
        $this->assertSame('SINUXYL', $lead->product->display_name);
    }

    /** HIGH RTS customers are never auto-assigned (2026-10-26): Pancake's
     *  internal note or a customer tag says HIGH RTS → the lead stays
     *  Unassigned, and the catch-up never hands it out either. */
    public function test_a_high_rts_order_is_left_unassigned(): void
    {
        $base = fn (int $id, array $extra) => array_merge([
            'id' => $id, 'bill_full_name' => 'Juan', 'bill_phone_number' => '0917123' . $id,
            'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(), 'customer' => [],
        ], $extra);
        $this->fakePancake([
            $base(9101, ['note' => 'HIGH RTS']),
            $base(9102, ['note' => 'jhun - high rts']),
            $base(9103, ['customer' => ['tags' => [['name' => 'HIGH RTS'], ['name' => 'FLAGGED']]]]),
            $base(9104, ['customer' => ['tags' => ['HIGH RTS']]]),
            $base(9106, ['customer' => ['conversation_tags' => ['ALDEN', 'HIGH RTS']]]),
            // a chat tag counts only with a real return behind it (#1410305, 2026-12-27)
            $base(9107, ['customer' => ['conversation_tags' => ['HIGH RTS'], 'returned_order_count' => 1]]),
            $base(9108, ['customer' => ['conversation_tags' => ['HIGH RTS'], 'returned_order_count' => 0]]),
            $base(9109, ['note' => 'HIGH RTS', 'customer' => ['returned_order_count' => 0]]),
            $base(9105, ['note' => 'Please call after 3pm']),
        ]);

        Artisan::call('pancake:sync-leads');

        foreach (['9101', '9102', '9103', '9104', '9106', '9107', '9109'] as $id) {
            $lead = Lead::where('pancake_order_id', $id)->first();
            $this->assertTrue($lead->high_rts, $id);
            $this->assertSame('unassigned', $lead->status, $id);
            $this->assertNull($lead->tsa_id, $id);
            $this->assertTrue(\App\Models\LeadActivity::where('lead_id', $lead->id)->where('type', 'high_rts_held')->exists());
        }
        foreach (['9105', '9108'] as $id) {
            $normal = Lead::where('pancake_order_id', $id)->first();
            $this->assertFalse($normal->high_rts, $id);
            $this->assertSame('assigned', $normal->status, $id);
        }

        // a later sync's catch-up still doesn't hand them out
        \App\Models\RoundRobinState::query()->update(['roster_available_since' => now()->subHour()]);
        Artisan::call('pancake:sync-leads');
        $this->assertSame('unassigned', Lead::where('pancake_order_id', '9101')->first()->status);
    }

    /** #1385832: HIGH RTS added in Pancake just after the lead was handed
     *  out — an untouched lead goes back to Unassigned; one the TSA already
     *  called stays with them. A HIGH RTS order tag counts too. */
    public function test_a_lead_marked_high_rts_after_assignment_is_taken_back_if_untouched(): void
    {
        $base = fn (int $id, array $extra = []) => array_merge([
            'id' => $id, 'bill_full_name' => 'Juan', 'bill_phone_number' => '0917123' . $id,
            'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(), 'customer' => [],
        ], $extra);
        $orders = [$base(9201), $base(9202)];
        Http::fake(['pos.pages.fm/api/v1/shops/*/orders?*' => function () use (&$orders) {
            return Http::response(['data' => $orders], 200);
        }]);

        Artisan::call('pancake:sync-leads');
        $this->assertSame('assigned', Lead::where('pancake_order_id', '9201')->first()->status);
        Lead::where('pancake_order_id', '9202')->first()->update(['called_at' => now(), 'disposition' => 'callback']);

        $orders = [$base(9201, ['note' => 'HIGH RTS']), $base(9202, ['tags' => [['id' => 1, 'name' => 'HIGH RTS']]])];
        Artisan::call('pancake:sync-leads');

        $untouched = Lead::where('pancake_order_id', '9201')->first();
        $this->assertTrue($untouched->high_rts);
        $this->assertSame('unassigned', $untouched->status);
        $this->assertNull($untouched->tsa_id);

        $called = Lead::where('pancake_order_id', '9202')->first();
        $this->assertTrue($called->high_rts);
        $this->assertSame('assigned', $called->status);
        $this->assertNotNull($called->tsa_id);
    }

    /**
     * Regression test — root-caused live on production, 2026-09-18: "why is
     * it like no leads distributed in the leads page?" at 07:41 AM Manila
     * time, with real Pancake orders confirmed arriving (Order rows synced
     * fine) but the Leads page ("today's" leads, filtered by
     * pancake_created_at) showed none.
     *
     * Confirmed via direct DB comparison: the SAME real order's
     * Order.pancake_created_at read 2026-09-18 07:41:56 (correct Manila
     * time) while the matching Lead.pancake_created_at read
     * 2026-09-17 23:41:56 — exactly 8 hours earlier, landing on the
     * PREVIOUS calendar day. Root cause: this line parsed Pancake's raw
     * inserted_at (a bare UTC string with NO offset marker — see
     * SyncTodayOrders::flushOrders()'s own "Fix 1: Pancake stores UTC
     * without TZ marker — parse as UTC, convert to Manila" comment, the
     * SAME fix that command already has) as UTC but never converted it to
     * Manila time before saving — so the raw UTC clock-time was stored
     * as-is. Every Manila morning before 8:00 AM, a genuinely-today order
     * landed with a pancake_created_at still reading as "yesterday" to
     * every view that filters on it (Leads, Overdue, Callbacks, the
     * sidebar badge, Monitor, Dashboard, Analytics — all of them).
     *
     * This test uses a BARE datetime string (no +08:00/Z suffix), matching
     * real Pancake data and SyncTodayOrders's own test fixtures
     * (SyncTodayOrdersBacklogTest.php) — every OTHER test in this file
     * uses now()->toIso8601String(), which embeds an explicit offset
     * Carbon::parse() respects regardless of the 'UTC' argument, so none
     * of them ever exercised the real "offset-less string" case that
     * actually triggers this bug in production.
     */
    public function test_pancake_created_at_is_stored_in_manila_time_not_raw_utc_clock_time(): void
    {
        // 23:41:56 UTC = 07:41:56 the NEXT calendar day in Manila (UTC+8) —
        // the exact real-world case that surfaced this bug.
        $this->fakePancake([[
            'id'               => 9010,
            'bill_full_name'   => 'Early Morning Order',
            'bill_phone_number' => '09171234568',
            'tags'        => [],
            'items'       => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => '2026-09-17 23:41:56',
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9010')->first();
        $this->assertNotNull($lead);
        $this->assertSame(
            '2026-09-18 07:41:56',
            $lead->pancake_created_at->toDateTimeString(),
            'pancake_created_at must be converted to Asia/Manila time, not left as the raw UTC clock-time — '
                . 'a bare UTC 23:41:56 order is 07:41:56 the NEXT day in Manila.'
        );
    }

    public function test_an_order_with_no_conversation_link_still_syncs_fine(): void
    {
        $this->fakePancake([[
            'id'   => 9007,
            'bill_full_name' => 'No Conversation Link',
            'tags' => [],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9007')->first();
        $this->assertNotNull($lead);
        $this->assertNull($lead->conversation_link);
    }

    /**
     * Root-cause regression test: bill_phone_number and bill_full_name are
     * the primary source, but a real order missing them (e.g. an older
     * record) still has the customer's own phone/name on file — this must
     * fall back to customer.name / customer.phone_numbers[0] (plural array,
     * NOT the singular customer.phone_number this code used to guess).
     */
    public function test_a_missing_bill_name_and_phone_falls_back_to_the_customer_record(): void
    {
        $this->fakePancake([[
            'id'    => 9006,
            'tags'  => [],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
            'customer' => [
                'name'          => 'Marites Listor',
                'phone_numbers' => ['09815159190'],
            ],
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9006')->first();
        $this->assertNotNull($lead);
        $this->assertSame('Marites Listor', $lead->customer_name);
        $this->assertSame('09815159190', $lead->phone_number);
    }

    public function test_an_order_already_carrying_a_known_tsas_tag_is_left_alone(): void
    {
        $this->fakePancake([[
            'id'    => 9002,
            'bill_full_name'  => 'Already Claimed',
            'tags'  => [['id' => 1, 'name' => 'MARIEL']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '9002']);
    }

    /** 2026-12-06: Carol tags "Caroline", Kath tags "KATH" — aliases, not
     *  tsa_keys. An order arriving with one is claimed too. */
    public function test_an_order_carrying_a_tsas_alias_tag_is_left_alone(): void
    {
        TsaShift::where('tsa_key', 'Mariel')->first()->update(['tag_keywords' => 'MARIEL,YEL']);
        $this->fakePancake([[
            'id' => 9003, 'bill_full_name' => 'Alias Claimed',
            'tags' => [['id' => 1, 'name' => 'Yel ']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '9003']);
    }

    /** TSA feedback 2026-12-06 (#1402947, #1403063): a TSA tags the order in
     *  Pancake after the lead was pulled in. An undialed lead moves to her;
     *  one already dialed stays; a tag this app wrote itself is no claim. */
    public function test_a_tsa_tag_added_in_pancake_later_moves_an_undialed_lead_to_her(): void
    {
        $base = fn (int $id, array $tags = []) => [
            'id' => $id, 'bill_full_name' => 'Juan', 'bill_phone_number' => '0917123' . $id,
            'tags' => $tags, 'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(), 'customer' => [],
        ];
        $orders = [$base(9301), $base(9302), $base(9303)];
        Http::fake(['pos.pages.fm/api/v1/shops/*/orders?*' => function () use (&$orders) {
            return Http::response(['data' => $orders], 200);
        }]);
        Artisan::call('pancake:sync-leads');

        $mariel = TsaShift::where('tsa_key', 'Mariel')->first();
        $mariel->update(['tag_keywords' => 'MARIEL,YEL']);
        $leads = Lead::whereIn('pancake_order_id', ['9301', '9302', '9303'])->get()->keyBy('pancake_order_id');
        Lead::whereIn('id', $leads->pluck('id'))->update(['tsa_id' => TsaShift::where('tsa_key', 'Gemma')->value('id')]);
        $leads['9302']->update(['dialed_at' => now()]);
        Order::create(['pancake_order_id' => '9303', 'product' => 'Sinuxyl', 'team' => 'SH Naturals',
            'pancake_created_at' => now(), 'app_added_tags' => ['YEL']]);
        // Gemma's name tag was queued for 9301 — must not be re-added later.
        Order::create(['pancake_order_id' => '9301', 'product' => 'Sinuxyl', 'team' => 'SH Naturals',
            'pancake_created_at' => now(), 'app_added_tags' => ['Gemma', 'SINUXYL']]);

        $orders = [$base(9301, [['id' => 5, 'name' => 'YEL']]), $base(9302, [['id' => 5, 'name' => 'YEL']]), $base(9303, [['id' => 5, 'name' => 'YEL']])];
        Artisan::call('pancake:sync-leads');

        $moved = Lead::where('pancake_order_id', '9301')->first();
        $this->assertSame($mariel->id, $moved->tsa_id);
        $this->assertSame('assigned', $moved->status);
        $this->assertTrue(LeadActivity::where('lead_id', $moved->id)->where('description', 'like', 'Tagged in Pancake by Mariel%')->exists());
        $this->assertSame(['SINUXYL'], Order::where('pancake_order_id', '9301')->first()->app_added_tags);

        $this->assertNotSame($mariel->id, Lead::where('pancake_order_id', '9302')->first()->tsa_id);
        $this->assertNotSame($mariel->id, Lead::where('pancake_order_id', '9303')->first()->tsa_id);
    }

    /**
     * Explicit report, 2026-09-19: "is it possible that can be not
     * distribute the leads that is duplicated from logistics? like from AJ
     * DELA CRUZ and RALPH CRUZ" — two separate real orders, each already
     * carrying Pancake's own "DUPLICATED BY LOGISTICS" note (staff-written
     * when a warehouse/logistics duplicate creates a second order for the
     * same real lead), still got pulled in as Leads and round-robin
     * assigned to a TSA to call. Same live-note check
     * Order::isDuplicatedByLogistics() already applies at Order-sync time
     * and at reporting time, now also applied here before a Lead is ever
     * created — a duplicate should never reach a TSA's queue at all.
     */
    public function test_an_order_flagged_duplicated_by_logistics_is_not_pulled_in_as_a_lead(): void
    {
        $this->fakePancake([[
            'id'              => 9099,
            'bill_full_name'  => 'Ralph Cruz',
            'tags'            => [],
            'items'           => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at'     => now()->toIso8601String(),
            'note'            => 'DUPLICATED BY LOGISTICS',
        ]]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '9099']);
    }

    /**
     * Explicit report, 2026-09-28: real production orders #1373293,
     * #1373292, #1373288, #1373287, all created by AJ Dela Cruz, still got
     * pulled in and distributed as Leads. Confirmed live via #1373292's own
     * Pancake detail: "creator" is AJ Dela Cruz, and its Note reads "9-28-
     * Nacancel ni encoder kya na duplicate" — a genuine duplicate, just
     * never caught by the DUPLICATED BY LOGISTICS note check above because
     * this order's own informal note never contains that literal phrase.
     * Order::isCreatedByLogisticsStaff() catches this by WHO created the
     * order instead, covering both logistics staff named in the original
     * 2026-09-19 report (AJ Dela Cruz and Ralph Cruz).
     */
    public function test_an_order_created_by_logistics_staff_is_not_pulled_in_as_a_lead(): void
    {
        $this->fakePancake([
            [
                'id'             => 1373292,
                'bill_full_name' => 'Janet Ignacio Bonifacio',
                'tags'           => [],
                'items'          => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'    => now()->toIso8601String(),
                'note'           => '9-28- Nacancel ni encoder kya na duplicate',
                'creator'        => ['id' => 'staff-1', 'name' => 'AJ Dela Cruz'],
            ],
            [
                'id'             => 9100,
                'bill_full_name' => 'Some Other Customer',
                'tags'           => [],
                'items'          => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'    => now()->toIso8601String(),
                'creator'        => ['id' => 'staff-2', 'name' => 'Ralph Cruz'],
            ],
        ]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '1373292']);
        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '9100']);
    }

    /** A normal TSA/marketer creating a real order (not logistics staff)
     *  must still be pulled in as a lead as usual — the exclusion above is
     *  scoped to the two named logistics staff, not creators in general. */
    public function test_an_order_created_by_someone_other_than_logistics_staff_still_becomes_a_lead(): void
    {
        $this->fakePancake([[
            'id'             => 9101,
            'bill_full_name' => 'Real Customer',
            'tags'           => [],
            'items'          => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at'    => now()->toIso8601String(),
            'creator'        => ['id' => 'staff-3', 'name' => 'Some Marketer'],
        ]]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseHas('leads', ['pancake_order_id' => '9101']);
    }

    /** Explicit request, 2026-10-29: quick-add orders shouldn't be distributed. */
    public function test_a_quick_add_order_is_not_pulled_in_as_a_lead(): void
    {
        $this->fakePancake([
            [
                'id'                 => 9102,
                'bill_full_name'     => 'Quick Add Customer',
                'tags'               => [],
                'items'              => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'        => now()->toIso8601String(),
                'order_sources_name' => 'Quick add',
            ],
            [
                'id'             => 9103,
                'bill_full_name' => 'Quick Add Customer Two',
                'tags'           => [],
                'items'          => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'    => now()->toIso8601String(),
                'order_sources'  => [['id' => -5, 'name' => 'Quick-Add']],
            ],
            [
                'id'                 => 9104,
                'bill_full_name'     => 'Facebook Customer',
                'tags'               => [],
                'items'              => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'        => now()->toIso8601String(),
                'order_sources_name' => 'Facebook',
            ],
        ]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '9102']);
        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '9103']);
        $this->assertDatabaseHas('lead_sync_skips', ['pancake_order_id' => '9102', 'reason' => 'quick_add']);
        $this->assertDatabaseHas('leads', ['pancake_order_id' => '9104']);
    }

    /** #1385734: source "Online" but its product line is a Quick add item
     *  (no catalog product) — not distributed, even with no Assignee. */
    public function test_an_order_with_a_quick_add_product_line_is_not_pulled_in_as_a_lead(): void
    {
        $this->fakePancake([
            [
                'id'                 => 9105,
                'bill_full_name'     => 'Quick Add Item Customer',
                'tags'               => [],
                'items'              => [['product_id' => null, 'variation_id' => null, 'variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'        => now()->subMinutes(10)->toIso8601String(),
                'order_sources_name' => 'Online',
            ],
            [
                'id'                 => 9106,
                'bill_full_name'     => 'Catalog Item Customer',
                'tags'               => [],
                'items'              => [['product_id' => 'p-1', 'variation_id' => 'v-1', 'variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'        => now()->subMinutes(10)->toIso8601String(),
                'order_sources_name' => 'Online',
            ],
        ]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '9105']);
        $this->assertDatabaseHas('lead_sync_skips', ['pancake_order_id' => '9105', 'reason' => 'quick_add']);
        $this->assertDatabaseHas('leads', ['pancake_order_id' => '9106']);
    }

    /** Explicit request, 2026-10-29: an order with no Assignee in Pancake
     *  waits 5 minutes before it's distributed; one with an Assignee, or
     *  one already 5+ minutes old, goes out right away. */
    public function test_an_order_with_no_assignee_waits_five_minutes_before_it_is_distributed(): void
    {
        Setting::set('lead_unassigned_wait_minutes', '5');
        $this->fakePancake([
            [
                'id'             => 9110,
                'bill_full_name' => 'Fresh No Assignee',
                'tags'           => [],
                'items'          => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'    => now('UTC')->subMinutes(2)->format('Y-m-d\TH:i:s'),
            ],
            [
                'id'               => 9111,
                'bill_full_name'   => 'Fresh With Assignee',
                'tags'             => [],
                'items'            => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'      => now('UTC')->subMinutes(2)->format('Y-m-d\TH:i:s'),
                'assigning_seller' => ['id' => 'staff-9', 'name' => 'Some Staff'],
            ],
            [
                'id'             => 9112,
                'bill_full_name' => 'Old No Assignee',
                'tags'           => [],
                'items'          => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at'    => now('UTC')->subMinutes(6)->format('Y-m-d\TH:i:s'),
            ],
        ]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '9110']);
        $this->assertDatabaseMissing('lead_sync_skips', ['pancake_order_id' => '9110']);
        $this->assertDatabaseHas('leads', ['pancake_order_id' => '9111']);
        $this->assertDatabaseHas('leads', ['pancake_order_id' => '9112']);
        // Listed for Monitor TSA while it waits; the others never are.
        $this->assertDatabaseHas('pending_assignee_orders', ['pancake_order_id' => '9110']);
        $this->assertDatabaseCount('pending_assignee_orders', 1);

        // Once it's past 5 minutes, the next tick picks it up and it stops
        // being listed as waiting.
        $this->travel(4)->minutes();
        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseHas('leads', ['pancake_order_id' => '9110']);
        $this->assertDatabaseCount('pending_assignee_orders', 0);
    }

    /** Root-caused 2026-10-29 (Lika's "Deleted recently" pile): a second
     *  order that only matched its product on retry was handed out without
     *  the duplicate check, since that check needs a product. It's now
     *  removed and recorded as a duplicate skip instead; a stuck lead with
     *  no earlier order for that phone still gets its product as usual. */
    public function test_a_lead_matched_to_its_product_on_retry_is_dropped_if_it_duplicates_an_earlier_order(): void
    {
        $product = Product::create(['display_name' => 'Rooster Medallion 2.0', 'match_keyword' => 'Rooster', 'team' => 'SH Naturals', 'sort_order' => 0]);
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();

        Lead::create([
            'pancake_order_id' => '1385510', 'customer_name' => 'Allan Rubang', 'phone_number' => '09693168696',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned', 'assigned_at' => now(),
            'pancake_created_at' => now()->subMinutes(30),
        ]);
        foreach (['1385511' => '09693168696', '1385999' => '09170000000'] as $orderId => $phone) {
            Lead::create([
                'pancake_order_id' => $orderId, 'customer_name' => 'Customer', 'phone_number' => $phone,
                'product_id' => null, 'status' => 'unassigned', 'pancake_created_at' => now()->subMinutes(29),
            ]);
            Order::create([
                'pancake_order_id' => $orderId, 'team' => 'SH Naturals', 'tsa_name' => null,
                'product' => 'Rooster Medallion 2.0', 'is_upsell' => false,
                'status_code' => 0, 'pancake_created_at' => now()->subMinutes(29), 'synced_at' => now(),
            ]);
        }
        $this->fakePancake([]);

        Artisan::call('pancake:sync-leads');

        $this->assertDatabaseMissing('leads', ['pancake_order_id' => '1385511']);
        $this->assertDatabaseHas('lead_sync_skips', ['pancake_order_id' => '1385511', 'reason' => 'duplicate', 'detail' => 'Duplicate of #1385510 (' . $gemma->display_name . ')']);
        $this->assertDatabaseHas('leads', ['pancake_order_id' => '1385999', 'product_id' => $product->id]);
    }

    public function test_an_order_matching_no_known_product_is_pulled_in_as_unassigned(): void
    {
        $this->fakePancake([[
            'id'    => 9003,
            'bill_full_name'  => 'Mystery Product Buyer',
            'tags'  => [],
            'items' => [['variation_info' => ['name' => 'Some Other Thing']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9003')->first();
        $this->assertNotNull($lead);
        $this->assertSame('unassigned', $lead->status);
        $this->assertNull($lead->tsa_id);
    }

    /**
     * Regression test for the exact-ID matching priority added to doSync()
     * — root-caused live, 2026-10-07: real production orders for "Clear
     * Sight 3.0"/"CanPro Guyabano Herbal Drink" landed unassigned
     * (product_id NULL) despite Product::matchesText() independently
     * confirmed TRUE against the same item name when replayed by hand,
     * and despite the matching Product row already having the exact right
     * pancake_product_ids value from ProductPerformance's own ID-matching
     * feature (2026-08-17) — a real, pre-existing column SyncPancakeLeads
     * itself just never consulted. Root transient cause was never
     * conclusively identified (a live catch window came up empty), but the
     * gap itself — an order whose item name happens to not substring-match
     * ANY configured keyword, while its real product_id IS linked — is real
     * and worth closing regardless: this proves that order now resolves via
     * the ID the keyword-only path alone would have missed.
     */
    public function test_an_order_matches_by_exact_pancake_product_id_even_when_the_item_name_would_not_match_any_keyword(): void
    {
        $posProductId = '3c1e5840-04f1-42d7-a32d-69e3fea98551';
        Product::where('display_name', 'SINUXYL')->update(['pancake_product_ids' => [$posProductId]]);

        $this->fakePancake([[
            'id'               => 9010,
            'bill_full_name'   => 'ID Matched Buyer',
            'bill_phone_number' => '09170001111',
            'tags'             => [],
            // Deliberately a name that would NOT substring-match "SINUXYL"
            // under matchesText() — the only way this lead can resolve to
            // SINUXYL is via the linked pancake_product_ids above.
            'items'            => [['product_id' => $posProductId, 'variation_info' => ['name' => 'Totally Unrelated Wording']]],
            'inserted_at'      => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9010')->first();
        $this->assertNotNull($lead);
        $this->assertSame('SINUXYL', $lead->product->display_name);
        $this->assertSame('assigned', $lead->status);
    }

    /**
     * Reversed (explicit follow-up request, 2026-09-03: "when there's new
     * leads it is auto tagging ... because it is their leads") — round-robin
     * assignment now pushes the new owner's own POS name tag to Pancake
     * immediately, same as LeadController::tagOutcomeInPancake() does when an
     * outcome is logged, via the shared tagTsaOnPancakeOrder() helper. Was
     * previously a local-only signal with no tag write-back at all.
     */
    public function test_a_new_leads_round_robin_assignment_tags_the_new_owner_in_pancake(): void
    {
        $this->fakePancake([[
            'id'    => 9004,
            'bill_full_name'  => 'Tag Check',
            'tags'  => [],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]], [
            'pos.pages.fm/api/v1/shops/*/orders/tags*' => Http::response(['success' => true, 'data' => [
                ['id' => 11, 'name' => 'Gemma'],
            ]], 200),
            'pos.pages.fm/api/v1/shops/*/orders/9004*' => Http::response(['success' => true, 'data' => ['id' => 9004, 'tags' => []]], 200),
        ]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9004')->first();
        $this->assertSame('assigned', $lead->status);
        $this->assertSame('Gemma', $lead->tsa->tsa_key);

        Http::assertSent(function ($r) {
            if ($r->method() !== 'PUT' || !str_contains($r->url(), '/orders/9004')) return false;
            return collect($r['tags'])->pluck('name')->contains('Gemma');
        });
    }

    /**
     * Regression test, 2026-09-16: root-caused live in two passes. First
     * looked like Kathleen/Grace Olivo/Angel Margallo's tsa_key just had no
     * matching Pancake tag at all ("why now there's a leads that is not
     * auto tagging like tsa tag name like that but there's sometimes that
     * is auto tagging"). A follow-up screenshot of the real POS tag search
     * ("there's angel in the POS... it should be angel") corrected that:
     * their real Pancake tag is a DIFFERENT alias than tsa_key (same shape
     * GoogleDriveClient::folderBelongsToTsa() already root-caused
     * 2026-09-08 for Drive folder matching) — resolveTsaTagName() now tries
     * every one of the TSA's tag_keywords aliases before ever creating a
     * new tag. This test proves the "genuinely no alias matches anything"
     * last-resort path still works.
     */
    public function test_a_tsa_with_no_matching_tag_under_any_alias_gets_a_new_tag_created(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $gemma->update(['tag_keywords' => 'GEMMA']);

        $this->fakePancake([[
            'id'    => 9010,
            'bill_full_name'  => 'New Tag Check',
            'tags'  => [],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]], [
            // Http::sequence() consumes in call order regardless of
            // method, and GET+POST both hit /orders/tags: (1)
            // resolveTsaTagName()'s own listTags() GET — empty, no alias
            // matches; (2) createTagIfMissing()'s POST that creates the
            // tag and busts the cache; (3) addTagsToOrder()'s listTags()
            // GET, now fresh again since the cache was just forgotten.
            'pos.pages.fm/api/v1/shops/*/orders/tags*' => Http::sequence()
                ->push(['success' => true, 'data' => []], 200)
                ->push(['success' => true, 'data' => ['id' => 99, 'name' => 'Gemma']], 200)
                ->push(['success' => true, 'data' => [['id' => 99, 'name' => 'Gemma']]], 200),
            'pos.pages.fm/api/v1/shops/*/orders/9010*' => Http::response(['success' => true, 'data' => ['id' => 9010, 'tags' => []]], 200),
        ]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9010')->first();
        $this->assertSame('assigned', $lead->status);
        $this->assertSame('Gemma', $lead->tsa->tsa_key);

        Http::assertSent(fn ($r) => $r->method() === 'POST' && ($r['name'] ?? null) === 'Gemma');
        Http::assertSent(function ($r) {
            if ($r->method() !== 'PUT' || !str_contains($r->url(), '/orders/9010')) return false;
            return collect($r['tags'])->pluck('name')->contains('Gemma');
        });
    }

    /**
     * The actual fix this session's report was about: a TSA whose tsa_key
     * itself has no matching Pancake tag, but one of her OTHER
     * tag_keywords aliases does (Angel Margallo's real shape: tsa_key
     * "Angelica" has 851 historical orders, but her real Pancake tag is
     * "ANGEL" — see resolveTsaTagName()'s own doc comment) — the real
     * existing alias tag wins, no redundant new tag is ever created for
     * her.
     */
    public function test_a_tsa_whose_real_tag_is_a_keyword_alias_not_her_tsa_key_is_tagged_correctly(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $gemma->update(['tag_keywords' => 'GEMMA,GEM']);

        $this->fakePancake([[
            'id'    => 9011,
            'bill_full_name'  => 'Alias Tag Check',
            'tags'  => [],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]], [
            // "Gemma" (tsa_key) has no match, but "GEM" (a tag_keywords
            // alias) does — real production shape for Angel/"ANGEL".
            'pos.pages.fm/api/v1/shops/*/orders/tags*' => Http::response(['success' => true, 'data' => [
                ['id' => 42, 'name' => 'GEM'],
            ]], 200),
            'pos.pages.fm/api/v1/shops/*/orders/9011*' => Http::response(['success' => true, 'data' => ['id' => 9011, 'tags' => []]], 200),
        ]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9011')->first();
        $this->assertSame('assigned', $lead->status);

        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        Http::assertSent(function ($r) {
            if ($r->method() !== 'PUT' || !str_contains($r->url(), '/orders/9011')) return false;
            return collect($r['tags'])->pluck('name')->contains('GEM');
        });
    }

    public function test_running_the_sync_twice_does_not_reassign_or_duplicate_a_lead(): void
    {
        $order = [
            'id'    => 9005,
            'bill_full_name'  => 'Idempotency Check',
            'tags'  => [],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ];
        $this->fakePancake([$order]);

        Artisan::call('pancake:sync-leads');
        $firstTsa = Lead::where('pancake_order_id', '9005')->first()->tsa->tsa_key;

        Artisan::call('pancake:sync-leads');

        $this->assertSame(1, Lead::where('pancake_order_id', '9005')->count());
        $this->assertSame($firstTsa, Lead::where('pancake_order_id', '9005')->first()->tsa->tsa_key);
    }

    /**
     * Explicit request (2026-08-26): Pancake sometimes creates two separate
     * orders for what's really the same customer inquiry — confirmed live,
     * orders #1357483/#1357480, same phone, same product, both landing on
     * the same TSA purely by round-robin coincidence. Same phone (last 9
     * digits) + same matched product + same calendar day (Asia/Manila) now
     * auto-routes to whoever already has the first one, instead of spending
     * a fresh round-robin slot on what's probably not a genuinely new lead.
     */
    /**
     * Reversed 2026-09-22 (explicit request: "is it possible in the leads
     * all of the leads that is duplicate orders like double order is will
     * not be in the leads... it should be 1 order right? that is the
     * first one that is created from the pos") — a same-phone/same-
     * product/same-day repeat order no longer becomes a Lead at all
     * (previously: still created, just auto-routed to the original's own
     * TSA instead of a fresh round-robin pick — see
     * findLikelyDuplicateLead()'s own doc comment for that history).
     */
    public function test_a_same_day_same_phone_same_product_duplicate_order_never_becomes_a_lead(): void
    {
        // All three in ONE batch, same shape a real sync page fetch already
        // returns — Http::fake() re-registering the same URL pattern mid-test
        // doesn't reliably override the prior stub, so every case in this
        // file that needs multiple orders present at once uses one fake
        // response instead of re-faking between separate Artisan::call()s.
        $this->fakePancake([
            ['id' => 9101, 'bill_full_name' => 'M Jr Barbarona', 'bill_phone_number' => '09850050211',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]], 'inserted_at' => now()->toIso8601String()],
            // A differently-formatted but same real number, same product, same day.
            ['id' => 9102, 'bill_full_name' => 'M Jr barbarona', 'bill_phone_number' => '(0985) 005-0211',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]], 'inserted_at' => now()->toIso8601String()],
            // A genuinely new lead (different phone) — must still get the
            // SECOND rotation slot (Mariel), proving the duplicate never
            // consumed one of its own.
            ['id' => 9103, 'bill_full_name' => 'Someone Else', 'bill_phone_number' => '09991112222',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]], 'inserted_at' => now()->toIso8601String()],
        ]);
        Artisan::call('pancake:sync-leads');

        $first  = Lead::where('pancake_order_id', '9101')->first();
        $second = Lead::where('pancake_order_id', '9102')->first();
        $third  = Lead::where('pancake_order_id', '9103')->first();

        $this->assertSame('Gemma', $first->tsa->tsa_key); // first in SINUXYL's rotation
        $this->assertNull($second); // no Lead at all for the duplicate
        $this->assertSame('Mariel', $third->tsa->tsa_key); // the SECOND rotation slot, untouched by the duplicate
    }

    /** Explicit follow-up, 2026-09-22 ("it should be the has duplicate
     *  will not appear in any leads"): a detected duplicate order gets NO
     *  Pancake write-back either — it's purely ignored, not silently
     *  tagged/claimed on the original's TSA's behalf (unlike the old
     *  auto-route version, which DID tag the duplicate order in Pancake
     *  as a side effect of creating a Lead for it — see
     *  tagTsaOnPancakeOrder()'s own call site). */
    public function test_a_duplicate_order_is_never_tagged_in_pancake(): void
    {
        $this->fakePancake([
            ['id' => 9110, 'bill_full_name' => 'Original Order', 'bill_phone_number' => '09850050211',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]], 'inserted_at' => now()->toIso8601String()],
            ['id' => 9111, 'bill_full_name' => 'Duplicate Order', 'bill_phone_number' => '09850050211',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]], 'inserted_at' => now()->toIso8601String()],
        ], [
            'pos.pages.fm/api/v1/shops/*/orders/tags*' => Http::response(['success' => true, 'data' => [
                ['id' => 11, 'name' => 'Gemma'],
            ]], 200),
        ]);

        Artisan::call('pancake:sync-leads');

        Http::assertNotSent(function ($r) {
            return $r->method() === 'PUT' && str_contains($r->url(), '/orders/9111');
        });
    }

    public function test_a_different_product_on_the_same_day_and_phone_is_not_treated_as_a_duplicate(): void
    {
        $this->fakePancake([
            ['id' => 9201, 'bill_full_name' => 'First Order', 'bill_phone_number' => '09850050211',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]], 'inserted_at' => now()->toIso8601String()],
            ['id' => 9202, 'bill_full_name' => 'Second Order', 'bill_phone_number' => '09850050211',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'AudiCure']]], 'inserted_at' => now()->toIso8601String()],
        ]);
        Artisan::call('pancake:sync-leads');

        // A different product is never a duplicate, regardless of phone —
        // still gets its own real Lead.
        $second = Lead::where('pancake_order_id', '9202')->first();
        $this->assertNotNull($second);
    }

    public function test_a_same_phone_same_product_order_from_a_different_day_is_not_treated_as_a_duplicate(): void
    {
        $this->fakePancake([
            ['id' => 9301, 'bill_full_name' => 'Yesterday Order', 'bill_phone_number' => '09850050211',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at' => now('Asia/Manila')->subDay()->toIso8601String()],
            ['id' => 9302, 'bill_full_name' => 'Today Order', 'bill_phone_number' => '09850050211',
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
                'inserted_at' => now('Asia/Manila')->toIso8601String()],
        ]);
        Artisan::call('pancake:sync-leads', ['--hours' => 48]);

        // A different calendar day is never a duplicate — still gets its
        // own real Lead.
        $second = Lead::where('pancake_order_id', '9302')->first();
        $this->assertNotNull($second);
    }

    /** A duplicate is excluded even when the "original" itself has no
     *  TSA yet (still unassigned) — explicit scope confirmed 2026-09-22:
     *  "1 order, the first one created" means the SECOND order is never a
     *  Lead regardless of whether the first has been picked up, unlike
     *  the old auto-route version (which needed the original to already
     *  have a tsa_id to route the duplicate to, and fell through to a
     *  fresh round-robin pick otherwise). Genuinely needs two separate
     *  Artisan::call()s (the roster changes in between), so this uses
     *  Http::sequence() instead of re-faking the same URL pattern
     *  mid-test — see the main duplicate test's own comment on why a
     *  plain second fakePancake() call doesn't reliably override the
     *  first. */
    public function test_a_duplicate_of_a_still_unassigned_original_is_also_excluded(): void
    {
        // No product_tsa roster for AudiCure in this test, so the first
        // order lands unassigned.
        Product::where('display_name', 'AUDICURE')->first()->tsas()->detach();

        Http::fake([
            'pos.pages.fm/api/v1/shops/*/orders?*' => Http::sequence()
                ->push(['data' => [
                    ['id' => 9401, 'bill_full_name' => 'Unassigned Original', 'bill_phone_number' => '09850050211',
                        'tags' => [], 'items' => [['variation_info' => ['name' => 'AudiCure']]], 'inserted_at' => now()->toIso8601String()],
                ]], 200)
                ->push(['data' => [
                    ['id' => 9402, 'bill_full_name' => 'Second Order Same Phone', 'bill_phone_number' => '09850050211',
                        'tags' => [], 'items' => [['variation_info' => ['name' => 'AudiCure']]], 'inserted_at' => now()->toIso8601String()],
                ]], 200),
        ]);

        Artisan::call('pancake:sync-leads');
        $first = Lead::where('pancake_order_id', '9401')->first();
        $this->assertSame('unassigned', $first->status);

        Artisan::call('pancake:sync-leads');
        $second = Lead::where('pancake_order_id', '9402')->first();

        $this->assertNull($second);
    }

    /**
     * Regression test, 2026-09-14: "why mariel is currently online today
     * but no leads" — root-caused: the catch-up sweep used to process
     * EVERY unassigned lead with no limit, and after a backlog grew to
     * thousands of leads (a mass-dump incident the same day, see
     * RoundRobinAssigner's own comment), a single run's real cost —
     * dominated by tagTsaOnPancakeOrder()'s live Pancake API call per
     * successful assignment — started taking minutes, so most sync ticks
     * just skipped with "already running" and round-robin couldn't reach
     * every eligible TSA in a timely way. Bounded to
     * SyncPancakeLeads::CATCH_UP_BATCH_LIMIT oldest leads per run instead —
     * confirmed here that with a backlog bigger than the batch limit, only
     * the oldest ones get swept up in one run, and the normal round-robin
     * rotation still divides them fairly among whoever's eligible within
     * that batch (explicit follow-up, same conversation: "i want in all
     * tsa when they are login and has same product it should be like
     * equally divided of leads" — confirmed this fairness is unaffected by
     * the batch limit, only how MANY get processed per run changes).
     */
    public function test_the_catch_up_sweep_is_bounded_to_a_batch_and_still_divides_fairly(): void
    {
        $product = Product::where('display_name', 'SINUXYL')->first();
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $mariel  = TsaShift::where('tsa_key', 'Mariel')->first();

        // More unassigned leads than the batch limit, oldest first. Seeded
        // TODAY (not 2 days ago, as an earlier version of this test did) —
        // 2026-10-12 fix: catchUpUnassignedLeads() now scopes to today only
        // (same productBackfillCutoff() backfillMissingProductIds() already
        // used), root-caused live after a 7-week-old backlog (145 leads
        // dating back to 2026-08-24) permanently occupied this method's
        // own 200-row batch, starving same-day leads on a DIFFERENT,
        // fully-staffed product from ever being considered at all. A lead
        // older than today is now deliberately excluded from this sweep —
        // this test's own seed must reflect that, or it'd be testing
        // behavior the fix intentionally removed.
        $total = 210;
        for ($i = 0; $i < $total; $i++) {
            Lead::create([
                'pancake_order_id' => "batch-{$i}", 'customer_name' => "Backlog {$i}",
                'product_id' => $product->id, 'status' => 'unassigned',
                'pancake_created_at' => now()->startOfDay()->addMinutes($i),
            ]);
        }

        // Both TSAs have been online well past the handover buffer (see
        // RoundRobinAssigner::GAP_BUFFER_MINUTES) — this test is about
        // batch-limit bounding, not the handover-fairness buffer itself
        // (see test_catch_up_holds_a_products_backlog_until_the_handover_
        // buffer_elapses below for that).
        RoundRobinState::updateOrCreate(
            ['product_id' => $product->id],
            ['roster_available_since' => now()->subMinutes(10)]
        );

        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);

        Artisan::call('pancake:sync-leads');

        $assignedCount = Lead::whereIn('pancake_order_id', array_map(fn ($i) => "batch-{$i}", range(0, $total - 1)))
            ->where('status', 'assigned')->count();

        // Only up to the batch limit got processed this run — the rest
        // stay unassigned, waiting for the next tick.
        $this->assertLessThanOrEqual(200, $assignedCount);
        $this->assertGreaterThan(0, $assignedCount);

        // The oldest ones (lowest index) are the ones that got processed —
        // still oldest-first within the batch, same fairness ordering as
        // before.
        $this->assertSame('assigned', Lead::where('pancake_order_id', 'batch-0')->first()->status);

        // Normal round-robin rotation still divides the processed batch
        // between both eligible TSAs, not all landing on one.
        $gemmaCount  = Lead::where('tsa_id', $gemma->id)->whereIn('pancake_order_id', array_map(fn ($i) => "batch-{$i}", range(0, $total - 1)))->count();
        $marielCount = Lead::where('tsa_id', $mariel->id)->whereIn('pancake_order_id', array_map(fn ($i) => "batch-{$i}", range(0, $total - 1)))->count();
        $this->assertGreaterThan(0, $gemmaCount);
        $this->assertGreaterThan(0, $marielCount);
    }

    /** Regression test for the real 2026-10-12 production incident: order
     *  #1379785 (Clear Sight) sat unassigned for 108 minutes/108
     *  consecutive successful sync runs, despite its own eligible roster
     *  being continuously online the whole time — root-caused via a
     *  production data investigation to a 7-week-old, 145-lead backlog on
     *  OTHER products permanently occupying catchUpUnassignedLeads()'s own
     *  200-row LIMIT (oldest-first, system-wide, no per-product split), so
     *  the new same-day lead on a DIFFERENT, fully-staffed product never
     *  even made it into the query at all. Reproduces the exact shape: a
     *  huge old (yesterday) backlog on SINUXYL, whose own roster has NO
     *  eligible TSA (so it would never clear on its own even if
     *  considered), must not prevent a single today's lead on AUDICURE —
     *  a completely different, fully-staffed product — from being
     *  assigned the same run. */
    public function test_an_old_backlog_on_one_product_does_not_block_todays_lead_on_another(): void
    {
        $sinuxyl  = Product::where('display_name', 'SINUXYL')->first();
        $audicure = Product::where('display_name', 'AUDICURE')->first();
        $gemma    = TsaShift::where('tsa_key', 'Gemma')->first();

        // SINUXYL's own roster has nobody eligible — these leads would
        // never clear via next() even if considered; they exist purely to
        // occupy the old-fashioned global LIMIT 200 ahead of today's real
        // lead, same shape as the real incident's own 145-lead pileup.
        foreach (Product::where('display_name', 'SINUXYL')->first()->tsas as $tsa) {
            $tsa->update(['status' => 'logout']);
        }
        for ($i = 0; $i < 210; $i++) {
            Lead::create([
                'pancake_order_id' => "old-backlog-{$i}", 'customer_name' => "Old Backlog {$i}",
                'product_id' => $sinuxyl->id, 'status' => 'unassigned',
                // Yesterday — this is the exact condition the 2026-10-12
                // fix excludes from catchUpUnassignedLeads() entirely.
                'pancake_created_at' => now()->subDay()->startOfDay()->addMinutes($i),
            ]);
        }

        // AUDICURE's own roster IS eligible, and this one lead was created
        // TODAY — it must be assigned this run regardless of SINUXYL's own
        // huge backlog existing in the same leads table.
        foreach ($audicure->tsas as $tsa) {
            $tsa->update(['status' => 'login']);
        }
        $todayLead = Lead::create([
            'pancake_order_id' => 'todays-real-lead', 'customer_name' => 'Todays Real Lead',
            'product_id' => $audicure->id, 'status' => 'unassigned',
            'pancake_created_at' => now(),
        ]);

        RoundRobinState::updateOrCreate(
            ['product_id' => $audicure->id],
            ['roster_available_since' => now()->subMinutes(10)]
        );

        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);

        Artisan::call('pancake:sync-leads');

        $todayLead->refresh();
        $this->assertSame('assigned', $todayLead->status, "today's lead on a fully-staffed product must not be starved by an old backlog on a different, unstaffed product");
        $this->assertSame($gemma->id, $todayLead->tsa_id);

        // The old backlog itself is untouched — still unassigned, since
        // it's outside today's own window now (same "a real config gap,
        // not something this sweep retries forever" reasoning the fix's
        // own doc comment describes).
        $this->assertSame(210, Lead::where('product_id', $sinuxyl->id)->where('status', 'unassigned')->count());
    }

    /**
     * Shift-handover fairness (explicit request, 2026-09-17: "there's tsa
     * that is login in 6am so all of leads will his/her... 7am that got
     * login... is it onwards... it should not be bulk all redistribute to
     * the one tsa that got first login") — a product's backlog of
     * unassigned leads must NOT get swept up the instant the first TSA
     * of the day/shift logs in; it should wait
     * RoundRobinAssigner::GAP_BUFFER_MINUTES so the rest of the
     * closing/opening team has a chance to log in too. Only Gemma is
     * online here — the whole SINUXYL backlog stays unassigned for this
     * run since her roster_available_since is still inside the buffer.
     */
    public function test_catch_up_holds_a_products_backlog_until_the_handover_buffer_elapses(): void
    {
        $product = Product::where('display_name', 'SINUXYL')->first();
        TsaShift::where('tsa_key', '!=', 'Gemma')->update(['status' => TsaShift::STATUS_LOGOUT]);

        Lead::create([
            'pancake_order_id' => 'gap-1', 'customer_name' => 'Overnight Lead',
            'product_id' => $product->id, 'status' => 'unassigned',
            'pancake_created_at' => now()->subHours(3),
        ]);

        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);

        // Gemma's own first sync tick — RoundRobinAssigner::trackRosterAvailability()
        // stamps roster_available_since = now() for SINUXYL right here, since
        // the roster just went from empty (everyone else logged out above) to
        // non-empty (Gemma alone). The lead created above is unrelated to
        // WHEN it went unassigned — the buffer only measures the roster.
        Artisan::call('pancake:sync-leads');

        $this->assertSame('unassigned', Lead::where('pancake_order_id', 'gap-1')->first()->status);
    }

    /**
     * Explicit request, 2026-09-22: "even tsa login... before 6am like
     * 5:40... i want even when she is login the leads still distribute
     * around 6:03... when tsa login before 6 it should always start 6am
     * the backlog" — an early login (Gemma's own real shift_start is
     * 06:00) must NOT start the 3-minute buffer counting from 5:40; that
     * would hand the WHOLE backlog to her alone by 5:43, before the rest
     * of the 06:00 team has had any real chance to log in — exactly the
     * "bulk all redistribute to the one tsa that got first login" problem
     * GAP_BUFFER_MINUTES exists to prevent, just triggered by an early
     * login instead of a same-time-different-instant race. Confirms the
     * buffer stays held even once 3 real minutes have passed since the
     * actual (early) login, as long as it's still before 6am.
     */
    public function test_an_early_login_before_shift_start_does_not_start_the_buffer_early(): void
    {
        $product = Product::where('display_name', 'SINUXYL')->first();
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $gemma->update(['shift_start' => '06:00']);
        TsaShift::where('tsa_key', '!=', 'Gemma')->update(['status' => TsaShift::STATUS_LOGOUT]);

        Lead::create([
            'pancake_order_id' => 'early-gap-1', 'customer_name' => 'Overnight Lead',
            'product_id' => $product->id, 'status' => 'unassigned',
            'pancake_created_at' => now()->subHours(3),
        ]);

        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);

        // Freeze "now" at 5:40am, well before Gemma's 6:00 shift_start —
        // her own first sync tick here is what would previously have
        // stamped roster_available_since = 5:40am.
        Carbon::setTestNow(today()->setTime(5, 40));
        Artisan::call('pancake:sync-leads');

        // Fast-forward to 5:44am — 4 real minutes past the actual login,
        // more than GAP_BUFFER_MINUTES (3), but still before 6am. The OLD
        // (pre-fix) behavior would have released the backlog here.
        Carbon::setTestNow(today()->setTime(5, 44));
        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);
        Artisan::call('pancake:sync-leads');

        $this->assertSame('unassigned', Lead::where('pancake_order_id', 'early-gap-1')->first()->status);

        Carbon::setTestNow();
    }

    /** Companion to the early-login test above — once 6:00 actually
     *  arrives, the SAME 3-minute buffer still applies from there (not
     *  released immediately just because the clock caught up to
     *  shift_start), and releases at 6:03 same as a normal on-time
     *  login would. */
    public function test_the_backlog_releases_three_minutes_after_shift_start_not_immediately_at_it(): void
    {
        $product = Product::where('display_name', 'SINUXYL')->first();
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $gemma->update(['shift_start' => '06:00']);
        TsaShift::where('tsa_key', '!=', 'Gemma')->update(['status' => TsaShift::STATUS_LOGOUT]);

        Lead::create([
            'pancake_order_id' => 'early-gap-2', 'customer_name' => 'Overnight Lead',
            'product_id' => $product->id, 'status' => 'unassigned',
            'pancake_created_at' => now()->subHours(3),
        ]);

        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);

        Carbon::setTestNow(today()->setTime(5, 40));
        Artisan::call('pancake:sync-leads');

        // 6:02am — 2 minutes past shift_start, still inside the buffer.
        Carbon::setTestNow(today()->setTime(6, 2));
        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);
        Artisan::call('pancake:sync-leads');
        $this->assertSame('unassigned', Lead::where('pancake_order_id', 'early-gap-2')->first()->status);

        // 6:03am — exactly 3 minutes past shift_start, buffer elapsed.
        Carbon::setTestNow(today()->setTime(6, 3, 1));
        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);
        Artisan::call('pancake:sync-leads');
        $this->assertSame('assigned', Lead::where('pancake_order_id', 'early-gap-2')->first()->status);

        Carbon::setTestNow();
    }

    /** A normal on-time login (shift_start already in the past, e.g.
     *  logging in mid-shift after a break, or shift_start left unset)
     *  keeps anchoring to the real login time exactly as before this
     *  fix — "the current behavior is right" outside the early-login
     *  case specifically. */
    public function test_an_on_time_login_still_anchors_to_the_real_login_time(): void
    {
        $product = Product::where('display_name', 'SINUXYL')->first();
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $gemma->update(['shift_start' => '06:00']);
        TsaShift::where('tsa_key', '!=', 'Gemma')->update(['status' => TsaShift::STATUS_LOGOUT]);

        Lead::create([
            'pancake_order_id' => 'ontime-gap-1', 'customer_name' => 'Overnight Lead',
            'product_id' => $product->id, 'status' => 'unassigned',
            'pancake_created_at' => now()->subHours(3),
        ]);

        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);

        // Logs in at 6:05am — already past her own 6:00 shift_start, so
        // this is a normal (slightly late) login, not an early one.
        Carbon::setTestNow(today()->setTime(6, 5));
        Artisan::call('pancake:sync-leads');

        // 6:07 — only 2 minutes after the real login, still inside the
        // buffer measured from THAT login time (not from 6:00).
        Carbon::setTestNow(today()->setTime(6, 7));
        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);
        Artisan::call('pancake:sync-leads');
        $this->assertSame('unassigned', Lead::where('pancake_order_id', 'ontime-gap-1')->first()->status);

        // 6:09 — 4 minutes after the real login, buffer elapsed.
        Carbon::setTestNow(today()->setTime(6, 9));
        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);
        Artisan::call('pancake:sync-leads');
        $this->assertSame('assigned', Lead::where('pancake_order_id', 'ontime-gap-1')->first()->status);

        Carbon::setTestNow();
    }

    /**
     * Companion to the buffer test above: once the buffer has elapsed, the
     * backlog releases and divides fairly across whoever logged in within
     * that window — Mariel joining a couple minutes after Gemma still gets
     * her fair share instead of Gemma having already absorbed everything.
     */
    public function test_catch_up_divides_a_gaps_backlog_fairly_once_the_buffer_elapses(): void
    {
        $product = Product::where('display_name', 'SINUXYL')->first();
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $mariel  = TsaShift::where('tsa_key', 'Mariel')->first();
        TsaShift::where('tsa_key', '!=', 'Gemma')->where('tsa_key', '!=', 'Mariel')->update(['status' => TsaShift::STATUS_LOGOUT]);

        for ($i = 0; $i < 6; $i++) {
            Lead::create([
                'pancake_order_id' => "gap2-{$i}", 'customer_name' => "Overnight Lead {$i}",
                'product_id' => $product->id, 'status' => 'unassigned',
                'pancake_created_at' => now()->subHours(3)->addMinutes($i),
            ]);
        }

        // Both Gemma and Mariel were already online past the buffer by the
        // time this run fires — simulates Gemma logging in at 6:00, Mariel
        // at 6:03, and this sync tick landing at 6:05 or later.
        RoundRobinState::updateOrCreate(
            ['product_id' => $product->id],
            ['roster_available_since' => now()->subMinutes(5)]
        );

        Http::fake(['pos.pages.fm/api/v1/*' => Http::response(['success' => true], 200)]);

        Artisan::call('pancake:sync-leads');

        $orderIds = array_map(fn ($i) => "gap2-{$i}", range(0, 5));
        $gemmaCount  = Lead::where('tsa_id', $gemma->id)->whereIn('pancake_order_id', $orderIds)->count();
        $marielCount = Lead::where('tsa_id', $mariel->id)->whereIn('pancake_order_id', $orderIds)->count();
        $this->assertGreaterThan(0, $gemmaCount);
        $this->assertGreaterThan(0, $marielCount);
        $this->assertSame(6, $gemmaCount + $marielCount);
    }

    /** 2026-10-28: auto-call claimed a lead while the catch-up sweep was
     *  still busy with an earlier one in its batch, and the sweep then
     *  handed the same lead to a second TSA. */
    public function test_catch_up_skips_a_lead_auto_call_claimed_mid_sweep(): void
    {
        $product = Product::where('display_name', 'SINUXYL')->first();
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $mariel  = TsaShift::where('tsa_key', 'Mariel')->first();
        TsaShift::where('tsa_key', '!=', 'Gemma')->update(['status' => TsaShift::STATUS_LOGOUT]);

        $first = Lead::create([
            'pancake_order_id' => 'race-0', 'customer_name' => 'First', 'product_id' => $product->id,
            'status' => 'unassigned', 'pancake_created_at' => now()->subHours(2),
        ]);
        $second = Lead::create([
            'pancake_order_id' => 'race-1', 'customer_name' => 'Second', 'product_id' => $product->id,
            'status' => 'unassigned', 'pancake_created_at' => now()->subHours(1),
        ]);
        RoundRobinState::updateOrCreate(['product_id' => $product->id], ['roster_available_since' => now()->subMinutes(5)]);

        // Right after the sweep assigns the first lead (its Pancake tag
        // round-trip), Mariel's auto-call claims the second one.
        $claimedMidSweep = false;
        Http::fake(function () use (&$claimedMidSweep, $first, $second, $mariel) {
            if (!$claimedMidSweep && $first->fresh()->status === 'assigned') {
                $claimedMidSweep = true;
                Lead::whereKey($second->id)->update(['tsa_id' => $mariel->id, 'status' => 'assigned', 'assigned_at' => now()]);
            }

            return Http::response(['success' => true], 200);
        });

        Artisan::call('pancake:sync-leads');

        $this->assertTrue($claimedMidSweep);
        $this->assertSame($gemma->id, $first->fresh()->tsa_id);
        $this->assertSame($mariel->id, $second->fresh()->tsa_id);
        $this->assertSame(0, LeadActivity::where('lead_id', $second->id)->where('description', 'like', 'Round-robin assigned%')->count());
    }

    /**
     * Originally root-caused 2026-09-08 (explicit request: "all of the
     * leads in the pos that has unattended and not answering tag is
     * should be display in the callbacks page") against Not Answering/
     * Unattended Pancake tags. Updated 2026-09-22 for the
     * CALLBACK_TRIGGER_KEYWORDS reversal (see that constant's own doc
     * comment) — the mechanism under test (a lead someone tagged directly
     * in Pancake, not through this app's own Log Outcome flow, still
     * picks up a callback_at) is unchanged, only which tag now matches.
     * This is the every-minute sync's own re-check of an
     * ALREADY-EXISTING lead's current tags, not the new-lead creation path
     * above.
     */
    public function test_an_existing_leads_pancake_tag_backfills_a_callback(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9501', 'customer_name' => 'Already Synced',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9501, 'bill_full_name' => 'Already Synced', 'bill_phone_number' => '09171234567',
            'tags' => [['name' => 'CALL BACK']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertSame('CALL BACK', $lead->disposition);
        $this->assertNotNull($lead->callback_at);
        // Due NOW, not +1 day (root-caused 2026-09-08: an earlier version of
        // this fix used +1 day, the same fallback updateDisposition() uses
        // for a TSA who hasn't picked a time — but the Callbacks view only
        // ever shows callback_at <= now(), so every backfilled lead was
        // invisible on today's Callbacks page until the NEXT day).
        $this->assertTrue($lead->callback_at->lte(now()));
        // status/tsa_id untouched — this only ever fills in the callback,
        // never re-processes the lead as if it were brand new.
        $this->assertSame('assigned', $lead->status);
        $this->assertSame($gemma->id, $lead->tsa_id);

        $activity = LeadActivity::where('lead_id', $lead->id)->where('type', 'callback_scheduled')->first();
        $this->assertNotNull($activity);
        $this->assertStringContainsString('Pancake tag', $activity->description);
    }

    /**
     * The actual end-to-end proof the earlier version of this fix lacked —
     * confirming the backfilled lead genuinely appears on the real
     * Callbacks page (not just that callback_at got set to SOME value).
     * This is the exact gap that let the +1-day bug ship: every unit-level
     * assertion above passed with the wrong due time, since none of them
     * hit the real view's own callback_at <= now() filter.
     */
    public function test_a_pancake_tag_backfilled_lead_actually_shows_on_the_callbacks_page(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        Lead::create([
            'pancake_order_id' => '9506', 'customer_name' => 'Should Appear Today',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9506, 'bill_full_name' => 'Should Appear Today', 'bill_phone_number' => '09171234572',
            'tags' => [['name' => 'CALL BACK']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $user = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($user)->get(route('calls.leads.index', ['view' => 'callbacks']));

        $response->assertOk();
        $response->assertSee('Should Appear Today');
    }

    /** Not Answering/Unattended Pancake tags no longer backfill a callback
     *  (reversed 2026-09-22 — see CALLBACK_TRIGGER_KEYWORDS' own doc
     *  comment) — they now belong to the Unanswered Calls page instead,
     *  which matches on disposition directly and never touches
     *  callback_at at all. */
    public function test_the_unattended_tag_no_longer_backfills_a_callback(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        Lead::create([
            'pancake_order_id' => '9502', 'customer_name' => 'Unattended Lead',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9502, 'bill_full_name' => 'Unattended Lead', 'bill_phone_number' => '09171234568',
            'tags' => [['name' => 'Unattended']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9502')->first();
        $this->assertNull($lead->callback_at);
    }

    public function test_a_lead_already_called_is_never_overwritten_by_a_pancake_tag(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9503', 'customer_name' => 'Already Called',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'called',
            'disposition' => 'Confirmed via call',
        ]);

        $this->fakePancake([[
            'id' => 9503, 'bill_full_name' => 'Already Called', 'bill_phone_number' => '09171234569',
            'tags' => [['name' => 'CALL BACK']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertSame('Confirmed via call', $lead->disposition);
        $this->assertNull($lead->callback_at);
    }

    public function test_a_lead_with_an_existing_callback_is_never_rescheduled_by_a_pancake_tag(): void
    {
        $gemma    = TsaShift::where('tsa_key', 'Gemma')->first();
        $product  = Product::where('display_name', 'SINUXYL')->first();
        $original = now()->addHours(3);
        $lead = Lead::create([
            'pancake_order_id' => '9504', 'customer_name' => 'Has Callback',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'called',
            'disposition' => 'Call Back', 'callback_at' => $original,
        ]);

        $this->fakePancake([[
            'id' => 9504, 'bill_full_name' => 'Has Callback', 'bill_phone_number' => '09171234570',
            'tags' => [['name' => 'CALL BACK']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertEquals($original->timestamp, $lead->callback_at->timestamp);
    }

    public function test_a_lead_with_no_matching_tag_is_left_untouched(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9505', 'customer_name' => 'No Matching Tag',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9505, 'bill_full_name' => 'No Matching Tag', 'bill_phone_number' => '09171234571',
            'tags' => [['name' => 'CONFIRMED VIA CALL']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertNull($lead->disposition);
        $this->assertNull($lead->callback_at);
    }

    /**
     * Root-caused 2026-09-08 (real production case: order #1365830 was
     * tagged "Not Answering" — correctly triggered a callback via
     * backfillCallbackFromTags() under the keyword set at the time — then
     * someone called it directly in Pancake and it's now tagged
     * "Confirmed Via Call" instead; the lead sat stuck showing as a due
     * callback forever on the Callbacks page, since nothing ever
     * re-checked it once the real tag moved on). Updated 2026-09-22 to use
     * "CALL BACK" as the initially-matching tag (CALLBACK_TRIGGER_KEYWORDS
     * reversal — see that constant's own doc comment); the clearing
     * behavior itself is unchanged. status stays non-'called' the whole
     * time here (this is the exact signal that distinguishes a
     * backfill-set callback from a TSA's own logged Outcome — see this
     * method's own doc comment) — a real TSA Log Outcome always sets
     * status='called' in the same write, so it can never be silently
     * cleared by this.
     */
    public function test_a_backfilled_callback_is_cleared_once_the_real_tag_no_longer_justifies_it(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9506', 'customer_name' => 'Now Confirmed',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
            'disposition' => 'CALL BACK', 'callback_at' => now(),
        ]);

        $this->fakePancake([[
            'id' => 9506, 'bill_full_name' => 'Now Confirmed', 'bill_phone_number' => '09171234572',
            'tags' => [['name' => 'CONFIRMED VIA CALL']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertNull($lead->disposition);
        $this->assertNull($lead->callback_at);
        // status/tsa_id untouched — clearing the callback doesn't turn
        // this into "called" on its own; a real TSA still needs to log
        // the actual outcome for that.
        $this->assertSame('assigned', $lead->status);
    }

    /**
     * The other half of the same fix: a TSA's own manually-scheduled
     * callback (status='called', a real logged Outcome via
     * updateDisposition()) must NEVER be auto-cleared just because the
     * order's current Pancake tags don't happen to include a trigger
     * keyword anymore — that's a human decision, not this sync's to undo.
     */
    public function test_a_tsas_own_logged_callback_is_never_auto_cleared(): void
    {
        $gemma    = TsaShift::where('tsa_key', 'Gemma')->first();
        $product  = Product::where('display_name', 'SINUXYL')->first();
        $original = now()->addHours(3);
        $lead = Lead::create([
            'pancake_order_id' => '9507', 'customer_name' => 'TSA Scheduled',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'called',
            'disposition' => 'Call Back', 'callback_at' => $original,
        ]);

        $this->fakePancake([[
            'id' => 9507, 'bill_full_name' => 'TSA Scheduled', 'bill_phone_number' => '09171234573',
            'tags' => [['name' => 'CONFIRMED VIA CALL']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertSame('Call Back', $lead->disposition);
        $this->assertEquals($original->timestamp, $lead->callback_at->timestamp);
    }

    /**
     * Real production gap, root-caused 2026-09-22 the same day Unanswered
     * Calls shipped: "why the unanswered is in tsd report leads is this
     * much but it is only displaying in unanswered calls is only 1" —
     * confirmed live via tinker: 65 of 66 leads tagged Not Answering/
     * Unattended/Invalid Number in Pancake today had disposition still
     * null, because the CALLBACK_TRIGGER_KEYWORDS reversal earlier that
     * day silently removed the ONLY mechanism that ever copied those 3
     * tags into Lead::disposition (it used to happen as a side effect of
     * backfillCallbackFromTags() scheduling a callback, back when those
     * keywords were still part of that constant). This is
     * backfillUnansweredDispositionFromTags()'s own regression test —
     * disposition gets backfilled from a real Pancake tag with NO TSA
     * having logged an outcome, same mechanism as Call Back's own
     * backfill, just without ever touching callback_at.
     */
    public function test_an_existing_leads_not_answering_tag_backfills_disposition_with_no_callback(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9510', 'customer_name' => 'Should Backfill',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9510, 'bill_full_name' => 'Should Backfill', 'bill_phone_number' => '09171234580',
            'tags' => [['name' => 'NOT ANSWERING']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertSame('NOT ANSWERING', $lead->disposition);
        // The whole point of splitting this into its own method — Call
        // Back is the only thing that schedules a callback now.
        $this->assertNull($lead->callback_at);
        $this->assertSame('assigned', $lead->status);
    }

    public function test_the_unattended_tag_also_backfills_disposition_with_no_callback(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        Lead::create([
            'pancake_order_id' => '9511', 'customer_name' => 'Unattended Backfill',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9511, 'bill_full_name' => 'Unattended Backfill', 'bill_phone_number' => '09171234581',
            'tags' => [['name' => 'Unattended']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9511')->first();
        $this->assertSame('Unattended', $lead->disposition);
        $this->assertNull($lead->callback_at);
    }

    public function test_the_invalid_number_tag_also_backfills_disposition_with_no_callback(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        Lead::create([
            'pancake_order_id' => '9512', 'customer_name' => 'Invalid Number Backfill',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9512, 'bill_full_name' => 'Invalid Number Backfill', 'bill_phone_number' => '09171234582',
            'tags' => [['name' => 'Invalid Number']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead = Lead::where('pancake_order_id', '9512')->first();
        $this->assertSame('Invalid Number', $lead->disposition);
        $this->assertNull($lead->callback_at);
    }

    /** The actual end-to-end proof — confirming the backfilled lead
     *  genuinely appears on the real Unanswered Calls page, not just that
     *  disposition got set to SOME value. */
    public function test_a_backfilled_unanswered_lead_actually_shows_on_the_unanswered_calls_page(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        Lead::create([
            'pancake_order_id' => '9513', 'customer_name' => 'Should Appear Unanswered',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9513, 'bill_full_name' => 'Should Appear Unanswered', 'bill_phone_number' => '09171234583',
            'tags' => [['name' => 'NOT ANSWERING']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $user = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($user)->get(route('calls.leads.index', ['view' => 'unanswered']));

        $response->assertOk();
        $response->assertSee('Should Appear Unanswered');
    }

    /** Call Back's own backfill must be untouched by this sibling method —
     *  each keyword set owns its own lane (disposition-only vs
     *  disposition+callback_at) and never interferes with the other. */
    public function test_a_call_back_tag_is_not_touched_by_the_unanswered_backfill(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9514', 'customer_name' => 'Call Back Only',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
        ]);

        $this->fakePancake([[
            'id' => 9514, 'bill_full_name' => 'Call Back Only', 'bill_phone_number' => '09171234584',
            'tags' => [['name' => 'CALL BACK']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertSame('CALL BACK', $lead->disposition);
        $this->assertNotNull($lead->callback_at);
    }

    /** A lead already carrying a disposition this method didn't set (e.g.
     *  Call Back's own backfill) must never be overwritten by an
     *  unanswered-keyword tag appearing alongside it. */
    public function test_a_lead_with_an_existing_call_back_disposition_is_never_overwritten_by_an_unanswered_tag(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9515', 'customer_name' => 'Already Call Back',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
            'disposition' => 'Call Back', 'callback_at' => now()->addDay(),
        ]);

        $this->fakePancake([[
            'id' => 9515, 'bill_full_name' => 'Already Call Back', 'bill_phone_number' => '09171234585',
            'tags' => [['name' => 'CALL BACK'], ['name' => 'Not Answering']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertSame('Call Back', $lead->disposition);
    }

    /** Mirrors backfillCallbackFromTags()'s own auto-clear behavior — a
     *  lead this method backfilled must have its disposition cleared once
     *  the real Pancake tags no longer justify it, so a resolved lead
     *  doesn't sit stuck on the Unanswered Calls page forever. */
    public function test_a_backfilled_unanswered_disposition_is_cleared_once_the_real_tag_no_longer_justifies_it(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9516', 'customer_name' => 'Now Confirmed Unanswered',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned',
            'disposition' => 'NOT ANSWERING',
        ]);

        $this->fakePancake([[
            'id' => 9516, 'bill_full_name' => 'Now Confirmed Unanswered', 'bill_phone_number' => '09171234586',
            'tags' => [['name' => 'CONFIRMED VIA CALL']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertNull($lead->disposition);
        $this->assertSame('assigned', $lead->status);
    }

    /** A TSA's own logged outcome (status='called') must never be
     *  overwritten OR cleared by this backfill, even if it happens to
     *  match one of the 3 keywords — a human's own Log Outcome record
     *  always outranks a bare Pancake tag. */
    public function test_a_tsas_own_logged_not_answering_outcome_is_never_touched(): void
    {
        $gemma   = TsaShift::where('tsa_key', 'Gemma')->first();
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create([
            'pancake_order_id' => '9517', 'customer_name' => 'TSA Logged Not Answering',
            'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'called',
            'disposition' => 'Not Answering',
        ]);

        $this->fakePancake([[
            'id' => 9517, 'bill_full_name' => 'TSA Logged Not Answering', 'bill_phone_number' => '09171234587',
            'tags' => [['name' => 'CONFIRMED VIA CALL']],
            'items' => [['variation_info' => ['name' => 'Sinuxyl']]],
            'inserted_at' => now()->toIso8601String(),
        ]]);

        Artisan::call('pancake:sync-leads');

        $lead->refresh();
        $this->assertSame('Not Answering', $lead->disposition);
        $this->assertSame('called', $lead->status);
    }

    /**
     * Root-caused live, 2026-09-22 (Sync Health: "Sync appears stale —
     * last synced 4 minutes ago"): confirmed via a direct timed request
     * from production that Pancake's own /orders endpoint was responding
     * at roughly 18 KB/s that day — Http::timeout(30)->get(...) then
     * throws Illuminate\Http\Client\ConnectionException on an actual cURL
     * timeout (distinct from a non-2xx response, which the loop's own
     * `if (!$response->successful())` already handled), and that
     * exception previously propagated straight past this loop, all the
     * way out of doSync() uncaught — the outer handle()'s bare
     * try{}finally{} still reset the $running flag on that path, but
     * recordRun() never ran, so a timed-out tick left NO LeadSyncRun row
     * at all, silently invisible to Sync Health's "last synced" readout
     * instead of showing up as a real failed run. Confirms the fix: a
     * connection timeout now resolves the same way a non-2xx response
     * already did — breaks the pagination loop, records a real (failed)
     * LeadSyncRun row, and returns cleanly instead of throwing.
     */
    public function test_a_connection_timeout_on_the_list_fetch_records_a_failed_run_instead_of_crashing(): void
    {
        Http::fake([
            'pos.pages.fm/api/v1/shops/*/orders?*' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds with 474711 out of 2754467 bytes received');
            },
        ]);

        $exitCode = Artisan::call('pancake:sync-leads');

        $this->assertSame(1, $exitCode); // self::FAILURE
        $run = LeadSyncRun::latest('id')->first();
        $this->assertNotNull($run);
        $this->assertFalse($run->success);
        $this->assertStringContainsString('Connection error on page 1', $run->error_message);

        // The overlap-guard flag must still be cleared afterward (the
        // outer handle()'s finally{} block), same as it always was on the
        // non-2xx failure path — a timeout must never leave the NEXT
        // tick permanently locked out.
        $this->assertSame('', Setting::get('pancake_sync_leads_running'));
    }

    /** Orders already fetched on an EARLIER page before a later page times
     *  out must still be processed and reflected in the recorded run —
     *  a timeout on page 2 doesn't undo page 1's already-synced leads. */
    public function test_a_connection_timeout_on_a_later_page_still_records_earlier_pages_progress(): void
    {
        // A full 100-row page (not just 5) — the loop's own pagination
        // guard (`if (count($orders) < 100) break;`) would otherwise stop
        // after page 1 on its own, never reaching page 2's timeout at all.
        // An unmatched product name (not "Sinuxyl") lands each as
        // 'unassigned' (see test_an_order_matching_no_known_product_is_
        // pulled_in_as_unassigned() above) — deliberately avoids the real
        // round-robin + tagTsaOnPancakeOrder() Pancake-tagging path 100
        // matched leads would each trigger, which is irrelevant to what
        // THIS test actually verifies (partial-progress recording on a
        // timeout) and was making the test itself take ~47s just from 100
        // extra faked HTTP round-trips.
        Http::fake([
            'pos.pages.fm/api/v1/shops/*/orders?*page_number=1*' => Http::response(['data' => collect(range(1, 100))->map(fn ($i) => [
                'id' => 20000 + $i, 'bill_full_name' => 'Page One Lead ' . $i, 'bill_phone_number' => '09170' . str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'tags' => [], 'items' => [['variation_info' => ['name' => 'Some Other Thing']]],
                'inserted_at' => now()->toIso8601String(),
            ])->all()], 200),
            'pos.pages.fm/api/v1/shops/*/orders?*page_number=2*' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
        ]);

        Artisan::call('pancake:sync-leads');

        $this->assertSame(100, Lead::whereIn('pancake_order_id', range(20001, 20100))->count());
        $run = LeadSyncRun::latest('id')->first();
        $this->assertFalse($run->success);
        $this->assertSame(100, $run->total_fetched);
    }

    /**
     * Real production incident, 2026-09-22: a deploy's container restart
     * killed an in-flight detached background sync (see handle()'s own
     * doc comment on why pancake:sync-leads runs detached via exec('...
     * &') from CronController — a container SIGTERM/SIGKILL never lets
     * that process reach the finally block that clears
     * pancake_sync_leads_running). Since the flag lives in Postgres, not
     * in-process memory, it survived the restart and blocked every sync
     * attempt — including a manual "Sync Now" click — until
     * runningFlagIsStale() finally cleared it. Threshold was briefly
     * lowered to 2 minutes the same day, then reverted back to 5 (see
     * that method's own doc comment for the full story — 2 minutes
     * stopped being safe headroom once the fetch loop's per-page timeout
     * was ITSELF reverted from 10s back to 30s, since a real run's own
     * worst case then exceeds 2 minutes). This test locks in the CURRENT
     * (5-minute) threshold directly against the running flag/last_run
     * Settings this method actually reads, without waiting 5 real
     * minutes — same "freeze the clock, don't sleep the test" approach
     * as every other time-window test in this suite (e.g.
     * pancake_created_at range tests).
     */
    public function test_an_orphaned_running_flag_is_treated_as_stale_after_five_minutes(): void
    {
        Setting::set('pancake_sync_leads_running', '1');
        Setting::set('pancake_sync_leads_last_run', now()->subMinutes(5)->subSecond()->toIso8601String());

        $this->fakePancake([]);
        Artisan::call('pancake:sync-leads');

        // A real run happened (not skipped) — proves the stale flag was
        // ignored and a fresh sync actually ran, overwriting last_run to
        // just now rather than leaving it at the 5-minute-1-second-old
        // orphaned value.
        $this->assertTrue(\Illuminate\Support\Carbon::parse(Setting::get('pancake_sync_leads_last_run'))->diffInSeconds(now()) < 5);
    }

    /** The other half of the same guard — a flag younger than 5 minutes
     *  must still be honored as a genuinely in-progress run, not treated
     *  as stale just because SOME time has passed. Without this, lowering
     *  the threshold too far would defeat the overlap guard's entire
     *  purpose (letting two real syncs run concurrently). */
    public function test_a_running_flag_under_five_minutes_old_still_blocks_a_second_run(): void
    {
        $orphanedLastRun = now()->subMinutes(3)->toIso8601String();
        Setting::set('pancake_sync_leads_running', '1');
        Setting::set('pancake_sync_leads_last_run', $orphanedLastRun);

        $this->fakePancake([]);
        Artisan::call('pancake:sync-leads');

        // Skipped, not run — last_run must be untouched by this call
        // (only a real run through doSync() would have overwritten it to
        // "just now").
        $this->assertSame($orphanedLastRun, Setting::get('pancake_sync_leads_last_run'));
        // A skip records no LeadSyncRun row at all (mirrors the existing
        // "API key not configured" early-return, the only OTHER
        // recordRun()-free path — this is the second).
        $this->assertNull(LeadSyncRun::latest('id')->first());
    }
}
