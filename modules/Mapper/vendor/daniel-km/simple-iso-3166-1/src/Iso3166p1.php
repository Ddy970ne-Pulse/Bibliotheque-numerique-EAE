<?php declare(strict_types=1);

namespace Iso3166p1;

// For direct use.
require_once __DIR__ . '/Country.php';

/**
 * Automatically generated lists of countries from standard sources.
 *
 * Adapted from daniel-km/simple-iso-639-3.
 *
 * @link https://www.iso.org/obp/ui (extracted from response)
 * @link https://en.wikipedia.org/wiki/List_of_ISO_3166_country_codes
 */
class Iso3166p1
{
    /**
     * List of the constants of Country containing names, by precedence.
     *
     * @var array
     */
    const NAME_LISTS = [
        'NAMES',
        'ENGLISH_NAMES',
        'FRENCH_NAMES',
    ];

    /**
     * Cache of the lists of names, uppercased.
     *
     * This cache allows to search them without rebuilding them on each call.
     *
     * @var array
     */
    protected static $upperedNames = [];

    /**
     * Get shortest country code from code or native, English or French name.
     *
     * Every country of the standard has a two letters code, so the returned
     * code always has two letters, for example "BE" for Belgium. It is the
     * region subtag used to build a language tag (BCP 47), that is the value of
     * a html attribute "lang": "fr" and "BE" give "fr-BE".
     * Use code3letters() to always get three letters.
     *
     * @uses self::code3letters()
     * @param string $country
     * @return string If country doesn't exist, an empty string is returned.
     */
    public static function code($country)
    {
        $code = self::code3letters($country);
        return $code
            ? (self::variant2letters($code) ?: $code)
            : '';
    }

    /**
     * Get standard 3-letters code from code or native, English or French name.
     *
     * This is the canonical code: all the lists of names and the numeric codes
     * are keyed by it.
     *
     * For performance in case of a full country, it is recommended to respect
     * standard case (lowercase or uppercase first letter) according to the
     * country.
     *
     * @param string $country
     * @return string If country doesn't exist, an empty string is returned.
     */
    public static function code3letters($country)
    {
        $country = (string) $country;

        if ($country === '') {
            return '';
        }

        if (is_numeric($country) && (int) $country < 100) {
            $country = '0' . $country;
        }

        $upper = function_exists('mb_strtoupper')
            ? mb_strtoupper($country)
            : strtoupper($country);
        if (isset(Country::CODES[$upper])) {
            return Country::CODES[$upper];
        }

        // The comparison is loose in order to match a numeric code that is not
        // padded with zeros.
        $code = array_search($country, Country::CODES_NUM);
        if ($code !== false) {
            return $code;
        }

        // Search the names with the original case first: it avoids to build the
        // uppercased lists when the case is the standard one.
        foreach (self::NAME_LISTS as $list) {
            $code = array_search($country, constant(Country::class . '::' . $list), true);
            if ($code !== false) {
                return $code;
            }
        }

        foreach (self::NAME_LISTS as $list) {
            $code = array_search($upper, self::upperedNames($list), true);
            if ($code !== false) {
                return $code;
            }
        }

        return '';
    }

    /**
     * Get a list of names of Country uppercased, and cache it.
     *
     * @param string $list One of self::NAME_LISTS.
     * @return array
     */
    protected static function upperedNames($list)
    {
        if (!isset(self::$upperedNames[$list])) {
            self::$upperedNames[$list] = array_map(
                function_exists('mb_strtoupper') ? 'mb_strtoupper' : 'strtoupper',
                constant(Country::class . '::' . $list)
            );
        }
        return self::$upperedNames[$list];
    }

    /**
     * Get standard 2-letters code from code or native, English or French name.
     *
     * @uses self::code3letters()
     * @param string $country
     * @return string If country doesn't exist, an empty string is returned.
     */
    public static function code2letters($country)
    {
        $code = self::code3letters($country);
        return $code
            ? self::variant2letters($code)
            : '';
    }

    /**
     * Get the two letters variant of a canonical three letters code.
     *
     * The two letters codes are generated in a specific list, so they are not
     * searched inside the full list of the codes, and the result does not
     * depend on the order of the generation.
     *
     * @param string $code A canonical three letters code.
     * @return string An empty string when the country has no two letters code.
     */
    protected static function variant2letters($code)
    {
        return Country::CODES_2LETTERS[$code] ?? '';
    }

    /**
     * Get standard 3-digits code from code or native, English or French name.
     *
     * @uses self::code3letters()
     * @param string $country
     * @return string If country doesn't exist, an empty string is returned.
     */
    public static function numerical($country)
    {
        $code = self::code3letters($country);
        return $code
            // The numeric codes are keyed by three letters code.
            ? (Country::CODES_NUM[$code] ?? '')
            : '';
    }

    /**
     * Get all variant codes of a country (two, three letters and numeric).
     *
     * Examples: France => [FR, FRA, 250].
     *
     * @uses self::code3letters()
     * @param string $country
     * @return array
     */
    public static function codes($country)
    {
        $code = self::code3letters($country);
        return $code
            ? [
                self::code2letters($code),
                $code,
                Country::CODES_NUM[$code] ?? '',
            ]
            : [];
    }

    /**
     * Get the native country name from a country string, if available.
     *
     * @uses self::code3letters()
     * @param string $country
     * @return string If country doesn't exist, an empty string is returned.
     */
    public static function name($country)
    {
        $cntry = self::code3letters($country);
        return $cntry
            ? Country::NAMES[$cntry]
            : '';
    }

    /**
     * Get the country name in English from a country string.
     *
     * @uses self::code3letters()
     * @param string $country
     * @return string If country doesn't exist, an empty string is returned.
     */
    public static function englishName($country)
    {
        $cntry = self::code3letters($country);
        return $cntry
            ? Country::ENGLISH_NAMES[$cntry]
            : '';
    }

    /**
     * Get the country name in French from a country string.
     *
     * @uses self::code3letters()
     * @param string $country
     * @return string If country doesn't exist, an empty string is returned.
     */
    public static function frenchName($country)
    {
        $cntry = self::code3letters($country);
        return $cntry
            ? Country::FRENCH_NAMES[$cntry]
            : '';
    }
}
