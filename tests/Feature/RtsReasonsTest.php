<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Setting;
use App\Models\TsaShift;
use App\Models\User;
use App\Support\ReturnReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** RTS / Delivered → Reasons: why returned orders came back. */
class RtsReasonsTest extends TestCase
{
    use RefreshDatabase;

    private const MIXED = 'Wrong product/Wrong COD/Late delivery/Fake order/Changed mind/Damaged goods';
    private const NO_ANSWER = 'By shipping partner/CX FAULT/Rejected(Valid Proof) CX Unresponsive – No Answer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Setting::set('pancake_api_key', 'test-key');
        Setting::set('shop_id', '30037101');
    }

    private function order(string $id, int $status, float $amount, ?string $reason, array $extra = []): Order
    {
        return Order::create($extra + [
            'pancake_order_id' => $id, 'team' => 'SH Naturals', 'tsa_name' => $this->tsa('SH Naturals'),
            'product' => 'CANPRO', 'is_upsell' => true, 'raw_tags' => ['CANPRO', 'UPSELL TSD - CANPRO'], 'status_code' => $status,
            'amount' => $amount, 'returned_reason' => $reason, 'pancake_created_at' => now(), 'pancake_inserted_at' => now(), 'synced_at' => now(),
        ]);
    }

    private function tsa(string $team): string
    {
        return TsaShift::where('team', $team)->first()->tsa_key;
    }

    private function seedOrders(): void
    {
        $this->order('mix', 5, 100, self::MIXED);
        $this->order('call-1', 5, 200, 'Cannot contact/Number unreachable/Receiver unreachable');
        $this->order('call-2', 4, 300, self::NO_ANSWER, ['tsa_name' => $this->tsa('Eyecare Team'), 'team' => 'Eyecare Team']);
        $this->order('call-3', 5, 50, self::NO_ANSWER, ['product' => 'ZZZ', 'raw_tags' => ['UPSELL TSD - ZZZ']]);
        $this->order('storm', 5, 400, 'Road blocked/Natural disaster/storm/virus/Heavy rain');
        $this->order('blank', 5, 500, '');
        $this->order('new', 5, 600, null);
        $this->order('ok', 3, 999, null);
    }

    private function tab(array $query = [])
    {
        return $this->get(route('rts-report', ['tab' => 'reasons'] + $query))->assertOk();
    }

    private function ids(string $key, array $query = []): array
    {
        return collect($this->getJson(route('rts-report.drilldown', $query + ['team' => 'all', 'date_from' => today()->toDateString(), 'column' => "life-$key"]))
            ->assertOk()->json())->pluck('id')->sort()->values()->all();
    }

    public function test_pancake_wording_is_grouped_and_shortened(): void
    {
        foreach ([
            [self::MIXED, 'mixed', 'Wrong product, Wrong COD, Late delivery, Fake order, Changed mind, Damaged goods'],
            [self::NO_ANSWER, 'unreachable', 'CX Unresponsive – No Answer'],
            ['Coor. Shipped Parcel/Unresponsive', 'unreachable', 'Unresponsive'],
            ['Coor. Shipped Parcel/For Reschedule', 'reschedule', 'For Reschedule'],
            ['Sellers Fault/SELLERS FAULT / Fake or Invalid Order (TSD)', 'seller', 'Fake or Invalid Order (TSD)'],
            ['Coor. Shipped Parcel/Waiting for the delivery', 'waiting', 'Waiting for the delivery'],
            ['By shipping partner/CX FAULT/Rejected(Valid Proof) No Budget – Waiting for Salary', 'budget', 'No Budget – Waiting for Salary'],
            ['Coor. Shipped Parcel/CS is not in the area', 'away', 'CS is not in the area'],
            ["Customer's Fault 2.0/CX FAULT/Rejected(Valid Proof) Change of Mind – Family Declined", 'mind', 'Change of Mind – Family Declined'],
            ["Rider's or Courier's Fault/Rider's Fault/False Tag – Invalid Proof", 'courier', 'False Tag – Invalid Proof'],
            ['Other reason', 'other', 'Other reason'],
            ['By shipping partner/CS FAULT / Rejected (Valid Proof) - Customer has no order', 'small', 'Customer has no order'],
            ['', 'none', 'No reason in Pancake'],
            [null, 'unchecked', 'Not checked yet'],
        ] as [$raw, $group, $text]) {
            $this->assertSame([$group, $text], [ReturnReason::groupOf($raw), ReturnReason::text($raw)], (string) $raw);
        }
    }

    public function test_rows_add_up_to_the_returned_orders_and_open_their_own(): void
    {
        $this->seedOrders();
        $view = $this->tab()->assertSee('Still getting reasons from Pancake: 1 returned order to go');
        $rows = $view->viewData('reasonRows');

        $this->assertSame('unreachable', $rows[0]['key']);
        $this->assertSame(['small', 'none', 'unchecked'], $rows->pluck('key')->slice(-3)->values()->all());
        $this->assertSame(7, $rows->sum('qty'));
        $this->assertEqualsWithDelta(100, $rows->sum('share'), 0.001);
        $this->assertEqualsWithDelta(2150, $rows->sum('amount'), 0.001);
        $this->assertCount(7, $this->ids('returns'));

        foreach ($rows as $group) {
            $this->assertCount($group['qty'], $this->ids('reason-' . $group['key']), $group['key']);
            $this->assertContains($group['reasons']->sum('qty'), [0, $group['qty']], $group['key']);
            foreach ($group['reasons'] as $reason) {
                $this->assertCount($reason['qty'], $this->ids('reason-' . $reason['key']), $reason['label']);
            }
        }
        $this->assertSame(['call-1', 'call-2', 'call-3'], $this->ids('reason-unreachable'));
    }

    public function test_tsa_and_product_choices_filter_and_are_remembered(): void
    {
        $this->seedOrders();
        $eyecare = $this->tsa('Eyecare Team');

        $this->assertSame(1, $this->tab(['tsa' => $eyecare])->viewData('reasonRows')->sum('qty'));
        $this->assertSame(1, $this->tab()->viewData('reasonRows')->sum('qty'));
        $this->assertSame(['call-2'], $this->ids('reason-unreachable', ['tsa' => $eyecare]));
        $this->assertSame(7, $this->tab(['tsa' => ''])->viewData('reasonRows')->sum('qty'));

        // 0 = no product match, a real choice, not "all products"
        $this->assertSame(1, $this->tab(['product' => '0'])->assertSee('data-dd-product="0"', false)->viewData('reasonRows')->sum('qty'));
        $this->assertSame(['call-3'], $this->ids('reason-unreachable', ['product' => 0]));
        $this->assertSame(7, $this->tab(['tsa' => 'nobody', 'product' => ['x']])->viewData('reasonRows')->sum('qty'));
    }

    public function test_order_lists_on_the_other_tabs_show_the_reason(): void
    {
        $this->seedOrders();
        $rows = collect($this->getJson(route('rts-report.drilldown', ['team' => 'all', 'date_from' => today()->toDateString(), 'column' => 'rts']))->json())->keyBy('id');

        $this->assertSame('CX Unresponsive – No Answer', $rows['call-2']['reason']);
        $this->assertNull($rows['new']['reason']);
    }

    public function test_sync_saves_the_reason_only_for_returned_orders(): void
    {
        $now = now('UTC')->format('Y-m-d\TH:i:s');
        $raw = fn (int $id, int $status, ?string $reason) => ['id' => $id, 'status' => $status, 'inserted_at' => $now, 'updated_at' => $now,
            'tags' => [['name' => 'CANPRO']], 'items' => [], 'returned_reason_name' => $reason];
        Http::fake(['pos.pages.fm/api/v1/shops/*/orders*' => Http::response(['data' => [
            $raw(71, 5, self::NO_ANSWER . '     '), $raw(72, 3, null), $raw(73, 5, null),
        ]])]);

        $this->artisan('pancake:sync-today');
        $this->assertSame(['71' => self::NO_ANSWER, '72' => null, '73' => ''], Order::orderBy('pancake_order_id')->pluck('returned_reason', 'pancake_order_id')->all());
    }

    public function test_backfill_checks_each_returned_order_once(): void
    {
        $this->order('1', 5, 100, null);
        $this->order('2', 4, 100, null);
        $this->order('3', 5, 100, 'Other reason');
        $this->order('4', 3, 100, null);
        $this->order('5', 5, 100, null);
        $this->order('6', 5, 100, null);
        Http::fake([
            '*/orders/1*' => Http::response(['data' => ['id' => 1, 'returned_reason_name' => 'Other reason  ']]),
            '*/orders/2*' => Http::response(['data' => ['id' => 2, 'returned_reason_name' => null]]),
            '*/orders/5*' => Http::response([], 404),
            '*/orders/6*' => Http::response([], 500), // retried next time
        ]);

        $this->artisan('pancake:backfill-return-reasons')->assertSuccessful();
        $this->assertSame(['1' => 'Other reason', '2' => '', '3' => 'Other reason', '4' => null, '5' => '', '6' => null],
            Order::orderBy('pancake_order_id')->pluck('returned_reason', 'pancake_order_id')->all());
        Http::assertSentCount(4);

        $this->artisan('pancake:backfill-return-reasons')->assertFailed(); // only the failing one left
        Http::assertSentCount(5);
    }
}
