<?php
declare(strict_types=1);

/**
 * Plugin registry/manager for the racoon⁵ clone.
 *
 * Plugin code lives outside the PHP docroot (default:
 * racoon-data/plugins, override with RACOON_PLUGIN_DIR).  This file only reads manifests and a
 * tiny registry.json; it never executes plugin code.  The Python runtime in
 * plugins/runtime.py is responsible for loading/importing plugin.py and firing
 * hooks.  PHP is used for dashboard management and audits.
 */

if (!defined('RACOON_PLUGIN_DIR')) {
    $configured = getenv('RACOON_PLUGIN_DIR');
    if (!is_string($configured) || $configured === '') {
        $dataDir = defined('DATA_DIR') ? (string) DATA_DIR : dirname(__DIR__, 3) . '/racoon-data';
        $configured = rtrim($dataDir, '/') . '/plugins';
        // Bare-metal deploy may keep plugins in the repo's plugins-src/
        // when nothing has been copied to the data dir yet.
        $repoPlugins = dirname(__DIR__, 2) . '/plugins-src';
        if (!is_file($configured . '/registry.json') && is_file($repoPlugins . '/registry.json')) {
            $configured = $repoPlugins;
        }
    }
    define('RACOON_PLUGIN_DIR', rtrim($configured, '/'));
}

const RACOON_PLUGIN_SCHEMA_VERSION = '1.0';
const RACOON_PLUGIN_API_VERSION = '1.0';
const RACOON_PLUGIN_HOSTS = ['skyx', 'skyproxy', 'nexus', 'payloads'];
const RACOON_PLUGIN_PERMISSIONS = [
    'network',
    'filesystem:read',
    'filesystem:write',
    'database',
    'subprocess',
    'raw_socket',
];

function racoon_plugin_errors(array $manifest): array
{
    $errors = [];
    $id = $manifest['id'] ?? null;
    $host = $manifest['host'] ?? null;
    $version = $manifest['version'] ?? null;
    $entry = $manifest['entry_point'] ?? null;
    $hooks = $manifest['hooks'] ?? null;
    $permissions = $manifest['permissions'] ?? [];
    $settings = $manifest['settings'] ?? null;
    $config = $manifest['config'] ?? null;

    if (($manifest['schema_version'] ?? RACOON_PLUGIN_SCHEMA_VERSION) !== RACOON_PLUGIN_SCHEMA_VERSION) {
        $errors[] = 'schema_version must be 1.0';
    }
    if (!is_string($id) || !preg_match('/\A[a-z0-9][a-z0-9._-]{2,127}\Z/', $id)) {
        $errors[] = 'id must match /^[a-z0-9][a-z0-9._-]{2,127}$/';
    }
    if (!isset($manifest['name']) || !is_string($manifest['name']) || trim($manifest['name']) === '') {
        $errors[] = 'name is required';
    }
    if (!is_string($version) || !preg_match('/\A\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?\Z/', $version)) {
        $errors[] = 'version must be semver (e.g. 1.0.0)';
    }
    if (!in_array($host, RACOON_PLUGIN_HOSTS, true)) {
        $errors[] = 'host must be one of: ' . implode(', ', RACOON_PLUGIN_HOSTS);
    }
    if (!is_string($entry) || $entry === '') {
        $errors[] = 'entry_point is required';
    } else {
        if (str_starts_with($entry, '/') || str_contains($entry, '..')) {
            $errors[] = 'entry_point must be a relative path without ..';
        } elseif (!str_ends_with($entry, '.py')) {
            $errors[] = 'entry_point must be a .py file for this runtime';
        }
    }

    if (!is_array($hooks) || $hooks === []) {
        $errors[] = 'hooks must be a non-empty object mapping hook -> method';
    } else {
        foreach ($hooks as $hook => $method) {
            if (!is_string($hook) || !preg_match('/\A[a-z][a-z0-9_.:-]{2,127}\Z/', $hook)) {
                $errors[] = 'invalid hook name: ' . var_export($hook, true);
            }
            if (!is_string($method) || !preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]{0,127}\Z/', $method)) {
                $errors[] = 'invalid method for hook ' . $hook;
            }
        }
    }

    if (!is_array($permissions)) {
        $errors[] = 'permissions must be an array';
    } else {
        foreach ($permissions as $permission) {
            if (!is_string($permission) || !in_array($permission, RACOON_PLUGIN_PERMISSIONS, true)) {
                $errors[] = 'unknown permission: ' . var_export($permission, true);
            }
        }
    }

    if ($settings !== null && !is_array($settings)) {
        $errors[] = 'settings must be an object';
    }
    if ($config !== null && !is_array($config)) {
        $errors[] = 'config must be an object';
    }
    if (($manifest['api_version'] ?? RACOON_PLUGIN_API_VERSION) !== RACOON_PLUGIN_API_VERSION) {
        $errors[] = 'api_version must be 1.0';
    }

    return $errors;
}

