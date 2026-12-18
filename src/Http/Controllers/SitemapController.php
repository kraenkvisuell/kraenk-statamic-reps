<?php

namespace Kraenkvisuell\StatamicReps\Http\Controllers;

use Bastihilger\SimpleStatamicTranslations\Translations as Languages;
use Kraenkvisuell\StatamicReps\Reps;
use Kraenkvisuell\StatamicReps\Translations\SimpleTranslations;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * /sitemap.xml: the home pages, the listing pages of seo.index_pages and every indexable entry, in
 * every site – or, with simple translations, in every language (one site, the language in the URL).
 */
class SitemapController
{
    public function __invoke()
    {
        $urls = [];
        $simple = SimpleTranslations::enabled();

        // home URL and key of seo.index_pages paths per site or language
        $homes = $simple
            ? collect(Languages::codes())->mapWithKeys(fn ($code) => [$code => url($code)])
            : Site::all()->mapWithKeys(fn ($site) => [$site->handle() => $site->absoluteUrl()]);

        foreach ($homes as $key => $home) {
            $urls[] = ['loc' => $home, 'lastmod' => null];

            foreach (Reps::config('seo.index_pages', []) as $page) {
                if ($path = $this->indexPath($page, $key, $simple)) {
                    $urls[] = ['loc' => rtrim($home, '/').'/'.ltrim($path, '/'), 'lastmod' => null];
                }
            }
        }

        $collections = array_filter(
            Reps::config('seo.sitemap_collections', []),
            fn ($handle) => Reps::hasCollection($handle) && Collection::findByHandle($handle)?->route(Site::default()->handle()),
        );

        Entry::query()
            ->whereIn('collection', $collections)
            ->where('published', true)
            ->get()
            ->reject(fn ($entry) => in_array('noindex', (array) $entry->get('robots', []), true)
                || $entry->get('is_external')
                || ! $entry->url())
            ->each(function ($entry) use (&$urls, $simple) {
                $lastmod = $entry->lastModified()?->toW3cString();

                // with simple translations an entry has a URL per language (when its route has one)
                $locs = $simple && Languages::routeHasLanguage($entry->route())
                    ? array_map(fn ($code) => Languages::in($code, fn () => $entry->absoluteUrl()), Languages::codes())
                    : [$entry->absoluteUrl()];

                foreach ($locs as $loc) {
                    $urls[] = ['loc' => $loc, 'lastmod' => $lastmod];
                }
            });

        return response()
            ->view('kraenk-statamic-reps::sitemap', ['urls' => collect($urls)->unique('loc')->values()])
            ->header('Content-Type', 'text/xml');
    }

    /** A listing page's path for a site handle, or a language (whose default is keyed `default`). */
    protected function indexPath(mixed $page, string $key, bool $simple): ?string
    {
        $path = is_array($page) ? ($page[1] ?? null) : null;

        if (! is_array($path)) {
            return $path;
        }

        if ($simple && $key === Languages::default()) {
            return $path[$key] ?? $path['default'] ?? null;
        }

        return $path[$key] ?? null;
    }
}
