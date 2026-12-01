<?php

namespace Tests\Feature;

use App\Models\CostBreakdownRole;
use App\Models\ExpectedIncomeEntry;
use App\Models\Product;
use App\Models\TsaShift;
use App\Models\User;
use App\Services\PartnerSync;
use App\Support\DataSet;
use App\Support\TsaDailyRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Partners Data Management (2026-10-29): TSD's Data Management on synced partner data. */
class PartnersDataManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['partners.secret' => 'shh']);
        $this->artisan('migrate', ['--database' => DataSet::PARTNERS]);
    }

    protected function tearDown(): void
    {
        DataSet::reset();
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'name' => 'Raysan']);
    }

    /** Fakes PEAK.CO's feed and syncs it; the other two partners send nothing. */
    private function syncPeak(array $laterOrders = []): void
    {
        $date = '2026-10-05';
        $order = fn (int $id, string $status, float $amount) => [
            'id' => $id, 'pancake_order_id' => (string) (900 + $id), 'team' => 'Opening', 'tsa_name' => 'JOANA', 'product' => 'PEAKGLOW',
            'is_upsell' => 0, 'amount' => $amount, 'status_code' => $status, 'raw_tags' => json_encode(['UPSELL TSD - PEAKGLOW']),
            'pancake_created_at' => "{$date} 10:00:00", 'synced_at' => "{$date} 10:05:00", 'created_at' => "{$date} 10:05:00", 'updated_at' => "{$date} 10:05:0{$id}",
        ];
        Http::fake([
            'peak-co*/api/tsd-feed/products' => Http::response(['rows' => [
                ['id' => 7, 'display_name' => 'PEAKGLOW', 'match_keyword' => 'PEAKGLOW', 'team' => 'Opening', 'sort_order' => 1, 'is_hidden' => 0, 'has_cost_allocation' => 1, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00', 'deleted_at' => null],
            ]]),
            'peak-co*/api/tsd-feed/tsas' => Http::response(['rows' => [
                ['id' => 3, 'tsa_key' => 'JOANA', 'display_name' => 'Joana', 'team' => 'Opening', 'tiktok_upsell' => 1, 'active' => 1, 'sort_order' => 1, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00', 'deleted_at' => null],
            ]]),
            'peak-co*/api/tsd-feed/orders*' => Http::sequence()->push(['rows' => [$order(1, 3, 1000), $order(2, 1, 500)]])
                ->push(['rows' => $laterOrders])->whenEmpty(Http::response(['rows' => []])),
        ]);
        app(PartnerSync::class)->sync('peak-co');
        if ($laterOrders !== []) {
            app(PartnerSync::class)->sync('peak-co');
        }
    }

    public function test_sync_copies_partner_data_tagged_with_the_partner(): void
    {
        $this->syncPeak();

        DataSet::onPartners(function () {
            $this->assertSame(['PEAKGLOW'], Product::pluck('display_name')->all(), 'TSD products seeded by migrations are removed');
            $this->assertSame('PEAK.CO', Product::first()->team);
            $tsa = TsaShift::sole();
            $this->assertSame(['PEAK.CO:JOANA', 'Joana', 'PEAK.CO', false], [$tsa->tsa_key, $tsa->display_name, $tsa->team, (bool) $tsa->tiktok_upsell]);
            $this->assertSame(['peak-co:901', 'peak-co:902'], DB::table('orders')->orderBy('pancake_order_id')->pluck('pancake_order_id')->all());
            $this->assertSame('PEAK.CO:JOANA', DB::table('orders')->value('tsa_name'));
        });

        $this->assertNotContains('PEAKGLOW', Product::pluck('display_name')->all(), 'main database untouched');
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer shh'));
    }

    /** 2026-11-30: M&K removed CLEAR SIGHT, but it stayed on Partners DSPPR. */
    public function test_a_product_or_tsa_the_partner_deleted_is_removed_on_the_next_sync(): void
    {
        $this->syncPeak();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'peak-co*/api/tsd-feed/products' => Http::response(['rows' => []]),
            'peak-co*/api/tsd-feed/tsas' => Http::response(['rows' => []]),
            'peak-co*/api/tsd-feed/orders*' => Http::response(['rows' => []]),
            'peak-co*/api/tsd-feed/product-costs*' => Http::response(['rows' => []]),
        ]);
        app(PartnerSync::class)->sync('peak-co');

        DataSet::onPartners(function () {
            $this->assertSame(0, Product::withTrashed()->count());
            $this->assertSame(0, TsaShift::withTrashed()->count());
            $this->assertSame(0, DB::table('partner_imports')->whereIn('resource', ['product', 'tsa'])->count());
        });
    }

    public function test_a_broken_feed_reply_removes_nothing(): void
    {
        $this->syncPeak();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['peak-co*/api/tsd-feed/*' => Http::response(['error' => 'oops'])]);

        try {
            app(PartnerSync::class)->sync('peak-co');
            $this->fail('expected the broken feed to throw');
        } catch (\RuntimeException) {
        }

        DataSet::onPartners(fn () => $this->assertSame(['PEAKGLOW'], Product::pluck('display_name')->all()));
    }

    public function test_sync_command_clears_tsd_seed_rows_even_without_a_secret(): void
    {
        config(['partners.secret' => '']);
        $this->assertGreaterThan(0, DataSet::onPartners(fn () => Product::count()));

        $this->artisan('partners:sync')->assertSuccessful();

        DataSet::onPartners(fn () => $this->assertSame([0, 0], [Product::count(), TsaShift::count()]));
        $this->assertGreaterThan(0, Product::count(), 'main database untouched');
    }

    public function test_sync_is_incremental_and_updates_changed_orders(): void
    {
        $this->syncPeak([
            ['id' => 1, 'pancake_order_id' => '901', 'team' => 'Opening', 'tsa_name' => 'JOANA', 'product' => 'PEAKGLOW', 'amount' => 1000, 'status_code' => 6,
             'pancake_created_at' => '2026-10-05 10:00:00', 'created_at' => '2026-10-05 10:05:00', 'updated_at' => '2026-10-06 08:00:00'],
        ]);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'orders') && ($r->data()['since'] ?? null) === '2026-10-05 10:05:02' && (int) ($r->data()['after_id'] ?? 0) === 2);
        DataSet::onPartners(fn () => $this->assertSame(6, (int) DB::table('orders')->where('pancake_order_id', 'peak-co:901')->value('status_code')));
    }

    public function test_normal_users_can_open_partners_and_tsd_data_management(): void
    {
        $tsa = User::factory()->create(['role' => 'normal']);
        $this->actingAs($tsa)->get('/partners/projections')->assertOk()->assertSee('Partners Data Management');
        $this->actingAs($tsa)->get('/data/projections')->assertOk()->assertSee('TSD Data Management');
    }

    public function test_partner_pages_run_tsd_data_management_on_partner_data(): void
    {
        $this->syncPeak();
        $this->actingAs($this->admin());

        $this->get('/partners/expected-income?date_from=2026-10-05&date_to=2026-10-05&team=peak-co')->assertOk()
            ->assertSee('Partners Data Management')->assertSee('PEAK.CO')->assertSee('M&amp;J', false)->assertSee('Joana')->assertSee('PEAKGLOW')
            ->assertDontSee('TIKTOK')->assertSee(url('/partners/expected-income'), false)->assertSee('href="' . url('/partners/dsppr') . '"', false);
        $this->get('/partners/actual-income?month=2026-10')->assertOk()->assertSee('PEAKGLOW');
        $this->get('/partners/tsa-sales?date_from=2026-10-05&date_to=2026-10-05')->assertOk()->assertSee('JOANA')
            ->assertDontSee('class="tsr-group-total-row tsr-tiktok-total-row', false)->assertDontSee('No TSAs in TikTok Upsell yet')
            ->assertSee(url('/partners/tsa-sales/lock'), false);
        $this->get('/partners/projections?month=2026-10')->assertOk()->assertSee('PEAK.CO: Monthly Target')->assertSee('MLC — Individual TSA: Daily Target');
        $this->get('/partners/cost-breakdown')->assertOk()->assertSee('Telesales Supervisor')->assertSee('Communication Allowance')->assertSee('Joana')
            ->assertDontSee('Lhiza Alconera')->assertDontSee('title="TikTok Upsell"', false);

        // TSD's own pages still show TSD's data.
        $this->get('/data/expected-income?date_from=2026-10-05&date_to=2026-10-05')->assertOk()->assertSee('TSD Data Management')->assertDontSee('PEAKGLOW');
    }

    public function test_picking_a_partner_shows_only_its_own_products(): void
    {
        $this->syncPeak();
        DataSet::onPartners(fn () => Product::create(['display_name' => 'MJ CREAM', 'match_keyword' => 'MJ CREAM', 'team' => 'M&J', 'sort_order' => 1]));
        $this->actingAs($this->admin());

        $this->get('/partners/expected-income?date_from=2026-10-05&date_to=2026-10-05&team=peak-co')->assertOk()
            ->assertSee('PEAKGLOW')->assertDontSee('MJ CREAM');
        $this->get('/partners/expected-income/summary?date_from=2026-10-05&date_to=2026-10-05&team=mj')->assertOk()
            ->assertSee('MJ CREAM')->assertDontSee('PEAKGLOW');
        $this->get('/partners/actual-income?month=2026-10&team=mj')->assertOk()->assertSee('MJ CREAM')->assertDontSee('PEAKGLOW');
        $this->get('/partners/expected-income?date_from=2026-10-05&date_to=2026-10-05&team=all')->assertOk()
            ->assertSee('PEAKGLOW')->assertSee('MJ CREAM');

        // On the All view each partner's own row lists only its own products.
        $all = $this->get('/partners/expected-income/summary?date_from=2026-10-05&date_to=2026-10-05&team=all')->assertOk()->getContent();
        $this->assertSame(2, substr_count($all, 'MJ CREAM')); // overall summary + M&J's row, not PEAK.CO's or MLC's
    }

    public function test_edits_save_to_the_partners_database(): void
    {
        $this->syncPeak();
        $product = DataSet::onPartners(fn () => Product::sole());

        $this->actingAs($this->admin())
            ->patchJson("/partners/expected-income/{$product->id}/2026-10-05", ['advertising_cost' => 250])->assertOk();
        DataSet::reset(); // what ResetDataSet does at the start of the next request

        DataSet::onPartners(fn () => $this->assertEquals(250, ExpectedIncomeEntry::where('product_id', $product->id)->value('advertising_cost')));
        $this->assertSame(0, ExpectedIncomeEntry::count(), 'nothing written to the main database');
        $this->assertStringStartsWith('[Partners] ', \App\Models\ActivityLog::latest('id')->value('description'));
    }

    public function test_partner_tax_allocation_is_a_typed_amount_not_a_rate(): void
    {
        $this->actingAs($this->admin());
        $this->get('/partners/projections?month=2026-11')->assertOk()->assertSee('data-amount="1"', false);

        $computed = collect($this->patchJson('/partners/projections/rates', ['key' => 'tax_allocation', 'value' => 25000, 'shift' => 'peak_co_shift'])
            ->assertOk()->json('computed'))->keyBy('column.key');

        $this->assertEquals(25000, $computed['peak_co_shift']['pnl']['tax_allocation'], 'holds even with ₱0 Gross Sales');
        $this->assertEquals(0, $computed['mj_shift']['pnl']['tax_allocation']);
        $this->get('/data/projections?month=2026-11')->assertOk()->assertDontSee('data-amount="1"', false);
    }

    public function test_sync_now_pulls_partner_data_immediately(): void
    {
        Http::fake([
            'peak-co*/api/tsd-feed/tsas' => Http::response(['rows' => [
                ['id' => 4, 'tsa_key' => 'NEWBIE', 'display_name' => 'Newbie', 'team' => 'Opening', 'tiktok_upsell' => 0, 'active' => 1, 'sort_order' => 1, 'created_at' => '2026-11-03 00:00:00', 'updated_at' => '2026-11-03 00:00:00', 'deleted_at' => null],
            ]]),
            '*' => Http::response(['rows' => []]),
        ]);
        $this->actingAs($this->admin());
        $this->get('/partners/projections')->assertOk()->assertSee('aria-label="Sync now"', false);
        $this->get('/data/projections')->assertOk()->assertDontSee('aria-label="Sync now"', false);

        $this->from('/partners/cost-breakdown')->post('/partners/sync-now')->assertRedirect('/partners/cost-breakdown')->assertSessionHas('success');
        DataSet::reset();

        DataSet::onPartners(fn () => $this->assertTrue(TsaShift::where('display_name', 'Newbie')->exists()));
        $this->post('/data/sync-now')->assertNotFound();
    }

    public function test_summary_sales_report_credits_partner_tsas_whose_keys_contain_a_colon(): void
    {
        $this->syncPeak();
        $this->actingAs($this->admin());

        $this->get('/partners/tsa-sales?date_from=2026-10-05&date_to=2026-10-05')->assertOk()
            ->assertViewHas('overallTotal', fn ($t) => $t['gross_sales'] > 0 && $t['total_orders'] > 0);
    }

    public function test_dsppr_runs_on_partner_data_without_tiktok(): void
    {
        $this->syncPeak();
        $this->actingAs($this->admin());

        $this->get('/partners/dsppr?date_from=2026-10-05&date_to=2026-10-05')->assertOk()
            ->assertSee('PEAKGLOW')->assertDontSee('data-row-key="tiktok"', false)
            ->assertSee('Projected Answered')->assertSee('Projected Sold')->assertSee('Expected Sales')
            ->assertSee('data-out="expected_sales"', false);
        $this->get('/data/dsppr?date_from=2026-10-05&date_to=2026-10-05')->assertOk()->assertSee('data-row-key="tiktok"', false);
    }

    /** 2026-11-04: an M&J order must never be credited to another partner's
     *  product — M&J Pterygium showed 0 vs M&J's own 6 orders. */
    public function test_product_matching_stays_inside_each_partner(): void
    {
        DataSet::onPartners(function () {
            $pterygium = Product::create(['display_name' => 'PTERYGIUM EYE DROPS', 'match_keyword' => 'PTERYGIUM', 'team' => 'M&J']);
            $mjClear = Product::create(['display_name' => 'CLEAR EYE SIGHT', 'match_keyword' => 'CLEAR EYE SIGHT', 'team' => 'M&J']);
            $peakClear = Product::create(['display_name' => 'CLEARSIGHT', 'match_keyword' => 'CLEAR SIGHT', 'team' => 'PEAK.CO']);
            $order = new \App\Models\Order(['team' => 'M&J', 'tsa_name' => 'M&J:Trocio', 'product' => 'Pterygium Eye Drops',
                'base_product' => 'Clear Sight 3.0', 'raw_tags' => ['UPSELL TSD - PTERYGIUM'], 'is_upsell' => true, 'amount' => 750, 'status_code' => 1]);
            $order->id = 1;
            $products = collect([$pterygium, $mjClear, $peakClear]);

            $this->assertCount(1, \App\Support\ProductPerformance::matchingOrders($pterygium, collect([$order]), $products));
            $this->assertCount(0, \App\Support\ProductPerformance::matchingOrders($peakClear, collect([$order]), $products), 'another partner\'s product never takes an M&J order');
        });
    }

    /** Excluded Leads (VIP / RESTOCKING ORDERS / EXCLUDED LEADS, uncalled)
     *  are left out of Number of Leads on Partners too (2026-12-01). */
    public function test_partner_number_of_leads_leaves_out_excluded_leads(): void
    {
        $this->actingAs($this->admin());
        $date = '2026-10-05';
        DataSet::onPartners(function () use ($date) {
            Product::create(['display_name' => 'PEAKGLOW', 'match_keyword' => 'PEAKGLOW', 'team' => 'PEAK.CO', 'sort_order' => 1]);
            TsaShift::create(['tsa_key' => 'PEAK.CO:JOANA', 'display_name' => 'Joana', 'team' => 'PEAK.CO', 'active' => true]);
            foreach (['called' => ['CONFIRMED VIA CALL'], 'plain' => [], 'vip' => ['VIP - CRD'], 'restock' => ['RESTOCKING ORDERS'], 'excl' => ['EXCLUDED LEADS']] as $id => $tags) {
                \App\Models\Order::create([
                    'pancake_order_id' => "p-excl-{$id}", 'team' => 'PEAK.CO', 'tsa_name' => 'PEAK.CO:JOANA', 'product' => 'PEAKGLOW',
                    'disposition' => $id === 'called' ? 'CONFIRMED VIA CALL' : null, 'raw_tags' => array_merge(['PEAKGLOW'], $tags),
                    'is_upsell' => false, 'status_code' => 1, 'pancake_created_at' => "{$date} 10:00:00", 'synced_at' => "{$date} 10:05:00",
                ]);
            }
        });

        $html = $this->get("/partners/expected-income?date_from={$date}&date_to={$date}&team=peak-co")->assertOk()->getContent();
        preg_match('/data-out="number_of_leads"[^>]*>([^<]*)</', $html, $m);
        $this->assertSame('2', $m[1] ?? null);
    }

    /** M&K went live 2026-12-01: its earlier orders (copied data in its app)
     *  are skipped by the sync, and any already copied are removed. */
    public function test_mk_orders_before_its_start_date_are_left_out(): void
    {
        DataSet::onPartners(fn () => \App\Models\Order::create([
            'pancake_order_id' => 'mk:old', 'team' => 'M&K', 'tsa_name' => 'M&K:ANA', 'product' => 'AUDICURE',
            'is_upsell' => true, 'amount' => 700, 'status_code' => 1, 'raw_tags' => [], 'pancake_created_at' => '2026-11-29 10:00:00',
        ]));
        $order = fn (int $id, string $date) => [
            'id' => $id, 'pancake_order_id' => (string) (500 + $id), 'team' => 'Opening', 'tsa_name' => 'ANA', 'product' => 'AUDICURE',
            'is_upsell' => 1, 'amount' => 700, 'status_code' => 1, 'raw_tags' => json_encode(['UPSELL TSD - AUDICURE']),
            'pancake_created_at' => "{$date} 10:00:00", 'synced_at' => "{$date} 10:05:00", 'created_at' => "{$date} 10:05:00", 'updated_at' => "{$date} 10:05:0{$id}",
        ];
        $productCost = fn (string $date) => ['product_id' => 9, 'tsa_id' => null, 'entry_date' => $date, 'product_cost' => 100];
        Http::fake([
            'mk-leads*/api/tsd-feed/products' => Http::response(['rows' => [
                ['id' => 9, 'display_name' => 'AUDICURE', 'match_keyword' => 'AUDICURE', 'team' => 'Opening', 'sort_order' => 1, 'is_hidden' => 0, 'has_cost_allocation' => 1, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00', 'deleted_at' => null],
            ]]),
            'mk-leads*/api/tsd-feed/tsas' => Http::response(['rows' => []]),
            'mk-leads*/api/tsd-feed/orders*' => Http::sequence()->push(['rows' => [$order(1, '2026-11-30'), $order(2, '2026-12-01')]])->whenEmpty(Http::response(['rows' => []])),
            'mk-leads*/api/tsd-feed/product-costs*' => Http::response(['rows' => [$productCost('2026-11-30'), $productCost('2026-12-01')]]),
        ]);
        $this->travelTo('2026-12-01 12:00:00');

        app(PartnerSync::class)->sync('mk');

        DataSet::onPartners(function () {
            $this->assertSame(['mk:502'], \App\Models\Order::where('team', 'M&K')->pluck('pancake_order_id')->all());
            $this->assertSame(['2026-12-01'], ExpectedIncomeEntry::where('product_cost', '>', 0)->pluck('entry_date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
        });
    }

    /** A partner app sends a removed TSA's re-synced orders with no TSA
     *  (MLC's Julie, removed 2026-12-01 when she moved to M&K). Her
     *  "JULIE - TSA" tag maps them back to her, new and already-copied
     *  orders alike, and only within that partner. */
    public function test_an_order_with_no_tsa_gets_it_from_its_tsa_tag(): void
    {
        DataSet::onPartners(function () {
            TsaShift::create(['tsa_key' => 'M&K:Julie', 'display_name' => 'Julie', 'team' => 'M&K', 'tag_keywords' => 'JULIE', 'active' => true]);
            \App\Models\Order::create([
                'pancake_order_id' => 'mlc:old', 'team' => 'MLC', 'tsa_name' => null, 'product' => 'CLEAR SIGHT',
                'is_upsell' => true, 'amount' => 500, 'status_code' => 2, 'raw_tags' => ['JULIE - TSA', 'CLEARSIGHT'], 'pancake_created_at' => '2026-11-29 00:28:00',
            ]);
        });
        $order = fn (int $id, array $tags) => [
            'id' => $id, 'pancake_order_id' => (string) (68500 + $id), 'team' => 'Opening', 'tsa_name' => null, 'product' => 'CLEAR SIGHT',
            'is_upsell' => 1, 'amount' => 1000, 'status_code' => 2, 'raw_tags' => json_encode($tags),
            'pancake_created_at' => '2026-11-29 10:00:00', 'synced_at' => '2026-12-01 17:08:00', 'created_at' => '2026-11-29 10:05:00', 'updated_at' => "2026-12-01 17:08:0{$id}",
        ];
        Http::fake([
            'mlc-leads*/api/tsd-feed/products' => Http::response(['rows' => []]),
            // MLC still sends Julie, removed, with her last day Nov 30.
            'mlc-leads*/api/tsd-feed/tsas' => Http::response(['rows' => [
                ['id' => 4, 'tsa_key' => 'Julie', 'display_name' => 'Julie Francisco', 'team' => 'Opening', 'tag_keywords' => 'JULIE,JULIE - TSA', 'active' => 1, 'last_day' => '2026-11-30', 'sort_order' => 1, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-12-01 05:53:47', 'deleted_at' => '2026-12-01 05:53:47'],
            ]]),
            'mlc-leads*/api/tsd-feed/orders*' => Http::sequence()->push(['rows' => [$order(1, ['julie - tsa ', 'UPSELL - TSD CLEARSIGHT SET']), $order(2, ['CLEARSIGHT'])]])->whenEmpty(Http::response(['rows' => []])),
            'mlc-leads*/api/tsd-feed/product-costs*' => Http::response(['rows' => []]),
        ]);

        app(PartnerSync::class)->sync('mlc');

        DataSet::onPartners(function () {
            $names = \App\Models\Order::where('team', 'MLC')->pluck('tsa_name', 'pancake_order_id')->all();
            $this->assertSame('MLC:Julie', $names['mlc:68501']);   // new, from its tag (any case/spacing)
            $this->assertSame('MLC:Julie', $names['mlc:old']);     // already copied, fixed on sync
            $this->assertNull($names['mlc:68502']);               // no TSA tag: left alone
        });
    }

    /** Explicit request, 2026-11-04: no Fulfillment Fee anywhere in Partners. */
    public function test_partners_have_no_fulfillment_fee(): void
    {
        $this->syncPeak();
        $this->actingAs($this->admin());

        foreach (['/expected-income?date_from=2026-10-05&date_to=2026-10-05&team=peak-co', '/actual-income?month=2026-10', '/projections?month=2026-10'] as $page) {
            $this->get('/partners' . $page)->assertOk()->assertDontSee('data-line="fulfillment_fee"', false)->assertDontSee('data-rate-pct="fulfillment_fee"', false)->assertDontSee('>Fulfillment Fee<', false);
        }
        $this->get('/data/expected-income?date_from=2026-10-05&date_to=2026-10-05')->assertOk()->assertSee('Fulfillment Fee');
        $this->get('/data/projections?month=2026-10')->assertOk()->assertSee('data-line="fulfillment_fee"', false);

        DataSet::onPartners(function () {
            $this->assertArrayNotHasKey('fulfillment_fee', \App\Support\ExpectedIncomeCalculator::sellingCostRows());
            $derived = \App\Support\ExpectedIncomeCalculator::derive(['gross_sales' => 1000, 'number_of_orders' => 4]);
            $this->assertArrayNotHasKey('fulfillment_fee', $derived['selling_lines']->all(), 'no ₱25/order cost either');
        });
    }

    public function test_costs_start_like_tsd_with_one_supervisor_shared_by_the_partners(): void
    {
        DataSet::onPartners(function () {
            foreach (['PEAK.CO' => 2, 'M&J' => 1, 'MLC' => 0] as $team => $count) {
                for ($i = 0; $i < $count; $i++) {
                    TsaShift::create(['tsa_key' => "{$team}:T{$i}", 'display_name' => "T{$i}", 'team' => $team, 'active' => true]);
                }
            }
            \App\Support\CostBreakdownMonths::seed('2026-10');

            $this->assertSame(['ceo', 'sales_director', 'telesales_manager', 'qa_specialist', 'junior_ai_engineer', 'supervisor'],
                CostBreakdownRole::where('month', '2026-10')->orderBy('sort_order')->pluck('seed_key')->all());
            $this->assertSame(count(\App\Models\CostBreakdownPool::SEED_POOLS), \App\Models\CostBreakdownPool::where('month', '2026-10')->count());

            TsaShift::all()->each(fn ($t) => \App\Models\CostBreakdownTsaEntry::updateOrCreate(['month' => '2026-10', 'tsa_id' => $t->id], ['base_salary' => 15000]));
            $supervisor = CostBreakdownRole::where(['month' => '2026-10', 'seed_key' => 'supervisor'])->sole();
            $supervisor->update(['base_salary' => 30000]);
            $roles = CostBreakdownRole::where('month', '2026-10')->whereIn('seed_key', ['qa_specialist', 'supervisor'])->get();
            $qa = $roles->firstWhere('seed_key', 'qa_specialist');
            // Supervisor ÷ every active partner TSA (3 here), same share for each.
            $this->assertSame(3, CostBreakdownRole::divisorCount($supervisor->overhead_divisor, $supervisor));
            $refs = TsaDailyRateService::partnerOverheadRefsByTeam($roles, CostBreakdownRole::overheadByRoleId($roles));

            $this->assertEqualsWithDelta([28000 / 3, 10000], $refs['PEAK.CO'], 0.001);
            $this->assertEqualsWithDelta([28000 / 3, 10000], $refs['M&J'], 0.001);

            // A TSA with 0.00 base salary takes no share (2026-11-04).
            TsaShift::create(['tsa_key' => 'M&J:NEW', 'display_name' => 'New', 'team' => 'M&J', 'active' => true]);
            \App\Support\RequestMemo::flush();
            $this->assertSame(3, CostBreakdownRole::divisorCount($supervisor->overhead_divisor, $supervisor));
        });
    }

    public function test_partners_pnl_shares_income_before_opex_then_takes_tax_and_opex(): void
    {
        $this->syncPeak();
        $this->actingAs($this->admin());

        $this->get('/partners/expected-income?date_from=2026-10-05&date_to=2026-10-05&team=peak-co')->assertOk()
            ->assertSee('Expected Shared Income from Partnership')->assertSee('Standard Cost Per Lead')->assertSee('Partnership share');
        $this->get('/data/expected-income?date_from=2026-10-05&date_to=2026-10-05')->assertOk()
            ->assertDontSee('Expected Shared Income from Partnership')->assertSee('Standard Cost Per Message');

        $this->patch('/partners/expected-income/share-rate', ['rate' => 40])->assertRedirect();
        $this->patch('/data/expected-income/share-rate', ['rate' => 40])->assertNotFound();
        DataSet::reset();

        $row = ['gross_sales' => 1000, 'tax_allocation' => 30, 'product_cost' => 100, 'advertising_cost' => 50, 'salaries' => 20];
        $tsd = \App\Support\ExpectedIncomeCalculator::derive($row);
        $this->assertEqualsWithDelta(1000 - 250 - 30 - 100, $tsd['gross_profit'], 0.001, 'TSD unchanged: tax inside Gross Profit');

        DataSet::onPartners(function () use ($row) {
            $d = \App\Support\ExpectedIncomeCalculator::derive($row);
            $ibo = 1000 - 250 - 100 - 50 - (750 * 0.0224) - 0;
            $this->assertEqualsWithDelta(650, $d['gross_profit'], 0.001);
            $this->assertEqualsWithDelta($ibo, $d['income_before_opex'], 0.001);
            $this->assertEqualsWithDelta($ibo * 0.4, $d['shared_income'], 0.001);
            $this->assertEqualsWithDelta($ibo * 0.4 - 30 - 20, $d['net_income'], 0.001);

            $taxed = \App\Support\ExpectedIncomeCalculator::withOverriddenTaxAllocation($d, 50);
            $this->assertEqualsWithDelta($ibo * 0.4 - 50 - 20, $taxed['net_income'], 0.001);
            $opex = \App\Support\ExpectedIncomeCalculator::withOverriddenOperatingCosts($d, ['salaries' => 70]);
            $this->assertEqualsWithDelta($ibo * 0.4 - 30 - 70, $opex['net_income'], 0.001);
        });
    }

    public function test_partner_tsas_list_under_the_shared_supervisor_in_salary_breakdown(): void
    {
        $this->syncPeak();
        $tsa = DataSet::onPartners(fn () => TsaShift::sole());

        $html = $this->actingAs($this->admin())->get('/partners/cost-breakdown?month=2026-10')->assertOk()->getContent();

        $this->assertStringContainsString('data-tsa-salary-row data-tsa-id="' . $tsa->id . '"', $html);
        $supervisorAt = strpos($html, 'Telesales Supervisor');
        $this->assertGreaterThan($supervisorAt, strpos($html, 'data-tsa-salary-row'), 'TSA rows follow the supervisor');
    }

    /** 2026-11-12: Product Cost is copied from each partner's own Expected
     *  Income on every sync and can't be typed on the Partners pages. */
    public function test_product_cost_is_copied_from_the_partner_and_not_editable(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-12 12:00:00');
        Http::fake(['peak-co*/api/tsd-feed/product-costs*' => Http::response(['rows' => [
            ['product_id' => 7, 'tsa_id' => null, 'entry_date' => '2026-11-10', 'product_cost' => 941],
            ['product_id' => 7, 'tsa_id' => 3, 'entry_date' => '2026-11-10', 'product_cost' => 120.5],
            ['product_id' => 99, 'tsa_id' => null, 'entry_date' => '2026-11-10', 'product_cost' => 5], // unknown product: ignored
        ]])]);
        $this->syncPeak();
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'product-costs') && ($r->data()['from'] ?? null) === '2026-09-11');

        [$productId, $tsaId] = DataSet::onPartners(fn () => [Product::sole()->id, TsaShift::sole()->id]);
        DataSet::onPartners(function () use ($productId, $tsaId) {
            $cost = fn ($tsa) => (float) ExpectedIncomeEntry::where('product_id', $productId)->where('tsa_id', $tsa)->whereDate('entry_date', '2026-11-10')->value('product_cost');
            $this->assertSame(941.0, $cost(null));
            $this->assertSame(120.5, $cost($tsaId));
            $this->assertSame(2, ExpectedIncomeEntry::count());
            // A day the partner no longer has a cost for goes back to 0 on the next sync.
            ExpectedIncomeEntry::create(['product_id' => $productId, 'tsa_id' => null, 'entry_date' => '2026-11-11', 'product_cost' => 50]);
        });
        app(PartnerSync::class)->sync('peak-co');
        DataSet::onPartners(fn () => $this->assertSame(0.0, (float) ExpectedIncomeEntry::whereDate('entry_date', '2026-11-11')->value('product_cost')));

        $admin = $this->admin();
        $this->actingAs($admin)->patchJson("/partners/expected-income/{$productId}/2026-11-10", ['product_cost' => 1])->assertStatus(422);
        $html = $this->actingAs($admin)->get('/partners/expected-income?date_from=2026-11-10&date_to=2026-11-10')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-field="product_cost"', $html);
        \Illuminate\Support\Carbon::setTestNow();
    }
}
