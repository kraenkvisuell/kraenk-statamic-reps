<?php

namespace Kraenkvisuell\StatamicReps\Listeners;

use Bastihilger\SimpleStatamicTranslations\Listeners\AdjustBlueprint;
use Illuminate\Support\Str;
use Kraenkvisuell\StatamicReps\Cp\PositionColumn;
use Kraenkvisuell\StatamicReps\Reps;
use Kraenkvisuell\StatamicReps\Translations\SimpleTranslations;
use Kraenkvisuell\StatamicReps\Translations\Translations;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Facades\Fieldset;
use Statamic\Statamic;

/**
 * Fits the addon's blueprints to the site's config: inlines the addon fieldsets, removes fields
 * of switched-off features (`reps_feature: <key>`) and blocks the site doesn't use, applies the
 * labels and appends the site's own fields from a `<blueprint>_extra` fieldset.
 */
class AdjustBlueprints
{
    public function handle(EntryBlueprintFound $event): void
    {
        $blueprint = $event->blueprint;
        $collection = preg_replace('~^collections[./]~', '', (string) $blueprint->namespace());

        if (! Reps::hasCollection($collection)) {
            return;
        }

        if ($blueprint->contents()['reps_adjusted'] ?? false) {
            static::perEntry($blueprint, $collection, $event->entry);

            return;
        }

        $contents = static::adjust($blueprint->contents(), $blueprint->handle());

        // a generated news title (news_headline) isn't edited: hidden, like Statamic's own with a title_format
        if ($collection === 'news' && Reps::feature('news_headline')) {
            $contents = static::generatedTitle($contents);
        }

        // the position select is the listing's first column (Cp\PositionColumn)
        if (in_array($collection, PositionColumn::collections(), true) && $tab = array_key_first($contents['tabs'] ?? [])) {
            array_unshift($contents['tabs'][$tab]['sections'][0]['fields'], PositionColumn::field());
        }

        $blueprint->setContents($contents);
        static::perEntry($blueprint, $collection, $event->entry);

        // the translated fields exist only now; simple-statamic-translations' own listener may
        // have run before this one (language switch, title/slug in the current language)
        if (SimpleTranslations::enabled()) {
            app(AdjustBlueprint::class)->handle($event);
        }
    }

    /** What depends on the entry: set on every lookup, the adjusted blueprint is reused. */
    protected static function perEntry($blueprint, string $collection, $entry): void
    {
        static::artistSelect($blueprint, $collection, $entry);

        // "Create news item" (Fieldtypes\CreateNews) only in a saved slideshow
        if ($blueprint->hasField('create_news')) {
            $blueprint->ensureFieldHasConfig('create_news', ['visibility' => $entry?->id() ? 'visible' : 'hidden']);
        }
    }

    /**
     * A slideshow's artist is hidden in the stack an artist opens it in ("Add slideshow" fills it
     * in, see Fieldtypes\Slideshows) and a select everywhere else in the CP (the collection's own
     * listing), so a slideshow created there still gets its artist. The stack loads the form as
     * JSON, a CP page through Inertia. Set on every lookup: the adjusted blueprint is reused.
     */
    protected static function artistSelect($blueprint, string $collection, $entry): void
    {
        $relation = SyncRelations::RELATIONS['artists'];

        if ($collection !== $relation['children'] || ! $blueprint->hasField($relation['parent']) || ! Statamic::isCpRoute()) {
            return;
        }

        $request = request();
        $inArtist = $request->wantsJson() && $request->isMethod('GET')
            && ($request->input('values.'.$relation['parent']) || $entry?->get($relation['parent']));

        $blueprint->ensureFieldHasConfig($relation['parent'], ['visibility' => $inArtist ? 'hidden' : 'visible']);
    }

    protected static function generatedTitle(array $contents): array
    {
        foreach ($contents['tabs'] ?? [] as $tabHandle => $tab) {
            foreach ($tab['sections'] ?? [] as $i => $section) {
                foreach ($section['fields'] ?? [] as $j => $field) {
                    if (($field['handle'] ?? null) === 'title') {
                        $contents['tabs'][$tabHandle]['sections'][$i]['fields'][$j]['field'] = ['type' => 'hidden', 'required' => false, 'localizable' => true];
                    }

                    // empty: follows the title on save (Listeners\NewsSlug)
                    if (($field['handle'] ?? null) === 'slug') {
                        $contents['tabs'][$tabHandle]['sections'][$i]['fields'][$j]['field']['required'] = false;
                        $contents['tabs'][$tabHandle]['sections'][$i]['fields'][$j]['field']['instructions'] = 'Empty: from the title.';
                    }
                }
            }
        }

        return $contents;
    }

