<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Models\ServiceAddon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Helpers for staff-written pages (knowledge base, announcements): the languages they can be
 * translated into, and web addresses made from titles.
 */
class ContentLanguages
{
    /**
     * The site's other switched-on languages, code => name in that language. Staff write the main
     * text in the default language.
     *
     * @return array<string, string>
     */
    public static function others(): array
    {
        $default = Locales::default();

        return array_filter(Locales::enabled(), fn (string $code): bool => $code !== $default, ARRAY_FILTER_USE_KEY);
    }

    /**
     * The language chosen with ?lang=, or null for the main text.
     */
    public static function chosen(?string $locale): ?string
    {
        return $locale !== null && isset(self::others()[$locale]) ? $locale : null;
    }

    /**
     * Reads the texts of the page's language for many models at once. The main language needs none.
     *
     * @param  iterable<Model|null>  $models  Models that use App\Models\Concerns\Translatable.
     */
    public static function load(iterable $models): void
    {
        $locale = app()->getLocale();

        if ($locale === Locales::default()) {
            return;
        }

        foreach (collect($models)->filter()->groupBy(fn (Model $model): string => $model::class) as $sameKind) {
            Collection::make($sameKind->all())->load(['translations' => fn ($translations) => $translations->where('locale', $locale)]);
        }
    }

    /**
     * Shows products, store groups and add-ons in the page's language; see
     * Translatable::showInPageLanguage(). Not for models whose names are saved elsewhere, such as
     * on an invoice.
     *
     * @param  iterable<Model|null>  $models
     */
    public static function show(iterable $models): void
    {
        if (app()->getLocale() === Locales::default()) {
            return;
        }

        $models = collect($models)->filter();
        self::load($models);
        $models->each(fn (Model $model) => $model->showInPageLanguage());
    }

    /**
     * Shows the add-ons of a service in the page's language. Their name is a copy from the day of
     * the order, so the translation comes from the add-on in the store, and the copy stays as it is.
     *
     * @param  iterable<ServiceAddon>  $addons
     */
    public static function showServiceAddons(iterable $addons): void
    {
        $locale = app()->getLocale();

        if ($locale === Locales::default()) {
            return;
        }

        $addons = Collection::make($addons)->loadMissing('addon');
        self::load($addons->pluck('addon'));

        foreach ($addons as $addon) {
            if (filled($title = $addon->addon?->translationFor($locale)?->title)) {
                $addon->setAttribute('name', $title);
                $addon->syncOriginalAttribute('name');
            }
        }
    }

    /**
     * Form rules for <x-content-languages> (content_translations[ckb][title] and [body]). Only the
     * site's other switched-on languages are allowed.
     *
     * @return array<string, list<string>>
     */
    public static function rules(int $bodyLimit): array
    {
        $codes = array_keys(self::others());

        if ($codes === []) {
            return ['content_translations' => ['prohibited']];
        }

        return [
            'content_translations' => ['nullable', 'array:'.implode(',', $codes)],
            'content_translations.*' => ['array:title,body'],
            'content_translations.*.title' => ['nullable', 'string', 'max:120'],
            'content_translations.*.body' => ['nullable', 'string', 'max:'.$bodyLimit],
        ];
    }

    /**
     * Field names for the error messages of rules().
     *
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'content_translations' => __('Other languages'),
            'content_translations.*.title' => __('Name'),
            'content_translations.*.body' => __('Description'),
        ];
    }

    /**
     * Saves the fields of <x-content-languages>. A language that was not posted keeps its texts.
     *
     * @param  Product|ProductGroup|ProductAddon  $model
     * @param  array<string, array{title?: ?string, body?: ?string}>  $byLocale
     */
    public static function save(Model $model, array $byLocale): void
    {
        foreach (array_intersect_key($byLocale, self::others()) as $locale => $texts) {
            $model->saveTranslation($locale, $texts['title'] ?? null, $texts['body'] ?? null);
        }
    }

    /**
     * A free web address made from the title: "reset-your-password", or "...-2" when taken.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $reserved
     */
    public static function slug(string $model, string $title, ?int $ignore = null, array $reserved = []): string
    {
        $base = Str::limit(Str::slug($title), 180, '') ?: 'page';
        $base = trim($base, '-') ?: 'page';
        $slug = $base;
        $number = 2;

        while (in_array($slug, $reserved, true) || $model::query()->where('slug', $slug)->when($ignore, fn ($query) => $query->whereKeyNot($ignore))->exists()) {
            $slug = $base.'-'.$number++;
        }

        return $slug;
    }
}
