<?php declare(strict_types=1);

namespace Iso639p3;

// For direct use.
require_once __DIR__ . '/Language.php';

use Iso639p3\Language;

/**
 * Automatically generated lists of languages from standard sources.
 *
 * See daniel-km/simple-iso-3166-1
 *
 * @link https://iso639-3.sil.org/code_tables/download_tables
 * @link https://www.loc.gov/standards/iso639-2/php/English_list.php
 * @link https://en.wikipedia.org/wiki/List_of_ISO_639-2_codes
 * @link https://www.loc.gov/standards/iso639-2/php/French_list.php
 */
class Iso639p3
{
    /**
     * List of the constants of Language containing names, by precedence.
     *
     * @var array
     */
    const NAME_LISTS = [
        'NAMES',
        'ENGLISH_NAMES',
        'ENGLISH_INVERTED_NAMES',
        'FRENCH_NAMES',
        'FRENCH_INVERTED_NAMES',
    ];

    /**
     * Cache of the lists of names, lowercased, in order to search them without
     * rebuilding them on each call.
     *
     * @var array
     */
    protected static $loweredNames = [];

    /**
     * Get the shortest normalized language code from a two or three letters
     * one, or language and country, or from an IETF language tag (BCP 47), or
     * from the English normalized name, raw or inverted.
     *
     * The two letters code is returned when the language has one, else the
     * three letters one. Use code3letters() to always get three letters.
     *
     * @uses self::code3letters()
     * @param string $language
     * @return string If language doesn't exist, an empty string is returned.
     */
    public static function code($language)
    {
        $code = self::code3letters($language);
        return $code
            ? (self::variant2letters($code) ?: $code)
            : '';
    }

    /**
     * Get a normalized three letters language code from a two or three letters
     * one, or language and country, or from an IETF language tag (BCP 47), or
     * from the English normalized name, raw or inverted.
     *
     * This is the canonical code: all the lists of names are keyed by it.
     *
     * For performance in case of a full language, it is recommended to respect
     * standard case (lowercase or uppercase first letter) according to the
     * language.
     *
     * @param string $language
     * @return string If language doesn't exist, an empty string is returned.
     */
    public static function code3letters($language)
    {
        $language = (string) $language;

        // Skip early: some native names are empty in the standard sources, so
        // an empty language would be found by array_search() below and return a
        // wrong code.
        if ($language === '') {
            return '';
        }

        // The method is called for each value in some cases, and the inputs
        // repeat a lot, so cache the results.
        static $cache = [];

        if (isset($cache[$language])) {
            return $cache[$language];
        }

        $hasMbFunctions = function_exists('mb_strtolower');
        $lower = $hasMbFunctions
            ? mb_strtolower($language)
            : strtolower($language);
        if (isset(Language::CODES[$lower])) {
            return $cache[$language] = Language::CODES[$lower];
        }

        // Search the names with the original case first: it avoids to build the
        // lowercased lists when the case is the standard one.
        foreach (self::NAME_LISTS as $list) {
            $code = array_search($language, constant(Language::class . '::' . $list), true);
            if ($code !== false) {
                return $cache[$language] = $code;
            }
        }

        // The alternate names are indexed by name, so the lookup is direct.
        if (isset(Language::ENGLISH_ALTERNATE_NAMES[$language])) {
            return $cache[$language] = Language::ENGLISH_ALTERNATE_NAMES[$language];
        }

        // Keep only the language of a locale or of an IETF language tag (BCP
        // 47). The check is done on "-" too, but only when the string looks
        // like a tag: many names hold a "-", and cutting them returned a wrong
        // code, for example "ell" for "El-Afrihili" or "aka" for "Aka-Bea". So
        // the subtags are limited to a script (four letters) and a region (two
        // letters or three digits). The names are searched before, because some
        // of them cannot be distinguished from a tag, like "Aka-Bo" or
        // "Lo-Toga".
        if (preg_match('~^[a-z]{2,3}(?:[_-](?:[a-z]{4}|[a-z]{2}|[0-9]{3}))*[_-]?$~', $lower)) {
            $lang = (string) strtok((string) strtok($lower, '_'), '-');
            if (isset(Language::CODES[$lang])) {
                return $cache[$language] = Language::CODES[$lang];
            }
        }

        foreach (self::NAME_LISTS as $list) {
            $code = array_search($lower, self::loweredNames($list), true);
            if ($code !== false) {
                return $cache[$language] = $code;
            }
        }

        $alternateNames = self::loweredAlternateNames();

        return $cache[$language] = $alternateNames[$lower] ?? '';
    }