    public static function adjust(array $contents, string $handle): array
    {
        // the artists' slideshows tab is named like the slideshows ("Projects" on some sites)
        if (isset($contents['tabs']['slideshows'])) {
            $contents['tabs']['slideshows']['display'] = Reps::label('slideshows');
        }

        foreach ($contents['tabs'] ?? [] as $tabHandle => $tab) {
            foreach ($tab['sections'] ?? [] as $i => $section) {
                $contents['tabs'][$tabHandle]['sections'][$i]['fields'] = static::fields($section['fields'] ?? []);
            }

            $contents['tabs'][$tabHandle]['sections'] = array_values(array_filter(
                $contents['tabs'][$tabHandle]['sections'],
                fn ($section) => ! empty($section['fields']),
            ));

            if (empty($contents['tabs'][$tabHandle]['sections'])) {
                unset($contents['tabs'][$tabHandle]);
            }
        }

        if ($extra = Fieldset::find("{$handle}_extra")) {
            $contents['tabs']['site'] = [
                'display' => $extra->title(),
                // inlined when translating, so its localizable fields become translatable too
                'sections' => [['fields' => Translations::enabled() || SimpleTranslations::enabled() ? $extra->contents()['fields'] ?? [] : [['import' => "{$handle}_extra"]]]],
            ];
        }

        if (Translations::enabled()) {
            $contents = static::translate($contents);
        } elseif (SimpleTranslations::enabled()) {
            foreach ($contents['tabs'] ?? [] as $tabHandle => $tab) {
                foreach ($tab['sections'] ?? [] as $i => $section) {
                    $contents['tabs'][$tabHandle]['sections'][$i]['fields'] = SimpleTranslations::fields($section['fields'] ?? []);
                }
            }
        }

        $contents['reps_adjusted'] = true;

        return $contents;
    }

    /**
     * Multi-site: every language in the default site's form (see Translations\Translations). The
     * language switcher goes into the sidebar, or (global sets have none) on top of every tab with
     * translatable fields; all switchers share the selected language.
     */
    protected static function translate(array $contents): array
    {
        $translatedTabs = [];

        foreach ($contents['tabs'] ?? [] as $tabHandle => $tab) {
            foreach ($tab['sections'] ?? [] as $i => $section) {
                $fields = Translations::fields($section['fields'] ?? []);

                if (collect($fields)->contains(fn ($item) => in_array($item['field']['type'] ?? null, ['reps_translatable', 'reps_site_value'], true))) {
                    $translatedTabs[$tabHandle] = true;
                }

                $contents['tabs'][$tabHandle]['sections'][$i]['fields'] = $fields;
            }
        }

        $tabs = isset($contents['tabs']['sidebar']) && $translatedTabs ? ['sidebar'] : array_keys($translatedTabs);

        foreach ($tabs as $tab) {
            array_unshift($contents['tabs'][$tab]['sections'][0]['fields'], Translations::switcher($tab));
        }

        return $contents;
    }

    /** @param  list<array>  $fields */
    public static function fields(array $fields): array
    {
        $result = [];

        foreach ($fields as $item) {
            if (! static::enabled($item['field'] ?? $item)) {
                continue;
            }

            if (isset($item['import']) && str_starts_with($item['import'], 'reps::')) {
                $fieldset = Fieldset::find($item['import']);
                $imported = static::fields($fieldset ? $fieldset->contents()['fields'] ?? [] : []);
                $prefix = $item['prefix'] ?? '';

                // `reps_except: [handle]`: those fields left out wherever they are in the fieldset (sets, grids)
                if ($except = $item['reps_except'] ?? []) {
                    $imported = static::without($imported, $except);
                }

                foreach ($imported as $field) {
                    if ($prefix && isset($field['handle'])) {
                        $field['handle'] = $prefix.$field['handle'];
                    }
                    $result[] = $field;
                }

                continue;
            }

            if (isset($item['field'])) {
                $item['field'] = static::field($item['handle'] ?? '', $item['field']);
            }

            $result[] = $item;
        }

        return $result;
    }

    /** On/off flags of a work: switches on top of the expanded row, badges in the collapsed one. */
    public const WORK_FLAGS = ['show_in_overview', 'is_portfolio_image', 'is_startpage_image', 'is_discipline_image'];

