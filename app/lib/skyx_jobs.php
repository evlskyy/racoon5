<?php
declare(strict_types=1);

// Validasi dan normalisasi job skyX. Dipakai oleh skyx.php (import)
// dan skyx_stream.php (path log) supaya aturan validasi tidak terpisah-pisah.

const SKYX_IMPORT_FIELDS = [
    'command', 'target', 'threads', 'format', 'modules',
    'terminal', 'wordlist', 'seccollect', 'spec', 'skill',
    'verbose', 'skip', 'proxy',
];

const SKYX_SKILL_RUNTIMES = ['dry-run', 'openai'];
const SKYX_SKILL_MAX_TASK = 8000;
const SKYX_SKILL_MAX_ARGS_BYTES = 16384;
const SKYX_SKILL_MIN_TIMEOUT = 10;
const SKYX_SKILL_MAX_TIMEOUT = 900;

const SKYX_SKIP_KEYS = ['skip_subdomains', 'skip_vuln', 'skip_auth', 'skip_api'];

function skyx_new_job_id(string $prefix = 'import'): string
{
    // Hindari dot: worker/stream memakai regex [A-Za-z0-9_-].
    return $prefix . '-' . bin2hex(random_bytes(8));
}

function skyx_valid_job_id(string $id): bool
{
    return (bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id);
}

function skyx_atomic_write_json(string $path, array $data): bool
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json) === false) {
        return false;
    }
    $fp = fopen($tmp, 'r+');
    if ($fp !== false) {
        fflush($fp);
        if (function_exists('fsync')) {
            @fsync($fp);
        }
        fclose($fp);
    }
    $lock = @fopen($path . '.lock', 'c+');
    if ($lock !== false) {
        // Worker CLI bisa berjalan sebagai user lain; lock hanya penanda
        // flock, jadi beri izin tulis untuk semua pihak yang mengantre.
        @chmod($path . '.lock', 0666);
        @flock($lock, LOCK_EX);
    }
    $ok = @rename($tmp, $path);
    if ($ok) {
        $dir = @fopen(dirname($path), 'r+');
        if ($dir !== false) {
            if (function_exists('fsync')) {
                @fsync($dir);
            }
            fclose($dir);
        }
    }
    if ($lock !== false) {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
    if (!$ok) {
        @unlink($tmp);
    }
    return $ok;
}

function skyx_job_owner_id(array $job): string
{
    return (string) ($job['owner_id'] ?? '');
}

/**
 * Petakan path laporan/log yang tersimpan di job ke root data lokal.
 *
 * Worker bisa berjalan di host dengan root berbeda dari web (mis. web di
 * container membaca mount yang sama di DATA_DIR). Job menyimpan path absolut
 * milik worker, sehingga is_file() di web gagal walau filenya ada. Path yang
 * sudah valid dikembalikan apa adanya; selain itu relatif terhadap segment
 * setelah "/skyx/" dicoba di bawah DATA_DIR/skyx.
 */
function skyx_local_data_path(string $path): string
{
    if ($path === '' || is_file($path)) {
        return $path;
    }
    $marker = '/skyx/';
    $pos = strpos($path, $marker);
    if ($pos === false) {
        return $path;
    }
    $rel = substr($path, $pos + strlen($marker));
    // Tolak traversal: hanya path relatif normal di bawah direktori data.
    if ($rel === '' || preg_match('~(^|/)\.\.?(/|$)~', $rel)) {
        return $path;
    }
    $dataDir = defined('DATA_DIR') ? (string) DATA_DIR : dirname(__DIR__, 2) . '/racoon-data';
    $candidate = rtrim($dataDir, '/') . '/skyx/' . $rel;
    return is_file($candidate) ? $candidate : $path;
}

function skyx_job_can_access(array $job, array $user): bool
{
    $isAdmin = ($user['role'] ?? '') === 'admin' || ($user['username'] ?? '') === 'admin';
    if ($isAdmin) {
        return true;
    }
    if (($job['command'] ?? '') === 'nettacker') {
        return false;
    }
    $owner = skyx_job_owner_id($job);
    $uid = (string) ($user['id'] ?? '');
    return $owner !== '' && hash_equals($owner, $uid);
}