/**
 * The manifest entry_point check above needs the plugin directory, which the
 * scanner knows.  This wrapper is used by racoon_plugin_discover().
 */
function racoon_plugin_validate_in_dir(array $manifest, string $directory): array
{
    $errors = racoon_plugin_errors($manifest);
    $entry = $manifest['entry_point'] ?? null;
    if (is_string($entry) && $entry !== '' && !str_starts_with($entry, '/') && !str_contains($entry, '..')) {
        $path = $directory . '/' . $entry;
        if (!is_file($path)) {
            $errors[] = 'entry_point not found: ' . $entry;
        }
    }
    return $errors;
}

function racoon_plugin_read_json(string $path): mixed
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function racoon_plugin_write_json(string $path, array $data): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false) {
        return false;
    }
    @chmod($tmp, 0600);
    return @rename($tmp, $path);
}

function racoon_plugin_registry(): array
{
    $path = RACOON_PLUGIN_DIR . '/registry.json';
    $registry = racoon_plugin_read_json($path);
    if (!is_array($registry)) {
        return ['version' => 1, 'enabled' => [], 'plugins' => []];
    }
    $enabled = $registry['enabled'] ?? [];
    $plugins = $registry['plugins'] ?? [];
    return [
        'version' => 1,
        'enabled' => array_values(array_unique(array_map('strval', is_array($enabled) ? $enabled : []))),
        'plugins' => is_array($plugins) ? $plugins : [],
    ];
}

