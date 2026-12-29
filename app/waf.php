<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/waf-db.php';
require_once __DIR__ . '/lib/page_monitor.php';
boot();

$user = require_admin();
$lang = lang_current();
$theme = (string) ($_COOKIE['racoon_theme'] ?? 'racoon');
if (!in_array($theme, ['dracula', 'racoon', 'ares', 'racoon'], true)) {
    $theme = 'racoon';
}
$tab = (string) ($_GET['tab'] ?? 'overview');
if (!in_array($tab, ['overview', 'events', 'hosts', 'monitor', 'policies', 'skyproxy', 'service', 'telemetry'], true)) {
    $tab = 'overview';
}

function wafc_sites_path(): string
{
    return __DIR__ . '/../../racoon-data/waf/sites.json';
}

function wafc_load_sites(): array
{
    $p = wafc_sites_path();
    if (!is_file($p)) {
        return [];
    }
    $d = json_decode((string) file_get_contents($p), true);
    return is_array($d) ? array_values(array_filter($d, 'is_array')) : [];
}

function wafc_save_sites(array $sites): void
{
    $p = wafc_sites_path();
    if (!is_dir(dirname($p))) {
        mkdir(dirname($p), 0775, true);
    }
    file_put_contents($p, json_encode(array_values($sites), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

function wafc_manifest_path(): string
{
    // Dua layout: deploy docker (plugins/skyproxy/...) dan native
    // (plugins/<id>/...). Pakai yang ada; default native.
    $cands = [
        __DIR__ . '/../../racoon-data/plugins/skyproxy/racoonwan-waf/plugin.manifest.json',
        __DIR__ . '/../../racoon-data/plugins/racoonwan-waf/plugin.manifest.json',
    ];
    foreach ($cands as $c) {
        if (is_file($c)) {
            return $c;
        }
    }
    return $cands[1];
}

function wafc_manifest(): array
{
    $d = json_decode((string) @file_get_contents(wafc_manifest_path()), true);
    return is_array($d) ? $d : [];
}

function wafc_save_list(string $key, array $values): void
{
    $m = wafc_manifest();
    if (!isset($m['settings']) || !is_array($m['settings'])) {
        $m['settings'] = [];
    }
    $m['settings'][$key] = array_values($values);
    file_put_contents(wafc_manifest_path(), json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

function wafc_sync_site_routes(): void
{
    $cfgPath = getenv('WAF_RUNTIME_CONFIG') ?: __DIR__ . '/../../proxy/skyProxy-waf.json';
    $cfg = json_decode((string) @file_get_contents($cfgPath), true);
    if (!is_array($cfg)) {
        return;
    }
    $routes = [];
    foreach ((array) ($cfg['routes'] ?? []) as $r) {
        if (is_array($r) && str_starts_with((string) ($r['id'] ?? ''), 'site-')) {
            continue;
        }
        $routes[] = $r;
    }
    foreach (wafc_load_sites() as $s) {
        if (empty($s['enabled'])) {
            continue;
        }
        $host = strtolower(trim((string) ($s['host'] ?? '')));
        if ($host === '') {
            continue;
        }
        $routes[] = [
            'id' => 'site-' . preg_replace('/[^a-z0-9]+/', '-', $host),
            'host_exact' => $host,
            'path_prefix' => '/',
            'target' => (string) ($s['upstream'] ?? 'http://127.0.0.1:8099'),
            'cache' => !empty($s['cache']),
        ];
    }
    $cfg['routes'] = $routes;
    file_put_contents($cfgPath, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

function wafc_redirect(string $tab, string $saved): void
{
    header('Location: /waf?tab=' . rawurlencode($tab) . '&saved=' . rawurlencode($saved));
    exit;
}

function waf_probe_url(string $url): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 5,
            'ignore_errors' => true,
            'header' => "User-Agent: racoonwan-monitor/1.0\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $start = microtime(true);
    $body = @file_get_contents($url, false, $context);
    $elapsedMs = (int) round((microtime(true) - $start) * 1000);
    $status = 0;
    $cfRay = '-';
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            $status = (int) $m[1];
        }
        if (stripos($line, 'cf-ray:') === 0) {
            $cfRay = trim(substr($line, strlen('cf-ray:')));
        }
    }
    $title = '-';
    if (is_string($body) && preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $m)) {
        $title = trim(strip_tags(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')));
        if (strlen($title) > 90) {
            $title = substr($title, 0, 90) . '…';
        }
    }
    return [
        'url' => $url,
        'host' => (string) (parse_url($url, PHP_URL_HOST) ?: '-'),
        'status' => $status,
        'ms' => $elapsedMs,
        'size' => is_string($body) ? strlen($body) : 0,
        'title' => $title,
        'cf_ray' => $cfRay,
    ];
}

function waf_cf_config(): array
{
    $home = (string) (getenv('HOME') ?: '');
    $file = $home !== '' ? $home . '/.config/cloudflare/racoon-api.env' : '';
    $token = (string) (getenv('CF_API_TOKEN') ?: '');
    $zoneId = (string) (getenv('CF_ZONE_ID') ?: '');
    $zoneName = (string) (getenv('CF_ZONE_NAME') ?: '');
    if (is_file($file) && is_readable($file)) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'CF_API_TOKEN=')) {
                $token = trim(substr($line, strlen('CF_API_TOKEN=')), " \t\"'");
            } elseif (str_starts_with($line, 'CF_ZONE_ID=')) {
                $zoneId = trim(substr($line, strlen('CF_ZONE_ID=')), " \t\"'");
            } elseif (str_starts_with($line, 'CF_ZONE_NAME=')) {
                $zoneName = trim(substr($line, strlen('CF_ZONE_NAME=')), " \t\"'");
            }
        }
    }
    return ['token' => $token, 'zone_id' => $zoneId, 'zone_name' => $zoneName, 'file' => $file];
}

function waf_cf_get(string $url, string $token): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 12,
            'ignore_errors' => true,
            'header' => "Authorization: Bearer {$token}\r\nAccept: application/json\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $raw = @file_get_contents($url, false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            $status = (int) $m[1];
            break;
        }
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'data' => is_array($decoded) ? $decoded : null];
}

function waf_cf_post_json(string $url, string $token, array $payload): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'timeout' => 12,
            'ignore_errors' => true,
            'header' => "Authorization: Bearer {$token}\r\nAccept: application/json\r\nContent-Type: application/json\r\n",
            'content' => json_encode($payload),
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $raw = @file_get_contents($url, false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            $status = (int) $m[1];
            break;
        }
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'data' => is_array($decoded) ? $decoded : null];
}

function waf_cf_error_text(array $payload): string
{
    $errors = $payload['errors'] ?? [];
    if (is_array($errors) && $errors !== []) {
        $msg = (string) ($errors[0]['message'] ?? 'API Cloudflare menolak request');
        $code = $errors[0]['code'] ?? null;
        return $code !== null ? ($msg . ' (code ' . $code . ')') : $msg;
    }
    $msg = $payload['message'] ?? null;
    if (is_string($msg) && $msg !== '') {
        return $msg;
    }
    return t('waf.cf_error_default');
}

$summaryRows = wafc_sqlite_json(
    "SELECT count(*) AS total, "
    . "coalesce(sum(CASE WHEN decision = 'block' THEN 1 ELSE 0 END), 0) AS blocks, "
    . "coalesce(sum(CASE WHEN decision = 'allow' THEN 1 ELSE 0 END), 0) AS allows, "
    . "coalesce(max(ts), 0) AS last_ts FROM decisions"
);
$summary = $summaryRows[0] ?? ['total' => 0, 'blocks' => 0, 'allows' => 0, 'last_ts' => 0];

$filterDecision = isset($_GET['decision']) && in_array($_GET['decision'], ['block', 'allow'], true) ? $_GET['decision'] : null;
$filterReason = isset($_GET['reason']) && preg_match('/^[a-z0-9_-]+$/', (string) $_GET['reason']) ? (string) $_GET['reason'] : null;
$clauses = [];
$params = [];
if ($filterDecision !== null) {
    $clauses[] = 'decision = ?';
    $params[] = $filterDecision;
}
if ($filterReason !== null) {
    $clauses[] = 'reason = ?';
    $params[] = $filterReason;
}
$where = $clauses ? 'WHERE ' . implode(' AND ', $clauses) . ' ' : '';
$recent = wafc_sqlite_json(
    "SELECT ts, ip, host, path, decision, reason FROM decisions " . $where . "ORDER BY ts DESC LIMIT 20",
    $params
);
$byReason = wafc_sqlite_json(
    "SELECT reason, count(*) AS n FROM decisions WHERE decision = 'block' GROUP BY reason ORDER BY n DESC LIMIT 12"
);
$byIp = wafc_sqlite_json(
    "SELECT ip, count(*) AS n FROM decisions WHERE decision = 'block' GROUP BY ip ORDER BY n DESC LIMIT 10"
);
$byHost = wafc_sqlite_json(
    "SELECT host, count(*) AS n, coalesce(sum(CASE WHEN decision = 'block' THEN 1 ELSE 0 END), 0) AS blocks "
    . "FROM decisions GROUP BY host ORDER BY n DESC LIMIT 10"
);
$byHostMap = [];
foreach ($byHost as $row) {
    $byHostMap[(string) ($row['host'] ?? '')] = $row;
}

