<?php

namespace App\Support;

use App\Models\Admin;
use App\Models\Client;
use Closure;
use Illuminate\Http\Request;
use Locale;

/**
 * The languages Nuvabill speaks: the most used languages in the world, with Kurdish (Sorani), Thai and
 * Mongolian. Arabic and Kurdish are written right to left; right-to-left languages show prices in Latin
 * digits so invoices and payments read the same everywhere. Mongolian is off on new sites until staff
 * turn it on in Settings → General.
 */
class Locales
{
    /**
     * In the order people see them: by their own name, Latin letters first.
     *
     * @var array<string, array{name: string, native: string, short: string, rtl: bool}>
     */
    public const ALL = [
        'de' => ['name' => 'German', 'native' => 'Deutsch', 'short' => 'DE', 'rtl' => false],
        'en' => ['name' => 'English', 'native' => 'English', 'short' => 'EN', 'rtl' => false],
        'es' => ['name' => 'Spanish', 'native' => 'Español', 'short' => 'ES', 'rtl' => false],
        'fr' => ['name' => 'French', 'native' => 'Français', 'short' => 'FR', 'rtl' => false],
        'mn' => ['name' => 'Mongolian', 'native' => 'Монгол', 'short' => 'MN', 'rtl' => false],
        'pt_BR' => ['name' => 'Portuguese (Brazil)', 'native' => 'Português (Brasil)', 'short' => 'PT', 'rtl' => false],
        'tr' => ['name' => 'Turkish', 'native' => 'Türkçe', 'short' => 'TR', 'rtl' => false],
        'ru' => ['name' => 'Russian', 'native' => 'Русский', 'short' => 'RU', 'rtl' => false],
        'ar' => ['name' => 'Arabic', 'native' => 'العربية', 'short' => 'AR', 'rtl' => true],
        'ckb' => ['name' => 'Kurdish (Sorani)', 'native' => 'کوردی', 'short' => 'KU', 'rtl' => true],
        'th' => ['name' => 'Thai', 'native' => 'ไทย', 'short' => 'TH', 'rtl' => false],
        'zh_CN' => ['name' => 'Chinese (Simplified)', 'native' => '简体中文', 'short' => 'ZH', 'rtl' => false],
    ];

    /**
     * Languages whose PDFs stay in English: see forPdf().
     *
     * @var list<string>
     */
    public const PDF_IN_ENGLISH = ['ar', 'ckb', 'th', 'zh_CN'];

    public const SESSION_CLIENT = 'locale';

    public const SESSION_ADMIN = 'admin_locale';

    /**
     * Languages people can pick, as code => name in that language.
     *
     * @return array<string, string>
     */
    public static function enabled(): array
    {
        $enabled = array_intersect(array_keys(self::ALL), (array) setting('locale.enabled'));
        $enabled = $enabled === [] ? ['en'] : $enabled;
        $default = self::default();

        if (! in_array($default, $enabled, true)) {
            array_unshift($enabled, $default);
        }

        return collect($enabled)->mapWithKeys(fn (string $code): array => [$code => self::ALL[$code]['native']])->all();
    }

