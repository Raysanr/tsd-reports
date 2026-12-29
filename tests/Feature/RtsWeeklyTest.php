<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\TsaShift;
use App\Models\User;
use App\Support\ReturnReason;
use App\Support\WeeklyRts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** RTS / Delivered → Weekly, the per-TSA reasons table and the admins' weekly notice. */
class RtsWeeklyTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = 'Wrong product/Wrong COD/Late delivery/Fake order/Changed mind/Damaged goods';
    private int $next = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 10:00:00'); // Tuesday
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function orders(int $count, string $day, int $status, array $extra = []): void
    {
        for ($i = 0; $i < $count; $i++) {
            Order::create($extra + [
                'pancake_order_id' => (string) $this->next++, 'team' => 'SH Naturals', 'tsa_name' => $this->tsas()[0],
                'product' => 'CANPRO', 'is_upsell' => true, 'raw_tags' => ['CANPRO', 'UPSELL TSD - CANPRO'], 'status_code' => $status,
                'amount' => 100, 'returned_reason' => ReturnReason::isReturned($status) ? self::REFUSED : null, 'province' => 'Cebu',
                'pancake_created_at' => $day, 'pancake_inserted_at' => $day, 'synced_at' => now(),
            ]);
        }
    }

    private function tsas(): array
    {
        return TsaShift::where('team', 'SH Naturals')->orderBy('id')->limit(2)->pluck('tsa_key')->all();
    }

    private function seedWeeks(): void
    {
        $this->orders(6, '2026-12-07 09:00:00', 3);
        $this->orders(4, '2026-12-13 23:30:00', 5);      // Sunday night: still that week, 40%
        $this->orders(32, '2026-12-14 00:10:00', 3);
        $this->orders(6, '2026-12-16 09:00:00', 5, ['tsa_name' => $this->tsas()[1], 'province' => '']);
        $this->orders(2, '2026-12-16 09:00:00', 5, ['returned_reason' => 'Other reason']); // 8 of 40 = 20%
        $this->orders(5, '2026-12-22 09:00:00', 3);
        $this->orders(5, '2026-12-22 09:00:00', 2);      // half still on the way
    }

    private function weekly(array $query = [])
    {
        return $this->get(route('rts-report', ['tab' => 'weekly'] + $query))->assertOk();
    }

    public function test_opens_on_the_latest_nearly_finished_week_and_compares_it(): void
    {
        $this->seedWeeks();
        $data = $this->weekly()->assertDontSee('Too early to judge')->viewData('weekly');

        $this->assertSame(['2026-12-14', '2026-12-07'], [$data['week']['monday'], $data['before']['monday']]);
        $this->assertSame([40, 32, 8, 0], [$data['week']['orders'], $data['week']['delivered'], $data['week']['returned'], $data['week']['open']]);
        $this->assertEqualsWithDelta(20, $data['week']['rts_pct'], 0.001);
        $this->assertSame('down 20.0 points', WeeklyRts::change($data['week'], $data['before']));
        $this->assertSame(['mixed' => [6, 4], 'other' => [2, 0]], WeeklyRts::top($data['week'], $data['before'], 'reasons')
            ->mapWithKeys(fn ($l) => [$l['key'] => [$l['returned'], $l['was']]])->all());
        $this->assertSame(['No province in Pancake', 'Cebu'], WeeklyRts::top($data['week'], $data['before'], 'provinces')->pluck('name')->all());
        foreach (['reasons', 'products', 'provinces'] as $list) {
            $this->assertSame(8, collect($data['week'][$list])->sum('returned'), $list);
        }
        $this->assertCount(6, $data['trend']);
    }

    public function test_a_picked_newer_week_is_marked_too_early_and_bad_picks_are_ignored(): void
    {
        $this->seedWeeks();
        $this->weekly(['week' => '2026-12-24'])->assertSee('Too early to judge: 5 of 10 orders');
        foreach (['2026-12-28', '2020-01-01', 'nope', ['x']] as $bad) {
            $this->assertSame('2026-12-14', $this->weekly(['week' => $bad])->viewData('weekly')['week']['monday']);
        }
    }

    public function test_per_tsa_reasons_add_up_and_open_their_orders(): void
    {
        $this->seedWeeks();
        [$first, $second] = $this->tsas();
        $range = ['date_from' => '2026-12-14', 'date_to' => '2026-12-20'];
        $table = $this->get(route('rts-report', $range))->assertOk()->assertSee('Why Each TSA', false)->viewData('tsaReturns');
        $rows = collect($table['rows'])->keyBy('key');

        $this->assertSame([$second, $first], $rows->keys()->all()); // highest RTS % first
        $this->assertSame([6, 6, ['mixed' => 6, 'other' => 0], false], [$rows[$second]['returned'], $rows[$second]['finished'], $rows[$second]['why'], $rows[$second]['high']]); // 100%, but only 6 orders
        $this->assertSame(8, $table['total']['returned']);
        foreach ($table['rows'] as $row) {
            $this->assertSame($row['returned'], array_sum($row['why']) + $row['other']);
        }
        $this->getJson(route('rts-report.drilldown', $range + ['team' => 'all', 'tsa' => $second, 'column' => 'life-reason-mixed']))->assertJsonCount(6);
        $this->assertSame($table, $this->weekly()->viewData('weekly')['week']['tsas']);
    }

    public function test_high_needs_enough_finished_orders(): void
    {
        [$first, $second] = $this->tsas();
        $this->orders(60, '2026-12-15 09:00:00', 3);
        $this->orders(24, '2026-12-15 09:00:00', 3, ['tsa_name' => $second]);
        $this->orders(6, '2026-12-15 09:00:00', 5, ['tsa_name' => $second]);
        $rows = collect($this->weekly()->viewData('weekly')['week']['tsas']['rows'])->pluck('high', 'key')->all();
        $this->assertSame([$second => true, $first => false], $rows);
    }

    public function test_the_notice_is_for_admins_only_and_names_no_product(): void
    {
        $this->assertNull(WeeklyRts::notice());
        cache()->store('shared')->flush();
        $this->seedWeeks();
        $this->get(route('hub'))->assertOk()->assertSee('rts-week-2026-12-28')->assertSee('down 20.0 points from Dec 7', false);
        $this->assertStringNotContainsString('CANPRO', json_encode(WeeklyRts::notice()));
        $this->actingAs(User::factory()->normal()->create())->get(route('hub'))->assertOk()->assertDontSee('rts-week-');
    }

    public function test_empty_weeks_render(): void
    {
        $this->weekly()->assertSee('No returned upsell orders');
        $this->get(route('rts-report'))->assertOk()->assertDontSee('rtsTsaReasonTable');
    }
}
