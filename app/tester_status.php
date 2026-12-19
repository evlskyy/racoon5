<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/auth.php';

boot();
$user = require_login();

$test = preg_replace('/[^a-z0-9_-]/i', '', substr((string) ($_GET['test'] ?? ''), 0, 80));
$pid = preg_replace('/[^a-z0-9_-]/i', '', substr((string) ($_GET['pid'] ?? ''), 0, 80));
if ($test === '' || $pid === '') {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'test and pid are required']);
    exit;
}

$testerPayload = payloads_store()->find($pid);
if ($testerPayload === null
    || (!is_admin($user) && (string) ($testerPayload['owner_id'] ?? '') !== (string) ($user['id'] ?? ''))) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'forbidden']);
    exit;
}

$found = [];
foreach (reports_store()->all() as $r) {
    if (($r['pid'] ?? '') !== $pid) {
        continue;
    }
    $extra = json_decode((string) ($r['extra'] ?? ''), true);
    $reportTest = (string) ($r['test'] ?? (is_array($extra) ? ($extra['test'] ?? '') : ''));
    if ($reportTest !== $test) {
        continue;
    }
    $found[] = [
        'id'       => (string) ($r['id'] ?? ''),
        'url'      => (string) ($r['url'] ?? ''),
        'origin'   => (string) ($r['origin'] ?? ''),
        'ua'       => (string) ($r['ua'] ?? ''),
        'at'       => (string) ($r['at'] ?? ''),
        'kind'     => (string) ($r['kind'] ?? ''),
        'probe'    => (string) ($r['probe'] ?? ''),
        'test'     => (string) ($r['test'] ?? ''),
        'extra'    => is_array($extra) ? $extra : [],
    ];
    if (count($found) >= 100) {
        break;
    }
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['ok' => true, 'count' => count($found), 'reports' => $found], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);