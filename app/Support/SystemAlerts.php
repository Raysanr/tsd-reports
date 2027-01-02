<?php

namespace App\Support;

use App\Models\LeadSyncRun;
use App\Models\Setting;
use App\Models\SystemAlert;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Error alerts (2027-01-02). Jobs could fail or be cut off for weeks with
 * nobody told (reconcile-statuses, PEAK.CO's order sync). Three sources:
 * - a scheduled job that fails or is killed by ScheduleRuntimeCap;
 * - order or lead sync with no successful run lately (alerts:check);
 * - an unexpected error on a page.
 *
 * Shown to admins in the announcement bar, and also posted to a chat when
 * ALERT_WEBHOOK_URL is set (Slack, Google Chat or Discord incoming webhook).
 * The chat message never carries error text, which can hold customer data.
 * Nothing in here may throw: an alert must never break what it watches.
 */
class SystemAlerts
{
    /** A job that runs several times an hour must fail this often in a row;
     *  one-off Pancake hiccups fix themselves on the next run. */
    private const FREQUENT_JOB_FAILURES = 3;

    /** Minutes without a successful run before a sync counts as stopped. */
    private const STALE_MINUTES = 15;

    private const REMIND_HOURS = 24;

    private static bool $busy = false;

    public static function listen(): void
    {
        Events::listen(ScheduledTaskFailed::class, fn ($e) => self::jobEnded($e->task, false));
        Events::listen(ScheduledTaskFinished::class, function ($e) {
            // A background job has only been started here; its result comes below.
            if (! $e->task->runInBackground && $e->task->exitCode === 0) {
                self::jobEnded($e->task, true);
            }
        });
        Events::listen(ScheduledBackgroundTaskFinished::class, fn ($e) => self::jobEnded($e->task, $e->task->exitCode === 0));
    }

    public static function jobEnded(Event $task, bool $ok): void
    {
        $name = self::jobName($task);
        if ($ok) {
            self::resolve("job:{$name}");

            return;
        }
        if ($task->exitCode === 143) {
            return; // stopped by a redeploy, not a failure
        }

        $why = match ($task->exitCode) {
            124     => 'It ran past its time limit and was cut off.',
            137     => 'It was killed: past its time limit, or out of memory.',
            null    => 'It could not be started.',
            default => "It ended with error code {$task->exitCode}.",
        };
        self::raise("job:{$name}", "Background job failing: {$name}", $why, self::isFrequent($task) ? self::FREQUENT_JOB_FAILURES : 1);
    }

    /** An error a visitor ran into. Called for every reported exception. */
    public static function exception(Throwable $e): void
    {
        // No route = artisan; a failing job is already covered by jobEnded().
        $route = request()?->route();
        if (! $route) {
            return;
        }
        $where = Str::after($e->getFile(), base_path() . DIRECTORY_SEPARATOR) . ':' . $e->getLine();
        $page = is_object($route) ? $route->uri() : '';
        // A query error's message holds the values, so customer data.
        $message = $e instanceof QueryException ? 'Database error ' . $e->getCode() : (string) SyncHealth::redactSecrets($e->getMessage());

        self::raise(
            'error:' . md5($e::class . $where),
            'Page error: ' . class_basename($e) . " on /{$page}",
            Str::limit($message, 300) . "\n{$where}",
        );
    }

    /** Every five minutes (alerts:check). */
    public static function check(): void
    {
        $stale = self::staleSyncs();
        foreach (['orders', 'leads'] as $sync) {
            isset($stale[$sync])
                ? self::raise("stale:{$sync}", $stale[$sync]['title'], $stale[$sync]['detail'])
                : self::resolve("stale:{$sync}");
        }

        self::safely(fn () => SystemAlert::where('key', 'like', 'error:%')->whereNull('resolved_at')
            ->where('last_at', '<', now()->subDay())->update(['resolved_at' => now()]));
    }

    /** @return array<string, array{title: string, detail: string}> */
    public static function staleSyncs(): array
    {
        return self::safely(function () {
            $limit = max(self::STALE_MINUTES, 3 * (int) Setting::get('sync_interval', 2));
            $last = array_filter([
                'orders' => Setting::get('last_synced'),
                'leads'  => LeadSyncRun::on(DataSet::mainConnection())->where('success', true)->max('ran_at'),
            ]);

            return collect($last)->map(fn ($at) => Carbon::parse($at))
                ->filter(fn (Carbon $at) => $at->lt(now()->subMinutes($limit)))
                ->map(fn (Carbon $at, string $sync) => [
                    'title'  => $sync === 'orders' ? 'Order sync has stopped' : 'Lead sync has stopped',
                    'detail' => 'Last successful run: ' . $at->format('M j, g:i A') . '.',
                ])->all();
        }) ?? [];
    }

    /** Announcement bar items for admins. Stale syncs are worked out live, so
     *  they show even when the scheduler itself is down. */
    public static function barItems(): Collection
    {
        $stale = collect(self::staleSyncs())->map(fn (array $s, string $sync) => [
            'id'    => "alert-stale-{$sync}-" . md5($s['detail']),
            'title' => $s['title'],
            'body'  => $s['detail'],
            'meta'  => 'System alert',
        ]);
        $open = self::safely(fn () => SystemAlert::open()->where('key', 'not like', 'stale:%')->latest('last_at')->limit(5)->get()) ?? collect();

        return $stale->values()->concat($open->map(fn (SystemAlert $a) => [
            // New id per episode: hiding it lasts until it is fixed and breaks again.
            'id'    => "alert-{$a->id}-{$a->first_at?->timestamp}",
            'title' => $a->title,
            'body'  => $a->detail . ($a->count > 1 ? "\n{$a->count} times since " . $a->first_at?->format('M j, g:i A') . '.' : ''),
            'meta'  => 'System alert · ' . $a->last_at?->diffForHumans(),
        ]))->map(fn (array $item) => $item + [
            'preview'   => Str::squish($item['body']),
            'important' => false,
            'url'       => route('sync-health'),
            'link'      => 'Open Sync Health',
        ]);
    }

    private static function raise(string $key, string $title, string $detail, int $threshold = 1): void
    {
        self::safely(function () use ($key, $title, $detail, $threshold) {
            $alert = SystemAlert::firstOrNew(['key' => $key]);
            if (! $alert->exists || $alert->resolved_at) {
                $alert->fill(['count' => 0, 'first_at' => now(), 'alerted_at' => null, 'resolved_at' => null]);
            }
            $alert->fill(['title' => Str::limit($title, 250), 'detail' => $detail, 'count' => $alert->count + 1, 'last_at' => now()]);

            $send = $alert->count >= $threshold
                && (! $alert->alerted_at || $alert->alerted_at->lt(now()->subHours(self::REMIND_HOURS)));
            if ($send) {
                $alert->alerted_at = now();
            }
            $alert->save();

            if ($send) {
                self::post("⚠️ {$alert->title}");
            }
        });
    }

    private static function resolve(string $key): void
    {
        self::safely(function () use ($key) {
            $alert = SystemAlert::where('key', $key)->whereNull('resolved_at')->first();
            if (! $alert) {
                return;
            }
            $alert->update(['resolved_at' => now()]);
            if ($alert->alerted_at) {
                self::post("✅ Working again: {$alert->title}");
            }
        });
    }

    private static function post(string $text): void
    {
        $url = (string) config('services.alerts.webhook_url');
        if ($url === '') {
            return;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $field = str_contains($host, 'discord') ? 'content' : 'text';
        $response = Http::timeout(5)->connectTimeout(3)->post($url, [$field => config('app.name') . ": {$text}"]);
        if ($response->failed()) {
            Log::warning('Alert webhook refused the message', ['status' => $response->status()]);
        }
    }

    private static function jobName(Event $task): string
    {
        $command = (string) ($task->command ?? $task->description ?? 'unknown');

        return Str::limit(trim(str_replace("'", '', preg_replace('/^.*artisan[\'"]?\s+/', '', $command))), 150);
    }

    /** Runs more than once an hour. */
    private static function isFrequent(Event $task): bool
    {
        return preg_match('/^(\*|\*\/\d+|\d+(,\d+)+) \* /', $task->getExpression()) === 1;
    }

    /** Also stops an error inside an alert from raising another alert. */
    private static function safely(\Closure $callback): mixed
    {
        if (self::$busy) {
            return null;
        }
        self::$busy = true;
        try {
            return $callback();
        } catch (Throwable $e) {
            // Class only: an HTTP error's message holds the webhook address.
            Log::warning('System alert could not be handled: ' . $e::class);

            return null;
        } finally {
            self::$busy = false;
        }
    }
}
