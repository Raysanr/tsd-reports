<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\TsaShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadsReportProductStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(20, 0));
        $this->actingAs(User::factory()->admin()->create());

        $this->order('a1', 'Sinuxyl', 'SINUXYL');
        $this->order('a2', 'Sinuxyl', 'SINUXYL');
        $this->order('b1', 'Audicure', 'AUDICURE');
        $this->product('AUDICURE')->forceFill(['is_active' => false])->save();
    }

    private function product(string $name): Product
    {
        return Product::where('display_name', $name)->firstOrFail();
    }

    private function order(string $id, string $item, string $tag): void
    {
        $shift = TsaShift::where('team', 'SH Naturals')->first();
        Order::create([
            'pancake_order_id' => $id, 'team' => 'SH Naturals', 'tsa_name' => $shift->tsa_key,
            'disposition' => 'CONFIRMED VIA CALL', 'product' => $item,
            'raw_tags' => [$tag, strtoupper($shift->tsa_key), 'CONFIRMED VIA CALL'],
            'is_upsell' => false, 'status_code' => 1,
            'pancake_created_at' => now(), 'synced_at' => now(),
        ]);
    }

    private function report(string $team, ?string $status, int $daysBack = 0)
    {
        return $this->get(route('leads-report', array_filter([
            'team' => $team, 'range' => 'dates', 'product_status' => $status,
            'date_from' => now()->subDays($daysBack)->toDateString(), 'date_to' => now()->toDateString(),
        ])))->assertOk();
    }

    public function test_totals_match_the_filter_on_every_view(): void
    {
        foreach ([['sh-naturals', 0], ['sh-naturals', 2], ['all', 0]] as [$team, $days]) {
            foreach (['active' => [2, 1], 'inactive' => [1, 2], 'all' => [3, 0]] as $status => [$total, $other]) {
                $response = $this->report($team, $status, $days);
                $this->assertSame($total, $response->viewData('grandTotal')['total'], "$team/$days/$status");
                $this->assertSame($other, $response->viewData('otherStatusLeads'), "$team/$days/$status other");
                if ($team !== 'all') {
                    $this->assertSame($total, collect($response->viewData('grandTotalHourlyRows'))->sum('row.total'));
                }
            }
        }
    }

    public function test_active_is_the_default_and_the_choice_is_remembered(): void
    {
        $this->assertSame('active', $this->report('sh-naturals', null)->viewData('productStatus'));
        $this->report('sh-naturals', 'inactive');
        $this->assertSame('inactive', $this->report('all', null)->viewData('productStatus'));
    }

    public function test_grand_total_drilldown_follows_the_filter(): void
    {
        foreach (['active' => 2, 'inactive' => 1, 'all' => 3] as $status => $count) {
            $this->getJson(route('leads-report.drilldown', [
                'team' => 'sh-naturals', 'date_from' => now()->toDateString(), 'product_status' => $status,
            ]))->assertOk()->assertJsonCount($count);
        }
    }

    public function test_admin_saves_the_checklist(): void
    {
        $sinuxyl = $this->product('SINUXYL');
        $audicure = $this->product('AUDICURE');
        $unlisted = $this->product('PTERYGIUM');

        $this->post(route('leads-report.product-status'), [
            'product_ids' => "{$sinuxyl->id},{$audicure->id}", 'active' => [$audicure->id],
        ])->assertRedirect();

        $this->assertFalse($sinuxyl->fresh()->is_active);
        $this->assertTrue($audicure->fresh()->is_active);
        $this->assertTrue($unlisted->fresh()->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'product.deactivated']);
    }

    public function test_non_admin_can_filter_but_not_change_status(): void
    {
        $this->actingAs(User::factory()->normal()->create());
        $sinuxyl = $this->product('SINUXYL');

        $this->post(route('leads-report.product-status'), ['product_ids' => (string) $sinuxyl->id]);
        $this->assertTrue($sinuxyl->fresh()->is_active);
        $this->report('sh-naturals', 'all')->assertDontSee('productStatusModal')->assertDontSee('Set active products');
    }
}
