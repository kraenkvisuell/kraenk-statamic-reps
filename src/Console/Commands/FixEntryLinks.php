<?php

namespace Kraenkvisuell\StatamicReps\Console\Commands;

use Illuminate\Console\Command;
use Kraenkvisuell\StatamicReps\Reps;
use Kraenkvisuell\StatamicReps\Support\EntryLinks;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;

/**
 * Links in rich text (Bard) that are plain URLs of an entry – this site's or the old one's, often
 * with the old mixed-case or accented slugs that no longer resolve – become entry links
 * (statamic://entry::<id>, keeping ?query and #fragment): they follow the entry's slug and render
 * in the page's language. The import does the same for entries that exist when it runs; this
 * repairs what was imported before, or before the linked entry existed. Repeatable.
 */
class FixEntryLinks extends Command
{
    protected $signature = 'reps:fix-entry-links
        {--collection=* : Only these collections (default: all of the addon\'s)}
        {--dry-run : Only report what would change}';

    protected $description = 'Turn URLs of entries in rich text into entry links';

    protected EntryLinks $links;

    /** @var array<string, list<string>> unresolved internal URLs with upper case or accents => entries */
    protected array $unresolved = [];

    public function handle(EntryLinks $links): int
    {
        $this->links = $links;
        $dry = (bool) $this->option('dry-run');
        $collections = $this->option('collection') ?: Reps::collections();
        $entries = 0;
        $count = 0;

        foreach (Entry::query()->whereIn('collection', $collections)->get() as $entry) {
            $replaced = [];
            $changed = [];

            foreach ($entry->data()->all() as $key => $value) {
                if (is_array($value) && ($fixed = $this->walk($value, $replaced, $entry)) !== $value) {
                    $changed[$key] = $fixed;
                }
            }

            if (! $changed) {
                continue;
            }

            $entries++;
            $count += count($replaced);

            foreach ($replaced as [$from, $to]) {
                $this->line("  {$this->name($entry)}: {$from} → {$to}");
            }

            if (! $dry) {
                foreach ($changed as $key => $value) {
                    $entry->set($key, $value);
                }

                $entry->save();
            }
        }

        foreach ($this->unresolved as $url => $names) {
            $this->warn("  Not an entry URL, left as is: {$url} (".implode(', ', array_unique($names)).')');
        }

        $this->info(($dry ? 'Would change' : 'Changed')." {$count} links in {$entries} entries.");

        return self::SUCCESS;
    }

    protected function walk(array $node, array &$replaced, EntryContract $entry): array
    {
        if (($node['type'] ?? null) === 'link' && is_string($href = $node['attrs']['href'] ?? null)) {
            if (str_starts_with($href, 'statamic://')) {
                return $node;
            }

            if ($to = $this->links->link($href)) {
                $node['attrs']['href'] = $to;
                $replaced[] = [$href, $to];
            } elseif ($this->looksBroken($href)) {
                $this->unresolved[$href][] = $this->name($entry);
            }

            return $node;
        }

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = $this->walk($value, $replaced, $entry);
            }
        }

        return $node;
    }

    // a relative URL with upper case or accents that isn't an entry: worth a look
    protected function looksBroken(string $href): bool
    {
        $path = parse_url($href, PHP_URL_PATH);

        return is_string($path) && str_starts_with($href, '/')
            && EntryLinks::plain(rawurldecode($path)) !== rawurldecode($path)
            && ! preg_match('/\.\w+$/', $path);
    }

    protected function name(EntryContract $entry): string
    {
        return $entry->collectionHandle().' '.($entry->get('title') ?? $entry->slug());
    }
}
