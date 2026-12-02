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
}
