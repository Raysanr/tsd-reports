<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\UnlistedProducts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class UnlistedProductsTest extends TestCase
{
    use RefreshDatabase;

    private int $nextId = 900000;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-28 16:00:00');
        $this->actingAs(User::factory()->create());
    }

    private function orders(int $count, string $name, array $ids, string $day): void
    {
        for ($i = 0; $i < $count; $i++) {
            Order::create([
                'pancake_order_id'    => (string) $this->nextId++,
                'team'                => 'SH Naturals',
                'product'             => $name,
                'base_product'        => $name,
                'pancake_product_ids' => $ids,
                'amount'              => 299,
                'raw_tags'            => [],
                'pancake_created_at'  => "$day 10:00:00",
                'pancake_inserted_at' => "$day 10:00:00",
                'synced_at'           => now(),
            ]);
        }
    }

    public function test_lists_only_unknown_products_with_ten_orders_in_one_recent_day(): void
    {
        $this->orders(10, 'Zebra Spray', ['pos-zebra'], '2026-12-26');
        $this->orders(3, 'Zebra Spray', ['pos-zebra'], '2026-12-28');
        $this->orders(9, 'Quiet Balls', ['pos-quiet'], '2026-12-28');
        $this->orders(9, 'Quiet Balls', ['pos-quiet'], '2026-12-27');
        $this->orders(12, 'Old Trap', ['pos-old'], '2026-12-21'); // outside the 7 days
        $this->orders(12, 'SINUXYL', ['pos-any'], '2026-12-28');  // known by name

        $this->assertSame([[
            'name' => 'Zebra Spray', 'pos_id' => 'pos-zebra', 'today' => 3,
            'best' => 10, 'best_date' => '2026-12-26', 'total' => 13,
        ]], UnlistedProducts::list()->all());
    }

    public function test_linked_and_removed_products_are_not_listed(): void
    {
        $this->orders(11, 'Renamed In Pos', ['pos-linked'], '2026-12-28');
        $this->orders(11, 'Retired Thing', ['pos-retired'], '2026-12-28');
        Product::create(['display_name' => 'Something Else', 'pancake_product_ids' => ['pos-linked'], 'team' => 'SH Naturals', 'sort_order' => 90]);
        Product::create(['display_name' => 'Retired Thing', 'team' => 'SH Naturals', 'sort_order' => 91])->delete();

        $this->assertTrue(UnlistedProducts::list()->isEmpty());
        $this->get(route('hub.product-management'))->assertOk()->assertDontSee('Not set up yet');
    }

    public function test_page_shows_the_list_and_adding_the_product_clears_it(): void
    {
        $this->orders(10, 'Zebra Spray', ['pos-zebra'], '2026-12-28');

        $this->get(route('hub.product-management'))->assertOk()
            ->assertSee('Not set up yet (1)')->assertSee('data-pos-id="pos-zebra"', false);

        $this->post(route('product-management.store'), ['display_name' => 'Zebra Spray', 'match_keyword' => '', 'pancake_product_ids' => 'pos-zebra']);

        $this->get(route('hub.product-management'))->assertOk()->assertDontSee('Not set up yet');
    }
}
