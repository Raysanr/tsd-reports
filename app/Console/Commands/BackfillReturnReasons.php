<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Setting;
use App\Support\CourierNotes;
use App\Support\ExpectedIncomeCalculator;
use App\Support\ReturnReason;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Fills orders.returned_reason, courier_reason and failed_days for returned TSA
 * orders missing any of them: those synced before the columns existed, and any
 * marked returned by something other than the order sync. Only reads from
 * Pancake, and only writes rows still missing something.
 */
class BackfillReturnReasons extends Command
{
    private const AT_ONCE = 10;

    protected $signature = 'pancake:backfill-return-reasons {--limit=300 : Most orders to check in this run}';

    protected $description = 'Fill in why already-synced orders were returned, for RTS / Delivered → Reasons';

    public function handle(): int
    {
        $missing = fn ($q) => $q->whereNull('returned_reason')->orWhereNull('failed_days');
        $ids = Order::where($missing)
            ->whereIn('status_code', ExpectedIncomeCalculator::ACTUAL_STATUS_BUCKETS['actual_returns'])
            ->whereNotNull('tsa_name')->where('tsa_name', '!=', '')
            ->orderByDesc('pancake_inserted_at')->orderByDesc('id')
            ->limit(max(1, (int) $this->option('limit')))->pluck('pancake_order_id');

        if ($ids->isEmpty()) {
            $this->info('Every returned order has been checked.');
            return self::SUCCESS;
        }

        $apiKey = Setting::get('pancake_api_key', '');
        $shopId = Setting::get('shop_id', '');
        if (empty($apiKey) || empty($shopId)) {
            $this->error('pancake_api_key / shop_id not configured.');
            return self::FAILURE;
        }

        $filled = 0;
        foreach ($ids->chunk(self::AT_ONCE) as $chunk) {
            $responses = Http::pool(fn ($pool) => $chunk->map(fn ($id) => $pool->as((string) $id)->timeout(15)
                ->get("https://pos.pages.fm/api/v1/shops/{$shopId}/orders/{$id}", ['api_key' => $apiKey]))->all());

            $ok = 0;
            foreach ($responses as $id => $response) {
                if (!$response instanceof Response) {
                    continue; // connection failed: stays unchecked, the next run retries it
                }
                // 404 = deleted in Pancake: checked, none.
                if ($response->status() !== 404 && !($response->successful() && is_array($response->json('data')))) {
                    continue;
                }
                $ok++;
                $order = $response->json('data') ?? [];
                $filled += Order::where($missing)->where('pancake_order_id', (string) $id)->toBase()
                    ->update(['returned_reason' => $order ? ReturnReason::clean($order['returned_reason_name'] ?? null)
                        : DB::raw("COALESCE(returned_reason, '')")] + CourierNotes::read($order)); // deleted: keep the reason we have
            }

            if ($ok === 0) {
                $this->error("Pancake did not answer; stopped after {$filled} orders.");
                return self::FAILURE;
            }
        }

        $this->info("{$filled} returned orders checked.");

        return self::SUCCESS;
    }
}