function racoon_plugin_discover(): array
{
    $root = RACOON_PLUGIN_DIR;
    if (!is_dir($root)) {
        return [];
    }

    $candidates = [];
    $children = @scandir($root);
    if ($children === false) {
        return [];
    }
    foreach ($children as $child) {
        if ($child === '.' || $child === '..') {
            continue;
        }
        $path = $root . '/' . $child;
        if (!is_dir($path)) {
            continue;
        }
        if (is_file($path . '/plugin.manifest.json')) {
            $candidates[] = $path;
            continue;
        }
        $subdirs = @scandir($path);
        if ($subdirs === false) {
            continue;
        }
        foreach ($subdirs as $sub) {
            if ($sub === '.' || $sub === '..') {
                continue;
            }
            $candidate = $path . '/' . $sub;
            if (is_dir($candidate) && is_file($candidate . '/plugin.manifest.json')) {
                $candidates[] = $candidate;
            }
        }
    }

    $registry = racoon_plugin_registry();
    $enabled = array_fill_keys($registry['enabled'], true);
    $plugins = [];
    $seen = [];

    foreach ($candidates as $directory) {
        $manifest = racoon_plugin_read_json($directory . '/plugin.manifest.json');
        if (!is_array($manifest)) {
            $manifest = ['id' => basename($directory), 'name' => basename($directory)];
            $errors = ['invalid or missing plugin.manifest.json'];
        } else {
            $errors = racoon_plugin_validate_in_dir($manifest, $directory);
        }

        $id = is_string($manifest['id'] ?? null) ? $manifest['id'] : basename($directory);
        if (isset($seen[$id])) {
            $errors[] = 'duplicate plugin id: ' . $id;
        }
        $seen[$id] = true;

        $settings = $manifest['settings'] ?? null;
        if (!is_array($settings)) {
            $config = $manifest['config'] ?? null;
            $settings = (is_array($config) && !isset($config['type'])) ? $config : [];
        }
        if (!is_array($settings)) {
            $settings = [];
        }
        $configFile = $directory . '/config.json';
        if (is_file($configFile)) {
            $fromFile = racoon_plugin_read_json($configFile);
            if (is_array($fromFile)) {
                $settings = array_merge($settings, $fromFile);
            }
        }

        $plugins[] = [
            'id' => (string) $id,
            'name' => (string) ($manifest['name'] ?? $id),
            'version' => (string) ($manifest['version'] ?? ''),
            'host' => (string) ($manifest['host'] ?? ''),
            'description' => (string) ($manifest['description'] ?? ''),
            'license' => (string) ($manifest['license'] ?? ''),
            'enabled' => isset($enabled[$id]) && $errors === [],
            'errors' => $errors,
            'hooks' => is_array($manifest['hooks'] ?? null) ? $manifest['hooks'] : [],
            'permissions' => is_array($manifest['permissions'] ?? null) ? $manifest['permissions'] : [],
            'settings' => $settings,
            'directory' => $directory,
            'data_dir' => $directory . '/data/' . $id,
        ];
    }

    usort($plugins, static fn (array $a, array $b): int => [$a['host'], $a['id']] <=> [$b['host'], $b['id']]);
    return $plugins;
}

function racoon_plugin_list(?string $host = null): array
{
    $plugins = racoon_plugin_discover();
    if ($host !== null && $host !== '') {
        $plugins = array_values(array_filter($plugins, static fn (array $p): bool => $p['host'] === $host));
    }
    return $plugins;
}

function racoon_plugin_get(string $id): ?array
{
    foreach (racoon_plugin_discover() as $plugin) {
        if ($plugin['id'] === $id) {
            return $plugin;
        }
    }
    return null;
}

function racoon_plugin_set_enabled(string $id, bool $enabled): array
{
    $plugin = racoon_plugin_get($id);
    if ($plugin === null) {
        return ['ok' => false, 'error' => 'plugin not found'];
    }
    if ($enabled && $plugin['errors'] !== []) {
        return ['ok' => false, 'error' => 'plugin manifest is invalid: ' . implode('; ', $plugin['errors'])];
    }

    $registry = racoon_plugin_registry();
    $enabledIds = array_values(array_filter($registry['enabled'], static fn (string $value): bool => is_string($value)));
    if ($enabled) {
        if (!in_array($id, $enabledIds, true)) {
            $enabledIds[] = $id;
        }
    } else {
        $enabledIds = array_values(array_filter($enabledIds, static fn (string $value): bool => $value !== $id));
    }
    sort($enabledIds);

    $registry['enabled'] = $enabledIds;
    $registry['plugins'][$id] = [
        'enabled' => $enabled,
        'updated_at' => date('c'),
    ];
    if (!racoon_plugin_write_json(RACOON_PLUGIN_DIR . '/registry.json', $registry)) {
        return ['ok' => false, 'error' => 'cannot write registry.json'];
    }
    return ['ok' => true, 'id' => $id, 'enabled' => $enabled];
}

function racoon_plugin_logs(string $id, int $limit = 100): array
{
    $limit = max(1, min(1000, $limit));
    $path = RACOON_PLUGIN_DIR . '/logs/' . $id . '.log';
    if (!is_file($path)) {
        return ['ok' => false, 'error' => 'log not found: ' . $path];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return ['ok' => false, 'error' => 'cannot read log'];
    }
    return ['ok' => true, 'lines' => array_slice($lines, -$limit)];
}