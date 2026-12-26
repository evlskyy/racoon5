<?php
declare(strict_types=1);

/**
 * Regression tests for the WAF dashboard helpers and the proxy tester SSRF
 * guard. Run: php tests/security_waf_proxy.php
 *
 * Exit code 0 = all assertions passed.
 */

require_once __DIR__ . '/../app/lib/waf-db.php';
require_once __DIR__ . '/../app/lib/proxy.php';

$failures = 0;
$checks = 0;

function check(string $label, bool $cond): void
{
    global $failures, $checks;
    $checks++;
    if ($cond) {
        echo "ok   {$label}\n";
        return;
    }
    $failures++;
    echo "FAIL {$label}\n";
}

// --- wafc_sqlite_json: parameterized queries, no shell, no python ---------
$db = tempnam(sys_get_temp_dir(), 'waf-test-');
unlink($db);
$pdo = new PDO('sqlite:' . $db);
$pdo->exec('CREATE TABLE decisions (ts INTEGER, ip TEXT, host TEXT, path TEXT, decision TEXT, reason TEXT)');
$pdo->exec("INSERT INTO decisions VALUES (1000,'1.2.3.4','a.com','/x','block','sqli'), (2000,'5.6.7.8','b.com','/y','allow',''), (3000,'9.9.9.9','c.com','/z','block','xss')");
putenv('RACOOON_WAF_DB=' . $db);

check('summary counts rows', wafc_sqlite_json("SELECT count(*) AS total FROM decisions")[0]['total'] === 3);
check('filtered by decision', wafc_sqlite_json("SELECT count(*) AS n FROM decisions WHERE decision = ?", ['block'])[0]['n'] === 2);
check('parameterized filter is data, not SQL', wafc_sqlite_json("SELECT count(*) AS n FROM decisions WHERE ip = ?", ["1.2.3.4' OR '1'='1"])[0]['n'] === 0);
check('GROUP BY works', count(wafc_sqlite_json("SELECT reason, count(*) AS n FROM decisions WHERE decision = 'block' GROUP BY reason")) === 2);
@unlink($db);
putenv('RACOOON_WAF_DB=/tmp/definitely-not-here.sqlite3');
check('missing db returns empty', wafc_sqlite_json('SELECT 1') === []);
putenv('RACOOON_WAF_DB=');

// --- wafc_service_status: unit name validation ---------------------------
check('rejects shell metacharacters in unit', wafc_service_status('racoon-waf; id') === 'tidak ada');
check('rejects path traversal in unit', wafc_service_status('../../etc/passwd') === 'tidak ada');
check('known unit returns status text', is_string(wafc_service_status('sshd')));
// Unit mati yang benar-benar ada (LoadState != not-found) harus melaporkan
// "inactive", bukan "tidak ada". Pilih unit mati dari systemd supaya tes
// tidak bergantung pada paket yang dipasang di mesin tertentu.
$inactiveUnits = [];
foreach (array_filter(array_map('trim', explode('\n', (string) shell_exec('systemctl list-units --type=service --state=inactive --no-legend --plain 2>/dev/null')))) as $name) {
    [$ls] = wafc_run(['systemctl', 'show', '-p', 'LoadState', $name], 5);
    if (trim($ls) === 'LoadState=loaded') {
        $inactiveUnits[] = $name;
    }
}
$inactiveUnit = $inactiveUnits[0] ?? '';
if ($inactiveUnit !== '') {
    check('inactive unit reports inactive (exit code not swallowed)', wafc_service_status($inactiveUnit) === 'inactive');
    check('inactive unit is not reported as missing', wafc_service_status($inactiveUnit) !== 'tidak ada');
} else {
    echo "skip  no inactive service unit on this host\n";
}
check('nonexistent unit does not crash', is_string(wafc_service_status('definitely-not-a-unit')));
check('missing unit reports tidak ada, not inactive', wafc_service_status('racoon-waf-does-not-exist') === 'tidak ada');
check('missing unit in user scope also tidak ada', wafc_service_status('racoon-waf-does-not-exist', true) === 'tidak ada');
check('wafc_run returns exit code', wafc_run(['/bin/sh', '-c', 'exit 7'])[1] === 7);
check('wafc_run returns stdout', trim(wafc_run(['/bin/sh', '-c', 'echo ok'])[0]) === 'ok');

