<?php
declare(strict_types=1);

// Seed payload default 'racoon' untuk instalasi bersih: root collector (GET /)
// dan p.php tanpa slug membutuhkannya. Idempotent — tidak menimpa bila sudah ada.
require_once '/var/www/html/app/config.php';
require_once '/var/www/html/app/lib/store.php';

$store = new Store('payloads');
foreach ($store->all() as $p) {
    if (($p['slug'] ?? '') === 'racoon') {
        exit(0);
    }
}

$store->add([
    'id' => 'racoon',
    'slug' => 'racoon',
    'name' => 'racoon default',
    'identifier' => '',
    'kind' => 'script',
    'active' => true,
    'persistent' => true,
    'spider' => true,
    'collect' => [
        'dom' => true, 'ls' => true, 'ss' => true, 'cookies' => true,
        'extra' => true, 'url' => true, 'ip' => true, 'referer' => true,
        'ua' => true, 'csp' => true, 'screenshot' => true,
    ],
    'extensions' => ['platform' => true, 'enhanced' => true, 'scanner' => true],
    'customjs' => '',
    'customjs_after' => '',
    'description' => 'default blind collector',
    'filters' => ['allow' => [], 'deny' => []],
    'pages' => [],
]);
echo "[racoon] Payload default 'racoon' di-seed.\n";
