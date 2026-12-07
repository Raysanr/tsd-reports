<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ProjectionColumn;
use App\Models\TargetReward;
use App\Models\TargetRewardClaim;
use App\Models\TsaShift;
use App\Models\User;
use App\Support\TargetRewards;
use App\Support\TsaDailyTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Daily Target rewards (2026-12-02), see App\Support\TargetRewards. */
class TargetRewardsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function tsaUser(TsaShift $tsa): User
    {
        return User::firstOrCreate(['email' => "tsa{$tsa->id}@test.com"], ['name' => 'TSA', 'password' => bcrypt('x'),
            'is_active' => true, 'role' => 'normal', 'tsa_id' => $tsa->id]);
    }

    private function hitTarget(TsaShift $tsa): void
    {
        ProjectionColumn::ensureSeededForMonth(now()->format('Y-m'));
        Order::create([
            'pancake_order_id' => 'hit-' . $tsa->id, 'team' => $tsa->team, 'tsa_name' => $tsa->tsa_key,
            'is_upsell' => true, 'is_returned_upsell' => false, 'amount' => TsaDailyTarget::for($tsa)['target'], 'status_code' => 1,
            'pancake_created_at' => now(), 'synced_at' => now(),
        ]);
    }

    public function test_admins_add_edit_switch_off_and_remove_choices(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('calls.target-rewards.store'), ['name' => 'Free milk tea', 'daily_stock' => 3])->assertRedirect();
        $reward = TargetReward::firstOrFail();
        $this->assertSame(3, $reward->daily_stock);

        $this->actingAs($admin)->patch(route('calls.target-rewards.update', $reward), ['name' => 'Milk tea (large)', 'note' => 'From Allaisa'])->assertRedirect();
        $this->assertSame('Milk tea (large)', $reward->fresh()->name);
        $this->assertNull($reward->fresh()->daily_stock);

        $this->actingAs($admin)->patchJson(route('calls.target-rewards.update', $reward), ['active' => false])->assertJson(['active' => false]);
        $this->actingAs($admin)->postJson(route('calls.target-rewards.toggle'), ['enabled' => false])->assertJson(['enabled' => false]);

        $this->actingAs($admin)->delete(route('calls.target-rewards.destroy', $reward))->assertRedirect();
        $this->assertSoftDeleted($reward);
        $this->actingAs($admin)->get(route('calls.target-rewards'))->assertOk()->assertSee('Add a reward');
    }

    public function test_a_tsa_cannot_open_the_admin_page(): void
    {
        $this->actingAs($this->tsaUser(TsaShift::firstOrFail()))->get(route('calls.target-rewards'))->assertForbidden();
    }

    public function test_no_choices_means_the_normal_bubble(): void
    {
        $tsa = TsaShift::firstOrFail();
        $this->actingAs($this->tsaUser($tsa))->getJson(route('calls.tsa-status.own-target'))->assertJsonPath('rewards', null);

        TargetReward::create(['name' => 'Milk tea']);
        \App\Models\Setting::set(TargetRewards::ENABLED_KEY, '0');
        $this->actingAs($this->tsaUser($tsa))->getJson(route('calls.tsa-status.own-target'))->assertJsonPath('rewards', null);
    }

    public function test_a_tsa_picks_only_after_hitting_and_can_change_until_given(): void
    {
        $tsa = TsaShift::where('team', 'SH Naturals')->firstOrFail();
        $user = $this->tsaUser($tsa);
        $tea = TargetReward::create(['name' => 'Milk tea']);
        $early = TargetReward::create(['name' => 'Leave 30 min early']);

        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $tea->id])->assertStatus(422);

        $this->hitTarget($tsa);
        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $tea->id])
            ->assertOk()->assertJsonPath('rewards.claim.name', 'Milk tea');
        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $early->id])
            ->assertOk()->assertJsonPath('rewards.claim.name', 'Leave 30 min early');
        $this->assertSame(1, TargetRewardClaim::count());

        $claim = TargetRewardClaim::firstOrFail();
        $this->actingAs($this->admin())->post(route('calls.target-rewards.given', $claim))->assertRedirect();
        $this->assertNotNull($claim->fresh()->given_at);
        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $tea->id])->assertStatus(422);
        $this->actingAs($user)->getJson(route('calls.tsa-status.own-target'))->assertJsonPath('rewards.claim.given', true);
    }

    public function test_daily_stock_and_team_limits(): void
    {
        [$a, $b] = TsaShift::where('team', 'SH Naturals')->take(2)->get()->all();
        $other = TsaShift::where('team', '!=', 'SH Naturals')->firstOrFail();
        $one = TargetReward::create(['name' => 'Only one', 'daily_stock' => 1]);
        $teamOnly = TargetReward::create(['name' => 'SH only', 'team' => 'SH Naturals']);
        foreach ([$a, $b, $other] as $t) {
            $this->hitTarget($t);
        }

        $this->actingAs($this->tsaUser($a))->postJson(route('calls.target-rewards.claim'), ['reward_id' => $one->id])->assertOk();
        $this->actingAs($this->tsaUser($b))->postJson(route('calls.target-rewards.claim'), ['reward_id' => $one->id])->assertStatus(422);
        $this->actingAs($this->tsaUser($b))->getJson(route('calls.tsa-status.own-target'))
            ->assertJsonPath('rewards.options.0.soldOut', true);

        $this->actingAs($this->tsaUser($other))->postJson(route('calls.target-rewards.claim'), ['reward_id' => $teamOnly->id])->assertStatus(422);
        $names = collect($this->actingAs($this->tsaUser($other))->getJson(route('calls.tsa-status.own-target'))->json('rewards.options'))->pluck('name');
        $this->assertFalse($names->contains('SH only'));
    }

    /** Admins see each pick on their bubble and a waiting count in the menu. */
    public function test_admins_are_told_about_picks(): void
    {
        $tsa = TsaShift::where('team', 'SH Naturals')->firstOrFail();
        $tea = TargetReward::create(['name' => 'Milk tea']);
        $this->hitTarget($tsa);
        $this->actingAs($this->tsaUser($tsa))->postJson(route('calls.target-rewards.claim'), ['reward_id' => $tea->id])->assertOk();

        $admin = $this->admin();
        $this->actingAs($admin)->getJson(route('calls.tsa-status.team-target'))->assertOk()
            ->assertJsonPath('reward_picks.0.reward', 'Milk tea')
            ->assertJsonPath('reward_picks.0.name', $tsa->display_name ?: $tsa->tsa_key)
            ->assertJsonPath('reward_picks.0.given', false);
        $this->actingAs($admin)->get(route('calls.target-rewards'))->assertSee('1 waiting', false);

        $this->actingAs($admin)->post(route('calls.target-rewards.given', TargetRewardClaim::firstOrFail()));
        $this->assertSame(0, TargetRewards::waitingCount());
    }

    /** Streak rewards (2026-12-07): her streak before today, as streakBefore() would cache it. */
    private function streakBefore(TsaShift $tsa, int $days): void
    {
        \Illuminate\Support\Facades\Cache::put("tsa_daily_target.streak.{$tsa->id}." . today()->toDateString(), $days, now()->endOfDay());
    }

    public function test_admins_add_streak_rewards_and_switch_each_kind_separately(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('calls.target-rewards.store'), ['name' => 'Free lunch', 'kind' => 'streak'])->assertSessionHasErrors('streak_days');
        $this->actingAs($admin)->post(route('calls.target-rewards.store'), ['name' => 'Free lunch', 'kind' => 'streak', 'streak_days' => 3])->assertRedirect();
        $reward = TargetReward::firstOrFail();
        $this->assertSame(['streak', 3], [$reward->kind, $reward->streak_days]);

        $this->actingAs($admin)->patch(route('calls.target-rewards.update', $reward), ['name' => 'Free lunch', 'streak_days' => 5])->assertRedirect();
        $this->assertSame(['streak', 5], [$reward->fresh()->kind, $reward->fresh()->streak_days]);

        $this->actingAs($admin)->postJson(route('calls.target-rewards.toggle'), ['enabled' => false, 'type' => 'streak'])->assertJson(['enabled' => false]);
        $this->assertFalse(TargetRewards::streakEnabled());
        $this->assertTrue(TargetRewards::enabled());
        $this->actingAs($admin)->get(route('calls.target-rewards'))->assertOk()->assertSee('Add a reward for 5 days');
    }

    /** Streaks are set up on the page; each holds its own rewards (2026-12-07). */
    public function test_admins_set_up_change_and_remove_streaks_on_the_page(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('calls.target-rewards'))->assertSee('No streaks yet');

        $this->actingAs($admin)->post(route('calls.target-rewards.streaks.store'), ['days' => 3])->assertRedirect();
        $this->actingAs($admin)->post(route('calls.target-rewards.streaks.store'), ['days' => 1])->assertSessionHasErrors('days');
        $this->assertSame([3], TargetRewards::streakDays());
        $this->actingAs($admin)->get(route('calls.target-rewards'))->assertSee('Add a reward for 3 days')->assertSee('No reward yet');

        $a = TargetReward::create(['name' => 'Free lunch', 'kind' => 'streak', 'streak_days' => 3]);
        $b = TargetReward::create(['name' => 'Milk tea', 'kind' => 'streak', 'streak_days' => 3]);
        $this->actingAs($admin)->get(route('calls.target-rewards'))->assertSee('2 rewards · they pick one');

        $this->actingAs($admin)->patch(route('calls.target-rewards.streaks.update', 3), ['days' => 4])->assertRedirect();
        $this->assertSame([4, 4], [$a->fresh()->streak_days, $b->fresh()->streak_days]);
        $this->assertSame([4], TargetRewards::streakDays());

        $this->actingAs($admin)->delete(route('calls.target-rewards.streaks.destroy', 4))->assertRedirect();
        $this->assertSoftDeleted($a);
        $this->assertSoftDeleted($b);
        $this->assertSame([], TargetRewards::streakDays());
    }

    public function test_streak_reward_is_teased_then_picked_on_the_day_it_is_reached_with_the_daily_one(): void
    {
        $tsa = TsaShift::where('team', 'SH Naturals')->firstOrFail();
        $user = $this->tsaUser($tsa);
        $tea = TargetReward::create(['name' => 'Milk tea']);
        $lunch = TargetReward::create(['name' => 'Free lunch', 'kind' => 'streak', 'streak_days' => 3]);
        $big = TargetReward::create(['name' => 'GCash', 'kind' => 'streak', 'streak_days' => 5]);
        $this->streakBefore($tsa, 2);

        $this->actingAs($user)->getJson(route('calls.tsa-status.own-target'))
            ->assertJsonPath('rewards.streak.reached', false)->assertJsonPath('rewards.streak.days', 3)->assertJsonPath('rewards.streak.next.in', 1);

        $this->hitTarget($tsa);
        \Illuminate\Support\Facades\Cache::flush();
        $this->streakBefore($tsa, 2);
        $this->actingAs($user)->getJson(route('calls.tsa-status.own-target'))
            ->assertJsonPath('rewards.streak.reached', true)->assertJsonPath('rewards.streak.options.0.name', 'Free lunch');

        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $big->id, 'kind' => 'streak'])->assertStatus(422);
        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $lunch->id, 'kind' => 'streak'])
            ->assertOk()->assertJsonPath('rewards.streak.claim.name', 'Free lunch');
        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $tea->id])
            ->assertOk()->assertJsonPath('rewards.claim.name', 'Milk tea');
        $this->assertSame(2, TargetRewardClaim::whereDate('claim_date', today())->count());
        // A streak reward can't be picked as the daily one.
        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $lunch->id])->assertStatus(422);
        $this->assertContains('🔥 3-day streak: Free lunch', array_column(TargetRewards::picksToday(), 'reward'));

        \App\Models\Setting::set(TargetRewards::STREAK_ENABLED_KEY, '0');
        $this->actingAs($user)->postJson(route('calls.target-rewards.claim'), ['reward_id' => $lunch->id, 'kind' => 'streak'])->assertStatus(422);
        $this->actingAs($user)->getJson(route('calls.tsa-status.own-target'))->assertJsonPath('rewards.streak', null);
    }

    public function test_success_message_is_a_toast_and_remove_asks_in_a_modal(): void
    {
        $admin = $this->admin();
        $reward = TargetReward::create(['name' => 'sefe']);
        $this->actingAs($admin)->delete(route('calls.target-rewards.destroy', $reward));
        $html = $this->actingAs($admin)->get(route('calls.target-rewards'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Removed “sefe”.'));
        $this->assertStringContainsString('id="flashSuccess"', $html);

        TargetReward::create(['name' => 'Milk tea']);
        $this->actingAs($admin)->get(route('calls.target-rewards'))->assertSee('data-confirm-modal="Remove “Milk tea”?"', false)->assertDontSee('return confirm(', false);
    }
}
