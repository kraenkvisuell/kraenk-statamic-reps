<?php

namespace Kraenkvisuell\StatamicReps\Console\Commands;

use Bastihilger\SimpleStatamicTranslations\Translations as Languages;
use GuzzleHttp\Psr7\Request;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kraenkvisuell\StatamicReps\Portfolio;
use Kraenkvisuell\StatamicReps\Reps;
use Kraenkvisuell\StatamicReps\StaticCaching\BunnyPurge;
use Kraenkvisuell\StatamicReps\StaticCaching\DeployWarmJob;
use Kraenkvisuell\StatamicReps\StaticCaching\WarmJob;
use Kraenkvisuell\StatamicReps\Translations\SimpleTranslations;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
use Statamic\StaticCaching\Cacher;
use Throwable;

/**
 * Re-caches the site: clears the static cache, then warms the pages in the order visitors reach
 * them: the home page(s), every page linked in the menu (the home page's <nav> elements, so it
 * follows the menu whatever builds it), the other pages the home page links to (news, teasers),
 * the Live pages (collections.live: start page, formats, occasions, locations, the artists' live
 * pages; config `live`), the artists, the categories, the special projects, then every published project of every
 * published artist. Every language (simple translations' /de, /en, or every site). A URL is
 * warmed once, in the first tier that lists it. Everything else is cached on its first visit.
 *
 * Deploys run it, and a save that changes every page (menus, globals …) should too, instead of
 * re-caching thousands of pages. Queued (--queue), the jobs go to
 * kraenk-statamic-reps.static_caching.warm_queue in this order; waiting jobs of an earlier run are
 * dropped first (see clearQueue()). Without --queue the pages are requested right away.
 */
#[Signature('reps:warm {--queue : Queue the requests (Horizon renders them in this order)} {--insecure : Skip SSL verification} {--dry-run : Only list the pages, clear nothing}')]
#[Description('Clear the static cache and warm the home page, the menu, the home page links, the Live pages, the artists, the categories, the special projects and the projects')]
class Warm extends Command
{
    public function handle(Cacher $cacher): int
    {
        if (! $this->option('dry-run')) {
            $cacher->flush();
            $this->line('Static cache cleared.');

            if (BunnyPurge::enabled()) {
                BunnyPurge::all();
                $this->line('Bunny pull zone purged.');
            }
        }

        if ($this->option('queue') && ! $this->option('dry-run')) {
            $this->clearQueue();
        }

        $tiers = collect([
            'home' => $this->homePaths(),
            'menu' => fn () => $this->homeLinks('//nav//a[@href]'),
            'home page links' => fn () => $this->homeLinks('//a[@href]'),
            'live' => fn () => $this->livePaths(),
            'artists' => fn () => $this->entryPaths('artists'),
            'categories' => fn () => $this->entryPaths('categories'),
            'special projects' => fn () => $this->entryPaths('special_projects'),
            'projects' => fn () => $this->projectPaths(),
        ]);

        $done = collect();

        foreach ($tiers as $name => $paths) {
            $paths = collect(value($paths))->unique()->diff($done)->values();
            $done = $done->merge($paths);

            $this->line(sprintf('<info>%s</info>: %d URLs', $name, $paths->count()));

            if ($this->output->isVerbose() || $this->option('dry-run')) {
                $paths->each(fn ($path) => $this->line("  $path"));
            }

            if (! $this->option('dry-run')) {
                $paths->each(fn ($path) => $this->warm($path));
            }
        }

        return self::SUCCESS;
    }

