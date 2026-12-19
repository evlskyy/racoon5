<?php
declare(strict_types=1);

// Regression: payload default tidak boleh bisa dihapus dari UI.
// Run: php tests/test_payloads.php

$root = dirname(__DIR__);
$testDir = sys_get_temp_dir() . '/racoon-payloads-' . getmypid();
@mkdir($testDir, 0700, true);
define('DATA_DIR', $testDir);

require_once $root . '/app/lib/store.php';
require_once $root . '/app/lib/payload-config.php';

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

$default = ['id' => 'racoon', 'slug' => 'racoon', 'name' => 'racoon default'];
check(payload_delete_blocked('racoon', $default) === true, 'default id cannot be deleted');
check(payload_delete_blocked('other-id', $default) === true, 'default slug cannot be deleted by other id');
check(payload_delete_blocked('racoon', ['id' => 'racoon', 'slug' => 'other']) === true, 'default id with changed slug protected');
check(payload_delete_blocked('normal', ['id' => 'normal', 'slug' => 'abc123']) === false, 'normal payload deletable');
check(payload_delete_blocked('missing', null) === false, 'missing payload not blocked here');

// Store round-trip: default seeded record stays protected.
$store = new Store('payloads');
$store->add($default);
$stored = $store->find('racoon');
check($stored !== null, 'default payload stored');
check(payload_delete_blocked('racoon', $stored) === true, 'stored default payload protected');

foreach (['payloads'] as $name) {
    $file = $testDir . '/' . $name . '.json';
    if (is_file($file)) {
        @unlink($file);
    }
}
@rmdir($testDir);

echo $failed === 0 ? "ALL PAYLOAD TESTS PASSED\n" : $failed . " PAYLOAD TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);