function skyx_is_admin_only_command(string $command): bool
{
    return in_array($command, ['nettacker', 'terminal', 'skill'], true);
}

function skyx_valid_url_target(string $target): bool
{
    $target = trim($target);
    if ($target === '' || mb_strlen($target) > 2048 || preg_match('/[[:space:]]/', $target)) {
        return false;
    }
    $parts = parse_url($target);
    if (!is_array($parts)) {
        return false;
    }
    if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
        return false;
    }
    if (empty($parts['host'])) {
        return false;
    }
    if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
        return false;
    }
    return true;
}

function skyx_valid_nettacker_target(string $target): bool
{
    // Pakai validator existing bila sudah terdeklarasikan (skyx.php), agar
    // logika CIDR/domain tidak duplikat.
    if (function_exists('skyx_nettacker_target_ok')) {
        return skyx_nettacker_target_ok($target);
    }

    $target = trim($target);
    if ($target === '' || mb_strlen($target) > 2048 || preg_match('/[[:space:]]/', $target) || $target[0] === '-') {
        return false;
    }
    $parts = parse_url($target);
    if (is_array($parts) && isset($parts['scheme'])) {
        if (!in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return false;
        }
        if (empty($parts['host'])) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            return false;
        }
        return true;
    }
    if (str_contains($target, '/')) {
        [$host, $prefix] = explode('/', $target, 2) + [1 => ''];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false && ctype_digit($prefix)) {
            $max = str_contains($host, ':') ? 128 : 32;
            $n = (int) $prefix;
            return $n >= 0 && $n <= $max;
        }
        return false;
    }
    if (filter_var($target, FILTER_VALIDATE_IP) !== false) {
        return true;
    }
    if (preg_match('/^(?!-)[A-Za-z0-9-]{1,63}(?<!-)$/', $target)) {
        return true;
    }
    return (bool) preg_match('/^(?=.{1,253}$)(?!-)[A-Za-z0-9-]{1,63}(?<!-)(\.(?!-)[A-Za-z0-9-]{1,63}(?<!-))+$/', $target);
}

function skyx_valid_modules(string $modules): bool
{
    $modules = trim($modules);
    if ($modules === '' || mb_strlen($modules) > 500 || str_starts_with($modules, '-')) {
        return false;
    }
    return (bool) preg_match('/^[A-Za-z0-9_.,:\/-]+$/', $modules);
}

/**
 * Normalisasi job command=skill. Mode ini sengaja hanya mengizinkan tools=
 * kosong: skill dijalankan sebagai prompt/teks, bukan agent dengan tool access.
 *
 * Input menerima bentuk flat (name/task/runtime/timeout/args/tools) atau
 * sudah berupa objek skill. Args boleh array atau JSON string.
 */
