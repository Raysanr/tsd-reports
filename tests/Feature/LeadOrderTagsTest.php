<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\TsaShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Explicit request (2026-08-22, from a screenshot of Pancake POS's own tag
 * chips): show the order's REAL current tags on the Leads tab — distinct from
 * the disposition-picker's own staged outcome selection, which only reflects
 * what a TSA is choosing to log, not everything already on the order — and
 * let a TSA remove one, writing back to Pancake the same GET-then-PUT way
 * every other order mutation on this page does.
 */
class LeadOrderTagsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('pancake_api_key', 'fake-api-key');
        Setting::set('shop_id', '4');
    }

    private function leadFor(TsaShift $tsa, string $orderId = '9001'): Lead
    {
        $product = Product::where('display_name', 'SINUXYL')->first();
        return Lead::create([
            'pancake_order_id' => $orderId, 'customer_name' => 'Juan', 'product_id' => $product->id,
            'tsa_id' => $tsa->id, 'status' => 'assigned',
        ]);
    }

    public function test_the_leads_table_shows_the_real_tags_inline_with_their_colors(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $lead  = $this->leadFor($gemma);
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        Order::create([
            'pancake_order_id' => '9001', 'team' => 'SH Naturals', 'status_code' => 0,
            'raw_tags' => ['GEMMA', 'NOT ANSWERING - EYECARE'], 'synced_at' => now(),
        ]);

        Http::fake([
            'pos.pages.fm/api/v1/shops/4/orders/tags*' => Http::response(['success' => true, 'data' => [
                ['id' => 1, 'name' => 'GEMMA', 'color' => '#123456'],
                ['id' => 2, 'name' => 'NOT ANSWERING - EYECARE', 'color' => '#abcdef'],
            ]], 200),
        ]);

        $response = $this->actingAs($user)->get(route('calls.leads.index'));

        $response->assertOk();
        // Tags render inline as POS-style chips again (2026-12-09), not behind
        // a click-to-open count badge.
        $response->assertDontSee('real-tags-badge', false);
        $response->assertSee('GEMMA');
        $response->assertSee('NOT ANSWERING - EYECARE');
        $response->assertSee('#123456', false);
    }

    public function test_the_leads_table_says_when_a_lead_is_high_rts(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $lead  = $this->leadFor($gemma);
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        Http::fake();

        $this->actingAs($user)->get(route('calls.leads.index'))->assertOk()->assertDontSee('High RTS</span>', false);
        $lead->update(['high_rts' => true]);
        $this->actingAs($user)->get(route('calls.leads.index'))->assertOk()->assertSee('High RTS</span>', false);
    }

    public function test_removing_a_tag_writes_it_back_to_the_real_order_and_the_local_cache(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $lead  = $this->leadFor($gemma);
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        Order::create([
            'pancake_order_id' => '9001', 'team' => 'SH Naturals', 'status_code' => 0,
            'raw_tags' => ['GEMMA', 'NOT ANSWERING - EYECARE'], 'synced_at' => now(),
        ]);

        Http::fake([
            'pos.pages.fm/api/v1/shops/4/orders/9001*' => Http::response(['success' => true, 'data' => [
                'id' => 9001, 'tags' => [
                    ['id' => 1, 'name' => 'GEMMA'],
                    ['id' => 2, 'name' => 'NOT ANSWERING - EYECARE'],
                ],
            ]], 200),
        ]);

        $response = $this->actingAs($user)->postJson(route('calls.leads.tags.remove', $lead), ['tag' => 'NOT ANSWERING - EYECARE']);

        $response->assertOk()->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && count($r['tags']) === 1
            && $r['tags'][0]['name'] === 'GEMMA');

        $this->assertSame(['GEMMA'], Order::where('pancake_order_id', '9001')->value('raw_tags'));
    }

    public function test_a_tsa_cannot_remove_a_tag_on_another_tsas_lead(): void
    {
        $gemma  = TsaShift::where('tsa_key', 'Gemma')->first();
        $mariel = TsaShift::where('tsa_key', 'Mariel')->first();
        $lead   = $this->leadFor($gemma);
        $user   = User::create(['name' => 'Mariel User', 'email' => 'mariel@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $mariel->id]);

        $response = $this->actingAs($user)->postJson(route('calls.leads.tags.remove', $lead), ['tag' => 'GEMMA']);

        $response->assertForbidden();
    }

    public function test_remove_tag_is_rejected_when_the_lead_has_no_linked_order(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create(['pancake_order_id' => '', 'customer_name' => 'Juan', 'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned']);

        $response = $this->actingAs($user)->postJson(route('calls.leads.tags.remove', $lead), ['tag' => 'GEMMA']);

        $response->assertStatus(422)->assertJson(['success' => false]);
    }

    /** Explicit follow-up request (2026-08-25): an inline "+ Add tag" chip
     *  right in the POS Tags panel, writing a real tag straight to Pancake
     *  — same GET-then-PUT-whole-order write as removeTag() above, mirror
     *  image of that test. */
    public function test_adding_a_tag_writes_it_to_the_real_order_and_the_local_cache(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $lead  = $this->leadFor($gemma);
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        Order::create([
            'pancake_order_id' => '9001', 'team' => 'SH Naturals', 'status_code' => 0,
            'raw_tags' => ['GEMMA'], 'synced_at' => now(),
        ]);

        // addTagsToOrder() now re-fetches after the PUT to verify the tag
        // actually landed (explicit report, 2026-09-18: "look at this at
        // angel, she tag it as upsell tsd" — a real PUT reported success
        // while the tag never actually appeared on the order) — a stateful
        // fake tracking tags across GET -> PUT -> verify-GET, not a fixed
        // 2-response sequence that the extra verify call would exhaust.
        $tagsOnOrder = [['id' => 1, 'name' => 'GEMMA']];
        Http::fake([
            'pos.pages.fm/api/v1/shops/4/orders/tags*' => Http::response(['success' => true, 'data' => [
                ['id' => 1, 'name' => 'GEMMA'],
                ['id' => 2, 'name' => 'SCAR CREAM'],
            ]], 200),
            'pos.pages.fm/api/v1/shops/4/orders/9001*' => function ($request) use (&$tagsOnOrder) {
                if ($request->method() === 'PUT') {
                    $tagsOnOrder = $request['tags'] ?? [];
                }
                return Http::response(['success' => true, 'data' => ['id' => 9001, 'tags' => $tagsOnOrder]], 200);
            },
        ]);

        $response = $this->actingAs($user)->postJson(route('calls.leads.tags.add', $lead), ['tag' => 'SCAR CREAM']);

        $response->assertOk()->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && count($r['tags']) === 2
            && collect($r['tags'])->pluck('name')->contains('SCAR CREAM'));

        $this->assertSame(['GEMMA', 'SCAR CREAM'], Order::where('pancake_order_id', '9001')->value('raw_tags'));
    }

    public function test_adding_a_tag_picks_the_exact_spelling_when_pancake_has_a_case_duplicate(): void
    {
        // Pancake had "Mariel" (#519, never sticks) listed before "MARIEL"
        // (#313) — picking "MARIEL" must write #313, not the first case-
        // insensitive match (2026-11-25).
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $lead  = $this->leadFor($gemma);
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma2@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        Order::create(['pancake_order_id' => '9001', 'team' => 'SH Naturals', 'status_code' => 0, 'raw_tags' => [], 'synced_at' => now()]);

        $tagsOnOrder = [];
        Http::fake([
            'pos.pages.fm/api/v1/shops/4/orders/tags*' => Http::response(['success' => true, 'data' => [
                ['id' => 519, 'name' => 'Mariel'],
                ['id' => 313, 'name' => 'MARIEL'],
            ]], 200),
            'pos.pages.fm/api/v1/shops/4/orders/9001*' => function ($request) use (&$tagsOnOrder) {
                if ($request->method() === 'PUT') {
                    $tagsOnOrder = $request['tags'] ?? [];
                }
                return Http::response(['success' => true, 'data' => ['id' => 9001, 'tags' => $tagsOnOrder]], 200);
            },
        ]);

        $this->actingAs($user)->postJson(route('calls.leads.tags.add', $lead), ['tag' => 'MARIEL'])
            ->assertOk()->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => $r->method() === 'PUT' && collect($r['tags'])->pluck('id')->all() === [313]);
    }

    public function test_a_tsa_cannot_add_a_tag_on_another_tsas_lead(): void
    {
        $gemma  = TsaShift::where('tsa_key', 'Gemma')->first();
        $mariel = TsaShift::where('tsa_key', 'Mariel')->first();
        $lead   = $this->leadFor($gemma);
        $user   = User::create(['name' => 'Mariel User', 'email' => 'mariel@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $mariel->id]);

        $response = $this->actingAs($user)->postJson(route('calls.leads.tags.add', $lead), ['tag' => 'SCAR CREAM']);

        $response->assertForbidden();
    }

    public function test_add_tag_is_rejected_when_the_lead_has_no_linked_order(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        $product = Product::where('display_name', 'SINUXYL')->first();
        $lead = Lead::create(['pancake_order_id' => '', 'customer_name' => 'Juan', 'product_id' => $product->id, 'tsa_id' => $gemma->id, 'status' => 'assigned']);

        $response = $this->actingAs($user)->postJson(route('calls.leads.tags.add', $lead), ['tag' => 'SCAR CREAM']);

        $response->assertStatus(422)->assertJson(['success' => false]);
    }

    /** A tag name that doesn't match anything in Pancake's own real catalog
     *  must fail cleanly, not silently no-op as if it succeeded — same
     *  "never invent a tag the catalog doesn't have" guarantee
     *  addTagsToOrder() itself already enforces. */
    public function test_add_tag_fails_when_the_name_matches_nothing_in_the_real_catalog(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $lead  = $this->leadFor($gemma);
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        Order::create(['pancake_order_id' => '9001', 'team' => 'SH Naturals', 'status_code' => 0, 'raw_tags' => [], 'synced_at' => now()]);

        Http::fake([
            'pos.pages.fm/api/v1/shops/4/orders/tags*' => Http::response(['success' => true, 'data' => [
                ['id' => 1, 'name' => 'GEMMA'],
            ]], 200),
        ]);

        $response = $this->actingAs($user)->postJson(route('calls.leads.tags.add', $lead), ['tag' => 'NOT A REAL TAG']);

        $response->assertStatus(500)->assertJson(['success' => false]);
        $this->assertSame([], Order::where('pancake_order_id', '9001')->value('raw_tags'));
    }

    public function test_remove_tag_returns_an_error_and_leaves_the_local_cache_untouched_when_the_pancake_write_fails(): void
    {
        $gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $lead  = $this->leadFor($gemma);
        $user  = User::create(['name' => 'Gemma User', 'email' => 'gemma@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'tsa', 'tsa_id' => $gemma->id]);
        Order::create([
            'pancake_order_id' => '9001', 'team' => 'SH Naturals', 'status_code' => 0,
            'raw_tags' => ['GEMMA'], 'synced_at' => now(),
        ]);

        Http::fake([
            'pos.pages.fm/api/v1/shops/4/orders/9001*' => Http::response(['message' => 'not found'], 404),
        ]);

        $response = $this->actingAs($user)->postJson(route('calls.leads.tags.remove', $lead), ['tag' => 'GEMMA']);

        $response->assertStatus(500)->assertJson(['success' => false]);
        $this->assertSame(['GEMMA'], Order::where('pancake_order_id', '9001')->value('raw_tags'));
    }

    /**
     * Regression test, 2026-09-16: "is it possible that in call tracker it
     * will not have auto tagging when it's redistribute like that" —
     * transfer() (single-row, admin-only) no longer pushes the new owner's
     * POS name tag to the real Pancake order at all.
     */
    public function test_transferring_a_lead_does_not_write_a_new_owner_tag_to_pancake(): void
    {
        Http::fake();
        $gemma  = TsaShift::where('tsa_key', 'Gemma')->first();
        $mariel = TsaShift::where('tsa_key', 'Mariel')->first();
        $admin  = User::create(['name' => 'Admin', 'email' => 'admin@test.com', 'password' => bcrypt('x'), 'is_active' => true, 'role' => 'admin']);
        $lead   = $this->leadFor($gemma);

        $response = $this->actingAs($admin)->postJson(route('calls.leads.transfer', $lead), ['tsa_id' => $mariel->id]);

        $response->assertOk()->assertJson(['success' => true]);
        $this->assertSame($mariel->id, $lead->fresh()->tsa_id);
        Http::assertNothingSent();
    }
}
