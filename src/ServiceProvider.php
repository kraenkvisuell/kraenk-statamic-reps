<?php

namespace Kraenkvisuell\StatamicReps;

use Illuminate\Support\Facades\Event;
use Kraenkvisuell\StatamicReps\Console\Commands;
use Kraenkvisuell\StatamicReps\Entries\EloquentEntryRepository;
use Kraenkvisuell\StatamicReps\Support\GlobalBlueprints;
use Statamic\Contracts\Entries\EntryRepository as EntryRepositoryContract;
use Statamic\Eloquent\Entries\EntryRepository as EloquentDriverEntryRepository;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Events\GlobalVariablesBlueprintFound;
use Statamic\Events\GlobalVariablesSaved;
use Statamic\Events\GlobalVariablesSaving;
use Statamic\Events\StaticCacheCleared;
use Statamic\Events\UrlInvalidated;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Entry;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;
use Stillat\Relationships\Support\Facades\Relate;

class ServiceProvider extends AddonServiceProvider
{
    protected $fieldsetNamespace = 'reps';

    // listing cells with HTML, copy buttons (plain JS, see the file)
    protected $scripts = [__DIR__.'/../resources/js/cp.js'];

    protected $stylesheets = [__DIR__.'/../resources/css/cp.css'];

    protected $commands = [
        Commands\Install::class,
        Commands\Import::class,
        Commands\CopyAssetsToBunny::class,
        Commands\WarmGlideCache::class,
        Commands\Warm::class,
        Commands\RefreshUris::class,
        Commands\Resync::class,
        Commands\FixEntryLinks::class,
    ];

    protected $tags = [
        Tags\Reps::class,
    ];

    protected $routes = [
        'web' => __DIR__.'/../routes/web.php',
        'cp' => __DIR__.'/../routes/cp.php',
    ];

    /**
     * The CP script and stylesheet are published with a hash of their content in the file name
     * (`cp.<hash>.js`) instead of Statamic's `cp.js?v=<version>`: a CDN in front of the site that
     * ignores query strings (the Bunny pull zones) served the old file under the new version, and
     * browsers then kept it for its max-age, so a release's CP changes didn't show up.
     */
    public function registerScript(string $path)
    {
        $this->registerVersionedAsset($path, 'js', fn ($name, $file) => Statamic::script($name, $file));
    }

    public function registerStylesheet(string $path)
    {
        $this->registerVersionedAsset($path, 'css', fn ($name, $file) => Statamic::style($name, $file));
    }

    protected function registerVersionedAsset(string $path, string $type, callable $register): void
    {
        $name = $this->getAddon()->packageName();
        $hash = substr(md5_file($path), 0, 12);
        $file = pathinfo($path, PATHINFO_FILENAME).".{$hash}.{$type}";

        $this->publishes([$path => public_path("vendor/{$name}/{$type}/{$file}")], $this->getAddon()->slug());

        // `?v=` keeps Statamic from appending a random version of its own
        $register($name, "{$file}?v={$hash}");
    }

    public function register(): void
    {
        parent::register();

        $defaults = require __DIR__.'/../config/kraenk-statamic-reps.php';
        $site = $this->app['config']->get('kraenk-statamic-reps', []);
        $this->app['config']->set('kraenk-statamic-reps', Reps::mergeConfig($defaults, $site));

        // structure changes write the entries' order without a queued full save per entry
        $this->app->extend(EntryRepositoryContract::class, fn ($repository, $app) => get_class($repository) === EloquentDriverEntryRepository::class
            ? $app->make(EloquentEntryRepository::class)
            : $repository);
    }

    public function bootAddon(): void
    {
        $this->publishes([
            __DIR__.'/../stubs/kraenk-statamic-reps.php' => config_path('kraenk-statamic-reps.php'),
        ], 'kraenk-statamic-reps-config');

        // German CP labels for the addon's blueprints (the CP translates field labels with __());
        // a site's own lang/de.json overrides them
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

        $this->registerDisks();
        $this->registerLegacyConnection();
        $this->registerBlueprints();

        $this->registerComputedValues();
        $this->registerLiveRelations();

        // warm jobs whose unique lock expires (see StaticCaching\WarmJob)
        if (! config('statamic.static_caching.warm_job')) {
            config(['statamic.static_caching.warm_job' => StaticCaching\WarmJob::class]);
        }

        // the Bunny pull zone in front of the site follows the static cache (see StaticCaching\BunnyPurge)
        Event::listen(UrlInvalidated::class, fn (UrlInvalidated $event) => StaticCaching\BunnyPurge::url($event->url));
        Event::listen(StaticCacheCleared::class, fn () => StaticCaching\BunnyPurge::all());

        $this->hideNestedCollectionsInNav();

        // the classes in src/Listeners register themselves (Statamic discovers them by their handle()
        // type); listening to them here as well ran every one of them twice
        Event::listen(EntrySaving::class, [Translations\Listener::class, 'entrySaving']);
        Event::listen(GlobalVariablesSaving::class, [Translations\Listener::class, 'globalsSaving']);
        Event::listen(GlobalVariablesSaved::class, [Translations\Listener::class, 'globalsSaved']);
        // global blueprints have no parent; translatable fields need the variables to find the other sites
        Event::listen(GlobalVariablesBlueprintFound::class, fn ($event) => $event->globals && $event->blueprint->setParent($event->globals));
        $this->app['router']->pushMiddlewareToGroup('statamic.cp.authenticated', Http\Middleware\EditInDefaultSite::class);
        Statamic::provideToScript([
            'repsTranslatableFields' => Translations\Translations::enabled(),
        ]);

        $this->app['router']->pushMiddlewareToGroup('statamic.web', Http\Middleware\RedirectOtherSiteSlugs::class);
    }

