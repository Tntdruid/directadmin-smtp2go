<?php
/**
 * Translations live in lang/<code>.php. To add a language, copy lang/en.php,
 * name it after the two-letter code DirectAdmin uses and translate the values.
 */

/**
 * Reduces a raw locale string ("de", "da_DK.UTF-8", "de:en", "danish") to a
 * two-letter code. Returns '' if there is nothing usable in it.
 */
function smtp2go_language_code(string $raw): string
{
    $raw     = strtolower(trim(explode(':', $raw)[0]));
    $aliases = array('danish' => 'da', 'german' => 'de', 'english' => 'en');
    if (isset($aliases[$raw])) {
        return $aliases[$raw];
    }

    return preg_match('/^([a-z]{2})($|[-_.;@])/', $raw, $match) ? $match[1] : '';
}

/**
 * Picks the language of the current request. The DirectAdmin panel language
 * decides; the browser is only asked if the panel sends none. English is used
 * whenever there is no translation for it.
 */
function smtp2go_language_pick(): string
{
    $panel = array($_SESSION['language'] ?? '', $_COOKIE['language'] ?? '', getenv('LANGUAGE'), $_SERVER['LANGUAGE'] ?? '');
    foreach ($panel as $raw) {
        $code = smtp2go_language_code((string)$raw);
        if ($code !== '') {
            return is_file(__DIR__ . "/lang/$code.php") ? $code : 'en';
        }
    }

    $browser = (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? getenv('HTTP_ACCEPT_LANGUAGE'));
    foreach (explode(',', $browser) as $part) {
        $code = smtp2go_language_code($part);
        if ($code !== '' && is_file(__DIR__ . "/lang/$code.php")) {
            return $code;
        }
    }

    return 'en';
}

/** Returns all strings; keys missing in a translation fall back to English. */
function smtp2go_language(): array
{
    $strings = require __DIR__ . '/lang/en.php';
    $code    = smtp2go_language_pick();
    if ($code !== 'en') {
        $strings = array_merge($strings, require __DIR__ . "/lang/$code.php");
    }

    return $strings;
}
