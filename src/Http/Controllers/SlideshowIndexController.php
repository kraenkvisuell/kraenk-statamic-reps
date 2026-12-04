<?php

namespace Kraenkvisuell\StatamicReps\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Data;
use Statamic\Http\Controllers\FrontendController;

/**
 * /…/<slideshow>/<n>: renders the slideshow (templates read the slide number from
 * {{ last_segment }}); every other path goes on to Statamic.
 *
 * The slideshow is looked up the way Statamic looks up any request URL (Data::findByRequestUrl),
 * so URLs other addons resolve there work too, e.g. simple-statamic-translations' URIs in the
 * other languages (`/en/slides/…`), which Entry::findByUri doesn't know.
 */
class SlideshowIndexController
{
    public function __invoke(Request $request, string $path, string $index)
    {
        $entry = Data::findByRequestUrl(Str::beforeLast($request->url(), '/'));

        if ($entry instanceof Entry && $entry->collectionHandle() === 'slideshows' && $entry->published()) {
            return $entry->toResponse($request);
        }

        return app(FrontendController::class)->index($request);
    }
}