$hourlyRaw = wafc_sqlite_json(
    "SELECT (CAST(ts/3600 AS INTEGER) * 3600) AS hour_ts, count(*) AS n FROM decisions "
    . "WHERE ts >= ? GROUP BY hour_ts ORDER BY hour_ts",
    [time() - 23 * 3600]
);
$hourlyByHour = [];
foreach ($hourlyRaw as $h) {
    $hourlyByHour[(int) ($h['hour_ts'] ?? 0)] = (int) ($h['n'] ?? 0);
}
$hourly = [];
$startHour = (int) floor(time() / 3600) * 3600 - 23 * 3600;
$hourlyMax = 1;
for ($i = 0; $i < 24; $i++) {
    $ht = $startHour + $i * 3600;
    $n = $hourlyByHour[$ht] ?? 0;
    $hourly[] = ['ts' => $ht, 'n' => $n];
    $hourlyMax = max($hourlyMax, $n);
}

$services = [];
$svcStatus = [];
foreach (['racoon-waf', 'racoon_skyProxy', 'racoon-dashboard', 'cloudflared-racoon', 'cloudflared-clone'] as $unit) {
    $st = wafc_service_status($unit, false);
    if ($st === 'tidak ada') {
        $st = wafc_service_status($unit, true);
    }
    $services[] = ['name' => $unit, 'status' => $st];
    $svcStatus[$unit] = $st;
}

$manifest = wafc_manifest();
$pluginSettings = is_array($manifest['settings'] ?? null) ? $manifest['settings'] : [];
$denyList = array_values(array_map('strval', (array) ($pluginSettings['deny_ips'] ?? [])));
$allowList = array_values(array_map('strval', (array) ($pluginSettings['allow_ips'] ?? [])));
$denyHostList = array_values(array_map('strval', (array) ($pluginSettings['deny_hosts'] ?? [])));
$sites = wafc_load_sites();
$pmStats = $tab === 'monitor' ? pm_snapshot_stats() : [];
$pmSources = $tab === 'monitor' ? pm_target_sources() : [];
$isEn = $lang === 'en';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'restart_waf') {
        wafc_run(['systemctl', '--user', 'restart', 'racoon-waf.service'], 15);
        $back = (string) ($_POST['return_tab'] ?? 'policies');
        wafc_redirect(in_array($back, ['overview', 'events', 'hosts', 'monitor', 'policies', 'skyproxy', 'service', 'telemetry'], true) ? $back : 'policies', 'restarted');
    }
    if (str_starts_with($action, 'pm_')) {
        $allTabs = ['overview', 'events', 'hosts', 'monitor', 'policies', 'skyproxy', 'service', 'telemetry'];
        $back = (string) ($_POST['return_tab'] ?? 'monitor');
        $back = in_array($back, $allTabs, true) ? $back : 'monitor';
        if ($action === 'pm_add') {
            $res = pm_add_target((string) ($_POST['pm_url'] ?? ''));
            wafc_redirect('monitor', $res['ok'] ? 'pm_added' : 'error');
        }
        if ($action === 'pm_remove') {
            wafc_redirect('monitor', pm_remove_target((string) ($_POST['pm_url'] ?? '')) ? 'pm_removed' : 'error');
        }
        if ($action === 'pm_clear') {
            $url = trim((string) ($_POST['pm_url'] ?? ''));
            pm_clear_history($url === '' ? null : $url);
            wafc_redirect('monitor', 'pm_cleared');
        }
        if ($action === 'pm_delete_snapshot') {
            $deleted = pm_delete_snapshot((int) ($_POST['pm_id'] ?? 0), trim((string) ($_POST['pm_url'] ?? '')));
            wafc_redirect('monitor', $deleted > 0 ? 'pm_snapshot_deleted' : 'error');
        }
        if ($action === 'pm_prune') {
            pm_prune_history();
            wafc_redirect('monitor', 'pm_pruned');
        }
        if ($action === 'pm_retention') {
            wafc_redirect('monitor', pm_set_retention((int) ($_POST['pm_keep'] ?? 100)) ? 'pm_saved' : 'error');
        }
        wafc_redirect($back, 'error');
    }
    if ($action === 'site_add') {
        $host = strtolower(trim((string) ($_POST['site_host'] ?? '')));
        $upstream = trim((string) ($_POST['site_upstream'] ?? '')) ?: 'http://127.0.0.1:8099';
        $validHost = (bool) preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $host);
        $validUp = (bool) preg_match('~^https?://[^\s/$.?#].[^\s]*$~', $upstream);
        $exists = false;
        foreach ($sites as $s) {
            if (strtolower((string) ($s['host'] ?? '')) === $host) {
                $exists = true;
            }
        }
        if ($validHost && $validUp && !$exists) {
            $sites[] = ['host' => $host, 'upstream' => $upstream, 'enabled' => true, 'cache' => !empty($_POST['site_cache']), 'created' => date('c')];
            wafc_save_sites($sites);
            wafc_sync_site_routes();
            wafc_redirect('hosts', 'site_saved');
        }
        wafc_redirect('hosts', 'error');
    }
    if ($action === 'site_toggle' || $action === 'site_delete' || $action === 'site_cache') {
        $host = strtolower(trim((string) ($_POST['site_host'] ?? '')));
        $out = [];
        foreach ($sites as $s) {
            if (strtolower((string) ($s['host'] ?? '')) === $host) {
                if ($action === 'site_toggle') {
                    $s['enabled'] = empty($s['enabled']);
                    $out[] = $s;
                } elseif ($action === 'site_cache') {
                    $s['cache'] = !empty($_POST['site_cache']);
                    $out[] = $s;
                }
                continue;
            }
            $out[] = $s;
        }
        wafc_save_sites($out);
        wafc_sync_site_routes();
        wafc_redirect('hosts', $action === 'site_delete' ? 'removed' : 'site_saved');
    }
    if ($action === 'list_add' || $action === 'list_remove') {
        $type = (string) ($_POST['list_type'] ?? '');
        if (!in_array($type, ['deny_ips', 'allow_ips', 'deny_hosts'], true)) {
            wafc_redirect('policies', 'error');
        }
        $value = trim((string) ($_POST['list_value'] ?? ''));
        $m = wafc_manifest();
        $settings = is_array($m['settings'] ?? null) ? $m['settings'] : [];
        $list = array_values(array_map('strval', (array) ($settings[$type] ?? [])));
        if ($action === 'list_add') {
            $valid = false;
            if ($type === 'deny_hosts') {
                $value = strtolower($value);
                $valid = (bool) preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $value);
            } elseif (str_contains($value, '/')) {
                $parts = explode('/', $value);
                $valid = count($parts) === 2 && filter_var($parts[0], FILTER_VALIDATE_IP) !== false && ctype_digit($parts[1]) && (int) $parts[1] <= 128;
            } else {
                $valid = filter_var($value, FILTER_VALIDATE_IP) !== false;
            }
            if ($valid && !in_array($value, $list, true)) {
                $list[] = $value;
            }
            wafc_save_list($type, $list);
            wafc_redirect('policies', $valid ? 'list_saved' : 'error');
        }
        $list = array_values(array_filter($list, static fn ($v): bool => $v !== $value));
        wafc_save_list($type, $list);
        wafc_redirect('policies', 'removed');
    }
    if ($action === 'block_ip') {
        $ip = trim((string) ($_POST['ip'] ?? ''));
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false && !in_array($ip, ['127.0.0.1', '::1'], true)) {
            $m = wafc_manifest();
            $settings = is_array($m['settings'] ?? null) ? $m['settings'] : [];
            $list = array_values(array_map('strval', (array) ($settings['deny_ips'] ?? [])));
            if (!in_array($ip, $list, true)) {
                $list[] = $ip;
            }
            wafc_save_list('deny_ips', $list);
            wafc_redirect('events', 'ip_blocked');
        }
        wafc_redirect('events', 'error');
    }
    wafc_redirect('overview', 'error');
}

$ruleCounts = [];
foreach ($byReason as $row) {
    $ruleCounts[(string) ($row['reason'] ?? '')] = (int) ($row['n'] ?? 0);
}
$ruleInfo = [
    'sqli-union' => t('waf.rule.sqli_union'),
    'sqli-or' => t('waf.rule.sqli_or'),
    'sqli-time' => t('waf.rule.sqli_time'),
    'sqli-schema' => t('waf.rule.sqli_schema'),
    'xss-script-tag' => t('waf.rule.xss_script_tag'),
    'xss-handler' => t('waf.rule.xss_handler'),
    'xss-js-uri' => t('waf.rule.xss_js_uri'),
    'traversal' => t('waf.rule.traversal'),
    'scanner-ua' => t('waf.rule.scanner_ua'),
    'canary-credential-path' => t('waf.rule.canary_credential'),
    'rate_limit' => t('waf.rule.rate_limit'),
];

$skyInstances = [];
$instanceDefs = [
    ['label' => 'racoonwanWAF', 'port' => 18082, 'unit' => 'racoon-waf', 'config' => getenv('WAF_RUNTIME_CONFIG') ?: __DIR__ . '/../../proxy/skyProxy-waf.json'],
    ['label' => 'racoon_skyProxy', 'port' => 18081, 'unit' => 'racoon_skyProxy', 'config' => __DIR__ . '/../../proxy/skyProxy_racoon.json'],
    ['label' => 'skyProxy lab', 'port' => 18080, 'unit' => 'racoon-dashboard', 'config' => __DIR__ . '/../../proxy/skyProxy-lab.local.json'],
];
foreach ($instanceDefs as $def) {
    $routes = [];
    if (is_file($def['config'])) {
        $cfg = json_decode((string) file_get_contents($def['config']), true);
        foreach ((array) ($cfg['routes'] ?? []) as $route) {
            if (!is_array($route)) {
                continue;
            }
            $target = (string) ($route['target'] ?? '-');
            if (str_contains($target, '@')) {
                $scheme = (string) (parse_url($target, PHP_URL_SCHEME) ?: 'http');
                $target = $scheme . '://***@' . (string) (parse_url($target, PHP_URL_HOST) ?: '-');
            }
            $routes[] = [
                'id' => (string) ($route['id'] ?? '-'),
                'host' => (string) ($route['host_exact'] ?? (isset($route['host_suffix']) ? '*.' . $route['host_suffix'] : '-')),
                'path' => (string) ($route['path_prefix'] ?? '/'),
                'target' => $target,
            ];
        }
    }
    $skyInstances[] = $def + ['status' => $svcStatus[$def['unit']] ?? 'tidak ada', 'routes' => $routes];
}

