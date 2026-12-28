<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Order;
use App\Models\ProjectionColumn;
use App\Models\TsaShift;
use App\Models\TsaStatusLog;
use App\Models\User;
use App\Support\ProjectionCalculator;
use App\Support\ProjectionMonth;
use App\Support\TsaDailyTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Daily Target countdown (2026-11-27) — see App\Support\TsaDailyTarget. */
class TsaDailyTargetTest extends TestCase
{
    use RefreshDatabase;

    private function tsa(string $team): TsaShift
    {
        return TsaShift::where('team', $team)->firstOrFail();
    }

    private function userFor(TsaShift $tsa): User
    {
        return User::create(['name' => 'TSA', 'email' => "tsa{$tsa->id}@test.com", 'password' => bcrypt('x'),
            'is_active' => true, 'role' => 'normal', 'tsa_id' => $tsa->id]);
    }

    private function seedProjection(): void
    {
        ProjectionColumn::ensureSeededForMonth(now()->format('Y-m'));
    }

    private function expectedDaily(string $key): float
    {
        $month = now()->format('Y-m');
        $columns = ProjectionColumn::where('month', $month)->orderBy('sort_order')->get();

        $gross = ProjectionMonth::with($month, fn () => (float) ProjectionCalculator::forAllColumns($columns, ProjectionCalculator::allRates())[$key]['pnl']['gross_sales']);

        // TsaDailyTarget rounds up to the next ₱1,000 (2026-12-01).
        return ceil(round($gross, 2) / 1000) * 1000;
    }

    private function upsellOrder(TsaShift $tsa, string $id, float $amount, array $extra = []): Order
    {
        return Order::create(array_merge([
            'pancake_order_id' => $id, 'team' => $tsa->team, 'tsa_name' => $tsa->tsa_key,
            'is_upsell' => true, 'is_returned_upsell' => false, 'amount' => $amount, 'status_code' => 1,
            'pancake_created_at' => now(), 'synced_at' => now(),
        ], $extra));
    }

    public function test_no_target_when_projections_has_no_month(): void
    {
        ProjectionColumn::query()->delete();
        $tsa = $this->tsa('SH Naturals');

        $this->actingAs($this->userFor($tsa))->getJson(route('calls.tsa-status.own-target'))
            ->assertOk()->assertJson(['target' => null]);
    }

    public function test_opening_and_closing_teams_use_their_own_daily_target(): void
    {
        $this->seedProjection();

        $this->assertEqualsWithDelta($this->expectedDaily('opening_individual_tsa_daily'), TsaDailyTarget::for($this->tsa('SH Naturals'))['target'], 0.01);
        $this->assertEqualsWithDelta($this->expectedDaily('closing_individual_tsa_daily'), TsaDailyTarget::for($this->tsa('Eyecare Team'))['target'], 0.01);
    }

    public function test_confirmed_sales_lower_the_remaining_amount(): void
    {
        $this->seedProjection();
        $tsa = $this->tsa('SH Naturals');
        $this->upsellOrder($tsa, 'o-1', 800);
        $this->upsellOrder($tsa, 'o-2', 1200);
        // Not an upsell (cancelled before it counted) — ignored.
        $this->upsellOrder($tsa, 'o-3', 5000, ['is_upsell' => false]);

        $t = TsaDailyTarget::for($tsa);

        $this->assertSame(2000.0, $t['confirmed']);
        $this->assertSame(0.0, $t['pending']);
        $this->assertEqualsWithDelta($t['target'] - 2000, $t['remaining'], 0.01);
        $this->assertFalse($t['hit']);
    }

    public function test_an_in_app_upsell_counts_as_pending_until_its_order_syncs(): void
    {
        $this->seedProjection();
        $tsa = $this->tsa('SH Naturals');
        $order = $this->upsellOrder($tsa, 'o-9', 0, ['is_upsell' => false, 'synced_at' => now()->subMinutes(10)]);
        $lead = Lead::create(['pancake_order_id' => 'o-9', 'customer_name' => 'Juan', 'tsa_id' => $tsa->id, 'status' => 'assigned']);
        LeadActivity::log($lead, 'upsell_added', 'Added upsell', null, 900);

        $this->assertSame(900.0, TsaDailyTarget::for($tsa)['pending']);

        // Next sync picks up the confirmed upsell — no longer pending, now confirmed.
        $order->update(['is_upsell' => true, 'amount' => 900, 'synced_at' => now()->addMinute()]);
        $t = TsaDailyTarget::for($tsa);

        $this->assertSame(0.0, $t['pending']);
        $this->assertSame(900.0, $t['confirmed']);
    }

