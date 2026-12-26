<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\TsaShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** RTS / Delivered → Funnel, Per Product and Stuck Orders tabs. */
class RtsReportLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    private function order(string $id, int $status, float $amount, array $extra = []): Order
    {
        return Order::create($extra + [
            'pancake_order_id' => $id, 'team' => 'SH Naturals', 'tsa_name' => TsaShift::where('team', 'SH Naturals')->first()->tsa_key,
            'product' => 'CANPRO', 'is_upsell' => true, 'raw_tags' => ['CANPRO', 'UPSELL TSD - CANPRO'],
            'status_code' => $status, 'amount' => $amount, 'pancake_created_at' => now(), 'synced_at' => now(),
        ]);
    }

    private function seedOrders(): void
    {
        $this->order('new', 0, 100);
        $this->order('stock', 11, 150);
        $this->order('canceled', 6, 200);
        $this->order('shipped', 2, 300);
        $this->order('returned', 5, 400);
        $this->order('received', 3, 600);
        $this->order('deleted', 7, 999); // never counts
        $this->order('unmatched', 3, 50, ['product' => 'ZZZ', 'raw_tags' => ['UPSELL TSD - ZZZ']]);
    }

    private function ids(array $query): array
    {
        return collect($this->getJson(route('rts-report.drilldown', $query + ['team' => 'all', 'date_from' => today()->toDateString()]))
            ->assertOk()->json())->pluck('id')->sort()->values()->all();
    }

    public function test_every_tab_renders_with_no_orders(): void
    {
        foreach (['funnel', 'products', 'stuck'] as $tab) {
            $this->get(route('rts-report', ['tab' => $tab]))->assertOk();
        }
        $this->get('/rts-report/nope')->assertNotFound();
    }

    public function test_funnel_counts_each_stage_and_its_drilldown_matches(): void
    {
        $this->seedOrders();
        $funnel = $this->get(route('rts-report', ['tab' => 'funnel']))->assertOk()->viewData('funnel');

        $this->assertSame([7, 4, 2], array_column($funnel['steps'], 'qty'));
        $this->assertSame(['unfulfilled' => 1, 'awaiting_stock' => 1, 'cancelled' => 1, 'fulfilled' => 1, 'returns' => 1, 'delivered' => 2],
            array_column($funnel['stages'], 'qty', 'column'));
        $this->assertEqualsWithDelta($funnel['steps'][0]['amount'], array_sum(array_column($funnel['stages'], 'amount')), 0.001);

        foreach ([...$funnel['steps'], ...$funnel['stages']] as $cell) {
            $this->assertCount($cell['qty'], $this->ids(['column' => 'life-' . $cell['column'], 'product' => 'step']), $cell['column']);
        }
        $this->assertSame(['canceled'], $this->ids(['column' => 'life-cancelled']));
    }

    public function test_product_rows_add_up_and_drill_down_to_their_own_orders(): void
    {
        $this->seedOrders();
        $view = $this->get(route('rts-report', ['tab' => 'products']))->assertOk();
        $rows = $view->viewData('productRows');
        $total = $view->viewData('productTotal');

        $this->assertSame($total['all']['qty'], $rows->sum('all.qty'));
        $main = $rows->first();
        $other = $rows->firstWhere('product_id', 0);
        $this->assertNotSame(0, $main['product_id']);
        $this->assertEqualsWithDelta(40, $main['rts_pct'], 0.001); // 400 / (400 + 600)
        $this->assertSame(1, $other['all']['qty']);
        $this->assertSame(['returned'], $this->ids(['column' => 'life-returns', 'product' => $main['product_id']]));
        $this->assertSame(['received'], $this->ids(['column' => 'life-delivered', 'product' => $main['product_id']]));
        $this->assertSame(['unmatched'], $this->ids(['column' => 'life-all', 'product' => 0]));
    }

    public function test_stuck_lists_only_orders_past_their_limit(): void
    {
        $old = fn (int $ordered, ?int $updated) => ['pancake_created_at' => now()->subDays($ordered), 'pancake_updated_at' => $updated === null ? null : now()->subDays($updated)];
        $this->order('ship-stuck', 2, 300, $old(12, 9));
        $this->order('ship-stuck-longer', 2, 300, $old(20, 15));
        $this->order('ship-moving', 2, 300, $old(12, 1));
        $this->order('confirmed-stuck', 1, 100, $old(4, null)); // no update time: counts from the order date
        $this->order('done', 3, 100, $old(30, 20));
        $this->order('too-old', 2, 100, $old(90, 80));

        $groups = $this->get(route('rts-report', ['tab' => 'stuck']))->assertOk()->viewData('stuckGroups')->keyBy('label');

        $this->assertSame(['ship-stuck-longer', 'ship-stuck'], $groups['Shipped, not delivered']['rows']->pluck('id')->all());
        $this->assertSame([15, 9], $groups['Shipped, not delivered']['rows']->pluck('days')->all());
        $this->assertSame(['confirmed-stuck'], $groups['Confirmed, not shipped']['rows']->pluck('id')->all());
        $this->assertSame(3, $groups->sum(fn ($g) => $g['rows']->count()));
    }
}