function skyx_normalize_skill_job(array $skill): array
{
    $name = trim((string) ($skill['name'] ?? ''));
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $name)) {
        return ['ok' => false, 'error' => 'nama skill harus 2-64 karakter huruf kecil/digit/./_/-'];
    }

    $task = trim((string) ($skill['task'] ?? ''));
    if ($task === '' || mb_strlen($task) > SKYX_SKILL_MAX_TASK) {
        return ['ok' => false, 'error' => 'tugas skill wajib diisi dan maksimal 8000 karakter'];
    }

    $runtime = strtolower(trim((string) ($skill['runtime'] ?? 'dry-run')));
    if (!in_array($runtime, SKYX_SKILL_RUNTIMES, true)) {
        return ['ok' => false, 'error' => 'runtime skill tidak valid (dry-run atau openai)'];
    }

    $timeout = isset($skill['timeout']) && $skill['timeout'] !== '' ? (int) $skill['timeout'] : 300;
    if ($timeout < SKYX_SKILL_MIN_TIMEOUT || $timeout > SKYX_SKILL_MAX_TIMEOUT) {
        return ['ok' => false, 'error' => 'timeout skill harus 10-900 detik'];
    }

    $args = $skill['args'] ?? [];
    if (is_string($args)) {
        $args = trim($args);
        if ($args === '') {
            $args = [];
        } else {
            $decoded = json_decode($args, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                return ['ok' => false, 'error' => 'args skill harus JSON object'];
            }
            $args = $decoded;
        }
    }
    if (!is_array($args)) {
        return ['ok' => false, 'error' => 'args skill harus JSON object'];
    }
    if (strlen((string) json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > SKYX_SKILL_MAX_ARGS_BYTES) {
        return ['ok' => false, 'error' => 'args skill maksimal 16384 byte'];
    }

    $tools = $skill['tools'] ?? [];
    if (is_string($tools)) {
        $tools = trim($tools);
        if ($tools === '') {
            $tools = [];
        } else {
            $decoded = json_decode($tools, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                return ['ok' => false, 'error' => 'tools skill harus JSON array'];
            }
            $tools = $decoded;
        }
    }
    if (!is_array($tools) || $tools !== []) {
        return ['ok' => false, 'error' => 'mode skill tanpa tool tidak menerima tools non-empty'];
    }

    return [
        'ok' => true,
        'error' => '',
        'job' => [
            'skill' => [
                'name' => $name,
                'task' => $task,
                'runtime' => $runtime,
                'timeout' => $timeout,
                'args' => $args,
                'tools' => [],
            ],
            'target' => 'skill: ' . $name,
            'threads' => 1,
            'format' => 'json',
            'modules' => '',
        ],
    ];
}

function skyx_sanitize_skip(mixed $skip): array
{
    if (!is_array($skip)) {
        return [];
    }
    return array_values(array_intersect(array_map('strval', $skip), SKYX_SKIP_KEYS));
}

/**
 * Normalisasi job hasil import. Hanya admin yang boleh import; field internal
 * (log/report/status/started/finished/pid/exit/error) ditolak/diganti server.
 */