    public function test_target_hit_reports_amount_over(): void
    {
        $this->seedProjection();
        $tsa = $this->tsa('SH Naturals');
        $target = TsaDailyTarget::for($tsa)['target'];
        $this->upsellOrder($tsa, 'o-big', $target + 500);

        $t = TsaDailyTarget::for($tsa);

        $this->assertTrue($t['hit']);
        $this->assertSame(0.0, $t['remaining']);
        $this->assertEqualsWithDelta(500, $t['over'], 0.01);
        $this->assertSame(100, $t['percent']);
    }

    /** The first time today's target is reached is kept for the day
     *  (2026-12-02, "hit her target at 2:15 PM" shout-outs). */
    public function test_hit_time_is_recorded_once_and_kept(): void
    {
        $this->seedProjection();
        $tsa = $this->tsa('SH Naturals');
        $this->assertNull(TsaDailyTarget::for($tsa)['hit_at']);

        $this->travelTo(today()->setTime(14, 15));
        $this->upsellOrder($tsa, 'o-hit', TsaDailyTarget::for($tsa)['target']);
        $this->assertSame('2:15 PM', TsaDailyTarget::for($tsa)['hit_at']);

        $this->travelTo(today()->setTime(16, 40));
        $this->upsellOrder($tsa, 'o-more', 500);
        $this->assertSame('2:15 PM', TsaDailyTarget::for($tsa)['hit_at']);
    }

    /** A TSA's bubble also gets the teammates who hit today, never herself. */
    public function test_own_target_lists_teammates_who_hit_today(): void
    {
        $this->seedProjection();
        $me = $this->tsa('SH Naturals');
        $mate = TsaShift::where('team', 'SH Naturals')->where('id', '!=', $me->id)->firstOrFail();
        $this->upsellOrder($mate, 'o-mate', TsaDailyTarget::for($mate)['target']);
        $this->upsellOrder($me, 'o-me', TsaDailyTarget::for($me)['target']);

        $hits = collect($this->actingAs($this->userFor($me))->getJson(route('calls.tsa-status.own-target'))
            ->assertOk()->json('team_hits'))->pluck('name');

        $this->assertTrue($hits->contains($mate->display_name ?: $mate->tsa_key));
        $this->assertFalse($hits->contains($me->display_name ?: $me->tsa_key));
    }

