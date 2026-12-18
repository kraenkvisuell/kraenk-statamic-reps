<?php

namespace Kraenkvisuell\StatamicReps\Live;

use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Entry;

/**
 * An artist's live formats are rows of a grid (`live_formats`: `format` + `image`, the artist's
 * overview image for that format). Each format's `artists` list (read-only in the CP) follows the
 * artists' grids: new artists are appended, the order otherwise stays.
 */
class LiveFormats
{
    /** @return list<string> the artist's format ids, in the grid's order */
    public static function ids(EntryContract $artist): array
    {
        return collect((array) $artist->root()->get('live_formats'))
            ->map(fn ($row) => is_array($row) ? (is_array($row['format'] ?? null) ? ($row['format'][0] ?? null) : ($row['format'] ?? null)) : null)
            ->filter()->unique()->values()->all();
    }

    /** The artist's overview image (asset path) for a format, if set in its row. */
    public static function image(EntryContract $artist, string $format): ?string
    {
        foreach ((array) $artist->root()->get('live_formats') as $row) {
            $id = is_array($row['format'] ?? null) ? ($row['format'][0] ?? null) : ($row['format'] ?? null);
            $image = is_array($row['image'] ?? null) ? ($row['image'][0] ?? null) : ($row['image'] ?? null);

            if ($id === $format && filled($image)) {
                return $image;
            }
        }

        return null;
    }

    public function handleSaved(EntrySaved $event): void
    {
        $entry = $event->entry;

        if ($entry->collectionHandle() === 'artists' && $entry->isRoot()) {
            $this->sync($entry->id(), static::ids($entry));
        }
    }

    public function handleDeleted(EntryDeleted $event): void
    {
        if ($event->entry->collectionHandle() === 'artists') {
            $this->sync($event->entry->id(), []);
        }
    }

    protected function sync(string $artist, array $formats): void
    {
        Entry::query()->where('collection', 'live_formats')->get()
            ->filter(fn ($format) => $format->isRoot())
            ->each(function ($format) use ($artist, $formats) {
                $artists = array_values((array) $format->get('artists'));
                $listed = in_array($artist, $artists, true);
                $linked = in_array($format->id(), $formats, true);

                if ($listed === $linked) {
                    return;
                }

                $format->set('artists', $linked
                    ? [...$artists, $artist]
                    : array_values(array_diff($artists, [$artist])))->saveQuietly();
            });
    }
}
