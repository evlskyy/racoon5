<?php
declare(strict_types=1);

/**
 * Page monitor dashboard integration tests (admin-only WAF console tab).
 *
 * Uses synthetic data in a temporary directory; never touches real credentials.
 * Run: php tests/test_page_monitor_ui.php
 */

$root = dirname(__DIR__);
$testDir = sys_get_temp_dir() . '/racoon-pm-ui-' . getmypid();
@mkdir($testDir . '/skyx/jobs', 0700, true);
@mkdir($testDir . '/skyx/reports', 0700, true);
@mkdir($testDir . '/waf', 0700, true);
@mkdir($testDir . '/nexus', 0700, true);

putenv('RACOON_DATA_DIR=' . $testDir);
putenv('RACOON_PM_CONFIG=' . $testDir . '/page_monitor.json');
define('DATA_DIR', $testDir);
require_once $root . '/app/lib/page_monitor.php';
require_once $root . '/app/lib/i18n.php';
if (!function_exists('e')) {
    function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        return 'test-csrf';
    }
}

$failed = 0;
$passed = 0;
function check(bool $ok, string $label): void
{
    global $failed, $passed;
    if ($ok) {
        $passed++;
        echo "ok   $label\n";
    } else {
        $failed++;
        echo "FAIL $label\n";
    }
}

// 1. Target validation rejects non-http schemes, credentials, query, fragments.
check(pm_normalize_target('example.com') === 'https://example.com', 'normalize bare domain');
check(pm_normalize_target('http://example.com:8080/path/') === 'http://example.com:8080/path', 'normalize URL with port and path');
check(pm_normalize_target('javascript:alert(1)') === null, 'reject javascript scheme');
check(pm_normalize_target('https://user:pass@example.com') === null, 'reject credentials');
check(pm_normalize_target('https://example.com/?a=1') === null, 'reject query string');
check(pm_normalize_target('https://example.com/#frag') === null, 'reject fragment');
check(pm_normalize_target('https://example.com:99999') === null, 'reject bad port');
check(pm_normalize_target('') === null, 'reject empty target');

// 2. Config add / remove / dedupe.
file_put_contents($testDir . '/page_monitor.json', json_encode(['targets' => [], 'history_per_target' => 100]));
$r1 = pm_add_target('https://alpha.example');
$r2 = pm_add_target('alpha.example');
check($r1['ok'] && $r1['url'] === 'https://alpha.example', 'add target');
check($r2['ok'] && count(pm_load_config()['targets']) === 1, 'dedupe normalized duplicate');
check(!pm_add_target('ftp://bad.example')['ok'], 'reject invalid add');
check(pm_set_retention(7) && pm_load_config()['history_per_target'] === 7, 'set retention');
check(pm_remove_target('alpha.example') && pm_load_config()['targets'] === [], 'remove permanently');

// 3. History collection from all dashboard sources (synthetic).
file_put_contents($testDir . '/reports.json', json_encode([
    'r1' => ['origin' => 'https://payload.example', 'url' => 'https://payload.example/login/#'],
    'r2' => ['url' => 'https://referer.example/page'],
]));
file_put_contents($testDir . '/skyx/jobs/j1.json', json_encode(['target' => 'https://skyx.example']));
file_put_contents($testDir . '/skyx/reports/r1.json', json_encode(['target' => 'https://skyx-report.example']));
file_put_contents($testDir . '/waf/sites.json', json_encode(['waf.example' => ['host' => 'waf.example']]));
file_put_contents($testDir . '/nexus/last-batch.json', json_encode(['domains' => ['nexus.example']]));
file_put_contents($testDir . '/page_monitor.json', json_encode([
    'targets' => ['https://watched.example'],
    'history_per_target' => 100,
]));
$urls = array_column(pm_target_sources(), 'url');
foreach (['https://payload.example', 'https://referer.example/page', 'https://skyx.example', 'https://skyx-report.example', 'https://waf.example', 'https://nexus.example', 'https://watched.example'] as $expected) {
    check(in_array($expected, $urls, true), "history source: $expected");
}

// 4. SQLite history clear / prune / stats using synthetic schema.
$db = new PDO('sqlite:' . $testDir . '/page_monitor.sqlite3');
$db->exec('CREATE TABLE targets(url TEXT PRIMARY KEY, created_at TEXT)');
$db->exec('CREATE TABLE snapshots(id INTEGER PRIMARY KEY AUTOINCREMENT, url TEXT, ts TEXT, status INTEGER, final_url TEXT, title TEXT, raw_bytes INTEGER, norm_text TEXT, similarity REAL, changed INTEGER, challenge INTEGER, error TEXT, alert INTEGER, channel TEXT, diff_samples TEXT)');
$db->exec('CREATE TABLE alert_state(url TEXT PRIMARY KEY, last_alert_ts INTEGER)');
$ins = $db->prepare('INSERT INTO snapshots(url, ts, status, similarity, changed, challenge) VALUES(?, ?, 200, 0.5, 1, 0)');
for ($i = 0; $i < 5; $i++) {
    $ins->execute(['https://watched.example', '2026-12-25T00:00:0' . $i . '+07:00']);
}
$ins->execute(['https://other.example', '2026-12-25T00:00:00+07:00']);
$stats = pm_snapshot_stats();
check($stats['snapshots'] === 6 && $stats['changes'] === 6, 'snapshot stats');
check(pm_clear_history('https://watched.example') === 5, 'clear history for one target');
check(pm_snapshot_stats()['snapshots'] === 1, 'other target history untouched');
check(pm_clear_history('all') === 1, 'clear all history');
check(pm_add_target('https://watched.example')['ok'] && pm_load_config()['targets'] === ['https://watched.example'], 're-add watched to config');
$ins->execute(['https://watched.example', '2026-12-25T00:00:00+07:00']);
$ins->execute(['https://watched.example', '2026-12-25T00:00:01+07:00']);
check(pm_prune_history(1) === 1 && pm_snapshot_stats()['snapshots'] === 1, 'prune keeps only target in config');

