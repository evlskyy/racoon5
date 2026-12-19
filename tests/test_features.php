<?php
declare(strict_types=1);

// Unit tests for alerts/settings/api keys/report shares.
// Run: php tests/test_features.php

$root = dirname(__DIR__);
$testDir = sys_get_temp_dir() . '/racoon-features-' . getmypid();
@mkdir($testDir, 0700, true);
define('DATA_DIR', $testDir);

require_once $root . '/app/lib/store.php';
require_once $root . '/app/lib/alerts.php';
require_once $root . '/app/lib/settings.php';
require_once $root . '/app/lib/api_keys.php';
require_once $root . '/app/lib/shares.php';

$failed = 0;
function check(bool $condition, string $message): void
{
    global $failed;
    if (!$condition) {
        echo "FAIL: $message\n";
        $failed++;
    }
}

// Alerts: valid config, masked public view, blank secret keeps old value.
$saved = alerts_save('u1', [
    'email' => 'admin@example.com',
    'email_enabled' => '1',
    'telegram_enabled' => '1',
    'telegram_bot_token' => '123:abc',
    'telegram_chat_id' => '-100123',
]);
check(($saved['ok'] ?? false) === true, 'alerts save should succeed');
$cfg = alerts_get('u1');
check(($cfg['email'] ?? '') === 'admin@example.com', 'alerts email saved');
check(($cfg['telegram_bot_token'] ?? '') === '123:abc', 'alerts token saved');
check(alerts_bool($cfg['telegram_enabled']) === 1, 'alerts telegram enabled');
$channels = alerts_enabled_channels($cfg);
check(in_array('email', $channels, true), 'email channel enabled');
check(in_array('telegram', $channels, true), 'telegram channel enabled');
$public = alerts_public($cfg);
check(($public['telegram_bot_token'] ?? '') === '******', 'alert token masked in public view');

$kept = alerts_save('u1', [
    'email' => 'admin@example.com',
    'email_enabled' => '1',
    'telegram_bot_token' => '',
    'telegram_chat_id' => '',
]);
check(($kept['ok'] ?? false) === true, 'alerts save with blank secrets should succeed');
check((alerts_get('u1')['telegram_bot_token'] ?? '') === '123:abc', 'blank secret keeps old token');

$invalid = alerts_save('u1', ['email' => 'not-an-email', 'email_enabled' => '1']);
check(($invalid['ok'] ?? false) === false, 'invalid email rejected');

$badSlack = alerts_save('u1', [
    'email' => 'admin@example.com',
    'email_enabled' => '1',
    'slack_enabled' => '1',
    'slack_webhook' => 'http://hooks.slack.com/services/x',
]);
check(($badSlack['ok'] ?? false) === false, 'http Slack webhook rejected');

// Settings/killswitch.
racoon_set_killswitch(true);
check(racoon_killswitch_enabled() === true, 'killswitch on');
racoon_set_killswitch(false);
check(racoon_killswitch_enabled() === false, 'killswitch off');

// API keys: token returned once, lookup works, delete works.
$created = api_key_create('u1', 'test');
$token = (string) ($created['token'] ?? '');
check($token !== '', 'api token returned');
$found = api_key_find_by_token($token);
check($found !== null, 'api token lookup works');
check((string) ($found['user_id'] ?? '') === 'u1', 'api key owner correct');
$keys = api_keys_for_user('u1');
check(count($keys) === 1, 'api key listed');
check(api_key_delete((string) ($keys[0]['id'] ?? ''), 'u1') === true, 'api key deleted');
check(api_key_find_by_token($token) === null, 'deleted api token no longer works');

// Report shares: active, expired, revoke.
$reports = new Store('reports');
$reports->add(['id' => 'rep1', 'url' => 'https://example.com/x', 'title' => 'x']);
$share = share_create('rep1', ['uri', 'dom'], date('c', time() + 3600), 'u1');
check($share !== null, 'share created');
$active = share_find_active((string) ($share['id'] ?? ''));
check($active !== null, 'share active');
check(in_array('uri', (array) ($active['columns'] ?? []), true), 'share columns normalized');
check(in_array('dom', (array) ($active['columns'] ?? []), true), 'share dom column kept');
$expired = share_create('rep1', ['url'], date('c', time() - 60), 'u1');
check($expired !== null, 'expired share created');
check(share_find_active((string) ($expired['id'] ?? '')) === null, 'expired share rejected');
check(share_delete((string) ($share['id'] ?? '')) === true, 'share revoked');
check(share_find_active((string) ($share['id'] ?? '')) === null, 'revoked share gone');

// Cleanup.
foreach (['alerts', 'settings', 'api_keys', 'shares', 'reports'] as $name) {
    $file = $testDir . '/' . preg_replace('/[^a-z0-9_]/i', '', $name) . '.json';
    if (is_file($file)) {
        @unlink($file);
    }
}
@rmdir($testDir);

echo $failed === 0 ? "ALL FEATURE TESTS PASSED\n" : $failed . " FEATURE TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);