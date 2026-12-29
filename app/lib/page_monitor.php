<?php
declare(strict_types=1);

/**
 * Page monitor (racoonwanWAF console) helpers.
 *
 * Targets live in ops/page_monitor.json; snapshots/history live in
 * <DATA_DIR>/page_monitor.sqlite3 (owned by ops/page_monitor.py). This library
 * is admin-only: callers must enforce require_admin() / csrf_check().
 */

if (!defined('DATA_DIR')) {
    define('DATA_DIR', dirname(__DIR__, 3) . '/racoon-data');
}

function pm_config_path(): string
{
    $env = getenv('RACOON_PM_CONFIG');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    return dirname(__DIR__, 2) . '/ops/page_monitor.json';
}

function pm_default_config(): array
{
    return [
        'targets' => [
            'https://example.com',
            'https://hybrid.example.com',
            'https://express.example.com',
        ],
        'interval_seconds' => 300,
        'history_per_target' => 100,
    ];
}

function pm_load_config(): array
{
    $path = pm_config_path();
    $defaults = pm_default_config();
    if (!is_file($path)) {
        return $defaults;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return $defaults;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? array_replace($defaults, $data) : $defaults;
}

function pm_save_config(array $cfg): bool
{
    $path = pm_config_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    $cfg['targets'] = array_values(array_unique(array_map('strval', (array) ($cfg['targets'] ?? []))));
    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    if ($json === false) {
        return false;
    }
    $tmp = $path . '.tmp-' . getmypid();
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function pm_db(): ?PDO
{
    $path = DATA_DIR . '/page_monitor.sqlite3';
    if (!is_file($path)) {
        return null;
    }
    try {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_TIMEOUT, 2);
        return $pdo;
    } catch (Throwable) {
        return null;
    }
}

/** Accept a domain, host, or full http(s) URL; return a stable fetchable URL or null. */
function pm_normalize_target(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 512) {
        return null;
    }
    if (!preg_match('~^https?://~i', $raw)) {
        if (str_contains($raw, '://') || str_starts_with($raw, '/')) {
            return null;
        }
        $raw = 'https://' . $raw;
    }
    $parts = parse_url($raw);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        return null;
    }
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : null;
    if ($port !== null && ($port < 1 || $port > 65535)) {
        return null;
    }
    $isHostname = (bool) preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $host);
    $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true) || filter_var($host, FILTER_VALIDATE_IP) !== false;
    if (!$isHostname && !$isLocal) {
        return null;
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path !== '' && !str_starts_with($path, '/')) {
        return null;
    }
    $path = rtrim($path, '/');
    if (strlen($path) > 180) {
        return null;
    }
    return $scheme . '://' . $host . ($port !== null ? ':' . $port : '') . $path;
}

/** JSON decode helper for history files. */
function pm_read_json(string $path): mixed
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    return json_decode($raw, true);
}

/**
 * Collect candidate monitor URLs from existing racoon history:
 * payload/beacon reports, skyX job targets, WAF sites, Nexus batches, and
 * current monitor config. No credentials or secrets are read.
 */