$ins->execute(['https://watched.example', '2026-12-29T00:00:10+07:00']);
$newId = (int) $db->lastInsertId();
check(pm_delete_snapshot($newId, 'https://watched.example') === 1, 'delete single snapshot');
check(pm_delete_snapshot($newId, 'https://watched.example') === 0, 'delete snapshot twice is no-op');
check(pm_delete_snapshot($newId, 'https://other.example') === 0, 'delete snapshot wrong url rejected');
check(pm_delete_snapshot(0, 'https://watched.example') === 0, 'delete snapshot invalid id rejected');

// 5. Admin guard + CSRF + /monitor redirect.
$monitor = file_get_contents($root . '/app/page_monitor.php');
check(is_string($monitor) && str_contains($monitor, 'require_admin()') && str_contains($monitor, '/waf.php?tab=monitor'), '/monitor is admin-only redirect to WAF console');
$waf = file_get_contents($root . '/app/waf.php');
check(is_string($waf) && str_contains($waf, "require_once __DIR__ . '/lib/page_monitor.php';") && str_contains($waf, "str_starts_with(\$action, 'pm_')"), 'waf.php loads monitor helper and handles pm_* POST');
check(is_string($waf) && str_contains($waf, "<?php elseif (\$tab === 'monitor'): ?>"), 'waf.php renders monitor tab');
check(is_string($waf) && str_contains($waf, 'pm_clear_history'), 'waf.php clear action calls history helper');

// 6. Template smoke: render the monitor tab with stubs and real helpers.
$src = file_get_contents($root . '/app/waf.php');
if (preg_match("/<\?php elseif \(\\\$tab === 'monitor'\): \?>(.*?)(?=<\?php elseif \(\\\$tab === 'policies'\): \?>)/s", $src, $m)) {
    $block = $m[1];
} else {
    $block = '';
}
check($block !== '', 'monitor tab block extracted from waf.php');
if ($block !== '') {
    $setup = <<<'PHP'
<?php
$tab = 'monitor';
$pmCfg = pm_load_config();
$pmStats = pm_snapshot_stats();
$pmSources = pm_target_sources();
$pmActive = array_values(array_unique(array_map('strval', (array) ($pmCfg['targets'] ?? []))));
$pmLatestMap = [];
foreach ((array) ($pmStats['latest'] ?? []) as $row) {
    $pmLatestMap[(string) ($row['url'] ?? '')] = $row;
}
$pmCsrf = 'test-csrf';
$isEn = false;
PHP;
    $tmp = tempnam(sys_get_temp_dir(), 'pmtpl-');
    file_put_contents($tmp, $setup . "\n?>\n" . $block);
    ob_start();
    include $tmp;
    $out = (string) ob_get_clean();
    @unlink($tmp);
    check(str_contains($out, 'pm_add') && str_contains($out, 'pm_remove') && str_contains($out, 'pm_clear') && str_contains($out, 'pm_prune') && str_contains($out, 'pm_retention'), 'monitor template renders all actions');
    check(str_contains($out, 'Tambah target monitoring'), 'monitor template uses ID labels');
    check(str_contains($out, 'pm-candidate-list'), 'monitor template has history candidate datalist');
    check(!str_contains($out, 'Warning') && !str_contains($out, 'Fatal error'), 'monitor template has no PHP warnings/errors');
    check(substr_count($out, 'data-confirm=') === 4, 'monitor confirmations use centered modal (data-confirm)');
    check(!str_contains($out, 'onsubmit="return confirm'), 'no native confirm() left in monitor actions');
    check(str_contains($out, 'pm_delete_snapshot'), 'history rows have delete action');
    check(str_contains($out, 'Hapus snapshot ini dari riwayat monitoring?'), 'history delete uses centered modal');
    $waf = file_get_contents($root . '/app/waf.php');
    check(str_contains($waf, '<script src="/assets/confirm.js?v=2"></script>') && str_contains($waf, '<script src="/assets/app.js"></script>'), 'waf.php loads confirm.js (centered modal) and app.js (auto-dismiss alerts)');
    check(str_contains($waf, "action === 'pm_delete_snapshot'") && str_contains($waf, 'pm_delete_snapshot('), 'waf.php handles single snapshot delete');
}

// 7. i18n parity for new keys across ID and EN.
$id = include $root . '/app/lib/i18n-data.php';
$keys = ['monitor.active_targets', 'monitor.add_title', 'monitor.btn_remove_permanent', 'monitor.saved_added', 'monitor.source_skyx', 'monitor.btn_delete_snapshot', 'monitor.delete_snapshot_confirm', 'monitor.saved_snapshot_deleted'];
foreach ($keys as $k) {
    check(isset($id['id'][$k]) && isset($id['en'][$k]), "i18n ID/EN key: $k");
}

echo $failed === 0 ? "\n$passed/$passed passed\n" : "\n$failed failed, $passed passed\n";
exit($failed === 0 ? 0 : 1);
