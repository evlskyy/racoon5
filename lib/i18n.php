<?php
declare(strict_types=1);

function lang_current(): string
{
    $lang = $_COOKIE['racoon_lang'] ?? $_SESSION['lang'] ?? 'id';
    return in_array($lang, ['id', 'en'], true) ? $lang : 'id';
}

function lang_boot(): void
{
    $requested = $_GET['lang'] ?? null;
    if (is_string($requested) && in_array($requested, ['id', 'en'], true)) {
        setcookie('racoon_lang', $requested, [
            'expires'  => time() + 60 * 60 * 24 * 365,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['racoon_lang'] = $requested;
        $_SESSION['lang'] = $requested;
    }
}

function lang_url(string $lang): string
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $query = $_GET;
    unset($query['lang']);
    $query['lang'] = $lang;
    return $path . '?' . http_build_query($query);
}

function t(string $key, array $params = []): string
{
    static $strings = null;
    if ($strings === null) {
        $strings = require __DIR__ . '/i18n-data.php';
        $extra = require __DIR__ . '/i18n-extra.php';
        $builder = require __DIR__ . '/i18n-builder.php';
        if (is_array($extra)) {
            $strings = array_replace_recursive($strings, $extra);
        }
        if (is_array($builder)) {
            $strings = array_replace_recursive($strings, $builder);
        }
    }

    $lang = lang_current();
    $text = $strings[$lang][$key] ?? $strings['id'][$key] ?? $key;

    if (!$params) {
        return $text;
    }

    return (string) preg_replace_callback(
        '/:[a-zA-Z0-9_]+/',
        static function (array $m) use ($params): string {
            $name = substr($m[0], 1);
            return array_key_exists($name, $params) ? (string) $params[$name] : $m[0];
        },
        $text
    );
}