    /**
     * Drops warm jobs still waiting from an earlier run (a deploy shortly after another one), so
     * this run's tiers start at the front instead of behind thousands of old slideshow pages.
     * Nothing is lost: this run renders every page again. Only a queue of its own is cleared
     * (kraenk-statamic-reps.static_caching.warm_queue), never the default one with other jobs.
     *
     * The warm jobs are unique per URL, and queue:clear leaves their locks behind: this run's
     * jobs for the same URLs would be dropped. So the locks of the waiting jobs are released
     * first.
     */
    protected function clearQueue(): void
    {
        $queue = $this->queue();
        $connection = config('statamic.static_caching.warm_queue_connection') ?? config('queue.default');

        if (! $queue || $queue === config("queue.connections.$connection.queue", 'default')) {
            $this->warn('The warm queue is the default queue: earlier warm jobs stay queued before this run.');

            return;
        }

        try {
            $payloads = $this->waitingPayloads($connection, $queue);
            $released = $this->releaseUniqueLocks($payloads);
            $this->call('queue:clear', ['connection' => $connection, '--queue' => $queue, '--force' => true]);
            $this->line(sprintf('Dropped %d waiting jobs of an earlier run (%s queue, %d locks released).', count($payloads), $queue, $released));
        } catch (Throwable $e) {
            $this->warn("Couldn't clear the $queue queue: ".$e->getMessage());
        }
    }

    protected function queue(): ?string
    {
        return Reps::config('static_caching.warm_queue') ?? config('statamic.static_caching.warm_queue');
    }

    /** @return list<string> the payloads of the jobs waiting on the queue (Redis or database) */
    protected function waitingPayloads(string $connection, string $queue): array
    {
        $driver = Queue::connection($connection);

        if ($driver instanceof RedisQueue) {
            $key = $driver->getQueue($queue);
            $redis = $driver->getConnection();

            return [...$redis->lrange($key, 0, -1), ...$redis->zrange("$key:delayed", 0, -1)];
        }

        if ($driver instanceof DatabaseQueue) {
            return DB::connection(config("queue.connections.$connection.connection"))
                ->table(config("queue.connections.$connection.table", 'jobs'))
                ->where('queue', $queue)
                ->whereNull('reserved_at')
                ->pluck('payload')
                ->all();
        }

        return [];
    }

    protected function releaseUniqueLocks(array $payloads): int
    {
        $locks = new UniqueLock(app(Cache::class));
        $released = 0;

        foreach ($payloads as $payload) {
            $command = json_decode($payload, true)['data']['command'] ?? null;
            $job = is_string($command) ? rescue(fn () => unserialize($command), report: false) : null;

            if ($job instanceof ShouldBeUnique) {
                $locks->release($job);
                $released++;
            }
        }

        return $released;
    }

    protected function warm(string $path): void
    {
        $request = new Request('GET', URL::makeAbsolute($path));
        $config = $this->clientConfig();

        if (! $this->option('queue')) {
            try {
                (new WarmJob($request, $config))->handle();
            } catch (Throwable $e) {
                $this->warn("$path: ".$e->getMessage());
            }

            return;
        }

        DeployWarmJob::dispatch($request, $config)
            ->onConnection(config('statamic.static_caching.warm_queue_connection') ?? config('queue.default'))
            ->onQueue($this->queue());
    }

    /** Guzzle options of the warm requests. */
    protected function clientConfig(): array
    {
        return ['verify' => ! $this->insecure(), 'timeout' => 300];
    }

    /** @return list<string> the root of every language (or site) */
    protected function homePaths(): array
    {
        if (SimpleTranslations::enabled()) {
            return collect(Languages::codes())->map(fn ($code) => '/'.$code)->all();
        }

        return Site::all()->map(fn ($site) => $this->path($site->absoluteUrl()))->values()->all();
    }

    /** @var array<string, string> the rendered home pages, fetched once for the link tiers */
    protected array $homeHtml = [];

    /** Internal links of every home page that the XPath selects (the menu: the links inside <nav>). */
    protected function homeLinks(string $xpath): Collection
    {
        return collect($this->homePaths())
            ->flatMap(fn ($home) => $this->links($this->homeHtml[$home] ??= $this->fetch($home), $xpath))
            ->map(fn ($href) => $this->path($href))
            ->filter()
            ->values();
    }