    /**
     * Special projects (and the `cp.nested_collections`, e.g. slideshows) are edited inside their
     * parent (a special category's projects, an artist's slideshows), so the collection has no
     * entry of its own under Collections in the CP nav. Matched by URL: the collection's title
     * differs between sites.
     */
    protected function hideNestedCollectionsInNav(): void
    {
        Nav::extend(function ($nav) {
            $urls = collect(['special_projects', ...(array) Reps::config('cp.nested_collections', [])])
                ->map(fn ($handle) => Collection::findByHandle($handle)?->showUrl())->filter()->all();
            $parent = $urls ? $nav->find('Content', 'Collections') : null;

            if (! $parent || ! $children = $parent->resolveChildren()->children()) {
                return;
            }

            $parent->children($children->reject(fn ($item) => in_array($item->url(), $urls, true)));
        });
    }

    // disks of the config (Bunny, the local mirror, the old media bucket) unless the site defines them
    protected function registerDisks(): void
    {
        // `'driver' => 'bunny'` (S3 with retried reads) comes from statamic-bunny-assets
        foreach (Reps::config('disks', []) as $name => $disk) {
            if (! $disk || config("filesystems.disks.$name")) {
                continue;
            }

            if (($disk['driver'] ?? null) === 'local' && ! str_starts_with($disk['root'], '/')) {
                $disk['root'] = base_path($disk['root']);
            }

            config(["filesystems.disks.$name" => $disk]);
        }
    }

    protected function registerLegacyConnection(): void
    {
        if (! config('database.connections.legacy')) {
            config(['database.connections.legacy' => Reps::config('legacy.connection')]);
        }
    }

    // slugs of the parent entry, for routes like /slideshows/{artist_slug}/{slug}
    protected function registerComputedValues(): void
    {
        // the reference is read from the origin (localizations inherit it), the slug is the parent's
        // slug in the entry's own site
        $parentSlug = fn (string $field) => function ($entry) use ($field) {
            $id = collect((array) $entry->root()->get($field))->first();
            $site = $entry->locale();

            return $id ? Blink::once("reps-slug-$id-$site", function () use ($id, $site) {
                $parent = Entry::find($id);

                return ($parent?->in($site) ?? $parent)?->slug();
            }) : null;
        };

        Collection::computed('slideshows', 'artist_slug', $parentSlug('artist'));
        Collection::computed('special_projects', 'special_category_slug', $parentSlug('special_category'));
        Collection::computed('artists', 'discipline_slug', $parentSlug('disciplines'));
        Cp\ArtistListing::register();
        Cp\ColorColumn::register();

        // the generated news title (title_format '{reps_title}', see Support\NewsTitle)
        if (Reps::feature('news_headline')) {
            Collection::computed('news', 'reps_title', fn ($news) => Support\NewsTitle::of($news));
        }
        Cp\PositionColumn::register();

        Collection::computed('categories', 'route_segment', fn ($entry) => Reps::config('category_route_segments.'.$entry->root()->slug())
            ?? Reps::config('category_route_segment', 'category'));
    }

    /**
     * Live (collections.live): both sides of an artist's live location stay in sync
     * (stillat/relationships), whichever side an editor sets. Formats are rows of the artist's grid
     * (with an image each); the formats' artist lists follow them (Live\LiveFormats).
     */
    protected function registerLiveRelations(): void
    {
        if (! Reps::config('collections.live')) {
            return;
        }

        Event::listen(EntrySaved::class, [Live\LiveFormats::class, 'handleSaved']);
        Event::listen(EntryDeleted::class, [Live\LiveFormats::class, 'handleDeleted']);
        Relate::oneToMany('artists.live_location', 'live_locations.artists');
    }

    protected function registerBlueprints(): void
    {
        $directory = __DIR__.'/../resources/collection-blueprints';

        foreach (Reps::collections() as $handle) {
            // Blueprint::in() looks the namespace up with a dot, makeBlueprintFromFile() with a slash
            Blueprint::addNamespace("collections.$handle", "$directory/$handle");
            Blueprint::addNamespace("collections/$handle", "$directory/$handle");
        }

        foreach (GlobalBlueprints::HANDLES as $handle) {
            Blueprint::setFallback("globals.$handle", fn () => GlobalBlueprints::make($handle));
        }
    }
}
