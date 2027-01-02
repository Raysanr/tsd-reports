<?php

namespace Tests\Feature;

use App\Models\LeadSyncRun;
use App\Models\Setting;
use App\Models\SystemAlert;
use App\Models\User;
use App\Support\SystemAlerts;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SystemAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.alerts.webhook_url' => 'https://chat.example.test/hook']);
        Http::fake();
    }

    private function task(string $cron, ?int $exitCode): Event
    {
        $task = (new Schedule())->command('pancake:sync-leads')->cron($cron);
        $task->exitCode = $exitCode;

        return $task;
    }

    private function failed(Event $task): void
    {
        event(new ScheduledTaskFailed($task, new \Exception('x')));
    }

    private function adminPage(string $role = 'admin')
    {
        return $this->actingAs(User::factory()->create(['role' => $role]))->get(route('hub'))->assertOk();
    }

    public function test_a_frequent_job_alerts_on_the_third_failure_in_a_row_and_once_only(): void
    {
        $task = $this->task('*/15 * * * *', 124);
        $this->failed($task);
        $this->failed($task);
        Http::assertNothingSent();
        $this->assertSame(0, SystemAlert::open()->count());

        $this->failed($task);
        $this->failed($task);
        Http::assertSentCount(1);
        $alert = SystemAlert::open()->sole();
        $this->assertSame('Background job failing: pancake:sync-leads', $alert->title);
        $this->assertStringContainsString('time limit', $alert->detail);
        $this->adminPage()->assertSee('Background job failing');
    }

    public function test_a_success_resets_the_count_and_reports_recovery(): void
    {
        $bad = $this->task('* * * * *', 1);
        $good = $this->task('* * * * *', 0);
        $this->failed($bad);
        $this->failed($bad);
        event(new ScheduledTaskFinished($good, 1.0));
        $this->failed($bad);
        Http::assertNothingSent();

        $this->failed($bad);
        $this->failed($bad);
        event(new ScheduledTaskFinished($good, 1.0));
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains($r['text'], 'Working again'));
        $this->assertSame(0, SystemAlert::open()->count());
    }

    public function test_a_nightly_background_job_alerts_at_once_from_its_real_result(): void
    {
        $task = $this->task('17 2 * * *', 0)->runInBackground();
        $task->exitCode = 124;
        event(new ScheduledBackgroundTaskFinished($task));
        $this->assertSame(1, SystemAlert::open()->count());

        $task->exitCode = 0; // only started: must not count as a success
        event(new ScheduledTaskFinished($task, 0.1));
        $this->assertSame(1, SystemAlert::open()->count());
    }

    public function test_a_redeploy_is_not_a_failure(): void
    {
        $this->failed($this->task('17 2 * * *', 143));
        $this->assertSame(0, SystemAlert::count());
    }

    public function test_stopped_syncs_alert_and_clear(): void
    {
        SystemAlerts::check();
        $this->assertSame(0, SystemAlert::count()); // never synced = not set up yet

        Setting::set('last_synced', now()->subMinutes(40)->toDateTimeString());
        LeadSyncRun::create(['ran_at' => now()->subHour(), 'total_fetched' => 0, 'new_leads' => 0, 'skipped' => 0, 'duration_ms' => 1, 'success' => true]);
        LeadSyncRun::create(['ran_at' => now(), 'total_fetched' => 0, 'new_leads' => 0, 'skipped' => 0, 'duration_ms' => 1, 'success' => false]);
        $this->artisan('alerts:check')->assertSuccessful();
        $this->assertEqualsCanonicalizing(['stale:orders', 'stale:leads'], SystemAlert::open()->pluck('key')->all());
        $this->adminPage()->assertSee('Order sync has stopped')->assertSee('Lead sync has stopped');

        Setting::set('last_synced', now()->toDateTimeString());
        SystemAlerts::check();
        $this->assertSame(['stale:leads'], SystemAlert::open()->pluck('key')->all());
    }

    public function test_page_errors_alert_without_their_text_in_chat_and_only_admins_see_them(): void
    {
        Route::middleware('web')->get('/boom', fn () => throw new \RuntimeException('call 0917 failed ?api_key=abc123'));
        $this->get('/boom')->assertStatus(500);
        $this->get('/boom')->assertStatus(500);
        $this->get('/no-such-page')->assertNotFound();

        $alert = SystemAlert::open()->sole();
        $this->assertSame(2, $alert->count);
        $this->assertSame('Page error: RuntimeException on /boom', $alert->title);
        $this->assertStringNotContainsString('abc123', $alert->detail);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => ! str_contains($r['text'], '0917'));

        $this->adminPage('normal')->assertDontSee('Page error');
        $this->adminPage()->assertSee('Page error');

        $this->travel(2)->days();
        SystemAlerts::check();
        $this->assertSame(0, SystemAlert::open()->count());
    }

    public function test_a_broken_webhook_never_breaks_the_job(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $this->failed($this->task('17 2 * * *', 1));
        $this->assertSame(1, SystemAlert::open()->count());
    }

    public function test_reconcile_runs_three_days_often_and_thirty_days_nightly(): void
    {
        $runs = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'reconcile-statuses'));
        $recent = $runs->first(fn ($e) => preg_match('/--days=\'?3\'?$/', $e->command));
        $full = $runs->first(fn ($e) => preg_match('/--days=\'?30\'?$/', $e->command));

        $this->assertSame('*/15 * * * *', $recent->expression);
        $this->assertSame('17 2 * * *', $full->expression);
        $this->assertTrue($full->runInBackground);
        $this->assertNotSame($recent->mutexName(), $full->mutexName());
    }
}
