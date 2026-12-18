<?php
declare(strict_types=1);

// Slug record default: root collector dan p.php tanpa slug butuh ini.
// Record tidak boleh dihapus dari UI karena semua callback tanpa slug
// akan langsung 404.
const RACOON_DEFAULT_PAYLOAD_SLUG = 'racoon';

function payload_is_default(array $payload): bool
{
    return (string) ($payload['id'] ?? '') === RACOON_DEFAULT_PAYLOAD_SLUG
        || (string) ($payload['slug'] ?? '') === RACOON_DEFAULT_PAYLOAD_SLUG;
}

function payload_delete_blocked(string $id, ?array $existing): bool
{
    if ($id === RACOON_DEFAULT_PAYLOAD_SLUG) {
        return true;
    }
    return $existing !== null && payload_is_default($existing);
}

// Normalisasi konfigurasi payload. Payload lama tidak punya field baru,
// jadi default-nya tetap koleksi penuh (kecuali screenshot).
function payload_config(array $payload): array
{
    $collect = is_array($payload['collect'] ?? null) ? $payload['collect'] : [];
    $pages = $payload['pages'] ?? [];
    if (!is_array($pages)) {
        $pages = [];
    }
    $pages = array_values(array_unique(array_filter(array_map('strval', $pages), static fn (string $p): bool => $p !== '')));

    $collectMerged = array_merge([
            'dom'      => true,
            'ls'       => true,
            'ss'       => true,
            'cookies'  => true,
            'extra'    => true,
            'url'      => true,
            'ip'       => true,
            'referer'  => true,
            'ua'       => true,
            'csp'      => true,
            'screenshot' => false,
        ], array_map(static fn ($v): bool => $v === true || $v === 1 || $v === '1', $collect));

    $extensionsRaw = is_array($payload['extensions'] ?? null) ? $payload['extensions'] : null;
    if ($extensionsRaw === null) {
        $legacyAll = !empty($collectMerged['extra']);
        $extensions = ['platform' => $legacyAll, 'enhanced' => $legacyAll, 'scanner' => $legacyAll];
    } else {
        $extensions = [
            'platform' => !empty($extensionsRaw['platform']),
            'enhanced' => !empty($extensionsRaw['enhanced']),
            'scanner' => !empty($extensionsRaw['scanner']),
        ];
    }
    $collectMerged['extra'] = !empty($collectMerged['extra']) || $extensions['platform'] || $extensions['enhanced'] || $extensions['scanner'];

    return [
        'identifier' => trim((string) ($payload['identifier'] ?? ''), '/'),
        'pages'     => $pages,
        'customjs'  => (string) ($payload['customjs'] ?? ''),
        'customjs_after' => (string) ($payload['customjs_after'] ?? ''),
        'kind'     => (string) ($payload['kind'] ?? 'script'),
        'payload'  => (string) ($payload['payload'] ?? ''),
        'persistent' => !empty($payload['persistent']),
        'spider'    => !empty($payload['spider']),
        'shortboost' => array_key_exists('shortboost', $payload) ? !empty($payload['shortboost']) : true,
        'collect'   => $collectMerged,
        'extensions' => $extensions,
    ];
}