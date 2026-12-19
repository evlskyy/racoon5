<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/lib/request.php';

$failed = 0;
function expect(string $label, $got, $want): void
{
    global $failed;
    if ($got !== $want) {
        echo "FAIL {$label}: expected ", var_export($want, true), " got ", var_export($got, true), "\n";
        $failed++;
    }
}

$server = [
    'REMOTE_ADDR' => '10.0.0.5',
    'HTTP_CF_CONNECTING_IP' => '203.0.113.7',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.2, 10.0.0.9',
];

// Default: header proxy diabaikan.
putenv('TRUST_PROXY');
expect('ip default', client_ip($server), '10.0.0.5');

// TRUST_PROXY=true: CF-Connecting-IP menang.
putenv('TRUST_PROXY=true');
expect('ip cf', client_ip($server), '203.0.113.7');

// Tanpa CF: hop pertama X-Forwarded-For yang valid.
$noCf = $server;
unset($noCf['HTTP_CF_CONNECTING_IP']);
$noCf['HTTP_X_FORWARDED_FOR'] = 'bukan-ip, 198.51.100.9, 10.1.1.1';
expect('ip xff', client_ip($noCf), '198.51.100.9');

// Semua header tidak valid: fallback REMOTE_ADDR.
$bad = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_CF_CONNECTING_IP' => 'xxx'];
expect('ip fallback', client_ip($bad), '10.0.0.5');
putenv('TRUST_PROXY');

// Gerbang host panel.
$_SERVER['HTTP_HOST'] = 'localhost:8099';
expect('host localhost', panel_host_allowed(), true);

$_SERVER['HTTP_HOST'] = 'evil.example';
putenv('PANEL_DOMAINS');
putenv('DOMAIN');
putenv('APP_URL');
expect('host tanpa config (gerbang mati)', panel_host_allowed(), true);

putenv('DOMAIN=racoon.example.com');
putenv('PANEL_DOMAINS=panel.example.com');
$_SERVER['HTTP_HOST'] = 'racoon.example.com';
expect('host domain sendiri', panel_host_allowed(), true);
$_SERVER['HTTP_HOST'] = 'sub.racoon.example.com';
expect('host subdomain', panel_host_allowed(), true);
$_SERVER['HTTP_HOST'] = 'panel.example.com:443';
expect('host panel domains + port', panel_host_allowed(), true);
$_SERVER['HTTP_HOST'] = 'evil.example';
expect('host asing ditolak', panel_host_allowed(), false);
$_SERVER['HTTP_HOST'] = '127.0.0.1';
expect('host loopback', panel_host_allowed(), true);

putenv('PANEL_DOMAINS');
putenv('DOMAIN');
putenv('APP_URL');

echo $failed === 0 ? "ALL REQUEST HELPER TESTS PASSED\n" : $failed . " FAILED\n";
exit($failed === 0 ? 0 : 1);