    /**
     * Get the alternate names lowercased, keyed by name, and cache them.
     *
     * @return array
     */
    protected static function loweredAlternateNames()
    {
        static $cache;

        if ($cache === null) {
            $lower = function_exists('mb_strtolower') ? 'mb_strtolower' : 'strtolower';
            $cache = [];
            foreach (Language::ENGLISH_ALTERNATE_NAMES as $name => $code) {
                $cache[$lower($name)] = $code;
            }
        }

        return $cache;
    }

    /**
     * Get a list of names of Language lowercased, and cache it.
     *
     * @param string $list One of self::NAME_LISTS.
     * @return array
     */
    protected static function loweredNames($list)
    {
        if (!isset(self::$loweredNames[$list])) {
            self::$loweredNames[$list] = array_map(
                function_exists('mb_strtolower') ? 'mb_strtolower' : 'strtolower',
                constant(Language::class . '::' . $list)
            );
        }
        return self::$loweredNames[$list];
    }

    /**
     * Get a normalized two letters language code from a two or three-letters
     * one, or language and country, or from an IETF language tag (BCP 47), or
     * from the English normalized name, raw or inverted.
     *
     * @uses self::code3letters()
     * @param string $language
     * @return string If language doesn't exist or has no two letters code, an
     * empty string is returned.
     */
    public static function code2letters($language)
    {
        $code = self::code3letters($language);
        return $code
            ? self::variant2letters($code)
            : '';
    }

    /**
     * Get the two letters variant of a canonical three letters code, if any.
     *
     * The two letters codes are generated in a specific list, so they are not
     * searched inside the full list of the codes: it avoids to scan the 8000
     * codes, and it does not depend on their order, that is alphabetical, so
     * the bibliographic code "baq" comes before "eu" for Basque.
     *
     * @param string $code A canonical three letters code.
     * @return string An empty string when the language has no two letters code.
     */
    protected static function variant2letters($code)
    {
        return Language::CODES_2LETTERS[$code] ?? '';
    }

    /**
     * Get all variant codes of a language (generally only one, except some
     * languages).
     *
     * Examples: fr_FR => [fr, fra, fre]; or Français => [fr, fra, fre].
     *
     * @uses self::code3letters()
     * @param string $language
     * @return array
     */
    public static function codes($language)
    {
        $code = self::code3letters($language);
        if (!$code) {
            return [];
        }

        // The codes are ordered alphabetically, so order them by length in
        // order to return the two letters code first, as documented.
        $codes = array_keys(Language::CODES, $code, true);
        usort($codes, function ($a, $b) {
            return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
        });

        return $codes;
    }

    /**
     * Get the native language name from a language string, if available.
     *
     * Most of the languages have no native name in the standard sources, so an
     * empty string is returned for them.
     *
     * @uses self::code3letters()
     * @param string $language
     * @return string If language doesn't exist, an empty string is returned.
     */
    public static function name($language)
    {
        $lang = self::code3letters($language);
        return $lang
            ? (Language::NAMES[$lang] ?? '')
            : '';
    }

    /**
     * Get the language name in English from a language string.
     *
     * @uses self::code3letters()
     * @param string $language
     * @return string If language doesn't exist, an empty string is returned.
     */
    public static function englishName($language)
    {
        $lang = self::code3letters($language);
        return $lang
            ? (Language::ENGLISH_NAMES[$lang] ?? '')
            : '';
    }

    /**
     * Get the language inverted name in English from a language string.
     *
     * The inverted language is used to simplify listing (ordered by root
     * language).
     *
     * @uses self::code3letters()
     * @param string $language
     * @return string If language doesn't exist, an empty string is returned.
     */
    public static function englishInvertedName($language)
    {
        $lang = self::code3letters($language);
        return $lang
            ? (Language::ENGLISH_INVERTED_NAMES[$lang] ?? '')
            : '';
    }

    /**
     * Get the language name in French from a language string.
     *
     * Most of the languages have no French name in the standard sources, so an
     * empty string is returned for them.
     *
     * @uses self::code3letters()
     * @param string $language
     * @return string If language doesn't exist, an empty string is returned.
     */
    public static function frenchName($language)
    {
        $lang = self::code3letters($language);
        return $lang
            ? (Language::FRENCH_NAMES[$lang] ?? '')
            : '';
    }

    /**
     * Get the language inverted name in French from a language string.
     *
     * The inverted language is used to simplify listing (ordered by root
     * language).
     *
     * Most of the languages have no French name in the standard sources, so an
     * empty string is returned for them.
     *
     * @uses self::code3letters()
     * @param string $language
     * @return string If language doesn't exist, an empty string is returned.
     */
    public static function frenchInvertedName($language)
    {
        $lang = self::code3letters($language);
        return $lang
            ? (Language::FRENCH_INVERTED_NAMES[$lang] ?? '')
            : '';
    }
}
