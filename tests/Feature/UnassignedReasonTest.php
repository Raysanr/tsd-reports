<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Product;
use App\Models\RoundRobinState;
use App\Models\Setting;
use App\Models\TsaShift;
use App\Models\User;
use App\Support\UnassignedReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class UnassignedReasonTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;
    private TsaShift $gemma;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-02 10:00:00');
        $this->product = Product::where('display_name', 'SINUXYL')->first();
        $this->gemma = TsaShift::where('tsa_key', 'Gemma')->first();
        $this->product->tsas()->sync([$this->gemma->id]);
        $this->gemma->update(['active' => true, 'status' => TsaShift::STATUS_READY_TO_CALL, 'daily_lead_cap' => null]);
        RoundRobinState::updateOrCreate(['product_id' => $this->product->id], ['roster_available_since' => now()->subHour()]);
    }

    private function lead(array $extra = []): Lead
    {
        return Lead::create($extra + [
            'pancake_order_id' => uniqid(), 'customer_name' => 'Ana', 'product_id' => $this->product->id,
            'status' => 'unassigned', 'pancake_created_at' => now()->subMinutes(5),
        ]);
    }

    private function label(array $extra = []): ?string
    {
        $lead = $this->lead($extra)->fresh();

        return UnassignedReason::forLeads([$lead])[$lead->id]['label'] ?? null;
    }

    public function test_each_reason(): void
    {
        $this->assertSame('Assigning soon', $this->label());
        $this->assertSame('High RTS', $this->label(['high_rts' => true]));
        $this->assertSame('Product not set up', $this->label(['product_id' => null]));
        $this->assertSame('From an earlier day', $this->label(['pancake_created_at' => now()->subDay()]));
        $this->assertNull($this->label(['status' => 'assigned', 'tsa_id' => $this->gemma->id]));

        RoundRobinState::where('product_id', $this->product->id)->update(['roster_available_since' => now()->subMinute()]);
        $this->assertSame('Waiting for the team', $this->label());

        $this->gemma->update(['daily_lead_cap' => 0]);
        $this->assertSame('Daily limit reached', $this->label());

        $this->gemma->update(['status' => TsaShift::STATUS_BREAK]);
        $this->assertSame('No TSA online', $this->label());

        $this->product->tsas()->detach();
        $this->assertSame('No TSA ticked', $this->label());
    }

    public function test_auto_call_waits_for_a_ready_tsa(): void
    {
        Setting::set('auto_call_enabled', '1');
        $this->gemma->update(['dialer_host' => '10.0.0.5', 'status' => TsaShift::STATUS_CALLING]);
        $lead = $this->lead();
        $reason = UnassignedReason::forLeads([$lead])[$lead->id];
        $this->assertSame('TSA busy', $reason['label']);
        $this->assertStringContainsString('(Calling)', $reason['detail']);

        $this->gemma->update(['status' => TsaShift::STATUS_READY_TO_CALL]);
        $this->assertSame('Assigning soon', $this->label());
    }

    public function test_shown_in_the_leads_list_monitor_detail_and_sync_health(): void
    {
        $this->product->tsas()->detach();
        $lead = $this->lead();
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        foreach ([route('calls.leads.index'), route('calls.monitor'), route('calls.leads.show', $lead), route('calls.sync-health')] as $url) {
            $this->get($url)->assertOk()->assertSee('No TSA ticked');
        }

        $lead->update(['status' => 'assigned', 'tsa_id' => $this->gemma->id]);
        $this->get(route('calls.leads.index'))->assertOk()->assertDontSee('data-unassigned-reason', false);
    }
}
