<?php
declare(strict_types=1);

// Tes kontrak API console/session untuk racProxy.
// Run: php tests/test_api_console.php

$root = dirname(__DIR__);
$testDir = sys_get_temp_dir() . '/racoon-api-console-' . getmypid();
@mkdir($testDir, 0700, true);
define('DATA_DIR', $testDir);

// Isolasi: bersihkan secret dari environment. Test di bawah memakai
// nilainya sendiri, jadi nilai eksternal tidak boleh mengubah hasil.
putenv('RACOON_PR_WS_SECRET');

require_once $root . '/app/lib/store.php';
require_once $root . '/app/lib/auth.php';
require_once $root . '/app/lib/api_scope.php';
require_once $root . '/app/lib/session-queue.php';
require_once $root . '/app/lib/api_console.php';

$failed = 0;
function check(bool $condition, string $message): void
{
    global $failed;
    if (!$condition) {
        echo "FAIL: $message\n";
        $failed++;
    } else {
        echo "ok: $message\n";
    }
}

// --- validasi ipport ---
check(api_console_ipport('proxy.example:8443') === 'proxy.example:8443', 'ipport host:port valid');
check(api_console_ipport('127.0.0.1:9443') === '127.0.0.1:9443', 'ipport ipv4:port valid');
check(api_console_ipport('[::1]:9443') === '[::1]:9443', 'ipport ipv6:port valid');
check(api_console_ipport('tanpa-port') === null, 'ipport tanpa port ditolak');
check(api_console_ipport('host:abc') === null, 'ipport port bukan angka ditolak');
check(api_console_ipport('host:99999:1') === null, 'ipport ganda ditolak');

// --- perintah yang diantrikan ---
$cmds = api_console_proxy_commands('127.0.0.1:9443', true, false);
check($cmds === ["rac_soc(\"127.0.0.1:9443\", '1')"], 'proxy: rac_soc dengan passorigin');
$cmds = api_console_proxy_commands('127.0.0.1:9443', false, true);
check($cmds[0] === "rac_soc(\"127.0.0.1:9443\", '0')", 'proxy: rac_soc tanpa passorigin');
check($cmds[1] === "localStorage.setItem('racProxy', \"127.0.0.1:9443\");", 'proxy: autoreconnect memakai kunci racProxy');
check(api_console_kill_commands() === ['rac_stop()'], 'kill: rac_stop()');

// --- secret WS dari env ikut dikirim dan disimpan ---
putenv('RACOON_PR_WS_SECRET=uji-rahasia');
$cmds = api_console_proxy_commands('127.0.0.1:9443', true, true);
check($cmds[0] === "rac_soc(\"127.0.0.1:9443\", '1', \"uji-rahasia\")", 'proxy: secret dari env ikut di rac_soc');
check($cmds[2] === "localStorage.setItem('racProxySecret', \"uji-rahasia\");", 'proxy: secret disimpan untuk auto-reconnect');
putenv('RACOON_PR_WS_SECRET');

// --- resolusi sesi per client id ---
$u1 = ['id' => 'u1', 'role' => 'user'];
$u2 = ['id' => 'u2', 'role' => 'user'];
$admin = ['id' => 'admin', 'role' => 'admin'];
$reports = [
    ['id' => 'r1', 'bid' => 'bidA', 'origin' => 'http://a.test', 'pid' => 'racoon', 'at' => '2026-12-19 10:00:00', 'owner_id' => 'u1', 'url' => 'http://a.test/1'],
    ['id' => 'r2', 'bid' => 'bidA', 'origin' => 'http://b.test', 'pid' => 'racoon', 'at' => '2026-12-19 11:00:00', 'owner_id' => 'u1', 'url' => 'http://b.test/1'],
    ['id' => 'r3', 'bid' => 'bidB', 'origin' => 'http://a.test', 'pid' => 'racoon', 'at' => '2026-12-19 12:00:00', 'owner_id' => 'u2', 'url' => 'http://a.test/2'],
];
$m = api_sessions_for_client($u1, 'bidA', $reports);
check(count($m) === 2 && $m[0]['id'] === 'r2', 'user: dua laporan bidA, terbaru dulu');
check(api_sessions_for_client($u1, 'bidB', $reports) === [], 'user: bid milik orang lain tidak terlihat');
check(count(api_sessions_for_client($admin, 'bidB', $reports)) === 1, 'admin: bid siapa pun terlihat');
check(count(api_sessions_for_client($u1, 'bidA', $reports, 'http://a.test')) === 1, 'filter origin');
check(api_sessions_for_client($u1, 'bidA', $reports, null, 'lain') === [], 'filter payload tidak cocok');

// --- ringkasan baris (dedupe origin|payload) ---
$rows = api_session_rows($m, 'bidA', ['last_seen' => time()]);
check(count($rows) === 2, 'dua baris unik untuk dua origin');
check($rows[0]['id'] === 'bidA' && $rows[0]['client_id'] === 'bidA', 'id baris = bid');
check($rows[0]['live'] === true, 'sesi baru dianggap live');
check(api_session_rows($m, 'bidA', ['last_seen' => time() - 3600])[0]['live'] === false, 'sesi lama tidak live');

// --- antrian console nyata ---
$qid = session_queue_push('bidA', 'racoon', "rac_soc(\"127.0.0.1:9443\", '1')");
check($qid !== '', 'push pertama mengembalikan id');
session_queue_push('bidA', 'racoon', 'rac_stop()');
$queue = session_queue_read('bidA');
check(count($queue['commands']) === 2, 'dua perintah di antrian');
check($queue['commands'][0]['code'] === "rac_soc(\"127.0.0.1:9443\", '1')", 'perintah pertama utuh');
check($queue['commands'][1]['code'] === 'rac_stop()', 'perintah kedua utuh');

// bersihkan
@unlink($testDir . '/session-queue/bidA.json');
@rmdir($testDir . '/session-queue');
foreach (['payloads', 'users', 'reports', 'api_keys'] as $name) {
    @unlink($testDir . '/' . $name . '.json');
}
@rmdir($testDir);

echo $failed === 0 ? "ALL API CONSOLE TESTS PASSED\n" : $failed . " API CONSOLE TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);