function pm_target_sources(): array
{
    $found = [];
    $add = static function (string $raw, string $source) use (&$found): void {
        $url = pm_normalize_target($raw);
        if ($url === null) {
            return;
        }
        if (!isset($found[$url])) {
            $found[$url] = ['url' => $url, 'sources' => [], 'count' => 0];
        }
        if (!in_array($source, $found[$url]['sources'], true)) {
            $found[$url]['sources'][] = $source;
        }
        $found[$url]['count']++;
    };

    $each = static function (mixed $data, callable $cb): void {
        if (!is_array($data)) {
            return;
        }
        foreach ($data as $key => $item) {
            if (is_array($item)) {
                $cb($item);
            } elseif (is_string($item)) {
                $cb(['value' => $item]);
            }
        }
    };

    // Shared helper: extract any URL-ish string from a report/history record.
    $fromRecord = static function (array $rec, string $source) use ($add): void {
        foreach (['origin', 'url', 'referer', 'target', 'domain', 'host', 'value'] as $field) {
            $raw = trim((string) ($rec[$field] ?? ''));
            if ($raw === '') {
                continue;
            }
            $p = parse_url(str_contains($raw, '://') ? $raw : 'https://' . $raw);
            if (is_array($p) && isset($p['scheme'], $p['host'])) {
                $candidate = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . (string) ($p['path'] ?? '');
                $add($candidate, $source);
            }
        }
    };

    $each(pm_read_json(DATA_DIR . '/reports.json'), static fn (array $r) => $fromRecord($r, 'report'));
    $each(pm_read_json(DATA_DIR . '/alerts.json'), static fn (array $r) => $fromRecord($r, 'report'));

    foreach (glob(DATA_DIR . '/skyx/jobs/*.json') ?: [] as $jobFile) {
        $each(pm_read_json($jobFile), static fn (array $r) => $fromRecord($r, 'skyx'));
    }
    foreach (glob(DATA_DIR . '/skyx/reports/*.json') ?: [] as $reportFile) {
        $each(pm_read_json($reportFile), static fn (array $r) => $fromRecord($r, 'skyx'));
    }

    $each(pm_read_json(DATA_DIR . '/waf/sites.json'), static fn (array $r) => $fromRecord($r, 'waf'));

    $nexus = pm_read_json(DATA_DIR . '/nexus/last-batch.json');
    $each($nexus, static function (array $r) use ($fromRecord, $each): void {
        $fromRecord($r, 'nexus');
        $each($r['domains'] ?? null, static fn (array $d) => $fromRecord($d, 'nexus'));
    });
    if (is_array($nexus) && is_array($nexus['domains'] ?? null)) {
        foreach ($nexus['domains'] as $domain) {
            if (is_string($domain)) {
                $add($domain, 'nexus');
            }
        }
    }

    foreach ((array) (pm_load_config()['targets'] ?? []) as $target) {
        $add((string) $target, 'monitor');
    }

    uasort($found, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strcmp($a['url'], $b['url']));
    return array_slice(array_values($found), 0, 200);
}

function pm_add_target(string $raw): array
{
    $url = pm_normalize_target($raw);
    if ($url === null) {
        return ['ok' => false, 'error' => 'invalid_url', 'url' => ''];
    }
    $cfg = pm_load_config();
    $targets = array_values(array_map('strval', (array) ($cfg['targets'] ?? [])));
    if (!in_array($url, $targets, true)) {
        $targets[] = $url;
        $cfg['targets'] = $targets;
        if (!pm_save_config($cfg)) {
            return ['ok' => false, 'error' => 'config_write_failed', 'url' => $url];
        }
    }
    $pdo = pm_db();
    if ($pdo !== null) {
        $stmt = $pdo->prepare('INSERT OR IGNORE INTO targets(url, created_at) VALUES(?, ?)');
        $stmt->execute([$url, gmdate('c')]);
    }
    return ['ok' => true, 'error' => null, 'url' => $url];
}

/** Permanently remove a target from monitor config AND from its SQLite history. */
function pm_remove_target(string $raw): bool
{
    $url = pm_normalize_target($raw);
    if ($url === null) {
        return false;
    }
    $cfg = pm_load_config();
    $targets = array_values(array_filter(
        array_map('strval', (array) ($cfg['targets'] ?? [])),
        static fn (string $t): bool => $t !== $url
    ));
    $cfg['targets'] = $targets;
    if (!pm_save_config($cfg)) {
        return false;
    }
    $pdo = pm_db();
    if ($pdo !== null) {
        foreach (['snapshots', 'alert_state', 'targets'] as $table) {
            $stmt = $pdo->prepare('DELETE FROM ' . $table . ' WHERE url = ?');
            $stmt->execute([$url]);
        }
    }
    return true;
}

/** Delete stored snapshots (history) while keeping the target monitored. Null = all. */
function pm_clear_history(?string $raw): int
{
    $pdo = pm_db();
    if ($pdo === null) {
        return 0;
    }
    if ($raw === null || trim($raw) === '' || trim($raw) === 'all') {
        return (int) $pdo->exec('DELETE FROM snapshots');
    }
    $url = pm_normalize_target($raw);
    if ($url === null) {
        return 0;
    }
    $stmt = $pdo->prepare('DELETE FROM snapshots WHERE url = ?');
    $stmt->execute([$url]);
    return $stmt->rowCount();
}

/** Delete a single snapshot (history entry) belonging to a target. */
function pm_delete_snapshot(int $id, string $rawUrl): int
{
    $pdo = pm_db();
    if ($pdo === null || $id <= 0) {
        return 0;
    }
    $url = pm_normalize_target($rawUrl);
    if ($url === null) {
        return 0;
    }
    $stmt = $pdo->prepare('DELETE FROM snapshots WHERE id = ? AND url = ?');
    $stmt->execute([$id, $url]);
    return $stmt->rowCount();
}

