<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Hub announcements board (2026-11-23). */
class HubAnnouncementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_posts_and_everyone_sees_it_on_the_hub(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('hub.announcements.store'), [
            'title' => 'New product launch', 'body' => "Monday 9 AM\nBring your spiel.", 'important' => '1',
        ])->assertRedirect(route('hub'));

        $this->actingAs(User::factory()->normal()->create())->get(route('hub'))->assertOk()
            ->assertSee('New product launch')->assertSee('class="anb" id="anb"', false)->assertSee('"important":true', false)
            ->assertDontSee('ann-bell" data-ann-compose', false)->assertDontSee('class="ann-remove"', false);
        $this->actingAs($admin)->get(route('hub'))->assertSee('ann-bell" data-ann-compose', false)->assertSee('class="ann-remove"', false);
    }

    public function test_expired_ones_disappear_and_admins_can_remove(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $old = Announcement::create(['title' => 'Old news', 'ends_on' => today()->subDay()]);
        $live = Announcement::create(['title' => 'Still on', 'ends_on' => today()]);

        $this->actingAs($admin)->get(route('hub'))->assertSee('Still on')->assertDontSee('Old news');
        $this->delete(route('hub.announcements.destroy', $live))->assertRedirect(route('hub'));
        $this->assertNull(Announcement::find($live->id));
    }

    public function test_show_until_choices_post_with_an_end_date_or_none(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('hub.announcements.store'), ['title' => 'Huddle', 'ends_on' => today()->addDays(2)->toDateString()])->assertRedirect(route('hub'));
        $this->post(route('hub.announcements.store'), ['title' => 'Forever', 'ends_on' => ''])->assertRedirect(route('hub'));

        $this->assertSame(today()->addDays(2)->toDateString(), Announcement::where('title', 'Huddle')->first()->ends_on->toDateString());
        $this->assertNull(Announcement::where('title', 'Forever')->first()->ends_on);
        $this->get(route('hub'))->assertSee('Showing now')->assertSee('No end date');
    }

    public function test_pick_date_uses_the_chosen_day(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $day = today()->addDays(20)->toDateString();
        $this->post(route('hub.announcements.store'), ['title' => 'Year end', 'ends_on' => 'custom', 'ends_on_custom' => $day])->assertRedirect(route('hub'));
        $this->assertSame($day, Announcement::where('title', 'Year end')->first()->ends_on->toDateString());

        $this->post(route('hub.announcements.store'), ['title' => 'No day', 'ends_on' => 'custom', 'ends_on_custom' => ''])->assertSessionHasErrors('ends_on');
        $this->post(route('hub.announcements.store'), ['title' => 'Past', 'ends_on' => 'custom', 'ends_on_custom' => today()->subDay()->toDateString()])->assertSessionHasErrors('ends_on');
        $this->assertSame(1, Announcement::count());
        $this->get(route('hub'))->assertSee('Pick date')->assertSee('name="ends_on_custom"', false);
    }

    public function test_the_bar_shows_on_module_pages_too_for_every_role(): void
    {
        Announcement::create(['title' => 'Team huddle at 2 PM', 'body' => 'Bring your follow-ups.']);
        $admin = User::factory()->create(['role' => 'admin']);

        foreach (['dashboard', 'calls.dashboard', 'hub.users'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertOk()
                ->assertSee('class="anb" id="anb"', false)->assertSee('Team huddle at 2 PM');
        }
    }

    public function test_no_banner_when_nothing_is_showing(): void
    {
        $this->actingAs(User::factory()->normal()->create())->get(route('hub'))->assertOk()->assertDontSee('class="anb" id="anb"', false);
    }

    public function test_normal_users_cannot_post_or_remove(): void
    {
        $a = Announcement::create(['title' => 'Keep me']);
        $this->actingAs(User::factory()->normal()->create());
        $this->post(route('hub.announcements.store'), ['title' => 'Nope'])->assertForbidden();
        $this->delete(route('hub.announcements.destroy', $a))->assertForbidden();
        $this->assertSame(1, Announcement::count());
    }
}