    /**
     * The collapsed work rows show what the old Nova list showed: the file (large preview), the
     * title and the flags and categories that are set (`reps_flag`); the other fields stay out of
     * the row header.
     */
    protected static function workRows(array $field): array
    {
        foreach ($field['sets'] ?? [] as $groupHandle => $group) {
            foreach ($group['sets'] ?? [] as $setHandle => $set) {
                foreach ($set['fields'] ?? [] as $i => $item) {
                    $config = &$field['sets'][$groupHandle]['sets'][$setHandle]['fields'][$i]['field'];

                    match (true) {
                        ! isset($item['handle'], $item['field']) => null,
                        $item['handle'] === 'file' => $config['reps_large_preview'] = true,
                        $item['handle'] === 'show_in_overview' => $config['reps_flag'] = 'In overview',
                        $item['handle'] === 'overview_categories' => $config['reps_flag'] = 'In overview',
                        $item['handle'] === 'represents_in' => $config['reps_flag'] = 'Category page',
                        in_array($item['handle'], [...static::WORK_FLAGS, 'overview_categories', 'represents_in'], true) => $config['reps_flag'] = true,
                        $item['handle'] !== 'title' => $config['replicator_preview'] = false,
                        default => null,
                    };

                    unset($config);
                }

                // the on/off flags as switches on top of the expanded row, one per line, label to the
                // right, followed by the category selects (overview categories, represents in)
                $fields = $field['sets'][$groupHandle]['sets'][$setHandle]['fields'] ?? [];
                $isFlag = fn ($item) => in_array($item['handle'] ?? null, static::WORK_FLAGS, true);
                $isCategories = fn ($item) => in_array($item['handle'] ?? null, ['overview_categories', 'represents_in'], true);
                foreach ($fields as $i => $item) {
                    if ($isFlag($item)) {
                        $fields[$i]['field'] = ['width' => 100, 'hide_display' => true, 'inline_label' => $item['field']['display'] ?? null] + $fields[$i]['field'];
                        $fields[$i]['field']['width'] = 100;
                    }
                }
                $field['sets'][$groupHandle]['sets'][$setHandle]['fields'] = [
                    ...array_values(array_filter($fields, $isFlag)),
                    ...array_values(array_filter($fields, $isCategories)),
                    ...array_values(array_filter($fields, fn ($item) => ! $isFlag($item) && ! $isCategories($item))),
                ];
            }
        }

        return $field;
    }

    /** `reps_feature: <feature>` / `reps_collection: <optional collection>` must be on (Reps::OPTIONAL_COLLECTIONS keys). */
    protected static function enabled(array $field): bool
    {
        return (! isset($field['reps_feature']) || Reps::feature($field['reps_feature']))
            && (! isset($field['reps_collection']) || Reps::config('collections.'.$field['reps_collection']));
    }

    /**
     * @param  list<array>  $fields
     * @param  list<string>  $handles
     */
    protected static function without(array $fields, array $handles): array
    {
        $fields = array_values(array_filter($fields, fn ($item) => ! in_array($item['handle'] ?? null, $handles, true)));

        foreach ($fields as $i => $item) {
            if (isset($item['field']['fields'])) {
                $fields[$i]['field']['fields'] = static::without($item['field']['fields'], $handles);
            }

            foreach ($item['field']['sets'] ?? [] as $groupHandle => $group) {
                foreach ($group['sets'] ?? [] as $setHandle => $set) {
                    $fields[$i]['field']['sets'][$groupHandle]['sets'][$setHandle]['fields'] = static::without($set['fields'] ?? [], $handles);
                }
            }
        }

        return $fields;
    }

    protected static function field(string $handle, array $field): array
    {
        unset($field['reps_feature'], $field['reps_collection']);

        if (isset($field['fields'])) {
            $field['fields'] = static::fields($field['fields']);
        }

        foreach ($field['sets'] ?? [] as $groupHandle => $group) {
            foreach ($group['sets'] ?? [] as $setHandle => $set) {
                if ($handle === 'main_content' && ! in_array($setHandle, Reps::config('page_blocks', []), true)) {
                    unset($field['sets'][$groupHandle]['sets'][$setHandle]);

                    continue;
                }

                if ($handle === 'works' && $setHandle === 'textbox' && ! Reps::feature('textboxes')) {
                    unset($field['sets'][$groupHandle]['sets'][$setHandle]);

                    continue;
                }

                $field['sets'][$groupHandle]['sets'][$setHandle]['fields'] = static::fields($set['fields'] ?? []);
            }
        }

        if ($handle === 'works') {
            $field = static::workRows($field);
        }

        if (in_array($handle, ['slideshow', 'slideshows', 'works', 'categories', 'disciplines'], true) && isset($field['display'])) {
            $field['display'] = Reps::label($handle);
        }

        $labels = [
            'is_portfolio_image' => 'portfolio_image', 'reps_portfolio_images' => 'portfolio_images',
            'is_startpage_image' => 'startpage_image', 'reps_startpage_images' => 'startpage_images',
        ];

        if (isset($labels[$handle])) {
            $field['display'] = Reps::label($labels[$handle]);
        }

        // the news type (feature news_post_types) names slideshows like the site does ("Link to project")
        if ($handle === 'type' && isset($field['options']['slideshow_link'])) {
            $field['options']['slideshow_link'] = 'Link to '.Str::lower(Reps::label('slideshow'));
        }

        if (in_array($handle, ['reps_portfolio_images', 'reps_startpage_images'], true) && Reps::config('cp.listing_videos', false)) {
            $field['type'] = 'reps_listing_assets';
        }

        return $field;
    }
}
