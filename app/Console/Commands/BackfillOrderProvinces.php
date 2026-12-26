<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Setting;
use App\Support\OrderProvince;
use App\Support\ProvinceRts;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Fills orders.province for orders synced before the column existed. Only
 * reads from Pancake and only ever writes rows whose province is still null.
 */
class BackfillOrderProvinces extends Command
{
    protected $signature = 'pancake:backfill-provinces {--days=3 : How many days of orders to fill in this run}';

    protected $description = 'Fill in the delivery province of already-synced orders for the RTS Heatmap';

    public function handle(): int
    {
        // Only days the map shows: newer orders get their province from the normal
        // sync, or here once their week joins the 12-week period.
        $since = ProvinceRts::firstDay();
        $until = $since->copy()->addWeeks(ProvinceRts::WEEKS);
        $days = Order::whereNull('province')->where('pancake_inserted_at', '>=', $since)->where('pancake_inserted_at', '<', $until)
            ->selectRaw('DATE(pancake_inserted_at) as d')->groupBy('d')->orderByDesc('d')
            ->limit(max(1, (int) $this->option('days')))->pluck('d');

        if ($days->isEmpty()) {
            $this->info('Every order in the heatmap period has been checked.');
            return self::SUCCESS;
        }

        $apiKey = Setting::get('pancake_api_key', '');
        $shopId = Setting::get('shop_id', '');
        if (empty($apiKey) || empty($shopId)) {
            $this->error('pancake_api_key / shop_id not configured.');
            return self::FAILURE;
        }

        foreach ($days as $day) {
            if (!$this->fillDay(Carbon::parse($day, 'Asia/Manila'), $apiKey, $shopId)) {
                return self::FAILURE; // the day stays unchecked, so the next run retries it
            }
        }

        return self::SUCCESS;
    }

    private function fillDay(Carbon $day, string $apiKey, string $shopId): bool
    {
        $byProvince = [];
        $unknown = [];
        for ($page = 1; $page <= 200; $page++) {
            try {
                $response = Http::timeout(30)->get("https://pos.pages.fm/api/v1/shops/{$shopId}/orders", [
                    'api_key' => $apiKey, 'page_size' => 100, 'page_number' => $page, 'updateStatus' => 'inserted_at',
                    'startDateTime' => $day->copy()->startOfDay()->timestamp, 'endDateTime' => $day->copy()->endOfDay()->timestamp,
                ]);
            } catch (\Throwable $e) {
                $this->error("  {$day->toDateString()} page {$page}: connection failed");
                return false;
            }
            if (!$response->successful() || !is_array($response->json('data'))) {
                $this->error("  {$day->toDateString()} page {$page}: HTTP {$response->status()}");
                return false;
            }

            $orders = $response->json('data');
            foreach ($orders as $raw) {
                $province = OrderProvince::fromRaw($raw);
                $byProvince[$province][] = (string) ($raw['id'] ?? '');
                if ($province === '' && !empty($raw['shipping_address']['province_name'])) {
                    $unknown[$raw['shipping_address']['province_name']] = true;
                }
            }
            if (count($orders) < 100) {
                break;
            }
        }

        $filled = 0;
        foreach ($byProvince as $province => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $filled += Order::whereNull('province')->whereIn('pancake_order_id', $chunk)->toBase()->update(['province' => $province]);
            }
        }

        // Orders Pancake no longer lists for that day (e.g. deleted): checked, none.
        $missing = Order::whereNull('province')->whereBetween('pancake_inserted_at', [
            $day->copy()->startOfDay()->toDateTimeString(), $day->copy()->endOfDay()->toDateTimeString(),
        ])->toBase()->update(['province' => '']);

        $this->info("  {$day->toDateString()}: {$filled} filled, {$missing} not found in Pancake");
        if ($unknown) {
            $this->warn('  Province names the map does not know: ' . implode(', ', array_keys($unknown)));
        }

        return true;
    }
}