$tabs = [
    'overview' => t('wafdash.tab_overview'),
    'events' => t('wafdash.tab_events'),
    'hosts' => t('wafdash.tab_hosts'),
    'monitor' => t('wafdash.tab_monitor'),
    'policies' => t('wafdash.tab_policies'),
    'skyproxy' => t('wafdash.tab_skyproxy'),
    'service' => t('wafdash.tab_service'),
    'telemetry' => t('wafdash.tab_telemetry'),
];
$tabSubtitles = [
    'overview' => t('wafdash.subtitle'),
    'events' => t('wafdash.events_subtitle'),
    'hosts' => t('wafdash.hosts_subtitle'),
    'monitor' => t('wafdash.monitor_subtitle'),
    'policies' => t('wafdash.policies_subtitle'),
    'skyproxy' => t('wafdash.skyproxy_subtitle'),
    'service' => t('wafdash.service_subtitle'),
    'telemetry' => t('wafdash.telemetry_subtitle'),
];
$wafSvc = (string) ($svcStatus['racoon-waf'] ?? '');
$wafActive = $wafSvc === 'active';
$wafDefinitelyOff = in_array($wafSvc, ['inactive', 'failed', 'activating', 'deactivating'], true);
$wafStateLabel = $wafActive
    ? t('wafdash.status_active')
    : ($wafDefinitelyOff ? t('wafdash.status_inactive') : t('wafdash.status_unknown'));
$wafDotClass = $wafActive ? 'is-on' : ($wafDefinitelyOff ? 'is-off' : 'is-unknown');
?>
<!doctype html>
<html lang="<?= $lang === 'en' ? 'en' : 'id' ?>" data-theme="<?= e($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>racoonwanWAF — <?= e(t('wafdash.console')) ?></title>
<link rel="icon" href="/assets/favicon.svg?v=5" type="image/svg+xml">
<link rel="stylesheet" href="/assets/style.css?v=32">
<link rel="stylesheet" href="/assets/app.css?v=7">
<link rel="stylesheet" href="/assets/theme-v5.css?v=8">
<link rel="stylesheet" href="/assets/waf-console-v2.css?v=6">
<link rel="stylesheet" href="/assets/page-monitor.css?v=2">
</head>
<body>
<div id="racoon-task-loader" class="task-loader" aria-hidden="true"><img class="task-loader-icon" src="/assets/racoonwan-icon.png" alt=""></div>
<noscript><style>.task-loader{display:none!important}</style></noscript>
<div class="wafc-shell">
  <aside class="wafc-side">
    <a class="wafc-brand" href="waf.php">
      <img src="/assets/racoonwan-logo.png" alt="racoonwanWAF">
    </a>
    <div class="wafc-brand-sub">racoonwanWAF · skyProxy_WAF :18082</div>
    <nav class="wafc-nav" aria-label="racoonwanWAF">
      <?php foreach (['overview', 'events', 'hosts', 'monitor', 'policies'] as $key): ?>
        <a class="<?= $tab === $key ? 'active' : '' ?>" href="waf.php?tab=<?= e($key) ?>"><?= e($tabs[$key]) ?></a>
      <?php endforeach; ?>
      <div class="wafc-side-head"><?= e(t('wafdash.side_system')) ?></div>
      <a class="<?= $tab === 'skyproxy' ? 'active' : '' ?>" href="waf.php?tab=skyproxy"><?= e($tabs['skyproxy']) ?></a>
      <a class="<?= $tab === 'service' ? 'active' : '' ?>" href="waf.php?tab=service"><?= e($tabs['service']) ?></a>
      <a class="<?= $tab === 'telemetry' ? 'active' : '' ?>" href="waf.php?tab=telemetry"><?= e($tabs['telemetry']) ?></a>
    </nav>
    <div class="wafc-side-foot">
      <span class="wafc-dot <?= e($wafDotClass) ?>"></span>
      <span>WAF: <?= e($wafStateLabel) ?></span>
      <span class="wafc-side-who"><span class="wafc-who-label"><?= e(t('wafdash.signed_in')) ?></span> <?= e((string) ($user['username'] ?? '')) ?></span>
    </div>
  </aside>

  <div class="wafc-content">
    <header class="wafc-content-head">
      <div>
        <h1><?= e($tabs[$tab] ?? $tab) ?></h1>
        <p class="muted small"><?= e($tabSubtitles[$tab] ?? '') ?></p>
      </div>
      <div class="wafc-head-actions">
        <form method="post" action="logout.php" class="wafc-logout">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <button class="btn ghost small" type="submit"><?= e(t('nav.logout')) ?></button>
        </form>
      </div>
    </header>
<?php $savedCode = (string) ($_GET['saved'] ?? ''); $savedMap = ['site_saved' => t('wafdash.saved_site'), 'list_saved' => t('wafdash.saved_list'), 'removed' => t('wafdash.saved_removed'), 'ip_blocked' => t('wafdash.saved_ip_blocked'), 'restarted' => t('wafdash.saved_restarted'), 'pm_added' => t('monitor.saved_added'), 'pm_removed' => t('monitor.saved_removed'), 'pm_cleared' => t('monitor.saved_cleared'), 'pm_snapshot_deleted' => t('monitor.saved_snapshot_deleted'), 'pm_pruned' => t('monitor.saved_pruned'), 'pm_saved' => t('monitor.saved_retention'), 'error' => t('wafdash.saved_error')]; if (isset($savedMap[$savedCode])): ?>
    <div class="alert <?= $savedCode === 'error' ? 'err' : 'ok' ?>"><?= e($savedMap[$savedCode]) ?></div>
<?php endif; ?>

