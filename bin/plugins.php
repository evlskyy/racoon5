#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI only' . PHP_EOL);
}

/**
 * CLI for the racoon⁵ plugin registry.
 *
 * Usage:
 *   php bin/plugins.php list [--json]
 *   php bin/plugins.php info <plugin-id>
 *   php bin/plugins.php enable <plugin-id>
 *   php bin/plugins.php disable <plugin-id>
 *   php bin/plugins.php logs <plugin-id> [--limit 100]
 *   php bin/plugins.php validate [--json]
 */

require_once __DIR__ . '/../app/lib/plugins.php';

$args = array_slice($argv, 1);
$command = array_shift($args) ?? '';
$json = in_array('--json', $args, true);
$limit = 100;
if (($pos = array_search('--limit', $args, true)) !== false) {
    $limit = max(1, min(1000, (int) ($args[$pos + 1] ?? 100)));
    unset($args[$pos], $args[$pos + 1]);
}
$args = array_values($args);

$out = static function (mixed $data) use ($json): void {
    if ($json) {
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
        return;
    }
    if (is_array($data) && array_keys($data) === range(0, count($data) - 1)) {
        foreach ($data as $line) {
            echo is_string($line) ? $line . "\n" : json_encode($line, JSON_UNESCAPED_SLASHES) . "\n";
        }
        return;
    }
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
};

$exit = 0;

switch ($command) {
    case 'list':
        $plugins = racoon_plugin_list();
        if ($json) {
            $out(array_map(static fn (array $p): array => [
                'id' => $p['id'],
                'name' => $p['name'],
                'version' => $p['version'],
                'host' => $p['host'],
                'enabled' => $p['enabled'],
                'hooks' => $p['hooks'],
                'errors' => $p['errors'],
            ], $plugins));
        } else {
            if ($plugins === []) {
                echo "No plugins found.\n";
                break;
            }
            echo str_pad('HOST', 10), ' ', str_pad('ID', 40), ' ', str_pad('VERSION', 10), ' ',
                str_pad('STATE', 8), ' ERRORS', "\n";
            foreach ($plugins as $p) {
                echo str_pad($p['host'], 10), ' ', str_pad($p['id'], 40), ' ',
                    str_pad($p['version'], 10), ' ',
                    str_pad($p['enabled'] ? 'enabled' : 'disabled', 8), ' ',
                    implode('; ', $p['errors']), "\n";
            }
        }
        break;

    case 'info':
        $id = $args[0] ?? '';
        $plugin = $id !== '' ? racoon_plugin_get($id) : null;
        if ($plugin === null) {
            fwrite(STDERR, "plugin not found: {$id}\n");
            $exit = 2;
            break;
        }
        $out([
            'id' => $plugin['id'],
            'name' => $plugin['name'],
            'version' => $plugin['version'],
            'host' => $plugin['host'],
            'enabled' => $plugin['enabled'],
            'description' => $plugin['description'],
            'license' => $plugin['license'],
            'permissions' => $plugin['permissions'],
            'hooks' => $plugin['hooks'],
            'settings' => $plugin['settings'],
            'directory' => $plugin['directory'],
            'data_dir' => $plugin['data_dir'],
            'errors' => $plugin['errors'],
        ]);
        break;

    case 'enable':
    case 'disable':
        $id = $args[0] ?? '';
        $result = racoon_plugin_set_enabled($id, $command === 'enable');
        if (empty($result['ok'])) {
            fwrite(STDERR, 'error: ' . ($result['error'] ?? 'unknown') . "\n");
            $exit = 2;
        } else {
            $out(['ok' => true, 'id' => $id, 'enabled' => (bool) $result['enabled']]);
        }
        break;

    case 'logs':
        $id = $args[0] ?? '';
        $plugin = $id !== '' ? racoon_plugin_get($id) : null;
        if ($plugin === null) {
            $safeId = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $id) ?? '';
            fwrite(STDERR, "plugin not found: {$safeId}\n");
            $exit = 2;
            break;
        }
        $result = racoon_plugin_logs($plugin['id'], $limit);
        if (empty($result['ok'])) {
            fwrite(STDERR, 'error: ' . ($result['error'] ?? 'unknown') . "\n");
            $exit = 1;
            break;
        }
        foreach ($result['lines'] as $line) {
            echo preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $line), "\n";
        }
        break;

    case 'validate':
        $plugins = racoon_plugin_list();
        $results = [];
        $invalid = 0;
        foreach ($plugins as $p) {
            $results[] = [
                'id' => $p['id'],
                'host' => $p['host'],
                'valid' => $p['errors'] === [],
                'errors' => $p['errors'],
            ];
            if ($p['errors'] !== []) {
                $invalid++;
            }
        }
        if ($json) {
            $out(['valid' => $invalid === 0, 'plugins' => $results]);
        } else {
            foreach ($results as $r) {
                echo str_pad($r['host'], 10), ' ', str_pad($r['id'], 40), ' ',
                    ($r['valid'] ? 'OK' : 'INVALID'), "\n";
                foreach ($r['errors'] as $error) {
                    echo "             - {$error}\n";
                }
            }
            echo sprintf("\n%d plugin(s), %d invalid\n", count($results), $invalid);
        }
        $exit = $invalid === 0 ? 0 : 1;
        break;

    default:
        fwrite(STDERR, "usage: php bin/plugins.php list|info|enable|disable|logs|validate [--json] [--limit N]\n");
        $exit = 2;
}

exit($exit);