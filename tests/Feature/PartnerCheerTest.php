<?php

namespace Tests\Feature;

use App\Models\PartnerCheer;
use App\Models\TsaShift;
use App\Models\User;
use App\Support\DataSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Partner cheers (2026-12-07): an admin cheers a partner TSA from the
 *  Partners target card; the partner app pulls it over the partner API. */
class PartnerCheerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['partners.secret' => 'shared-secret']);
        $this->artisan('migrate', ['--database' => DataSet::PARTNERS]);
    }

    protected function tearDown(): void
    {
        DataSet::reset();
        parent::tearDown();
    }

    /** A synced M&K TSA: partners-DB row + its mapping to M&K's own id 7. */
    private function partnerTsa(): int
    {
        return DataSet::onPartners(function () {
            $id = TsaShift::create(['tsa_key' => 'M&K:JULIE', 'display_name' => 'Julie Francisco', 'team' => 'M&K', 'active' => true])->id;
            DB::table('partner_imports')->insert(['partner' => 'mk', 'resource' => 'tsa', 'source_id' => 7, 'local_id' => $id, 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });
    }

    private function admin(): User
    {
        return User::create(['name' => 'Ana Reyes', 'email' => 'admin@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'admin']);
    }

    public function test_cheer_is_served_to_its_partner_once_until_acked(): void
    {
        $id = $this->partnerTsa();
        $this->actingAs($this->admin())->postJson(route('calls.partner-cheers.send'), ['tsa_id' => $id, 'message' => '🔥 Keep it up!'])
            ->assertOk()->assertJsonPath('name', 'Julie Francisco');

        $this->assertSame(1, PartnerCheer::count());
        $this->withToken('shared-secret')->getJson(route('api.partner.cheers', ['partner' => 'mj']))->assertOk()->assertJsonPath('cheers', []);

        $cheers = $this->withToken('shared-secret')->getJson(route('api.partner.cheers', ['partner' => 'mk']))->assertOk()->json('cheers');
        $this->assertCount(1, $cheers);
        $this->assertSame(7, $cheers[0]['tsa_id']);
        $this->assertSame('Ana', $cheers[0]['from']);
        $this->assertSame('🔥 Keep it up!', $cheers[0]['message']);

        $this->withToken('shared-secret')->postJson(route('api.partner.cheers.ack'), ['partner' => 'mk', 'ids' => [$cheers[0]['id']]])->assertOk();
        $this->withToken('shared-secret')->getJson(route('api.partner.cheers', ['partner' => 'mk']))->assertJsonPath('cheers', []);
    }

    public function test_cooldown_shows_on_the_partners_card_and_blocks_a_second_cheer(): void
    {
        $id = $this->partnerTsa();
        $admin = $this->admin();
        $send = fn () => $this->actingAs($admin)->postJson(route('calls.partner-cheers.send'), ['tsa_id' => $id, 'message' => 'Go!']);
        $send()->assertOk();
        $send()->assertStatus(429);

        $this->assertArrayHasKey($id, $this->getJson(route('calls.tsa-status.team-target', ['dataset' => 'partners']))->assertOk()->json('cheer_wait'));
    }

    public function test_api_needs_the_secret_and_unmapped_tsas_cannot_be_cheered(): void
    {
        $this->withToken('wrong')->getJson(route('api.partner.cheers', ['partner' => 'mk']))->assertUnauthorized();

        $loose = DataSet::onPartners(fn () => TsaShift::create(['tsa_key' => 'X', 'display_name' => 'X', 'team' => 'M&K', 'active' => true])->id);
        $this->actingAs($this->admin())->postJson(route('calls.partner-cheers.send'), ['tsa_id' => $loose, 'message' => 'Go!'])->assertStatus(422);
    }
}
