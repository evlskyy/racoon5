<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/api_keys.php';
require_once __DIR__ . '/lib/api_scope.php';
boot();

$header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+([A-Za-z0-9._~-]+)$/i', $header, $m)) {
    json_response(['error' => 'unauthorized'], 401);
}

$key = api_key_find_by_token($m[1]);
if ($key === null) {
    json_response(['error' => 'invalid_token'], 401);
}
$user = users_store()->find((string) ($key['user_id'] ?? ''));
if ($user === null) {
    json_response(['error' => 'invalid_token'], 401);
}

$surface = (string) ($_GET['surface'] ?? 'me');
if ($surface === 'me') {
    json_response([
        'id' => (string) ($user['id'] ?? ''),
        'username' => (string) ($user['username'] ?? ''),
        'display_name' => user_display_name($user),
        'is_admin' => is_admin($user),
    ]);
}

if ($surface === 'payloads') {
    $rows = [];
    foreach (api_payloads_for_user($user, payloads_store()->all()) as $p) {
        $rows[] = [
            'id' => (string) ($p['id'] ?? ''),
            'name' => (string) ($p['name'] ?? ''),
            'description' => (string) ($p['description'] ?? ''),
            'slug' => (string) ($p['slug'] ?? ''),
            'active' => !empty($p['active']),
            'filters' => $p['filters'] ?? ['allow' => [], 'deny' => []],
            'owner_id' => (string) ($p['owner_id'] ?? ''),
            'created_at' => (string) ($p['created_at'] ?? ''),
        ];
    }
    usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    json_response(['data' => $rows]);
}

if ($surface === 'reports') {
    $limit = (int) ($_GET['limit'] ?? 50);
    $limit = max(1, min(200, $limit));
    $reports = api_reports_for_user($user, reports_store()->all());
    if (isset($_GET['payload'])) {
        $pid = (string) $_GET['payload'];
        $reports = array_values(array_filter($reports, static fn (array $r): bool => (string) ($r['pid'] ?? '') === $pid));
    }
    usort($reports, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
    $full = ($_GET['full'] ?? '') === '1';
    $out = [];
    foreach (array_slice($reports, 0, $limit) as $r) {
        $item = [
            'id' => (string) ($r['id'] ?? ''),
            'pid' => (string) ($r['pid'] ?? ''),
            'url' => (string) ($r['url'] ?? ''),
            'referer' => (string) ($r['referer'] ?? ''),
            'ua' => (string) ($r['ua'] ?? ''),
            'ip' => (string) ($r['ip'] ?? ''),
            'title' => (string) ($r['title'] ?? ''),
            'at' => (string) ($r['at'] ?? ''),
            'cookies' => (string) ($r['cookies'] ?? ''),
            'owner_id' => (string) ($r['owner_id'] ?? ''),
        ];
        if ($full) {
            $item['dom'] = (string) ($r['dom'] ?? '');
            $item['ls'] = json_decode((string) ($r['ls'] ?? ''), true);
            $item['ss'] = json_decode((string) ($r['ss'] ?? ''), true);
        }
        $out[] = $item;
    }
    json_response(['data' => $out]);
}

json_response(['error' => 'unknown_surface'], 404);