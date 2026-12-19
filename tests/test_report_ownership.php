<?php
declare(strict_types=1);

// Regression: owner/admin hanya yang boleh kelola laporan; legacy tanpa owner
// hanya admin. Run: php tests/test_report_ownership.php

$root = dirname(__DIR__);
$testDir = sys_get_temp_dir() . '/racoon-report-auth-' . getmypid();
@mkdir($testDir, 0700, true);
define('DATA_DIR', $testDir);

require_once $root . '/app/lib/store.php';
require_once $root . '/app/lib/auth.php';
require_once $root . '/app/lib/report_access.php';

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

$owner = ['id' => 'owner-1', 'username' => 'owner', 'role' => 'user'];
$admin = ['id' => 'admin-1', 'username' => 'admin', 'role' => 'admin'];
$other = ['id' => 'other-1', 'username' => 'other', 'role' => 'user'];
$legacy = ['id' => 'rep-legacy', 'pid' => 'p1', 'url' => 'https://example.com'];
$owned = ['id' => 'rep-owned', 'pid' => 'p1', 'url' => 'https://example.com', 'owner_id' => 'owner-1'];
$otherOwned = ['id' => 'rep-other', 'pid' => 'p1', 'url' => 'https://example.com', 'owner_id' => 'other-1'];

check(report_can_manage($owned, $owner), 'owner can manage own report');
check(report_can_manage($owned, $admin), 'admin can manage any report');
check(!report_can_manage($owned, $other), 'non-owner cannot manage report');
check(!report_can_manage($legacy, $owner), 'legacy report without owner is admin-only');
check(report_can_manage($legacy, $admin), 'admin can manage legacy report');
check(!report_can_manage($otherOwned, $owner), 'report owned by another user cannot be managed');

$reports = reports_store();
$shares = shares_store();
$reports->add($owned);
$reports->add($otherOwned);
$shareId = 'share-1';
$shares->add([
    'id' => $shareId,
    'report_id' => 'rep-owned',
    'columns' => ['uri'],
    'expires_at' => '',
    'created_by' => 'owner-1',
    'created_at' => date('c'),
]);

check(report_share_can_manage($shareId, $owner), 'owner can revoke own share');
check(!report_share_can_manage($shareId, $other), 'non-owner cannot revoke share');
check(!report_share_can_manage('missing', $admin), 'missing share cannot be revoked');

users_store()->add(['id' => 'owner-2', 'username' => 'owner2', 'role' => 'user']);
users_store()->add(['id' => 'admin-2', 'username' => 'admin', 'role' => 'admin']);
$ownerInfo = report_owner_for_payload(['owner_id' => 'owner-2']);
check($ownerInfo['owner_id'] === 'owner-2', 'payload owner resolves to owner');
$fallback = report_owner_for_payload(['owner_id' => 'missing']);
check($fallback['owner_id'] === 'admin-2', 'missing payload owner falls back to admin');
$noOwner = report_owner_for_payload([]);
check($noOwner['owner_id'] === 'admin-2', 'payload without owner falls back to admin');

foreach (['reports', 'shares'] as $name) {
    $file = $testDir . '/' . $name . '.json';
    if (is_file($file)) {
        @unlink($file);
    }
}
@rmdir($testDir);

echo $failed === 0 ? "ALL REPORT OWNERSHIP TESTS PASSED\n" : $failed . " REPORT OWNERSHIP TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);