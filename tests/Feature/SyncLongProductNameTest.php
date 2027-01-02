<?php

namespace Tests\Feature;

use App\Models\LeadSyncRun;
use App\Models\LeadSyncSkip;
use App\Models\Order;
use App\Models\Setting;
use App\Models\SyncRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 2026-12-27: a 277-character product name crashed both Pancake syncs every
 *  minute for two hours, and Sync Health showed nothing. SQLite doesn't enforce
 *  varchar(255) like production's Postgres, so these check the stored length. */
class SyncLongProductNameTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('pancake_api_key', 'test-key');
        Setting::set('shop_id', '30037101');
        Http::fake(['pos.pages.fm/api/v1/shops/*/orders*' => Http::response(['data' => [$this->order()]])]);
    }

    private function order(): array
    {
        return [
            'id' => 7001, 'status' => 1, 'total_price' => 499,
            'bill_full_name' => 'Juana Cruz', 'bill_phone_number' => '09170000000', 'note' => 'DUPLICATED BY LOGISTICS',
            'inserted_at' => now('UTC')->format('Y-m-d\TH:i:s'), 'updated_at' => now('UTC')->format('Y-m-d\TH:i:s'),
            'tags' => [['name' => 'NOT ANSWERING']],
            'items' => [['variation_info' => ['name' => 'SINUXYL ' . str_repeat('ñ', 300), 'display_id' => str_repeat('x', 300)]]],
        ];
    }

    private function crash(string $command): void
    {
        try {
            Artisan::call($command);
            $this->fail('The crash must still surface to the scheduler.');
        } catch (\Illuminate\Database\QueryException) {
        }
    }

    public function test_the_order_sync_clips_a_long_product_name(): void
    {
        Artisan::call('pancake:sync-today');

        $order = Order::where('pancake_order_id', '7001')->firstOrFail();
        $this->assertSame(255, mb_strlen($order->product));
        $this->assertLessThanOrEqual(255, mb_strlen((string) $order->base_product));
        $this->assertLessThanOrEqual(255, mb_strlen((string) $order->bundle_description));
        $this->assertSame('NOT ANSWERING', $order->disposition);
    }

    public function test_the_leads_sync_clips_a_long_product_name(): void
    {
        Artisan::call('pancake:sync-leads');

        $this->assertSame(255, mb_strlen(LeadSyncSkip::where('pancake_order_id', '7001')->firstOrFail()->item_name));
    }

    public function test_a_crashed_order_sync_is_recorded_without_customer_data(): void
    {
        Schema::drop('orders');
        $this->crash('pancake:sync-today');

        $run = SyncRun::latest('id')->firstOrFail();
        $this->assertFalse((bool) $run->success);
        $this->assertStringContainsString('Sync crashed', $run->error_message);
        $this->assertStringNotContainsString('09170000000', $run->error_message);
        $this->assertSame('', (string) Setting::get('pancake_sync_running'));
    }

    public function test_a_crashed_leads_sync_is_recorded_without_customer_data(): void
    {
        Schema::drop('lead_sync_skips');
        $this->crash('pancake:sync-leads');

        $run = LeadSyncRun::latest('id')->firstOrFail();
        $this->assertFalse((bool) $run->success);
        $this->assertStringContainsString('Sync crashed', $run->error_message);
        $this->assertStringNotContainsString('09170000000', $run->error_message);
    }
}
