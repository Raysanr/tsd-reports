<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Setting;
use App\Models\TsaShift;
use App\Models\User;
use App\Support\ActualSplit;
use App\Support\OrderProvince;
use App\Support\ProvinceRts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** RTS / Delivered → Heatmap: province capture, backfill and the map's numbers. */
class RtsHeatmapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    private function order(string $id, int $status, float $amount, ?string $province, int $daysAfterStart = 8): Order
    {
        $at = ProvinceRts::firstDay()->addDays($daysAfterStart)->setTime(10, 0);

        return Order::create([
            'pancake_order_id' => $id, 'team' => 'SH Naturals', 'tsa_name' => TsaShift::where('team', 'SH Naturals')->first()->tsa_key,
            'product' => 'CANPRO', 'is_upsell' => true, 'raw_tags' => ['CANPRO', 'UPSELL TSD - CANPRO'], 'status_code' => $status,
            'amount' => $amount, 'province' => $province, 'pancake_created_at' => $at, 'pancake_inserted_at' => $at, 'synced_at' => now(),
        ]);
    }

    public function test_province_is_read_from_the_shipping_address(): void
    {
        $read = fn (array $address) => OrderProvince::fromRaw(['shipping_address' => $address]);

        $this->assertSame('Rizal', $read(['province_id' => '63_753', 'province_name' => 'Rizal']));
        $this->assertSame('Rizal', $read(['province_id' => '63_993']));
        $this->assertSame('Metro Manila', $read(['province_name' => 'Manila']));
        $this->assertSame('Tawi-Tawi', $read(['province_name' => 'TAWI TAWI']));
        $this->assertSame('', $read(['province_name' => 'Somewhere']));
        $this->assertSame('', $read(['province_id' => null]));
        $this->assertSame('', OrderProvince::fromRaw([]));
    }

    public function test_every_province_name_has_a_shape_on_the_map(): void
    {
        $shapes = collect(json_decode(file_get_contents(public_path('data/ph-provinces.json')), true)['provinces'])->pluck('n');

        $this->assertEqualsCanonicalizing($shapes->all(), array_values(OrderProvince::BY_ID));
    }

    public function test_cells_match_the_other_tabs_numbers(): void
    {
        $before = (int) ProvinceRts::dataFrom()->diffInDays(ProvinceRts::firstDay());
        $this->order('ret', 5, 400, 'Cebu');
        $this->order('del', 3, 600, 'Cebu');
        $this->order('week-one', 16, 100, 'Cebu', 0);
        $this->order('no-province', 3, 50, '');
        $this->order('not-checked', 3, 70, null);
        $this->order('moving', 2, 500, 'Cebu');
        $this->order('canceled', 6, 900, 'Cebu');
        $this->order('today', 3, 900, 'Cebu', (int) ProvinceRts::firstDay()->diffInDays(today()));
        $this->order('too-old', 3, 900, 'Cebu', -1 - $before);

        $heat = $this->get(route('rts-report', ['tab' => 'heatmap']))->assertOk()->assertSee('Still filling in provinces')->assertSee('Delivered %')->assertSee('data-v="del"', false)->viewData('heat');
        $cells = collect($heat['cells']);
        $cebu = $cells->where(0, 'Cebu');

        $this->assertSame([1, 3], [$cebu->sum(3), $cebu->sum(4)]);
        $this->assertEquals([400, 1600], [$cebu->sum(5), $cebu->sum(6)]);
        $this->assertSame([$before, $before + 8, $heat['days'] - 1], $cebu->pluck(2)->unique()->sort()->values()->all());
        $this->assertSame([$before, 12], [$heat['first'], $heat['weeks']]);
        $this->assertSame(1, $heat['unchecked']);
        $this->assertSame(2, $cells->where(0, '')->sum(4));
        $this->assertSame([1, 5], [$heat['open'][$before + 8], $heat['all'][$before + 8]]);

        $split = ActualSplit::forTsaKeys(TsaShift::pluck('tsa_key'), $heat['from'], today()->toDateString());
        $this->assertEqualsWithDelta($split['returns'], $cells->sum(5), 0.001);
        $this->assertEqualsWithDelta($split['delivered'], $cells->sum(6), 0.001);
    }

    public function test_the_date_picker_keeps_its_own_dates(): void
    {
        $url = fn (array $query) => route('rts-report', ['tab' => 'heatmap'] + $query);

        $this->assertNull($this->get($url([]))->assertOk()->assertSee('drpTrigger', false)->viewData('heat')['pick']);
        $this->assertSame(['2026-12-01', '2026-12-15'], $this->get($url(['date_from' => '2026-12-15', 'date_to' => '2026-12-01']))->assertOk()->viewData('heat')['pick']);
        $this->assertNull($this->get($url(['date_from' => 'x', 'date_to' => '2026-12-15']))->viewData('heat')['pick'] ?? null);

        // the other tabs still open on their own dates
        $this->get($url(['date_from' => '2026-12-01', 'date_to' => '2026-12-15']))->assertSessionMissing('filters.rts_report.date_from');
    }

    public function test_backfill_fills_only_unchecked_orders_and_never_loops(): void
    {
        Setting::set('pancake_api_key', 'test-key');
        Setting::set('shop_id', '30037101');
        $this->order('1', 3, 100, null);
        $this->order('2', 3, 100, null);
        $this->order('3', 3, 100, 'Laguna');
        $this->order('gone', 3, 100, null);
        Http::fake(['pos.pages.fm/api/v1/shops/*/orders*' => Http::response(['data' => [
            ['id' => 1, 'shipping_address' => ['province_id' => '63_993']],
            ['id' => 2, 'shipping_address' => ['province_name' => null]],
            ['id' => 3, 'shipping_address' => ['province_id' => '63_753']],
        ]])]);

        $this->artisan('pancake:backfill-provinces')->assertSuccessful();
        $this->assertSame(['1' => 'Rizal', '2' => '', '3' => 'Laguna', 'gone' => ''], Order::orderBy('id')->pluck('province', 'pancake_order_id')->all());

        $this->artisan('pancake:backfill-provinces')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_backfill_leaves_orders_unchecked_when_pancake_fails(): void
    {
        Setting::set('pancake_api_key', 'test-key');
        Setting::set('shop_id', '30037101');
        $this->order('1', 3, 100, null);
        Http::fake(['*' => Http::response(['message' => 'api_key is invalid'], 403)]);

        $this->artisan('pancake:backfill-provinces')->assertFailed();
        $this->assertNull(Order::first()->province);
    }

    public function test_sync_saves_the_province(): void
    {
        Setting::set('pancake_api_key', 'test-key');
        Setting::set('shop_id', '30037101');
        $now = now('UTC')->format('Y-m-d\TH:i:s');
        Http::fake(['pos.pages.fm/api/v1/shops/*/orders*' => Http::response(['data' => [[
            'id' => 77, 'status' => 1, 'inserted_at' => $now, 'updated_at' => $now, 'tags' => [['name' => 'CANPRO']],
            'items' => [], 'shipping_address' => ['province_id' => '63_753', 'province_name' => 'Rizal'],
        ]]])]);

        $this->artisan('pancake:sync-today');
        $this->assertSame('Rizal', Order::where('pancake_order_id', '77')->value('province'));
    }

    public function test_backfill_skips_days_the_map_does_not_show(): void
    {
        Setting::set('pancake_api_key', 'test-key');
        Setting::set('shop_id', '30037101');
        $first = ProvinceRts::firstDay();
        $this->order('too-old', 3, 100, null, -1 - (int) ProvinceRts::dataFrom()->diffInDays($first));
        $this->order('last-day', 3, 100, null, (int) $first->diffInDays(today()));
        Http::fake(['*' => Http::response(['data' => [['id' => 'last-day', 'shipping_address' => ['province_name' => 'Cebu']]]])]);

        $this->artisan('pancake:backfill-provinces', ['--days' => 5])->assertSuccessful();

        $this->assertSame('Cebu', Order::where('pancake_order_id', 'last-day')->value('province'));
        $this->assertNull(Order::where('pancake_order_id', 'too-old')->value('province'));
    }

    public function test_numbers_are_due_sooner_while_provinces_are_being_filled_in(): void
    {
        $this->assertTrue(ProvinceRts::isStale());
        $order = $this->order('1', 3, 100, null);
        ProvinceRts::refresh();
        $this->assertFalse(ProvinceRts::isStale());
        $this->travel(11)->minutes();
        $this->assertTrue(ProvinceRts::isStale());

        $order->update(['province' => 'Cebu']);
        ProvinceRts::refresh();
        $this->travel(11)->minutes();
        $this->assertFalse(ProvinceRts::isStale());
        $this->travel(20)->minutes();
        $this->assertTrue(ProvinceRts::isStale());
    }

    /** The scheduler and the website run with different APP_NAMEs, so different cache prefixes. */
    public function test_the_website_reads_what_the_scheduler_worked_out(): void
    {
        config(['cache.prefix' => 'scheduler-']);
        $this->order('1', 3, 100, 'Cebu');
        ProvinceRts::refresh();

        config(['cache.prefix' => 'website-']);
        app('cache')->forgetDriver('shared');
        $this->order('2', 3, 100, 'Cebu');

        $this->assertFalse(ProvinceRts::isStale());
        $this->assertSame(1, collect(ProvinceRts::data()['cells'])->sum(4)); // the saved copy, not a new count
    }
}
