<?php

namespace Kraenkvisuell\StatamicReps\Support;

use Bastihilger\SimpleStatamicTranslations\Routing\TranslatedUris;
use Kraenkvisuell\StatamicReps\Reps;
use Normalizer;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * Internal URLs → entries. The old texts link to pages by URL, often with the old mixed-case or
 * accented slugs ("/de/news/Infografik-Redakteur-Die-Zeit", "…-Hermès-für-…"), while every imported
 * slug is lower case without accents ("…-hermes-fur-…"). A URL on this site or the old one whose
 * plain path is an entry's URI (in any language with simple translations) resolves to that entry.
 */
class EntryLinks
{
    /** @var array<string, string|null> */
    protected array $found = [];

    /** Lower case, accents and umlauts reduced to their base letter: the form slugs were imported in. */
    public static function plain(string $path): string
    {
        $lower = mb_strtolower($path);
        $decomposed = Normalizer::normalize($lower, Normalizer::FORM_D);

        return preg_replace('/\p{Mn}+/u', '', $decomposed !== false ? $decomposed : $lower) ?? $lower;
    }

    /** statamic://entry::<id> (with the URL's ?query and #fragment), or null for any other URL. */
    public function link(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! ($id = $this->entryId($url))) {
            return null;
        }

        return "statamic://entry::{$id}"
            .(isset($parts['query']) ? "?{$parts['query']}" : '')
            .(isset($parts['fragment']) ? "#{$parts['fragment']}" : '');
    }

    /** The id of the entry the URL points to, ignoring case, accents and a trailing slash. */
    public function entryId(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['path']) || ! str_starts_with($parts['path'], '/')) {
            return null;
        }

        if (isset($parts['host']) && ! in_array($this->host($parts['host']), $this->hosts(), true)) {
            return null;
        }

        $path = static::plain(rawurldecode($parts['path']));
        $path = $path === '/' ? $path : rtrim($path, '/');

        return array_key_exists($path, $this->found)
            ? $this->found[$path]
            : $this->found[$path] = $this->find($path);
    }

    protected function find(string $path): ?string
    {
        foreach (Site::all() as $site) {
            $prefix = rtrim((string) parse_url($site->url(), PHP_URL_PATH), '/');

            if ($prefix !== '' && $path !== $prefix && ! str_starts_with($path, "$prefix/")) {
                continue;
            }

            $uri = substr($path, strlen($prefix)) ?: '/';

            if ($entry = Entry::query()->where('site', $site->handle())->where('uri', $uri)->first()) {
                return $entry->id();
            }

            if (class_exists(TranslatedUris::class) && ($row = TranslatedUris::find($uri, $site->handle()))) {
                return $row->entry_id;
            }
        }

        return null;
    }

    /** @return list<string> this site's host and the old site's, without www. */
    protected function hosts(): array
    {
        return collect([config('app.url'), Reps::config('legacy.url')])
            ->map(fn ($url) => $url ? parse_url($url, PHP_URL_HOST) : null)
            ->filter()
            ->map(fn ($host) => $this->host($host))
            ->unique()
            ->values()
            ->all();
    }

    protected function host(string $host): string
    {
        $host = strtolower($host);

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