/** Enforce history_per_target retention for every configured target. */
function pm_prune_history(?int $keep = null): int
{
    $pdo = pm_db();
    if ($pdo === null) {
        return 0;
    }
    $cfg = pm_load_config();
    $keep = $keep ?? (int) ($cfg['history_per_target'] ?? 100);
    if ($keep < 1) {
        return 0;
    }
    $deleted = 0;
    foreach ((array) ($cfg['targets'] ?? []) as $raw) {
        $url = pm_normalize_target((string) $raw);
        if ($url === null) {
            continue;
        }
        $stmt = $pdo->prepare(
            'DELETE FROM snapshots WHERE url = ? AND id NOT IN '
            . '(SELECT id FROM snapshots WHERE url = ? ORDER BY id DESC LIMIT ?)'
        );
        $stmt->execute([$url, $url, $keep]);
        $deleted += $stmt->rowCount();
    }
    return $deleted;
}

function pm_set_retention(int $keep): bool
{
    $cfg = pm_load_config();
    $cfg['history_per_target'] = max(1, min(1000, $keep));
    return pm_save_config($cfg);
}

function pm_snapshot_stats(): array
{
    $pdo = pm_db();
    $cfg = pm_load_config();
    $targets = array_values(array_unique(array_map('strval', (array) ($cfg['targets'] ?? []))));
    $dbPath = DATA_DIR . '/page_monitor.sqlite3';
    $out = [
        'targets' => $targets,
        'history_per_target' => (int) ($cfg['history_per_target'] ?? 100),
        'snapshots' => 0,
        'changes' => 0,
        'bytes' => is_file($dbPath) ? (int) filesize($dbPath) : 0,
        'latest' => [],
        'changes_rows' => [],
        'history_rows' => [],
        'error' => null,
    ];
    if ($pdo === null) {
        $out['error'] = is_file($dbPath) ? 'database_unavailable' : 'database_missing';
        return $out;
    }
    try {
        $out['snapshots'] = (int) $pdo->query('SELECT COUNT(*) FROM snapshots')->fetchColumn();
        $out['changes'] = (int) $pdo->query('SELECT COUNT(*) FROM snapshots WHERE changed=1 AND challenge=0')->fetchColumn();
        $stmt = $pdo->query('SELECT * FROM snapshots ORDER BY id DESC LIMIT 200');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $seen = [];
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            if (!isset($seen[$url])) {
                $seen[$url] = $row;
            }
            if ((int) ($row['changed'] ?? 0) === 1 && (int) ($row['challenge'] ?? 0) === 0 && count($out['changes_rows']) < 15) {
                $out['changes_rows'][] = $row;
            }
        }
        $out['latest'] = array_values($seen);
        $out['history_rows'] = array_slice($rows, 0, 30);
    } catch (Throwable $e) {
        error_log('pm_snapshot_stats: ' . $e->getMessage());
        $out['error'] = 'database_query_failed';
    }
    return $out;
}

if (!function_exists('monitor_state_label')) {
    function monitor_state_label(array $row, bool $isEn = false): string
    {
        if ((string) ($row['error'] ?? '') !== '') {
            return $isEn ? 'Error' : 'Galat';
        }
        if ((int) ($row['challenge'] ?? 0) === 1) {
            return $isEn ? 'Challenge' : 'Challenge';
        }
        if ((int) ($row['changed'] ?? 0) === 1) {
            return $isEn ? 'Changed' : 'Berubah';
        }
        return $isEn ? 'Stable' : 'Stabil';
    }
}

if (!function_exists('monitor_similarity')) {
    function monitor_similarity(mixed $value): string
    {
        return $value === null || $value === '' ? '—' : number_format((float) $value * 100, 2) . '%';
    }
}

if (!function_exists('monitor_samples')) {
    function monitor_samples(mixed $raw): array
    {
        $data = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : []);
        if (!is_array($data)) {
            return [];
        }
        return [
            'added' => array_slice(array_values(array_map('strval', (array) ($data['added'] ?? []))), 0, 3),
            'removed' => array_slice(array_values(array_map('strval', (array) ($data['removed'] ?? []))), 0, 3),
        ];
    }
}
