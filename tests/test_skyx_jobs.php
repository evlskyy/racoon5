<?php
declare(strict_types=1);

// Regression tests for skyX import validation and log containment.
// Run: php tests/test_skyx_jobs.php

$root = dirname(__DIR__);
require_once $root . '/app/lib/skyx_jobs.php';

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

$commands = ['scan', 'vuln', 'cve-2026-32746', 'headers', 'fingerprint', 'api', 'subdomains', 'recon', 'nettacker', 'terminal', 'list-scans'];
$tmp = sys_get_temp_dir() . '/racoon-skyx-jobs-' . getmypid();
@mkdir($tmp . '/logs', 0700, true);
@mkdir($tmp . '/project', 0700, true);
file_put_contents($tmp . '/project/README.md', "test\n");
file_put_contents($tmp . '/logs/job1.log', "safe log\n");
file_put_contents($tmp . '/logs/job2.log', "safe log 2\n");
@symlink('/etc/passwd', $tmp . '/logs/link.log');

// Import: non-admin ditolak.
$r = skyx_normalize_imported_job(['command' => 'scan', 'target' => 'https://example.com', 'threads' => 1], $commands, false);
check(empty($r['ok']), 'import non-admin rejected');

// Import admin valid: log/report/status internal diganti server.
$r = skyx_normalize_imported_job([
    'command' => 'scan',
    'target' => 'https://example.com/path',
    'threads' => 4,
    'format' => 'json',
    'log' => '/etc/passwd',
    'report' => '/etc/shadow',
    'status' => 'running',
    'started' => '2020-01-01T00:00:00+07:00',
    'pid' => 12345,
], $commands, true);
check(!empty($r['ok']), 'import admin valid scan accepted');
if (!empty($r['ok'])) {
    $job = $r['job'];
    check(array_key_exists('log', $job) && $job['log'] === null, 'imported log path replaced with server default');
    check(array_key_exists('report', $job) && $job['report'] === null, 'imported report path replaced with server default');
    check(($job['status'] ?? '') === 'queued', 'imported status forced queued');
    check(array_key_exists('started', $job) && $job['started'] === null, 'imported started forced null');
    check((bool) preg_match('/^import-[a-f0-9]{16}$/', (string) $job['id']), 'import ID generated without dot');
    check($job['id'] !== '' && !str_contains($job['id'], '.'), 'import ID has no dot');
    check(isset($job['created']), 'imported created timestamp set');
}

// Import tetap menolak nettacker non-admin / target-modul tidak valid.
$r = skyx_normalize_imported_job(['command' => 'nettacker', 'target' => '127.0.0.1', 'threads' => 1, 'modules' => 'port_scan'], $commands, false);
check(empty($r['ok']), 'nettacker import non-admin rejected');
$r = skyx_normalize_imported_job(['command' => 'nettacker', 'target' => '127.0.0.1', 'threads' => 1, 'modules' => 'port_scan'], $commands, true);
check(!empty($r['ok']), 'nettacker import admin valid accepted');
$r = skyx_normalize_imported_job(['command' => 'nettacker', 'target' => '127.0.0.1', 'threads' => 1, 'modules' => 'bad module'], $commands, true);
check(empty($r['ok']), 'nettacker invalid modules rejected');
$r = skyx_normalize_imported_job(['command' => 'nettacker', 'target' => '-o/etc', 'threads' => 1, 'modules' => 'port_scan'], $commands, true);
check(empty($r['ok']), 'nettacker target starting dash rejected');

// Terminal butuh direktori; opencode/hermes sudah dihapus dari skyX.
$base = ['command' => 'opencode', 'target' => $tmp . '/project', 'threads' => 1, 'opencode' => ['prompt' => 'hello', 'agent' => 'build', 'model' => '', 'timeout' => 900]];
$r = skyx_normalize_imported_job($base, $commands, true);
check(empty($r['ok']), 'opencode import rejected');
$bad = $base; $bad['command'] = 'terminal';
$r = skyx_normalize_imported_job($bad, $commands, true);
check(!empty($r['ok']), 'terminal import valid accepted');
$noPrompt = ['command' => 'terminal', 'target' => $tmp . '/project', 'threads' => 1, 'opencode' => ['agent' => 'build', 'timeout' => 900]];
$r = skyx_normalize_imported_job($noPrompt, $commands, true);
check(!empty($r['ok']), 'terminal import without prompt accepted');
$bad = $base; $bad['command'] = 'hermes'; $bad['hermes'] = ['prompt' => 'hello'];
$r = skyx_normalize_imported_job($bad, $commands, true);
check(empty($r['ok']), 'hermes import rejected');

// Log containment: path di luar logs ditolak, default dipakai.
$log = skyx_safe_job_log('job1', '/etc/passwd', $tmp . '/logs');
check($log === $tmp . '/logs/job1.log', 'unsafe job log falls back to default log');
check(str_starts_with($log, $tmp . '/logs/') && basename($log) === 'job1.log', 'safe log stays under logs dir');
$log = skyx_safe_job_log('job2', $tmp . '/logs/link.log', $tmp . '/logs');
check($log === $tmp . '/logs/job2.log', 'symlink outside logs falls back to default log');
check(str_contains((string) file_get_contents($log), 'safe log 2'), 'fallback log content is safe');

// cleanup.
foreach (glob($tmp . '/logs/*') ?: [] as $f) { @unlink($f); }
@rmdir($tmp . '/logs');
@rmdir($tmp . '/project');
@rmdir($tmp);

echo $failed === 0 ? "ALL SKYX JOB TESTS PASSED\n" : $failed . " SKYX JOB TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);