    /** The rendered page, '' when it can't be fetched. */
    protected function fetch(string $home): string
    {
        try {
            $response = Http::withOptions($this->clientConfig())->get(URL::makeAbsolute($home));
        } catch (Throwable $e) {
            $this->warn("$home: ".$e->getMessage());

            return '';
        }

        if (! $response->successful()) {
            $this->warn("$home: HTTP {$response->status()}");

            return '';
        }

        return $response->body();
    }

    /** @return list<string> hrefs of the links the XPath selects */
    protected function links(string $html, string $xpath): array
    {
        if ($html === '') {
            return [];
        }

        $dom = new \DOMDocument;
        @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        $links = [];

        foreach ((new \DOMXPath($dom))->query($xpath) as $link) {
            $links[] = $link->getAttribute('href');
        }

        return $links;
    }

    /** The published entries of a collection with a page (artists, categories), in every language (or site). */
    protected function entryPaths(string $collection): Collection
    {
        return Entry::query()->where('collection', $collection)->where('published', true)->get()
            ->flatMap(fn ($entry) => $this->entryUrls($entry))
            ->values();
    }

    /**
     * The Live pages (collections.live): the start page, the formats, occasions and locations, and
     * the live page of every artist with live formats or Live content. Their paths are the
     * site's routes (config `live`), even where a domain of their own serves them: the static
     * cache keeps them under these paths.
     */
    protected function livePaths(): Collection
    {
        if (! Reps::config('collections.live')) {
            return collect();
        }

        $languages = SimpleTranslations::enabled() ? Languages::codes() : [null];
        $prefix = fn ($code) => $code ? '/'.$code : '';

        $artists = Entry::query()->where('collection', 'artists')->where('published', true)->get()
            ->filter(fn ($artist) => filled($artist->get('live_formats')) || filled($artist->get('live_main_content')))
            ->sortBy(fn ($artist) => Str::lower(Str::ascii((string) $artist->get('title'))));

        return collect($languages)->map(fn ($code) => $prefix($code).Reps::config('live.home', '/live'))
            ->merge(collect(['live_formats', 'live_occasions', 'live_locations'])->flatMap(fn ($collection) => $this->entryPaths($collection)))
            ->merge($artists->flatMap(fn ($artist) => collect($languages)->map(
                fn ($code) => $prefix($code).str_replace('{slug}', $artist->slug(), Reps::config('live.artist', '/live/artists/{slug}'))
            )))
            ->values();
    }

    /** Every published project of every published artist: artists by name, projects in the artist's order. */
    protected function projectPaths(): Collection
    {
        return Entry::query()->where('collection', 'artists')->where('published', true)->get()
            ->sortBy(fn ($artist) => Str::lower(Str::ascii((string) $artist->get('title'))))
            ->flatMap(fn ($artist) => Portfolio::slideshows($artist))
            ->flatMap(fn ($slideshow) => $this->entryUrls($slideshow))
            ->values();
    }

    /** @return Collection<int, string> the entry's paths in every language (or its site) */
    protected function entryUrls($entry): Collection
    {
        $urls = SimpleTranslations::enabled()
            ? collect(Languages::codes())->map(fn ($code) => Languages::in($code, fn () => $entry->url()))
            : collect([$entry->url()]);

        return $urls->map(fn ($url) => $this->path($url))->filter();
    }

    /** The path of an internal URL ('/de/news'), null for other hosts, anchors, mailto: … */
    protected function path(?string $url): ?string
    {
        if (! $url || str_starts_with($url, '#') || preg_match('/^[a-z]+:(?!\/\/)/i', $url)) {
            return null;
        }

        $parts = parse_url($url);
        $host = parse_url(config('app.url'), PHP_URL_HOST);

        if (isset($parts['host']) && $parts['host'] !== $host) {
            return null;
        }

        return '/'.trim($parts['path'] ?? '', '/');
    }

    protected function insecure(): bool
    {
        return $this->option('insecure') || config('statamic.static_caching.warm_insecure', false);
    }
}