function skyx_normalize_imported_job(array $data, array $commands, bool $isAdmin): array
{
    if (!$isAdmin) {
        return ['ok' => false, 'error' => 'Import job hanya untuk admin'];
    }

    $job = array_intersect_key($data, array_flip(SKYX_IMPORT_FIELDS));
    $command = isset($job['command']) && is_string($job['command']) ? $job['command'] : '';
    if (!in_array($command, $commands, true)) {
        return ['ok' => false, 'error' => 'Invalid command'];
    }

    $target = isset($job['target']) && is_string($job['target']) ? trim($job['target']) : '';
    $threads = isset($job['threads']) ? (int) $job['threads'] : 0;
    $format = isset($job['format']) && is_string($job['format']) ? strtolower($job['format']) : 'json';
    $modules = isset($job['modules']) && is_string($job['modules']) ? trim($job['modules']) : '';
    $proxy = !empty($job['proxy']);
    $wordlist = isset($job['wordlist']) && is_string($job['wordlist']) ? trim($job['wordlist']) : '';
    $spec = isset($job['spec']) && is_string($job['spec']) ? trim($job['spec']) : '';

    if ($threads < 1 || $threads > 64) {
        return ['ok' => false, 'error' => 'threads harus 1-64'];
    }

    $skill = null;
    if ($command === 'skill') {
        $skillInput = isset($job['skill']) && is_array($job['skill']) ? $job['skill'] : [];
        $norm = skyx_normalize_skill_job($skillInput);
        if (empty($norm['ok'])) {
            return ['ok' => false, 'error' => $norm['error']];
        }
        $skill = $norm['job']['skill'];
        $target = $norm['job']['target'];
        $threads = 1;
        $format = 'json';
        $modules = '';
        $wordlist = '';
        $spec = '';
        $proxy = false;
    } elseif ($command === 'list-scans') {
        $target = '';
        $threads = 10;
        $format = 'json';
        $modules = '';
        $wordlist = '';
        $spec = '';
        $proxy = false;
    } elseif ($command === 'nettacker') {
        if (!skyx_valid_nettacker_target($target)) {
            return ['ok' => false, 'error' => 'target Nettacker tidak valid'];
        }
        if (!skyx_valid_modules($modules)) {
            return ['ok' => false, 'error' => 'modul Nettacker tidak valid'];
        }
        if (!in_array($format, ['json', 'html', 'txt'], true)) {
            return ['ok' => false, 'error' => 'format Nettacker tidak valid'];
        }
        if ($proxy) {
            return ['ok' => false, 'error' => 'proxy tidak didukung untuk Nettacker'];
        }
    } elseif ($command === 'terminal') {
        if ($target === '' || !is_dir($target)) {
            return ['ok' => false, 'error' => 'direktur proyek tidak valid'];
        }
        $job['terminal'] = ['directory' => $target];
    } else {
        // scan, vuln, cve-2026-32746, headers, fingerprint, api, subdomains, recon
        if ($command === 'recon') {
            $parts = parse_url($target);
            $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
            if ($host === '') {
                return ['ok' => false, 'error' => 'target recon tidak valid'];
            }
            $target = $host;
        }
        if (!skyx_valid_url_target($target)) {
            return ['ok' => false, 'error' => 'target tidak valid'];
        }
        if ($command === 'scan' && !in_array($format, ['json', 'html', 'txt'], true)) {
            return ['ok' => false, 'error' => 'format tidak valid'];
        }
        if ($wordlist !== '' && (!is_file($wordlist) || !is_readable($wordlist))) {
            return ['ok' => false, 'error' => 'wordlist tidak valid'];
        }
        if ($spec !== '' && !preg_match('~^https?://~i', $spec) && (!is_file($spec) || !is_readable($spec))) {
            return ['ok' => false, 'error' => 'spec API tidak valid'];
        }
        if ($proxy && preg_match('~^http://~i', $target)) {
            return ['ok' => false, 'error' => 'proxy HTTP tidak didukung'];
        }
        $job['modules'] = '';
    }

    $job['command'] = $command;
    $job['target'] = $target;
    $job['threads'] = $threads;
    $job['format'] = $format;
    $job['modules'] = $command === 'nettacker' ? $modules : '';
    $job['wordlist'] = $wordlist;
    $job['spec'] = $spec;
    $job['proxy'] = $proxy;
    $job['verbose'] = !empty($job['verbose']);
    $job['skip'] = skyx_sanitize_skip($job['skip'] ?? []);
    $job['seccollect'] = isset($job['seccollect']) && is_string($job['seccollect']) ? $job['seccollect'] : '';
    if ($command === 'skill') {
        $job['skill'] = $skill;
    } else {
        unset($job['skill']);
    }

    // Jangan pernah mewarisi path/log/status/internal dari file import.
    unset(
        $job['log'], $job['report'], $job['nettacker_findings'], $job['nettacker_parse_error'],
        $job['pid'], $job['exit'], $job['error'], $job['finished'], $job['started'], $job['created'], $job['status']
    );

    $job['id'] = skyx_new_job_id('import');
    $job['status'] = 'queued';
    $job['started'] = null;
    $job['finished'] = null;
    $job['pid'] = null;
    $job['exit'] = null;
    $job['error'] = null;
    $job['log'] = null;
    $job['report'] = null;
    $job['created'] = date('c');

    return ['ok' => true, 'error' => '', 'job' => $job];
}

/**
 * Ambil path log yang aman: hanya file nyata di bawah logs dir. Kalau log job
 * menunjuk ke luar (termasuk symlink), pakai log default <id>.log.
 */
function skyx_safe_job_log(string $id, string $log, string $logsDir): string
{
    if (!skyx_valid_job_id($id)) {
        return '';
    }
    $root = realpath($logsDir);
    if ($root === false) {
        return '';
    }
    $prefix = rtrim($root, '/') . '/';
    $default = $prefix . $id . '.log';

    $candidates = [];
    if (is_string($log) && $log !== '') {
        $candidates[] = $log;
    }
    $candidates[] = $default;

    foreach ($candidates as $candidate) {
        $real = realpath($candidate);
        if ($real !== false && is_file($real) && str_starts_with($real, $prefix)) {
            return $real;
        }
    }
    return $default;
}