    public static function default(): string
    {
        $default = (string) setting('locale.default');

        return isset(self::ALL[$default]) ? $default : 'en';
    }

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && isset(self::ALL[$locale]);
    }

    /**
     * The code for HTML lang attributes, such as pt-BR.
     */
    public static function htmlLang(?string $locale = null): string
    {
        return str_replace('_', '-', $locale ?? app()->getLocale());
    }

    /**
     * The name of a language in the language of the page, such as "German" or "Allemand",
     * from the server's language data, with the English name when that is missing.
     */
    public static function displayName(string $locale): string
    {
        $english = self::ALL[$locale]['name'] ?? $locale;

        if (! class_exists(Locale::class)) {
            return $english;
        }

        $name = (string) Locale::getDisplayName(self::htmlLang($locale), self::htmlLang());

        return $name === '' || strcasecmp($name, $locale) === 0 || strcasecmp($name, self::htmlLang($locale)) === 0 ? $english : $name;
    }

    /**
     * A label used inside a sentence, such as "Featured theme": lower case, except in German,
     * where nouns keep their capital letter.
     */
    public static function inSentence(string $label): string
    {
        return app()->getLocale() === 'de' ? $label : mb_strtolower($label);
    }

    public static function isRtl(?string $locale = null): bool
    {
        return self::ALL[$locale ?? app()->getLocale()]['rtl'] ?? false;
    }

    public static function direction(): string
    {
        return self::isRtl() ? 'rtl' : 'ltr';
    }

    /**
     * The locale for numbers and prices: right-to-left languages use English formats so digits
     * stay Latin (1,250.00) instead of Arabic-Indic.
     */
    public static function numberLocale(): string
    {
        return self::isRtl() ? 'en' : app()->getLocale();
    }

    /**
     * Pick the language for this request: the choice made in this browser, then the one saved
     * on the account, then the site default.
     *
     * The client area also follows a language picked with the admin language switch in this
     * browser, when no client language was picked here and clients may use that language. A
     * client choice always wins, and the admin area never follows the client area.
     */
    public static function forRequest(Request $request, bool $adminArea): string
    {
        $enabled = self::enabled();

        // A link to a language version (?lang=de, as search engines are given) wins and is remembered.
        $linked = $adminArea ? null : $request->query('lang');

        if (is_string($linked) && isset($enabled[$linked])) {
            if ($request->hasSession()) {
                $request->session()->put(self::SESSION_CLIENT, $linked);
            }

            return $linked;
        }

        $person = $adminArea ? $request->user('admin') : $request->user('web');
        $session = $request->hasSession() ? $request->session() : null;
        $choices = [
            $session?->get($adminArea ? self::SESSION_ADMIN : self::SESSION_CLIENT),
            // Only the admin language switch stores this, never the sign-in, so the client area
            // follows a language staff picked, not the one saved on the staff account.
            $adminArea ? null : $session?->get(self::SESSION_ADMIN),
            $person instanceof Admin || $person instanceof Client ? $person->language : null,
        ];

        foreach ($choices as $choice) {
            if (is_string($choice) && ($adminArea ? self::isSupported($choice) : isset($enabled[$choice]))) {
                return $choice;
            }
        }

        return self::default();
    }

    /**
     * Run something in English, like staff reports.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function inEnglish(Closure $callback): mixed
    {
        return self::in('en', $callback);
    }

    /**
     * Run something in a language, like an email to a client, then switch back.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function in(string $locale, Closure $callback): mixed
    {
        $previous = app()->getLocale();
        $locale = isset(self::ALL[$locale]) ? $locale : 'en';

        if ($previous === $locale) {
            return $callback();
        }

        app()->setLocale($locale);

        try {
            return $callback();
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * The language a client gets emails and PDF invoices in: the one they picked, if clients may
     * still pick it, otherwise the site's default language.
     */
    public static function forClient(?Client $client): string
    {
        $language = $client?->language;

        return is_string($language) && isset(self::enabled()[$language]) ? $language : self::default();
    }

    /**
     * The language to save on an account made or signed in to with this request, or null when it is
     * the site default: such an account follows the default when staff change it.
     */
    public static function toSave(): ?string
    {
        $locale = app()->getLocale();

        return isset(self::enabled()[$locale]) && $locale !== self::default() ? $locale : null;
    }

    /**
     * The language of a PDF. The PDF engine cannot join Arabic letters or draw Thai or Chinese ones,
     * so those PDFs stay in English. Its font has every Mongolian letter (Ө ө Ү ү too), so Mongolian
     * PDFs stay in Mongolian.
     */
    public static function forPdf(string $locale): string
    {
        return in_array($locale, self::PDF_IN_ENGLISH, true) ? 'en' : $locale;
    }
}