    /** Admins get the team-total bubble since 2026-12-01 (TsaDailyTarget::teamTotal()). */
    public function test_bubble_shows_own_target_for_a_tsa_and_team_total_for_an_admin(): void
    {
        $tsa = $this->tsa('SH Naturals');
        $tsaUser = $this->userFor($tsa);
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'admin']);

        $this->actingAs($tsaUser)->get(route('calls.dashboard'))->assertOk()->assertSee('id="dailyTargetRoot"', false);
        $this->actingAs($admin)->get(route('calls.dashboard'))->assertOk()
            ->assertSee('id="dailyTargetRoot"', false)
            ->assertSee(route('calls.tsa-status.team-target'), false);
    }

    public function test_an_upsell_refreshes_the_cached_figure_at_once(): void
    {
        $this->seedProjection();
        $tsa = $this->tsa('SH Naturals');
        $user = $this->userFor($tsa);
        $this->actingAs($user)->getJson(route('calls.tsa-status.own-target'))->assertJsonPath('target.confirmed', 0);

        $this->upsellOrder($tsa, 'o-c', 700);
        TsaDailyTarget::refresh($tsa);

        $this->actingAs($user)->getJson(route('calls.tsa-status.own-target'))->assertJsonPath('target.confirmed', 700);
    }

    /** Streaks (2026-12-03): hit days in a row before today; rest days and
     *  days not worked are skipped, a worked day below target ends it. */
    public function test_streak_counts_hit_days_skipping_rest_and_idle_days(): void
    {
        $this->travelTo(today()->setDay(15)->setTime(10, 0));
        $this->seedProjection();
        $tsa = $this->tsa('SH Naturals');
        $target = TsaDailyTarget::for($tsa)['target'];
        $day = fn (int $back) => today()->subDays($back)->setTime(11, 0);
        $tsa->update(['first_day' => null, 'rest_day_of_week' => strtolower($day(2)->format('l'))]);

        $this->upsellOrder($tsa, 'o-14', $target, ['pancake_created_at' => $day(1)]);  // hit
        // 13th: rest day, skipped
        $this->upsellOrder($tsa, 'o-12', $target, ['pancake_created_at' => $day(3)]);  // hit
        // 11th: not worked, skipped
        $this->upsellOrder($tsa, 'o-10', 100, ['pancake_created_at' => $day(5)]);      // worked, missed: ends it
        $this->upsellOrder($tsa, 'o-9', $target, ['pancake_created_at' => $day(6)]);   // beyond the break

        $this->assertSame(2, TsaDailyTarget::streakBefore($tsa->fresh()));
    }

    /** Pace line (2026-12-03): the day starts at her first non-Logout status
     *  change, else her scheduled shift_start. */
    public function test_shift_start_is_first_status_change_else_scheduled_start(): void
    {
        $this->travelTo(today()->setTime(13, 0));
        $tsa = $this->tsa('SH Naturals');
        $tsa->update(['shift_start' => '08:01']);
        $this->assertSame('08:01', TsaDailyTarget::shiftStartedAt($tsa)->format('H:i'));

        TsaStatusLog::create(['tsa_id' => $tsa->id, 'status' => TsaShift::STATUS_LOGOUT, 'created_at' => today()->setTime(7, 0)]);
        TsaStatusLog::create(['tsa_id' => $tsa->id, 'status' => TsaShift::STATUS_LOGIN, 'created_at' => today()->setTime(9, 12)]);
        $this->assertSame('09:12', TsaDailyTarget::shiftStartedAt($tsa)->format('H:i'));

        $this->seedProjection();
        $json = $this->actingAs($this->userFor($tsa))->getJson(route('calls.tsa-status.own-target'))->assertOk()->json();
        $this->assertSame(9, $json['shift']['hours']);
        $this->assertStringContainsString('T09:12', $json['shift']['start']);
        $this->assertSame(0, $json['streak']);
    }

    /** 👑 (2026-12-03): the earliest hit on each team is marked first, and
     *  her own-target response says so. */
    public function test_first_to_hit_today_is_marked_per_team(): void
    {
        $this->seedProjection();
        $me = $this->tsa('SH Naturals');
        $mate = TsaShift::where('team', 'SH Naturals')->where('id', '!=', $me->id)->firstOrFail();

        $this->travelTo(today()->setTime(10, 5));
        $this->upsellOrder($mate, 'o-mate', TsaDailyTarget::for($mate)['target']);
        TsaDailyTarget::for($mate); // records her hit time
        $this->travelTo(today()->setTime(11, 30));
        $this->upsellOrder($me, 'o-me', TsaDailyTarget::for($me)['target']);
        TsaDailyTarget::for($me);

        $rows = collect(TsaDailyTarget::teamTotal()['rows'])->keyBy('name');
        $this->assertTrue($rows[$mate->display_name ?: $mate->tsa_key]['first']);
        $this->assertFalse($rows[$me->display_name ?: $me->tsa_key]['first']);

        $json = $this->actingAs($this->userFor($me))->getJson(route('calls.tsa-status.own-target'))->assertOk()->json();
        $this->assertFalse($json['first']);
        $this->assertTrue(collect($json['team_hits'])->firstWhere('name', $mate->display_name ?: $mate->tsa_key)['first']);
    }

    /** Admin bubble (2026-12-28): live status per TSA, and who came in today. */
    public function test_team_bubble_shows_live_status_and_who_came_in_today(): void
    {
        $this->travelTo(today()->setTime(14, 0));
        $this->seedProjection();
        TsaShift::query()->update(['status' => TsaShift::STATUS_LOGOUT, 'status_changed_at' => now()->subDay()]);
        [$lunch, $left, $sold, $absent] = TsaShift::where('active', true)->with('restDays')->orderBy('sort_order')->get()
            ->reject(fn (TsaShift $t) => $t->isOffOn(today()) || TsaDailyTarget::for($t) === null)->take(4)->values()->all();
        \App\Models\TsaStatusLog::create(['tsa_id' => $absent->id, 'status' => TsaShift::STATUS_CALLING, 'created_at' => now()->subDay()]);
        $left->applyStatusChange(TsaShift::STATUS_READY_TO_CALL);
        $left->applyStatusChange(TsaShift::STATUS_LOGOUT);
        $this->upsellOrder($sold, 'o-sold', 500);

        $this->actingAs($this->admin());
        $rows = fn () => collect($this->getJson(route('calls.tsa-status.team-target'))->assertOk()->json('target.rows'))->keyBy('id');
        $before = $rows();
        $this->assertFalse($before[$absent->id]['in_today']);
        $this->assertTrue($before[$sold->id]['in_today']);
        $this->assertTrue($before[$left->id]['in_today']);
        $this->assertSame('Logged out', $before[$left->id]['status']['label']);
        $this->assertFalse($before[$left->id]['status']['on']);

        // The figures are cached for 30 s; the status isn't.
        $lunch->applyStatusChange(TsaShift::STATUS_LUNCH);
        $after = $rows()[$lunch->id];
        $this->assertSame(['key' => 'lunch', 'label' => 'Lunch', 'since' => now()->toIso8601String(), 'on' => true], $after['status']);
        $this->assertTrue($after['in_today']);
    }

    /** Slow-stretch nudge (2026-12-03): her latest sale today, upsell or order. */
    public function test_last_sale_is_her_newest_upsell_or_order_today(): void
    {
        $tsa = $this->tsa('SH Naturals');
        $this->assertNull(TsaDailyTarget::lastSaleAt($tsa));

        $this->upsellOrder($tsa, 'o-old', 500, ['pancake_created_at' => today()->setTime(9, 40)]);
        $this->upsellOrder($tsa, 'o-yday', 500, ['pancake_created_at' => today()->subDay()->setTime(17, 0)]);
        $this->assertSame('09:40', TsaDailyTarget::lastSaleAt($tsa)->format('H:i'));
    }

    private function admin(): User
    {
        return User::create(['name' => 'Ana Reyes', 'email' => 'admin@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'admin']);
    }

    /** Admin cheers (2026-12-03): stored until it plays on her screen, then seen. */
    public function test_admin_cheer_waits_for_the_tsa_until_marked_seen(): void
    {
        $tsa = $this->tsa('SH Naturals');
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('calls.cheers.send'), ['tsa_id' => $tsa->id, 'message' => '💪 You’re close, push!'])->assertOk();

        $cheers = $this->actingAs($this->userFor($tsa))->getJson(route('calls.tsa-status.own-target'))->assertOk()->json('cheers');
        $this->assertCount(1, $cheers);
        $this->assertSame('Ana', $cheers[0]['from']);
        $this->assertSame('💪 You’re close, push!', $cheers[0]['message']);

        $this->postJson(route('calls.cheers.seen'), ['ids' => [$cheers[0]['id']]])->assertOk();
        $this->assertSame([], $this->getJson(route('calls.tsa-status.own-target'))->json('cheers'));
    }

    public function test_admin_can_cheer_the_same_tsa_once_per_30_minutes(): void
    {
        $tsa = $this->tsa('SH Naturals');
        $admin = $this->admin();
        $send = fn () => $this->actingAs($admin)->postJson(route('calls.cheers.send'), ['tsa_id' => $tsa->id, 'message' => 'Go!']);

        $send()->assertOk();
        $send()->assertStatus(429);
        $this->assertArrayHasKey($tsa->id, $this->getJson(route('calls.tsa-status.team-target'))->json('cheer_wait'));
        $this->travel(31)->minutes();
        $send()->assertOk();
    }

    /** Yesterday's unseen cheers don't play today; TSAs can't send cheers. */
    public function test_cheers_expire_at_end_of_day_and_tsas_cannot_send(): void
    {
        $tsa = $this->tsa('SH Naturals');
        $this->actingAs($this->admin())->postJson(route('calls.cheers.send'), ['tsa_id' => $tsa->id, 'message' => 'Go!'])->assertOk();
        $this->travel(1)->days();

        $user = $this->userFor($tsa);
        $this->actingAs($user)->getJson(route('calls.tsa-status.own-target'))->assertOk()->assertJsonPath('cheers', []);
        $this->actingAs($user)->postJson(route('calls.cheers.send'), ['tsa_id' => $tsa->id, 'message' => 'Go!'])->assertForbidden();
    }
}
