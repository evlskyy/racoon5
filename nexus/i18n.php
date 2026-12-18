<?php
declare(strict_types=1);

function nx(string $key, array $params = []): string
{
    static $strings = null;
    if ($strings === null) {
        $strings = require __DIR__ . '/i18n-data.php';
    }
    $lang = function_exists('lang_current') ? lang_current() : 'id';
    $text = $strings[$lang][$key] ?? $strings['id'][$key] ?? $key;
    if (!$params) {
        return (string) $text;
    }
    return (string) preg_replace_callback(
        '/:[a-zA-Z0-9_]+/',
        static function (array $m) use ($params): string {
            $name = substr($m[0], 1);
            return array_key_exists($name, $params) ? (string) $params[$name] : $m[0];
        },
        (string) $text
    );
}