// --- wafc_db_path: dua layout docker vs native -----------------------------
$base = sys_get_temp_dir() . '/waf-base-' . uniqid();
mkdir($base . '/racoon-data/plugins/skyproxy/racoonwan-waf/data/racoonwan-skyproxy-waf', 0777, true);
mkdir($base . '/racoon-data/plugins/racoonwan-waf/data/racoonwan-skyproxy-waf', 0777, true);
file_put_contents($base . '/racoon-data/plugins/skyproxy/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3', '');
file_put_contents($base . '/racoon-data/plugins/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3', '');
check('prefers docker skyproxy path when both exist', str_ends_with(wafc_db_path($base), 'plugins/skyproxy/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3'));
unlink($base . '/racoon-data/plugins/skyproxy/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3');
check('falls back to native path when docker missing', str_ends_with(wafc_db_path($base), 'plugins/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3'));
unlink($base . '/racoon-data/plugins/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3');
check('defaults to native when nothing exists', str_ends_with(wafc_db_path($base), 'plugins/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3'));
rmdir($base . '/racoon-data/plugins/skyproxy/racoonwan-waf/data/racoonwan-skyproxy-waf');
rmdir($base . '/racoon-data/plugins/skyproxy/racoonwan-waf/data');
rmdir($base . '/racoon-data/plugins/skyproxy/racoonwan-waf');
rmdir($base . '/racoon-data/plugins/skyproxy');
rmdir($base . '/racoon-data/plugins/racoonwan-waf/data/racoonwan-skyproxy-waf');
rmdir($base . '/racoon-data/plugins/racoonwan-waf/data');
rmdir($base . '/racoon-data/plugins/racoonwan-waf');
rmdir($base . '/racoon-data/plugins');
rmdir($base . '/racoon-data');

// --- wafc_sqlite_query: DB pelengkap (mis. skyproxy-flows-lab) ---------------
$flowsDb = tempnam(sys_get_temp_dir(), 'flows-');
unlink($flowsDb);
$pdo = new PDO('sqlite:' . $flowsDb);
$pdo->exec('CREATE TABLE flows (id INTEGER PRIMARY KEY, target TEXT)');
$pdo->exec("INSERT INTO flows (target) VALUES ('http://a/1'), ('http://b/2')");
check('flows count via wafc_sqlite_query', (int) wafc_sqlite_query($flowsDb, 'SELECT count(*) AS n FROM flows')[0]['n'] === 2);
check('flows query on missing db returns empty', wafc_sqlite_query('/tmp/no-such-flows.sqlite3', 'SELECT count(*) AS n FROM flows') === []);
unlink($flowsDb);

// --- proxy_allow_url: allowlist + SSRF ------------------------------------
$cases = [
    ['http://127.0.0.1:8099/x', 'lab', true],
    ['http://localhost:8099/x', 'lab', true],
    ['http://app.lab.local/x', 'lab', true],
    // IP literal internal tetap diblokir di semua mode: harus lewat
    // hostname yang di-allowlist, bukan alamat IP mentah.
    ['http://169.254.169.254/latest/meta-data', 'lab', false],
    ['http://10.0.0.5/x', 'lab', false],
    ['http://192.168.1.1/x', 'public', false],
    ['http://127.0.0.1:8099/x', 'public', false],
    ['http://example.com/x', 'lab', false],
    ['http://user:pass@example.com/x', 'lab', false],
    ['ftp://example.com/x', 'lab', false],
    ['http://evil.lab.local.attacker.com/x', 'lab', false],
    ['javascript:alert(1)', 'lab', false],
];
foreach ($cases as [$url, $instance, $want]) {
    check("allow " . $url . " (" . $instance . ")", proxy_allow_url($url, $instance) === $want);
}

// --- proxy_ip_is_blocked boundaries ---------------------------------------
check('loopback blocked when private not allowed', proxy_ip_is_blocked('127.0.0.1', false));
check('private allowed in lab', !proxy_ip_is_blocked('10.1.2.3', true));
check('public allowed always', !proxy_ip_is_blocked('8.8.8.8', false));
check('metadata link-local blocked', proxy_ip_is_blocked('169.254.169.254', true));
check('CGNAT blocked', proxy_ip_is_blocked('100.64.0.1', true));
check('CGNAT upper edge blocked', proxy_ip_is_blocked('100.127.255.254', true));
check('100.128 outside CGNAT allowed', !proxy_ip_is_blocked('100.128.0.1', false));

echo "\n";
echo $failures === 0 ? "ALL {$checks} CHECKS PASSED\n" : "{$failures}/{$checks} CHECKS FAILED\n";
exit($failures === 0 ? 0 : 1);