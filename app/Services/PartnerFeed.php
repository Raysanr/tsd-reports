<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Reads the three partner apps' raw-data feed (/api/tsd-feed/*) for Partners
 * Data Management, over a shared bearer secret (the partner side calls it
 * TSD_MAIN_FEED_SECRET). See PartnerSync for what's done with it.
 */
class PartnerFeed
{
    /** @return array<string, array{name: string, url: string}> */
    public static function partners(): array
    {
        return config('partners.partners');
    }

    /** First day this partner's data counts (Y-m-d), or null for all of it. */
    public static function start(string $slug): ?string
    {
        return self::partners()[$slug]['start'] ?? null;
    }

    public static function name(string $slug): string
    {
        return self::partners()[$slug]['name'];
    }

    public function configured(): bool
    {
        return (string) config('partners.secret') !== '';
    }

    /** One feed resource's rows; throws on any failure. */
    public function rows(string $slug, string $resource, array $query = []): array
    {
        $url = rtrim(self::partners()[$slug]['url'], '/') . '/api/tsd-feed/' . $resource;

        $json = Http::withToken((string) config('partners.secret'))
            ->acceptJson()
            ->timeout(config('partners.timeout', 60))
            ->retry(2, 1000, throw: false)
            ->get($url, $query)
            ->throw()
            ->json();

        // A reply without a rows list is a broken feed, not "no rows" —
        // treating it as empty would remove every product/TSA of that
        // partner (PartnerSync prunes what a full list leaves out).
        if (!is_array($json) || !is_array($json['rows'] ?? null)) {
            throw new \RuntimeException("Partner feed {$slug}/{$resource} returned no rows list.");
        }

        return $json['rows'];
    }
}
