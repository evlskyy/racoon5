<?php
declare(strict_types=1);

// Regression: login throttle punya scope user/IP/global; admin memakai role eksplisit.
// Run: php tests/test_auth_hardening.php

require_once __DIR__ . '/../app/config.php';
require_once __DIR__ . '/../app/lib/store.php';
require_once __DIR__ . '/../app/lib/auth.php';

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

$tmp = sys_get_temp_dir() . '/racoon-auth-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($tmp, 0700, true)) {
    fwrite(STDERR, "gagal membuat temp dir\n");
    exit(1);
}
file_put_contents($tmp . '/.login_throttle.json', json_encode(['failures' => []]));

$ipKey = login_throttle_ip_key('203.0.113.10');
$otherIpKey = login_throttle_ip_key('203.0.113.11');
$globalKey = login_throttle_global_key();
$userKey = login_throttle_key('203.0.113.10', 'alice');

check(!login_throttle_scope_blocked('ip', $ipKey, 3, 900, $tmp), 'IP scope starts unblocked');
login_throttle_scope_fail('ip', $ipKey, 900, $tmp);
login_throttle_scope_fail('ip', $ipKey, 900, $tmp);
check(!login_throttle_scope_blocked('ip', $ipKey, 3, 900, $tmp), 'IP scope under limit');
login_throttle_scope_fail('ip', $ipKey, 900, $tmp);
check(login_throttle_scope_blocked('ip', $ipKey, 3, 900, $tmp), 'IP scope blocked at limit');
check(!login_throttle_scope_blocked('ip', $otherIpKey, 3, 900, $tmp), 'other IP not blocked by IP scope');
check(!login_throttle_scope_blocked('global', $globalKey, 5, 900, $tmp), 'global scope not blocked by IP failures');

login_throttle_scope_fail('global', $globalKey, 900, $tmp);
login_throttle_scope_fail('global', $globalKey, 900, $tmp);
check(login_throttle_scope_blocked('global', $globalKey, 2, 900, $tmp), 'global scope blocked at limit');
login_throttle_scope_clear('global', $globalKey, $tmp);
check(!login_throttle_scope_blocked('global', $globalKey, 2, 900, $tmp), 'global scope clears');

login_throttle_scope_fail('user', $userKey, 900, $tmp);
login_throttle_scope_fail('user', $userKey, 900, $tmp);
check(login_throttle_scope_blocked('user', $userKey, 2, 900, $tmp), 'user scope blocked at limit');
login_throttle_scope_clear('user', $userKey, $tmp);
check(!login_throttle_scope_blocked('user', $userKey, 2, 900, $tmp), 'user scope clears');

check(is_admin(['id' => 'x', 'username' => 'admin', 'role' => 'admin']), 'admin role passes is_admin');
check(!is_admin(['id' => 'x', 'username' => 'admin', 'role' => 'user']), 'username admin without role is not admin');
check(!is_admin(['id' => 'x', 'username' => 'x', 'role' => 'user']), 'normal user is not admin');

foreach (glob($tmp . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($tmp);

echo $failed === 0 ? "ALL AUTH HARDENING TESTS PASSED\n" : $failed . " AUTH HARDENING TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);