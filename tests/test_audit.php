<?php
declare(strict_types=1);

// Run: php tests/test_audit.php

$root = dirname(__DIR__);
$testDir = sys_get_temp_dir() . '/racoon-audit-' . getmypid();
@mkdir($testDir, 0700, true);
define('DATA_DIR', $testDir);
require_once $root . '/app/lib/audit.php';

$failed = 0;
function check(bool $condition, string $message): void
{
    global $failed;
    if (!$condition) {
        echo "FAIL: $message\n";
        $failed++;
    }
}

$ok = audit_log('test.event', [
    'password' => 'SUPER-SECRET-PASS',
    'token' => 'SUPER-SECRET-TOKEN',
    'cookie' => 'SESSION=abc',
    'url' => 'https://example.com/path?token=QUERY-SECRET',
    'nested' => ['api_key' => 'NESTED-SECRET'],
    'safe' => 'visible',
], ['id' => 'u1', 'username' => 'admin']);

check($ok === true, 'audit event should append');
$raw = (string) file_get_contents(DATA_DIR . '/audit.jsonl');
check(strpos($raw, 'SUPER-SECRET-PASS') === false, 'password must be redacted');
check(strpos($raw, 'SUPER-SECRET-TOKEN') === false, 'token must be redacted');
check(strpos($raw, 'QUERY-SECRET') === false, 'URL query must be redacted');
check(strpos($raw, 'NESTED-SECRET') === false, 'nested secret must be redacted');
check(strpos($raw, 'visible') !== false, 'safe detail should remain');

$verify = audit_verify();
check($verify['ok'] === true, 'audit chain should verify');
check(audit_count() === 1, 'audit count should be 1');
check(count(audit_recent(10)) === 1, 'audit_recent should return entry');

// Tamper with the file: verification must fail.
file_put_contents(DATA_DIR . '/audit.jsonl', "not-json\n", FILE_APPEND);
$broken = audit_verify();
check($broken['ok'] === false, 'tampered audit log must fail verification');
check(($broken['broken_at'] ?? 0) >= 1, 'tamper should report a line');

// CSV export must include the header and the entry.
$append = audit_log('test.event', ['x' => 1], ['id' => 'u1']);
check($append === true, 'second audit event should append');
$csv = audit_export_csv();
check(strpos($csv, 'seq,ts,action') === 0, 'CSV header must be first');
check(strpos($csv, 'test.event') !== false, 'CSV must include action');
check(count(explode("\n", trim($csv))) === 3, 'CSV should contain header + 2 rows');
check(strpos($csv, 'SUPER-SECRET-PASS') === false, 'CSV must not leak secrets');

@unlink(DATA_DIR . '/audit.jsonl');
@rmdir($testDir);

echo $failed === 0 ? "ALL AUDIT TESTS PASSED\n" : $failed . " AUDIT TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);