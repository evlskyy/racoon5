<?php
declare(strict_types=1);

// Regression: skyX job hanya owner/admin; nettacker admin-only. Run: php tests/test_skyx_ownership.php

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

$uA = ['id' => 'ua', 'username' => 'ua', 'role' => 'user'];
$uB = ['id' => 'ub', 'username' => 'ub', 'role' => 'user'];
$admin = ['id' => 'admin', 'username' => 'admin', 'role' => 'admin'];

$jobA = ['id' => 'job-a', 'command' => 'scan', 'owner_id' => 'ua'];
$jobB = ['id' => 'job-b', 'command' => 'scan', 'owner_id' => 'ub'];
$legacy = ['id' => 'job-legacy', 'command' => 'scan'];
$netA = ['id' => 'job-net-a', 'command' => 'nettacker', 'owner_id' => 'ua'];

check(skyx_job_can_access($jobA, $uA), 'owner can access own skyX job');
check(!skyx_job_can_access($jobA, $uB), 'non-owner cannot access skyX job');
check(skyx_job_can_access($jobA, $admin), 'admin can access any skyX job');
check(!skyx_job_can_access($legacy, $uA), 'legacy skyX job without owner is admin-only');
check(skyx_job_can_access($legacy, $admin), 'admin can access legacy skyX job');
check(!skyx_job_can_access($netA, $uA), 'non-admin cannot access nettacker job even as listed owner');
check(skyx_job_can_access($netA, $admin), 'admin can access nettacker job');
check(skyx_is_admin_only_command('nettacker'), 'nettacker is admin-only');
check(!skyx_is_admin_only_command('opencode'), 'opencode no longer supported');
check(skyx_is_admin_only_command('terminal'), 'terminal is admin-only');
check(!skyx_is_admin_only_command('hermes'), 'hermes no longer supported');
check(!skyx_is_admin_only_command('scan'), 'scan is not admin-only');

echo $failed === 0 ? "ALL SKYX OWNERSHIP TESTS PASSED\n" : $failed . " SKYX OWNERSHIP TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);