<?php if ($tab === 'overview'): ?>
    <div class="kpi-row">
      <div class="kpi">
        <div class="kpi-label"><?= e(t('wafdash.kpi_service')) ?></div>
        <div class="kpi-num"><?= e($wafStateLabel) ?></div>
        <div class="kpi-foot">127.0.0.1:18082 · <?= e((string) ($pluginSettings['mode'] ?? '-')) ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label"><?= e(t('wafdash.kpi_total')) ?></div>
        <div class="kpi-num"><?= (int) ($summary['total'] ?? 0) ?></div>
        <div class="kpi-foot"><?= e(t('wafdash.kpi_total_foot')) ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label"><?= e(t('wafdash.kpi_blocks')) ?></div>
        <div class="kpi-num"><?= (int) ($summary['blocks'] ?? 0) ?></div>
        <div class="kpi-foot"><?= !empty($summary['last_ts']) ? e(date('Y-m-d H:i:s', (int) $summary['last_ts'])) : '-' ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label"><?= e(t('wafdash.kpi_allows')) ?></div>
        <div class="kpi-num"><?= (int) ($summary['allows'] ?? 0) ?></div>
        <div class="kpi-foot"><?= e(t('wafdash.kpi_total_foot')) ?></div>
      </div>
    </div>

    <div class="card">
      <h2><?= e(t('wafdash.hourly')) ?></h2>
      <?php if ((int) ($summary['total'] ?? 0) > 0): ?>
        <div class="wafc-chart" role="img" aria-label="<?= e(t('wafdash.hourly')) ?>">
          <?php foreach ($hourly as $h): ?>
            <div class="wafc-bar" title="<?= e(date('m-d H:i', (int) $h['ts'])) ?>: <?= (int) $h['n'] ?>">
              <span style="height:<?= max(2, (int) round((int) $h['n'] * 100 / $hourlyMax)) ?>%"></span>
            </div>
          <?php endforeach; ?>
        </div>
        <p class="muted small"><?= e(t('waf.hourly_total', ['total' => (int) ($summary['total'] ?? 0)])) ?></p>
      <?php else: ?>
        <div class="empty">
          <div class="empty-icon">◍</div>
          <div class="strong"><?= e(t('wafdash.no_decisions')) ?></div>
          <a class="btn ghost small" href="waf.php?tab=events"><?= e(t('wafdash.tab_events')) ?> →</a>
        </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2><?= e(t('wafdash.recent_short')) ?></h2>
      <?php if (!$recent): ?>
        <div class="empty">
          <div class="empty-icon">◍</div>
          <div class="strong"><?= e(t('wafdash.no_decisions')) ?></div>
          <a class="btn ghost small" href="waf.php?tab=events"><?= e(t('wafdash.tab_events')) ?> →</a>
        </div>
      <?php else: ?>
        <table class="tbl">
          <thead><tr><th><?= e(t('waf.col_time')) ?></th><th><?= e(t('waf.col_host')) ?></th><th><?= e(t('waf.col_path')) ?></th><th><?= e(t('waf.col_decision')) ?></th><th><?= e(t('waf.col_reason')) ?></th></tr></thead>
          <tbody>
          <?php foreach (array_slice($recent, 0, 5) as $r): ?>
            <tr>
              <td><?= !empty($r['ts']) ? e(date('Y-m-d H:i:s', (int) $r['ts'])) : '-' ?></td>
              <td><?= e((string) ($r['host'] ?? '-')) ?></td>
              <td style="font-family:var(--mono,monospace);word-break:break-all"><?= e((string) ($r['path'] ?? '-')) ?></td>
              <td><?= e((string) ($r['decision'] ?? '-')) ?></td>
              <td><?= e((string) ($r['reason'] ?? '-')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <p class="muted small"><a href="waf.php?tab=events"><?= e(t('wafdash.tab_events')) ?> →</a></p>
      <?php endif; ?>
    </div>

<?php elseif ($tab === 'events'): ?>
    <div class="card">
      <?php if ($filterDecision !== null || $filterReason !== null): ?>
        <p class="muted small">
          <?= e(t('waf.filter_active')) ?>
          <?php if ($filterDecision !== null): ?>decision = <?= e($filterDecision) ?> <?php endif; ?>
          <?php if ($filterReason !== null): ?>reason = <?= e($filterReason) ?> <?php endif; ?>
          · <a href="waf.php?tab=events"><?= e(t('waf.filter_reset')) ?></a>
        </p>
      <?php endif; ?>
      <?php if (!$recent): ?>
        <p class="muted"><?= e(t('wafdash.no_decisions')) ?></p>
      <?php else: ?>
        <table class="tbl">
          <thead><tr><th><?= e(t('waf.col_time')) ?></th><th><?= e(t('waf.col_host')) ?></th><th><?= e(t('waf.col_path')) ?></th><th><?= e(t('waf.col_ip_masked')) ?></th><th><?= e(t('waf.col_decision')) ?></th><th><?= e(t('waf.col_reason')) ?></th><th><?= e(t('wafdash.col_action')) ?></th></tr></thead>
          <tbody>
          <?php foreach ($recent as $r): ?>
            <tr>
              <td><?= !empty($r['ts']) ? e(date('Y-m-d H:i:s', (int) $r['ts'])) : '-' ?></td>
              <td><?= e((string) ($r['host'] ?? '-')) ?></td>
              <td style="font-family:var(--mono,monospace);word-break:break-all"><?= e((string) ($r['path'] ?? '-')) ?></td>
              <td style="font-family:var(--mono,monospace)"><?= e((string) ($r['ip'] ?? '-')) ?></td>
              <td><?= e((string) ($r['decision'] ?? '-')) ?></td>
              <td><a href="waf.php?tab=events&decision=block&reason=<?= e(rawurlencode((string) ($r['reason'] ?? ''))) ?>"><?= e((string) ($r['reason'] ?? '-')) ?></a></td>
              <td>
                <?php $rowIp = trim((string) ($r['ip'] ?? '')); if ($rowIp !== '' && $rowIp !== '-' && !in_array($rowIp, ['127.0.0.1', '::1', 'unknown'], true)): ?>
                <form method="post" style="margin:0">
                  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="action" value="block_ip">
                  <input type="hidden" name="ip" value="<?= e($rowIp) ?>">
                  <button class="btn ghost small wafc-btn-danger" type="submit"><?= e(t('wafdash.block_ip_btn')) ?></button>
                </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2><?= e(t('wafdash.by_reason')) ?></h2>
      <?php if (!$byReason): ?>
        <p class="muted"><?= e(t('wafdash.no_decisions')) ?></p>
      <?php else: ?>
        <table class="tbl">
          <thead><tr><th><?= e(t('waf.col_reason')) ?></th><th><?= e(t('waf.col_count')) ?></th></tr></thead>
          <tbody>
          <?php foreach ($byReason as $row): ?>
            <tr><td><?= e((string) ($row['reason'] ?? '-')) ?></td><td><?= (int) ($row['n'] ?? 0) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
      <h2 style="margin-top:18px"><?= e(t('wafdash.by_ip')) ?></h2>
      <?php if (!$byIp): ?>
        <p class="muted"><?= e(t('wafdash.no_decisions')) ?></p>
      <?php else: ?>
        <table class="tbl">
          <thead><tr><th><?= e(t('waf.col_ip_masked')) ?></th><th><?= e(t('waf.col_count')) ?></th><th><?= e(t('wafdash.col_action')) ?></th></tr></thead>
          <tbody>
          <?php foreach ($byIp as $row): ?>
            <tr>
              <td style="font-family:var(--mono,monospace)"><?= e((string) ($row['ip'] ?? '-')) ?></td>
              <td><?= (int) ($row['n'] ?? 0) ?></td>
              <td>
                <?php $rowIp = trim((string) ($row['ip'] ?? '')); if ($rowIp !== '' && $rowIp !== '-' && !in_array($rowIp, ['127.0.0.1', '::1', 'unknown'], true)): ?>
                <form method="post" style="margin:0">
                  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="action" value="block_ip">
                  <input type="hidden" name="ip" value="<?= e($rowIp) ?>">
                  <button class="btn ghost small wafc-btn-danger" type="submit"><?= e(t('wafdash.block_ip_btn')) ?></button>
                </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

<?php elseif ($tab === 'hosts'): ?>
    <?php $wafRoutes = $skyInstances[0]['routes'] ?? []; ?>
    <div class="card">
      <h2><?= e(t('wafdash.sites_title')) ?></h2>
      <p class="muted small"><?= e(t('wafdash.restart_note')) ?></p>
      <table class="tbl">
        <thead><tr><th><?= e(t('waf.col_host')) ?></th><th><?= e(t('wafdash.col_upstream')) ?></th><th><?= e(t('wafdash.col_cache')) ?></th><th><?= e(t('wafdash.col_decisions')) ?></th><th><?= e(t('wafdash.kpi_blocks')) ?></th><th><?= e(t('wafdash.col_action')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($sites as $site): ?>
          <?php $h = strtolower((string) ($site['host'] ?? '')); ?>
          <tr>
            <td style="font-family:var(--mono,monospace)"><?= e($h) ?><?= empty($site['enabled']) ? ' <span class="muted small">(off)</span>' : '' ?></td>
            <td style="font-family:var(--mono,monospace)"><?= e((string) ($site['upstream'] ?? '-')) ?></td>
            <td><?= !empty($site['cache']) ? '✓' : '—' ?></td>
            <td><?= (int) ($byHostMap[$h]['n'] ?? 0) ?></td>
            <td><?= (int) ($byHostMap[$h]['blocks'] ?? 0) ?></td>
            <td>
              <form method="post" class="wafc-inline-form" style="margin:0">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="site_toggle">
                <input type="hidden" name="site_host" value="<?= e($h) ?>">
                <button class="btn ghost small" type="submit"><?= !empty($site['enabled']) ? e(t('wafdash.deactivate')) : e(t('wafdash.activate')) ?></button>
              </form>
              <form method="post" class="wafc-inline-form" style="margin:0">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="site_cache">
                <input type="hidden" name="site_host" value="<?= e($h) ?>">
                <input type="hidden" name="site_cache" value="<?= !empty($site['cache']) ? '0' : '1' ?>">
                <button class="btn ghost small" type="submit"><?= e(t('wafdash.col_cache')) ?>: <?= !empty($site['cache']) ? 'ON' : 'OFF' ?></button>
              </form>
              <form method="post" class="wafc-inline-form" style="margin:0">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="site_delete">
                <input type="hidden" name="site_host" value="<?= e($h) ?>">
                <button class="btn ghost small wafc-btn-danger" type="submit"><?= e(t('wafdash.remove_btn')) ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php foreach ($wafRoutes as $route): ?>
          <?php if (str_starts_with((string) ($route['id'] ?? ''), 'site-')) continue; ?>
          <?php $h = (string) ($route['host'] ?? '-'); ?>
          <tr>
            <td style="font-family:var(--mono,monospace)"><?= e((string) ($route['id'] ?? '-')) ?>: <?= e($h) ?></td>
            <td style="font-family:var(--mono,monospace)"><?= e((string) ($route['target'] ?? '-')) ?></td>
            <td>—</td>
            <td><?= (int) ($byHostMap[$h]['n'] ?? 0) ?></td>
            <td><?= (int) ($byHostMap[$h]['blocks'] ?? 0) ?></td>
            <td><span class="wafc-pill"><?= e(t('wafdash.builtin')) ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="muted small"><?= e(t('wafdash.hosts_note')) ?></p>
    </div>

    <div class="card">
      <h2><?= e(t('wafdash.site_add')) ?></h2>
      <form method="post" class="wafc-inline-form">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="site_add">
        <input type="text" name="site_host" required placeholder="<?= e(t('wafdash.site_host_ph')) ?>" style="font-family:var(--mono,monospace)">
        <input type="text" name="site_upstream" placeholder="http://127.0.0.1:8099" style="font-family:var(--mono,monospace)">
        <label class="wafc-check"><input type="checkbox" name="site_cache" value="1"> <?= e(t('wafdash.col_cache')) ?></label>
        <button class="btn small" type="submit"><?= e(t('wafdash.site_add')) ?></button>
      </form>
      <form method="post" class="wafc-inline-form" style="margin-top:14px">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="restart_waf">
        <input type="hidden" name="return_tab" value="hosts">
        <button class="btn ghost small" type="submit"><?= e(t('wafdash.restart_btn')) ?></button>
      </form>
    </div>

<?php elseif ($tab === 'monitor'): ?>
    <?php
      $pmCfg = pm_load_config();
      $pmActive = array_values(array_unique(array_map('strval', (array) ($pmCfg['targets'] ?? []))));
      $pmLatestMap = [];
      foreach ((array) ($pmStats['latest'] ?? []) as $row) {
          $pmLatestMap[(string) ($row['url'] ?? '')] = $row;
      }
      $pmCsrf = e(csrf_token());
    ?>
    <div class="kpi-row">
      <div class="kpi"><div class="kpi-label"><?= e(t('monitor.active_targets')) ?></div><div class="kpi-num"><?= count($pmActive) ?></div></div>
      <div class="kpi"><div class="kpi-label"><?= e(t('monitor.snapshots')) ?></div><div class="kpi-num"><?= (int) ($pmStats['snapshots'] ?? 0) ?></div><div class="kpi-foot"><?= e(t('monitor.retention')) ?>: <?= (int) ($pmStats['history_per_target'] ?? 100) ?>/target</div></div>
      <div class="kpi"><div class="kpi-label"><?= e(t('monitor.changes')) ?></div><div class="kpi-num"><?= (int) ($pmStats['changes'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-label"><?= e(t('monitor.db_size')) ?></div><div class="kpi-num"><?= number_format(((int) ($pmStats['bytes'] ?? 0)) / 1024, 1) ?> KB</div></div>
    </div>

    <?php if (!empty($pmStats['error'])): ?>
      <div class="alert err"><?= e((string) $pmStats['error']) ?> — <code>python3 ops/page_monitor.py init</code></div>
    <?php endif; ?>

    <div class="card">
      <h2><?= e(t('monitor.add_title')) ?></h2>
      <p class="muted small"><?= e(t('monitor.add_hint')) ?></p>
      <form method="post" class="wafc-inline-form">
        <input type="hidden" name="csrf" value="<?= $pmCsrf ?>">
        <input type="hidden" name="action" value="pm_add">
        <input class="input" type="text" name="pm_url" list="pm-candidate-list" placeholder="<?= e(t('monitor.url_placeholder')) ?>" required maxlength="512">
        <datalist id="pm-candidate-list">
          <?php foreach ($pmSources as $src): ?><option value="<?= e((string) $src['url']) ?>"></option><?php endforeach; ?>
        </datalist>
        <button class="btn small" type="submit"><?= e(t('monitor.add_btn')) ?></button>
      </form>
      <?php if ($pmSources !== []): ?>
        <p class="muted small" style="margin-top:10px"><?= e(t('monitor.history_sources')) ?></p>
        <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:6px">
          <?php foreach (array_slice($pmSources, 0, 40) as $src): ?>
            <?php $inConfig = in_array((string) $src['url'], $pmActive, true); ?>
            <?php if ($inConfig) continue; ?>
            <form method="post" class="wafc-inline-form" style="margin:0">
              <input type="hidden" name="csrf" value="<?= $pmCsrf ?>">
              <input type="hidden" name="action" value="pm_add">
              <input type="hidden" name="pm_url" value="<?= e((string) $src['url']) ?>">
              <button class="btn ghost small" type="submit" title="<?= e(implode(', ', array_map(fn ($s) => t('monitor.source_' . $s), (array) $src['sources']))) ?>">
                + <?= e((string) $src['url']) ?> <span class="muted small">(<?= e(implode(', ', array_map(fn ($s) => t('monitor.source_' . $s), (array) $src['sources']))) ?> · <?= (int) $src['count'] ?>)</span>
              </button>
            </form>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2><?= e(t('monitor.target_list')) ?></h2>
      <?php if (empty($pmActive)): ?>
        <div class="empty">
          <div class="empty-icon">◍</div>
          <div class="strong"><?= e(t('monitor.active_targets')) ?></div>
          <p class="muted small"><?= e(t('monitor.empty')) ?></p>
        </div>
      <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr>
            <th><?= e(t('monitor.col_target')) ?></th>
            <th><?= e(t('monitor.status')) ?></th>
            <th><?= e(t('monitor.similarity')) ?></th>
            <th><?= e(t('monitor.last_check')) ?></th>
            <th><?= e(t('monitor.error')) ?></th>
            <th><?= e(t('monitor.col_actions')) ?></th>
          </tr></thead>
          <tbody>
          <?php foreach ($pmActive as $url): ?>
            <?php
              $row = $pmLatestMap[$url] ?? [];
              $state = $row !== [] ? monitor_state_label($row, $isEn) : ($isEn ? 'Pending' : 'Menunggu');
              $isChanged = (int) ($row['changed'] ?? 0) === 1 && (int) ($row['challenge'] ?? 0) !== 1;
              $isBad = ($row['error'] ?? '') !== '' || (int) ($row['challenge'] ?? 0) === 1;
            ?>
            <tr>
              <td class="mono-small"><?= e($url) ?></td>
              <td><span class="pill <?= $isChanged ? 'pill-warn' : ($isBad ? 'pill-bad' : '') ?>"><?= e($state) ?></span></td>
              <td><?= e(monitor_similarity($row['similarity'] ?? null)) ?></td>
              <td class="small"><?= e((string) ($row['ts'] ?? '—')) ?></td>
              <td class="small muted"><?= e((string) ($row['error'] ?? '')) ?></td>
              <td>
                <form method="post" class="wafc-inline-form" style="margin:0" data-confirm="<?= e(t('monitor.clear_confirm')) ?>">
                  <input type="hidden" name="csrf" value="<?= $pmCsrf ?>">
                  <input type="hidden" name="action" value="pm_clear">
                  <input type="hidden" name="pm_url" value="<?= e($url) ?>">
                  <button class="btn ghost small" type="submit"><?= e(t('monitor.btn_clear_history')) ?></button>
                </form>
                <form method="post" class="wafc-inline-form" style="margin:0" data-confirm="<?= e(t('monitor.remove_confirm')) ?>">
                  <input type="hidden" name="csrf" value="<?= $pmCsrf ?>">
                  <input type="hidden" name="action" value="pm_remove">
                  <input type="hidden" name="pm_url" value="<?= e($url) ?>">
                  <button class="btn ghost small wafc-btn-danger" type="submit"><?= e(t('monitor.btn_remove_permanent')) ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2><?= e(t('monitor.maintenance_title')) ?></h2>
      <p class="muted small"><?= e(t('monitor.run_hint')) ?></p>
      <form method="post" class="wafc-inline-form">
        <input type="hidden" name="csrf" value="<?= $pmCsrf ?>">
        <input type="hidden" name="action" value="pm_retention">
        <label class="small muted" for="pm_keep"><?= e(t('monitor.keep_label')) ?></label>
        <input class="input" id="pm_keep" style="width:90px" type="number" name="pm_keep" min="1" max="1000" value="<?= (int) ($pmStats['history_per_target'] ?? 100) ?>">
        <button class="btn small" type="submit"><?= e(t('monitor.btn_save_retention')) ?></button>
      </form>
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
        <form method="post" class="wafc-inline-form" style="margin:0">
          <input type="hidden" name="csrf" value="<?= $pmCsrf ?>">
          <input type="hidden" name="action" value="pm_prune">
          <button class="btn ghost small" type="submit"><?= e(t('monitor.btn_prune')) ?></button>
        </form>
        <form method="post" class="wafc-inline-form" style="margin:0" data-confirm="<?= e(t('monitor.clear_all_confirm')) ?>">
          <input type="hidden" name="csrf" value="<?= $pmCsrf ?>">
          <input type="hidden" name="action" value="pm_clear">
          <input type="hidden" name="pm_url" value="all">
          <button class="btn ghost small wafc-btn-danger" type="submit"><?= e(t('monitor.btn_clear_all')) ?></button>
        </form>
      </div>
    </div>

    <div class="card">
      <h2><?= e(t('monitor.recent_changes')) ?></h2>
      <?php if (empty($pmStats['changes_rows'])): ?>
        <div class="empty">
          <div class="empty-icon">◍</div>
          <div class="strong"><?= e(t('monitor.no_changes')) ?></div>
        </div>
      <?php else: ?>
        <div class="changes-list">
          <?php foreach ($pmStats['changes_rows'] as $row): ?>
            <?php $samples = monitor_samples($row['diff_samples'] ?? null); ?>
            <div class="change-item">
              <div class="change-head">
                <span class="pill pill-warn"><?= e(t('monitor.changed')) ?></span>
                <span class="mono-small"><?= e((string) ($row['url'] ?? '')) ?></span>
                <span class="muted small"><?= e((string) ($row['ts'] ?? '')) ?></span>
                <span class="muted small"><?= e(t('monitor.similarity')) ?> <?= e(monitor_similarity($row['similarity'] ?? null)) ?></span>
              </div>
              <?php if ($samples['added'] || $samples['removed']): ?>
                <div class="change-samples">
                  <?php foreach ($samples['added'] as $sample): ?><div class="sample-add">+ <?= e((string) $sample) ?></div><?php endforeach; ?>
                  <?php foreach ($samples['removed'] as $sample): ?><div class="sample-remove">- <?= e((string) $sample) ?></div><?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2><?= e(t('monitor.recent')) ?> · <?= e(t('monitor.samples')) ?></h2>
      <?php if (empty($pmStats['history_rows'])): ?>
        <div class="empty">
          <div class="empty-icon">◍</div>
          <div class="strong"><?= e(t('monitor.snapshots')) ?></div>
          <p class="muted small"><?= e(t('monitor.empty')) ?></p>
        </div>
      <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Waktu</th><th>URL</th><th><?= e(t('monitor.status')) ?></th><th><?= e(t('monitor.similarity')) ?></th><th><?= e(t('monitor.changed')) ?></th><th><?= e(t('monitor.col_actions')) ?></th></tr></thead>
          <tbody>
          <?php foreach ((array) ($pmStats['history_rows'] ?? []) as $row): ?>
            <?php $changed = (int) ($row['changed'] ?? 0) === 1 && (int) ($row['challenge'] ?? 0) !== 1; ?>
            <tr>
              <td class="small"><?= e((string) ($row['ts'] ?? '')) ?></td>
              <td class="mono-small"><?= e((string) ($row['url'] ?? '')) ?></td>
              <td class="small"><?= e((string) ($row['status'] ?? '-')) ?></td>
              <td><?= e(monitor_similarity($row['similarity'] ?? null)) ?></td>
              <td class="small"><?= $changed ? '<span class="pill pill-warn">' . e(t('monitor.changed')) . '</span>' : e(monitor_state_label($row, $isEn)) ?></td>
              <td class="small">
                <form method="post" class="wafc-inline-form" style="margin:0" data-confirm="<?= e(t('monitor.delete_snapshot_confirm')) ?>">
                  <input type="hidden" name="csrf" value="<?= $pmCsrf ?>">
                  <input type="hidden" name="action" value="pm_delete_snapshot">
                  <input type="hidden" name="pm_id" value="<?= (int) ($row['id'] ?? 0) ?>">
                  <input type="hidden" name="pm_url" value="<?= e((string) ($row['url'] ?? '')) ?>">
                  <button class="btn ghost small wafc-btn-danger" type="submit"><?= e(t('monitor.btn_delete_snapshot')) ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

<?php elseif ($tab === 'policies'): ?>
    <div class="card">
      <p class="muted small"><?= e(t('wafdash.policies_note', ['mode' => (string) ($pluginSettings['mode'] ?? '-'), 'status' => (string) ($pluginSettings['block_status'] ?? '-')])) ?></p>
      <table class="tbl">
        <thead><tr><th><?= e(t('wafdash.col_rule')) ?></th><th><?= e(t('wafdash.col_rule_desc')) ?></th><th><?= e(t('waf.col_count')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($ruleInfo as $ruleName => $ruleDesc): ?>
          <tr>
            <td style="font-family:var(--mono,monospace)"><?= e($ruleName) ?></td>
            <td><?= e($ruleDesc) ?></td>
            <td><?= (int) ($ruleCounts[$ruleName] ?? 0) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="muted small" style="margin-top:12px">
        <?= e(t('wafdash.exclude_note')) ?>
        <span style="font-family:var(--mono,monospace)"><?= e(implode(', ', array_map(static fn ($v): string => (string) $v, (array) ($pluginSettings['exclude_paths'] ?? [])))) ?></span>
        · <?= e(t('wafdash.rate_note', ['max' => (string) ($pluginSettings['rate_max'] ?? '-'), 'window' => (string) ($pluginSettings['rate_window'] ?? '-')])) ?>
      </p>
    </div>

    <div class="card">
      <h2><?= e(t('wafdash.lists_title')) ?></h2>
      <p class="muted small"><?= e(t('wafdash.restart_note')) ?></p>
      <?php foreach ([['deny_ips', t('wafdash.list_deny_ip'), $denyList], ['allow_ips', t('wafdash.list_allow_ip'), $allowList], ['deny_hosts', t('wafdash.list_deny_host'), $denyHostList]] as [$lt, $llabel, $items]): ?>
        <h3 style="margin:16px 0 6px"><?= e($llabel) ?></h3>
        <?php if (!$items): ?>
          <p class="muted small">—</p>
        <?php else: ?>
          <ul class="wafc-list">
          <?php foreach ($items as $item): ?>
            <li><span><?= e((string) $item) ?></span><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="list_remove"><input type="hidden" name="list_type" value="<?= e($lt) ?>"><input type="hidden" name="list_value" value="<?= e((string) $item) ?>"><button class="btn ghost small wafc-btn-danger" type="submit"><?= e(t('wafdash.remove_btn')) ?></button></form></li>
          <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <form method="post" class="wafc-inline-form">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="list_add">
          <input type="hidden" name="list_type" value="<?= e($lt) ?>">
          <input type="text" name="list_value" required placeholder="<?= e($lt === 'deny_hosts' ? 'domain' : '203.0.113.10') ?>" style="font-family:var(--mono,monospace)">
          <button class="btn ghost small" type="submit"><?= e(t('wafdash.add_btn')) ?></button>
        </form>
      <?php endforeach; ?>
      <form method="post" class="wafc-inline-form" style="margin-top:14px">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="restart_waf">
        <input type="hidden" name="return_tab" value="policies">
        <button class="btn small" type="submit"><?= e(t('wafdash.restart_btn')) ?></button>
      </form>
    </div>

<?php elseif ($tab === 'skyproxy'): ?>
    <?php foreach ($skyInstances as $inst): ?>
      <div class="card">
        <div class="wafc-inst-head">
          <h2 style="margin:0"><?= e((string) $inst['label']) ?></h2>
          <span class="wafc-pill <?= ($inst['status'] ?? '') === 'active' ? 'is-active' : 'is-inactive' ?>"><?= ($inst['status'] ?? '') === 'active' ? e(t('wafdash.status_active')) : e((string) ($inst['status'] ?? '-')) ?></span>
        </div>
        <p class="muted small" style="font-family:var(--mono,monospace)">127.0.0.1:<?= (int) $inst['port'] ?> · <?= e((string) $inst['unit']) ?> · <?= count($inst['routes']) ?> route(s)</p>
        <table class="tbl">
          <thead><tr><th>Route</th><th><?= e(t('waf.col_host')) ?></th><th>Path</th><th>Target</th></tr></thead>
          <tbody>
          <?php foreach ($inst['routes'] as $route): ?>
            <tr>
              <td style="font-family:var(--mono,monospace)"><?= e((string) ($route['id'] ?? '-')) ?></td>
              <td style="font-family:var(--mono,monospace)"><?= e((string) ($route['host'] ?? '-')) ?></td>
              <td style="font-family:var(--mono,monospace)"><?= e((string) ($route['path'] ?? '/')) ?></td>
              <td style="font-family:var(--mono,monospace)"><?= e((string) ($route['target'] ?? '-')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endforeach; ?>

<?php elseif ($tab === 'telemetry'): ?>
<style>
.kpi-ic{display:inline-flex;width:34px;height:34px;align-items:center;justify-content:center;border-radius:10px;background:var(--card-2,var(--card));border:1px solid var(--line,#26334d);margin-bottom:10px;color:var(--accent,#38bdf8)}
.kpi-ic svg{width:18px;height:18px}
.kpi-ic img{width:100%;height:100%;object-fit:contain;border-radius:9px;filter:hue-rotate(-6deg);transition:filter .35s ease}
html[data-theme="dracula"] .kpi-ic img{filter:hue-rotate(42deg)}
html[data-theme="ares"] .kpi-ic img{filter:hue-rotate(167deg)}
html[data-theme="racoon"] .kpi-ic img{filter:hue-rotate(16deg)}
.kpi-brandcard{display:flex;align-items:center;justify-content:center;padding:18px}
.kpi-brandcard img{height:64px;width:auto;max-width:100%;object-fit:contain;filter:hue-rotate(-6deg);transition:filter .35s ease}
html[data-theme="dracula"] .kpi-brandcard img{filter:hue-rotate(42deg)}
html[data-theme="ares"] .kpi-brandcard img{filter:hue-rotate(167deg)}
html[data-theme="racoon"] .kpi-brandcard img{filter:hue-rotate(16deg)}
@media (min-width:941px){.kpi-brandcard{grid-column:span 3}}
@media (max-width:560px){.kpi-brandcard img{height:44px}}
.hourly-chart{width:100%;height:auto;display:block}
.hour-axis{stroke:var(--line,#26334d);stroke-width:1}
.hour-col rect{fill:var(--color-accent,var(--accent,#38bdf8));opacity:.55;transition:opacity .15s ease}
.hour-col.is-zero rect{fill:var(--line,#26334d);opacity:1}
.hour-col.is-peak rect{opacity:1}
.hour-col:hover rect,.hour-col:focus rect{opacity:1}
.hour-val{font-size:11px;font-weight:700;fill:var(--text,#e6e8ec);text-anchor:middle}
.hour-tick{font-size:10px;fill:var(--muted,#8b93a1);text-anchor:middle;font-family:var(--mono,monospace)}
.hourly-table{margin-top:10px}
.hourly-table summary{cursor:pointer;color:var(--muted);font-size:13px}
a.kpi-link{text-decoration:none;color:inherit;transition:border-color .15s ease,transform .15s ease}
a.kpi-link:hover,a.kpi-link:focus-visible{border-color:var(--accent,#38bdf8);transform:translateY(-2px)}
a.kpi-link:hover .kpi-go,a.kpi-link:focus-visible .kpi-go{color:var(--accent,#38bdf8)}
.kpi-go{position:absolute;top:10px;right:12px;color:var(--muted,#8b93a1);font-size:14px;line-height:1}
#waf-containers{scroll-margin-top:96px}
</style>
<?php
  $riskRows = wafc_sqlite_json("SELECT coalesce(sum(CASE WHEN decision = 'block' AND reason IN ('rate_limit', 'scanner-ua') THEN 1 ELSE 0 END), 0) AS risk3 FROM decisions");
  $risk3 = (int) ($riskRows[0]['risk3'] ?? 0);
  $topPaths = wafc_sqlite_json("SELECT path, count(*) AS n FROM decisions WHERE decision = 'block' GROUP BY path ORDER BY n DESC LIMIT 10");
  $containersActive = count(array_filter($services, static fn ($c): bool => ($c['status'] ?? '') === 'active'));
  $flowsTotal = null;
  $flowsPath = __DIR__ . '/../../racoon-data/skyproxy-flows-lab.sqlite3';
  if (is_file($flowsPath)) {
      $flows = wafc_sqlite_query($flowsPath, 'SELECT count(*) AS n FROM flows');
      if ($flows !== [] && isset($flows[0]['n'])) {
          $flowsTotal = (int) $flows[0]['n'];
      }
  }
  // Host telemetry dari konfigurasi instalasi ini (bukan daftar hardcoded).
  $cfHosts = [];
  $appHost = strtolower((string) (parse_url((string) (defined('APP_URL') ? APP_URL : ''), PHP_URL_HOST) ?: ''));
  if ($appHost !== '' && !in_array($appHost, ['localhost', '127.0.0.1', '::1'], true)) {
      $cfHosts[] = $appHost;
  }
  foreach (wafc_load_sites() as $site) {
      $h = strtolower(trim((string) ($site['host'] ?? '')));
      if ($h !== '' && !in_array($h, $cfHosts, true)) {
          $cfHosts[] = $h;
      }
  }
  $reqHost = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
  if ($reqHost !== '' && !in_array($reqHost, ['localhost', '127.0.0.1', '::1'], true) && !in_array($reqHost, $cfHosts, true)) {
      $cfHosts[] = $reqHost;
  }
  $cfHosts = array_values(array_slice(array_unique($cfHosts), 0, 12));
  $probes = [];
  foreach ($cfHosts as $cfHost) {
      $probes[] = waf_probe_url('https://' . $cfHost . '/');
  }
  $cfConfig = waf_cf_config();
  $cfConfigured = $cfConfig['token'] !== '';
  $cfError = '';
  // true bila GraphQL mengembalikan error (mis. token belum punya
  // permission zone.analytics.read untuk dataset firewallEventsAdaptive).
  // Ini bukan error fatal — dashboard hanya menampilkan info.
  $cfEventsSkip = false;
  $cfAgg = [];
  foreach ($cfHosts as $cfHost) {
      $cfAgg[$cfHost] = ['total' => 0, 'blocked' => 0, 'paths' => []];
  }
  $cfZoneName = (string) ($cfConfig['zone_name'] ?? '');
  $cfZoneCandidates = [];
  if ($cfZoneName !== '') {
      $cfZoneCandidates[] = strtolower(trim($cfZoneName));
  } elseif ($cfHosts !== []) {
      $h0 = strtolower(trim($cfHosts[0]));
      if ($h0 !== '') {
          $cfZoneCandidates[] = $h0; // host penuh
          $parts = array_values(array_filter(explode('.', $h0), static fn($p) => $p !== ''));
          // fallback: buang label kiri satu per satu, tapi jangan sampai <2 label
          for ($i = 1; $i <= count($parts) - 2; $i++) {
              $cand = implode('.', array_slice($parts, $i));
              if ($cand !== '' && !in_array($cand, $cfZoneCandidates, true)) {
                  $cfZoneCandidates[] = $cand;
              }
          }
      }
  }
  $cfZoneName = $cfZoneCandidates[0] ?? '';
  if ($cfConfigured && $cfHosts !== []) {
      $zoneId = $cfConfig['zone_id'];
      if ($zoneId === '') {
          $lastStatus = 0;
          $lastDetail = t('waf.cf_error_default');
          if ($cfZoneCandidates === []) {
              $cfError = 'CF_ZONE_ID/CF_ZONE_NAME belum dikonfigurasi.';
          } else {
              foreach ($cfZoneCandidates as $cand) {
                  $zoneResp = waf_cf_get('https://api.cloudflare.com/client/v4/zones?name=' . rawurlencode($cand), $cfConfig['token']);
                  $lastStatus = (int) ($zoneResp['status'] ?? 0);
                  $zoneId = (string) (($zoneResp['data']['result'][0]['id'] ?? '') ?: '');
                  $cfZoneName = $cand;
                  if ($zoneId !== '') {
                      break;
                  }
                  $lastDetail = waf_cf_error_text($zoneResp['data'] ?? []);
                  $result = $zoneResp['data']['result'] ?? null;
                  if (is_array($result) && $result === [] && $lastDetail === t('waf.cf_error_default')) {
                      $lastDetail = t('waf.cf_empty_zone');
                  }
              }
              if ($zoneId === '') {
                  $cfError = t('waf.cf_zone_missing', [
                      'zone' => $cfZoneName,
                      'http' => (string) $lastStatus,
                      'detail' => $lastDetail,
                  ]);
              }
          }
      }
      if ($zoneId !== '' && $cfError === '') {
          $since = gmdate('Y-m-d\TH:i:s\Z', time() - 86400);
          $until = gmdate('Y-m-d\TH:i:s\Z');
          // Endpoint REST /zones/{id}/firewall/events sudah dihapus
          // Cloudflare ("No route for that URI"); penggantinya GraphQL
          // Analytics API dataset firewallEventsAdaptive.
          $graphqlQuery = 'query($zoneTag:String!,$filter:FirewallEventsAdaptiveFilter_InputObject)'
              . '{viewer{zones(filter:{zoneTag:$zoneTag}){firewallEventsAdaptive(filter:$filter,limit:1000,orderBy:[datetime_DESC])'
              . '{datetime action source clientIP clientRequestHTTPHost clientRequestPath clientRequestQuery rayName userAgent clientCountryName clientAsn}}}}';
          $eventsResp = waf_cf_post_json('https://api.cloudflare.com/client/v4/graphql', $cfConfig['token'], [
              'query' => $graphqlQuery,
              'variables' => [
                  'zoneTag' => $zoneId,
                  'filter' => ['datetime_geq' => $since, 'datetime_leq' => $until],
              ],
          ]);
          $events = $eventsResp['data']['data']['viewer']['zones'][0]['firewallEventsAdaptive'] ?? null;
          if (!is_array($events)) {
              $respErrs = $eventsResp['errors'] ?? [];
              if ($respErrs !== []) {
                  // GraphQL mengembalikan error authz (token belum punya
                  // permission untuk dataset ini). Bukan fatal.
                  $cfEventsSkip = true;
              } else {
                  $cfError = t('waf.cf_events_unreadable', ['detail' => waf_cf_error_text($eventsResp['data'] ?? [])]);
              }
          } else {
              foreach ($events as $event) {
                  $host = strtolower((string) ($event['clientRequestHTTPHost'] ?? $event['request']['host'] ?? $event['host'] ?? ''));
                  if (!isset($cfAgg[$host])) {
                      continue;
                  }
                  $cfAgg[$host]['total']++;
                  $action = strtolower((string) ($event['action'] ?? $event['action_taken'] ?? $event['source'] ?? ''));
                  if (str_contains($action, 'block') || str_contains($action, 'deny') || str_contains($action, 'challenge')) {
                      $cfAgg[$host]['blocked']++;
                  }
                  $path = (string) ($event['clientRequestPath'] ?? $event['request']['path'] ?? $event['requestPath'] ?? $event['path'] ?? $event['url'] ?? '-');
                  $cfAgg[$host]['paths'][$path] = ($cfAgg[$host]['paths'][$path] ?? 0) + 1;
              }
          }
      }
  }
  $hourlyTotal = 0;
  $peakIdx = -1;
  $peakN = 0;
  foreach ($hourly as $hi => $h) {
      $n = (int) ($h['n'] ?? 0);
      $hourlyTotal += $n;
      if ($n > $peakN) { $peakN = $n; $peakIdx = $hi; }
  }
  $hourlySummary = t('waf.hourly_total', ['total' => $hourlyTotal]);
  $hourlySummary .= ($peakIdx >= 0 && $peakN > 0)
      ? ' ' . t('waf.hourly_peak', ['hour' => date('m-d H:i', (int) $hourly[$peakIdx]['ts']), 'count' => $peakN])
      : ' ' . t('waf.hourly_peak_none');
?>
<div class="kpi-row">
  <a class="kpi kpi-link" href="waf.php?tab=events">
    <span class="kpi-go" aria-hidden="true">↗</span>
    <span class="kpi-ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/></svg></span>
    <div class="kpi-label"><?= e(t('waf.kpi_events')) ?></div>
    <div class="kpi-num"><?= (int) ($summary['total'] ?? 0) ?></div>
    <div class="kpi-foot">racoonwan-waf decisions</div>
  </a>
  <a class="kpi kpi-link" href="waf.php?tab=events&amp;decision=block">
    <span class="kpi-go" aria-hidden="true">↗</span>
    <span class="kpi-ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></span>
    <div class="kpi-label"><?= e(t('waf.kpi_action1')) ?></div>
    <div class="kpi-num"><?= (int) ($summary['blocks'] ?? 0) ?></div>
    <div class="kpi-foot"><?= e(t('waf.kpi_action1_foot')) ?></div>
  </a>
  <a class="kpi kpi-link" href="waf.php?tab=events&amp;decision=block">
    <span class="kpi-go" aria-hidden="true">↗</span>
    <span class="kpi-ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
    <div class="kpi-label"><?= e(t('waf.kpi_risk')) ?></div>
    <div class="kpi-num"><?= (int) $risk3 ?></div>
    <div class="kpi-foot"><?= !empty($summary['last_ts']) ? e(date('Y-m-d H:i:s', (int) $summary['last_ts'])) : '-' ?></div>
  </a>
  <a class="kpi kpi-link" href="#waf-containers">
    <span class="kpi-go" aria-hidden="true">↗</span>
    <span class="kpi-ic" aria-hidden="true"><img src="/assets/racoonwan-icon.png" alt=""></span>
    <div class="kpi-label"><?= e(t('waf.kpi_containers')) ?></div>
    <div class="kpi-num"><?= (int) $containersActive ?></div>
    <div class="kpi-foot"><?= e(t('waf.kpi_containers_foot')) ?></div>
  </a>
  <a class="kpi kpi-link" href="proxy.php">
    <span class="kpi-go" aria-hidden="true">↗</span>
    <span class="kpi-ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg></span>
    <div class="kpi-label"><?= e(t('waf.kpi_flows')) ?></div>
    <div class="kpi-num"><?= $flowsTotal === null ? '-' : (int) $flowsTotal ?></div>
    <div class="kpi-foot"><?= e(t('waf.kpi_flows_foot')) ?></div>
  </a>
  <div class="kpi kpi-brandcard">
    <img src="/assets/racoonwan-logo.png" alt="racoonwan⁵">
  </div>
</div>

<div class="card">
  <h2><?= e(t('waf.cf_title')) ?></h2>
  <p class="muted small"><?= e(t('waf.cf_subtitle')) ?></p>
  <p class="muted small"><?= t('waf.hosts_note') ?></p>
  <table class="tbl">
    <thead><tr><th><?= e(t('waf.col_domain')) ?></th><th><?= e(t('waf.col_status')) ?></th><th><?= e(t('waf.col_title')) ?></th><th><?= e(t('waf.col_time')) ?></th><th><?= e(t('waf.col_size')) ?></th></tr></thead>
    <tbody>
    <?php if ($probes === []): ?>
      <tr><td colspan="5" class="muted small">Belum ada host terkonfigurasi. Set <code>APP_URL</code> di <code>.env</code>/config atau tambah situs di tab <strong>Hosts</strong>.</td></tr>
    <?php endif; ?>
    <?php foreach ($probes as $probe): ?>
      <tr>
        <td style="font-family:var(--mono,monospace)"><?= e($probe['host']) ?></td>
        <td><?= (int) $probe['status'] ?></td>
        <td><?= e($probe['title']) ?></td>
        <td><?= (int) $probe['ms'] ?> ms</td>
        <td><?= (int) $probe['size'] ?> B</td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <?php if (!$cfConfigured): ?>
    <div class="alert ok" style="margin-top:16px">
      <?= e(t('waf.cf_notoken', ['file' => $cfConfig['file'], 'zone' => ($cfZoneName !== '' ? $cfZoneName : t('waf.cf_zone_unset'))])) ?>
    </div>
  <?php elseif ($cfEventsSkip): ?>
    <div class="alert ok" style="margin-top:16px"><?= e(t('waf.cf_skip')) ?></div>
  <?php elseif ($cfError !== ''): ?>
    <div class="alert err" style="margin-top:16px"><?= e(t('waf.cf_api_error')) ?>: <?= e($cfError) ?></div>
  <?php else: ?>
    <table class="tbl" style="margin-top:16px">
      <thead><tr><th><?= e(t('waf.col_domain')) ?></th><th><?= e(t('waf.col_events24')) ?></th><th><?= e(t('waf.col_blocked')) ?></th><th><?= e(t('waf.col_top_path')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($cfHosts as $cfHost): $agg = $cfAgg[$cfHost]; $paths = $agg['paths']; arsort($paths); $topPath = $paths ? (string) array_key_first($paths) : '-'; ?>
        <tr>
          <td style="font-family:var(--mono,monospace)"><?= e($cfHost) ?></td>
          <td><?= (int) $agg['total'] ?></td>
          <td><?= (int) $agg['blocked'] ?></td>
          <td style="font-family:var(--mono,monospace);word-break:break-all"><?= e($topPath) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2><?= e(t('waf.hourly_title')) ?></h2>
  <p class="muted small"><?= e($hourlySummary) ?></p>
  <svg class="hourly-chart" viewBox="0 0 720 196" role="img" aria-label="<?= e($hourlySummary) ?>">
    <line class="hour-axis" x1="0" y1="158" x2="720" y2="158" />
    <?php foreach ($hourly as $hi => $h): ?>
      <?php
        $n = (int) ($h['n'] ?? 0);
        $ts = (int) ($h['ts'] ?? 0);
        $labelFull = $ts ? date('m-d H:i', $ts) : '-';
        $tip = t('waf.hourly_tooltip', ['label' => $labelFull, 'n' => $n]);
        $barH = $n === 0 ? 2 : ($hourlyMax > 0 ? 10 + (int) round($n * 122 / $hourlyMax) : 0);
        $barY = 158 - $barH;
        $barX = $hi * 30 + 6;
        $cls = 'hour-col' . ($n === 0 ? ' is-zero' : '') . ($hi === $peakIdx ? ' is-peak' : '');
      ?>
      <g class="<?= e($cls) ?>" tabindex="0" aria-label="<?= e($tip) ?>">
        <title><?= e($tip) ?></title>
        <rect x="<?= $barX ?>" y="<?= $barY ?>" width="18" height="<?= $barH ?>" rx="3" />
        <?php if ($n > 0): ?><text class="hour-val" x="<?= $hi * 30 + 15 ?>" y="<?= $barY - 6 ?>"><?= $n ?></text><?php endif; ?>
      </g>
      <?php if ($hi % 3 === 0 && $ts): ?><text class="hour-tick" x="<?= $hi * 30 + 15 ?>" y="176"><?= e(date('H', $ts)) ?></text><?php endif; ?>
    <?php endforeach; ?>
  </svg>
  <details class="hourly-table">
    <summary><?= e(t('waf.hourly_table_toggle')) ?></summary>
    <?php $hourlyHalf = (int) ceil(count($hourly) / 2); ?>
    <table class="tbl">
      <thead><tr><th><?= e(t('waf.col_time')) ?></th><th><?= e(t('waf.col_count')) ?></th><th><?= e(t('waf.col_time')) ?></th><th><?= e(t('waf.col_count')) ?></th></tr></thead>
      <tbody>
      <?php for ($i = 0; $i < $hourlyHalf; $i++): ?>
        <?php $left = $hourly[$i] ?? null; $right = $hourly[$i + $hourlyHalf] ?? null; ?>
        <tr>
          <td style="font-family:var(--mono,monospace)"><?= $left ? e(date('m-d H:i', (int) $left['ts'])) : '' ?></td>
          <td><?= $left ? (int) ($left['n'] ?? 0) : '' ?></td>
          <td style="font-family:var(--mono,monospace)"><?= $right ? e(date('m-d H:i', (int) $right['ts'])) : '' ?></td>
          <td><?= $right ? (int) ($right['n'] ?? 0) : '' ?></td>
        </tr>
      <?php endfor; ?>
      </tbody>
    </table>
  </details>
</div>

<div class="card" id="waf-grouping">
  <h2><?= e(t('waf.grouping_title')) ?></h2>
  <?php if (!$byReason): ?>
    <p class="muted"><?= e(t('waf.empty_events')) ?></p>
  <?php else: ?>
    <table class="tbl">
      <thead><tr><th><?= e(t('waf.col_reason')) ?></th><th><?= e(t('waf.col_count')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($byReason as $g): ?>
        <tr>
          <td><a href="waf.php?tab=events&amp;decision=block&amp;reason=<?= e(rawurlencode((string) ($g['reason'] ?? ''))) ?>"><?= e((string) ($g['reason'] ?? '-')) ?></a></td>
          <td><?= (int) ($g['n'] ?? 0) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2><?= e(t('waf.top_paths_title')) ?></h2>
  <?php if (!$topPaths): ?>
    <p class="muted"><?= e(t('waf.empty_paths')) ?></p>
  <?php else: ?>
    <table class="tbl">
      <thead><tr><th><?= e(t('waf.col_path')) ?></th><th><?= e(t('waf.col_count')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($topPaths as $row): ?>
        <tr>
          <td style="font-family:var(--mono,monospace);word-break:break-all"><?= e((string) ($row['path'] ?? '-')) ?></td>
          <td><?= (int) ($row['n'] ?? 0) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card" id="waf-containers">
  <h2><?= e(t('waf.containers_title')) ?></h2>
  <?php if (!$services): ?>
    <p class="muted"><?= e(t('waf.containers_empty')) ?></p>
  <?php else: ?>
    <table class="tbl">
      <thead><tr><th><?= e(t('waf.col_container')) ?></th><th><?= e(t('waf.col_status')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($services as $c): ?>
        <tr><td style="font-family:var(--mono,monospace)"><?= e((string) ($c['name'] ?? '-')) ?></td><td><?= e((string) ($c['status'] ?? '-')) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php else: ?>
    <div class="card">
      <table class="tbl">
        <thead><tr><th><?= e(t('wafdash.col_unit')) ?></th><th><?= e(t('waf.col_status')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($services as $s): ?>
          <tr><td style="font-family:var(--mono,monospace)"><?= e((string) ($s['name'] ?? '-')) ?></td><td><?= e(wafc_status_label($s['status'] ?? 'tidak ada')) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="muted small" style="margin-top:12px"><?= e(t('wafdash.tray_note')) ?></p>
      <p class="muted small"><a href="waf.php?tab=telemetry"><?= e(t('wafdash.tab_telemetry')) ?></a></p>
    </div>
<?php endif; ?>
  </div>
</div>

<script>
(function () {
  var loader = document.getElementById('racoon-task-loader');
  if (!loader) return;
  var shownAt = Date.now(), safety = null;
  function hide() {
    if (safety) { clearTimeout(safety); safety = null; }
    if (!loader.isConnected) return;
    var wait = Math.max(0, 450 - (Date.now() - shownAt));
    setTimeout(function () {
      loader.classList.add('is-done');
      setTimeout(function () { loader.remove(); }, 400);
    }, wait);
  }
  function show() {
    shownAt = Date.now();
    loader.classList.remove('is-done');
    if (!loader.isConnected && document.body) document.body.appendChild(loader);
    if (safety) clearTimeout(safety);
    safety = setTimeout(hide, 3500);
  }
  if (document.readyState === 'complete') hide();
  else window.addEventListener('load', hide);
  window.addEventListener('pageshow', function (ev) { if (ev.persisted && loader.isConnected) hide(); });
  setTimeout(hide, 4000);
  document.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
    if (!a || a.target === '_blank' || a.hasAttribute('download') || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    var href = a.getAttribute('href') || '';
    if (!href || href.charAt(0) === '#') return;
    try { if (new URL(a.href, location.href).origin !== location.origin) return; } catch (e) { return; }
    show();
  });
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f || !f.getAttribute) return;
    setTimeout(function () { if (!ev.defaultPrevented) show(); }, 250);
  }, true);
})();
</script>
<script>window.RACOON_CONFIRM_I18N = <?= json_encode(['title' => t('confirm.title'), 'cancel' => t('common.cancel'), 'confirm' => t('confirm.yes')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="/assets/confirm.js?v=2"></script>
<script src="/assets/app.js"></script>
</body>
</html>
