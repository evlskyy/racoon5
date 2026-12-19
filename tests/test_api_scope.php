<?php
declare(strict_types=1);

// Regression: API key hanya boleh melihat data pemiliknya; admin boleh semua.
// Run: php tests/test_api_scope.php

$root = dirname(__DIR__);
$testDir = sys_get_temp_dir() . '/racoon-api-scope-' . getmypid();
@mkdir($testDir, 0700, true);
define('DATA_DIR', $testDir);

require_once $root . '/app/lib/store.php';
require_once $root . '/app/lib/auth.php';
require_once $root . '/app/lib/api_scope.php';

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

$u1 = ['id' => 'u1', 'role' => 'user'];
$u2 = ['id' => 'u2', 'role' => 'user'];
$admin = ['id' => 'admin', 'role' => 'admin'];

$p1 = ['id' => 'p1', 'slug' => 'p1', 'owner_id' => 'u1'];
$p2 = ['id' => 'p2', 'slug' => 'p2', 'owner_id' => 'u2'];
$p3 = ['id' => 'p3', 'slug' => 'p3', 'owner_id' => ''];
$payloads = [$p1, $p2, $p3];

$r1 = ['id' => 'r1', 'pid' => 'p1', 'owner_id' => 'u1'];
$r2 = ['id' => 'r2', 'pid' => 'p2', 'owner_id' => 'u2'];
$r3 = ['id' => 'r3', 'pid' => 'p3'];
$reports = [$r1, $r2, $r3];

$ap = api_payloads_for_user($u1, $payloads);
check(array_column($ap, 'id') === ['p1'], 'user API key sees only own payloads');
check(!in_array('p1', array_column(api_payloads_for_user($u2, $payloads), 'id'), true), 'other user API key cannot see same payloads');
check(count(api_payloads_for_user($admin, $payloads)) === 3, 'admin API key sees all payloads');

$rr = api_reports_for_user($u1, $reports);
check(array_column($rr, 'id') === ['r1'], 'user API key sees only own reports');
check(count(api_reports_for_user($u2, $reports)) === 1, 'other user API key sees only own reports');
check(count(api_reports_for_user($admin, $reports)) === 3, 'admin API key sees all reports including legacy');
check(!in_array('r3', array_column(api_reports_for_user($u1, $reports), 'id'), true), 'legacy report hidden from non-admin API key');

foreach (['payloads', 'api_keys', 'reports', 'shares'] as $name) {
    $file = $testDir . '/' . $name . '.json';
    if (is_file($file)) {
        @unlink($file);
    }
}
@rmdir($testDir);

echo $failed === 0 ? "ALL API SCOPE TESTS PASSED\n" : $failed . " API SCOPE TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);