<?php

namespace Kraenkvisuell\StatamicReps\StaticCaching;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Kraenkvisuell\StatamicReps\Reps;
use Throwable;

/**
 * Drops pages from the Bunny pull zone in front of the site, so a re-cached page is what visitors
 * get right away (static_caching.bunny: an account API key and the pull zone id). Without it Bunny
 * keeps its copy of a page until it expires (30 days for the static files, which carry no
 * Cache-Control): the server had the new page seconds after a save, visitors didn't.
 *
 * Purged: every URL a warm job has just rendered (WarmJob), every invalidated URL (UrlInvalidated:
 * deletions, changed slugs), the whole pull zone when the static cache is cleared (reps:warm,
 * static:clear). Failures are reported, never thrown: a page must still be re-cached when Bunny's
 * API is down.
 *
 * Bunny's purge API allows bursts of 20 requests, then one every 2 s (429 beyond that). A warm
 * run or a save that re-caches every page renders thousands of URLs, so above 15 URLs in 30 s (or
 * on a 429) the URL isn't purged on its own: the whole zone is purged once instead, by PurgeZone,
 * after the warm queues have run empty (so no page is purged before it was re-rendered).
 *
 * Off with the `bunny` strategy (kraenkvisuell/statamic-bunny-cache), which does the purging itself.
 */
class BunnyPurge
{
    /** Set while a whole-zone purge is queued: single URLs needn't be purged until it ran. */
    public const PENDING = 'kraenk-statamic-reps:bunny-purge-zone';

    protected const LIMITER = 'kraenk-statamic-reps:bunny-purge';

    public static function enabled(): bool
    {
        // with statamic-bunny-cache's `bunny` strategy the pull zone is the static cache, and that
        // addon purges exactly what Statamic invalidates (pages by tag, never the assets)
        if (config('statamic.static_caching.strategy') === 'bunny') {
            return false;
        }

        return filled(Reps::config('static_caching.bunny.api_key')) && filled(Reps::config('static_caching.bunny.pull_zone'));
    }

    /** One URL, without its query string (the pull zone ignores query strings). */
    public static function url(string $url): void
    {
        if (! static::enabled() || Cache::has(static::PENDING)) {
            return;
        }

        if (RateLimiter::tooManyAttempts(static::LIMITER, 15)) {
            static::later();

            return;
        }

        RateLimiter::hit(static::LIMITER, 30);

        $url = strtok($url, '?');

        if (! static::request(fn ($http) => $http->post('https://api.bunny.net/purge?'.http_build_query(['url' => $url, 'async' => 'false'])))) {
            static::later();
        }
    }

    /** Everything in the pull zone. */
    public static function all(): void
    {
        if (! static::enabled()) {
            return;
        }

        if (! static::request(fn ($http) => $http->post('https://api.bunny.net/pullzone/'.Reps::config('static_caching.bunny.pull_zone').'/purgeCache'))) {
            static::later();
        }
    }

    /** Queues one whole-zone purge (PurgeZone) for when the warm queues are empty. */
    public static function later(): void
    {
        if (Cache::add(static::PENDING, true, now()->addHours(3))) {
            PurgeZone::dispatch()->delay(now()->addMinute());
        }
    }

    /** False when Bunny's rate limit refused the request (429); other failures are reported. */
    protected static function request(callable $send): bool
    {
        try {
            $http = Http::withHeaders(['AccessKey' => Reps::config('static_caching.bunny.api_key')])
                ->timeout(15)
                ->retry(2, 500, fn ($e) => ! ($e instanceof RequestException && $e->response->status() === 429), throw: false);

            $response = $send($http);

            if ($response->status() === 429) {
                return false;
            }

            $response->throw();
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }
}
