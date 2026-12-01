<?php

namespace Tests\Feature;

use App\Models\ProjectionColumn;
use App\Support\DataSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /api/partner/v1/daily-target (2026-11-27) — partner apps' Daily Target
 *  bubble reads its target from Partners Data Management → Projections. */
class PartnerDailyTargetApiTest extends TestCase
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

    private function fetchTarget(array $query, ?string $token = 'shared-secret')
    {
        return $this->withToken((string) $token)->getJson(route('api.partner.daily-target', $query));
    }

    public function test_returns_the_partners_individual_tsa_daily_gross_sales(): void
    {
        DataSet::onPartners(function () {
            ProjectionColumn::ensureSeededForMonth('2026-11');
            // 24 orders × ₱1,000 = ₱24,000 monthly for 1 TSA ÷ 24 working days = ₱1,000/day.
            ProjectionColumn::where('month', '2026-11')->where('key', 'mk_shift')
                ->update(['orders_override' => 24, 'average_order_value' => 1000, 'tsa_count' => 1]);
        });

        $this->fetchTarget(['partner' => 'mk', 'month' => '2026-11'])->assertOk()->assertExactJson([
            'partner' => 'mk', 'name' => 'M&K', 'month' => '2026-11', 'daily_target' => 1000,
        ]);
        // Another partner's column is untouched — no target yet.
        $this->fetchTarget(['partner' => 'mj', 'month' => '2026-11'])->assertOk()->assertJsonPath('daily_target', null);
    }

    public function test_null_when_the_month_has_no_projections(): void
    {
        $this->fetchTarget(['partner' => 'mk', 'month' => '2030-01'])->assertOk()->assertJsonPath('daily_target', null);
    }

    public function test_rejects_a_wrong_secret_and_an_unknown_partner(): void
    {
        $this->fetchTarget(['partner' => 'mk'], 'nope')->assertUnauthorized();
        $this->fetchTarget(['partner' => 'nobody'])->assertUnprocessable();
    }

    /** Admin bubble on Partners Data Management (2026-12-01): partner TSAs'
     *  total vs Partners Projections, grouped by partner, rounded up to the
     *  next ₱1,000; a partner with no target is listed as not counted. */
    public function test_admin_team_target_for_partners(): void
    {
        $month = now()->format('Y-m');
        DataSet::onPartners(function () use ($month) {
            ProjectionColumn::ensureSeededForMonth($month);
            // 24 orders × ₱1,250 for 1 TSA ÷ 24 days = ₱1,250/day → ₱2,000 rounded up.
            ProjectionColumn::where('month', $month)->where('key', 'mk_shift')
                ->update(['orders_override' => 24, 'average_order_value' => 1250, 'tsa_count' => 1]);
            \App\Models\TsaShift::create(['tsa_key' => 'M&K:ANA', 'display_name' => 'Ana', 'team' => 'M&K', 'active' => true]);
            \App\Models\TsaShift::create(['tsa_key' => 'M&J:BEA', 'display_name' => 'Bea', 'team' => 'M&J', 'active' => true]);
        });
        $admin = \App\Models\User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->getJson(route('calls.tsa-status.team-target', ['dataset' => 'partners']))->assertOk()
            ->assertJsonPath('target.tsas', 1)
            ->assertJsonPath('target.target', 2000)
            ->assertJsonPath('target.rows.0.name', 'Ana')
            ->assertJsonPath('target.rows.0.group', 'M&K')
            ->assertJsonPath('target.no_target', ['Bea']);

        // The TSD figure stays separate: no partner TSA in it.
        $this->actingAs($admin)->getJson(route('calls.tsa-status.team-target'))->assertOk()->assertDontSee('Ana')->assertDontSee('M&K');
        // Partners pages render the bubble pointed at the Partners total.
        $this->actingAs($admin)->get('/partners/projections?month=' . $month)->assertOk()
            ->assertSee('data-label="Partners target today"', false);
    }
}
