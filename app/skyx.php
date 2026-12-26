<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/skyx_jobs.php';

boot();
$user = require_login();
$canUseNettacker = is_admin($user);

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

define('SKYX_BASE', DATA_DIR . '/skyx');
define('SKYX_JOBS', SKYX_BASE . '/jobs');
define('SKYX_LOGS', SKYX_BASE . '/logs');
define('SKYX_REPORTS', SKYX_BASE . '/reports');

const SKYX_COMMANDS = ['scan', 'vuln', 'cve-2026-32746', 'headers', 'fingerprint', 'api', 'subdomains', 'recon', 'nettacker', 'terminal', 'skill', 'list-scans'];
const SKYX_FORMATS = ['json', 'html', 'txt'];
const SKYX_SKIP_KEYS = ['skip_subdomains', 'skip_vuln', 'skip_auth', 'skip_api'];
// Batas anti-abuse: daftar job dibaca terbatas, tiap user hanya boleh punya
// beberapa job aktif, dan job selesai dipangkas menurut jumlah/umur.
const SKYX_JOB_LIST_SCAN = 200;
const SKYX_MAX_ACTIVE_PER_USER = 3;
const SKYX_MAX_JOBS_PER_USER = 100;
const SKYX_JOB_RETENTION_DAYS = 14;
const SKYX_MAX_FIELD_CHARS = 2048;

function skyx_user_job_dir(): string
{
    // Satu direktori job untuk UI dan worker. Subfolder per-user yang dulu
    // sempat dipakai di sini tidak pernah dibuat dan tidak dikenali worker.
    return SKYX_JOBS;
}

function skyx_job_path(string $id): string
{
    return skyx_user_job_dir() . '/' . $id . '.json';
}

function skyx_load_job(string $id): ?array
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
        return null;
    }
    $path = skyx_job_path($id);
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

/**
 * Ringkas job milik satu user: jumlah job aktif dan daftar job selesai
 * (terbaru dulu) untuk retensi.
 *
 * @return array{active:int, finished:array<int, array{id:string, file:string, at:int}>}
 */
function skyx_owner_job_stats(string $ownerId): array
{
    $stats = ['active' => 0, 'finished' => []];
    if (!is_dir(SKYX_JOBS)) {
        return $stats;
    }
    try {
        $entries = iterator_to_array(new FilesystemIterator(SKYX_JOBS, FilesystemIterator::SKIP_DOTS), false);
    } catch (Throwable) {
        return $stats;
    }
    foreach ($entries as $entry) {
        if (!$entry->isFile() || $entry->getExtension() !== 'json') {
            continue;
        }
        $data = json_decode((string) file_get_contents($entry->getPathname()), true);
        if (!is_array($data) || (string) ($data['owner_id'] ?? '') !== $ownerId) {
            continue;
        }
        $id = (string) ($data['id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            continue;
        }
        if (in_array((string) ($data['status'] ?? ''), ['queued', 'running'], true)) {
            $stats['active']++;
            continue;
        }
        $stamp = (string) ($data['finished'] ?? $data['created'] ?? '');
        $stats['finished'][] = [
            'id' => $id,
            'file' => $entry->getPathname(),
            'at' => (int) (strtotime($stamp) ?: $entry->getMTime()),
        ];
    }
    usort($stats['finished'], static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
    return $stats;
}

/** Hapus job selesai milik user yang melewati batas jumlah/umur retensi. */
function skyx_prune_owner_jobs(string $ownerId): void
{
    $cutoff = time() - SKYX_JOB_RETENTION_DAYS * 86400;
    foreach (skyx_owner_job_stats($ownerId)['finished'] as $index => $item) {
        if ($index < SKYX_MAX_JOBS_PER_USER && $item['at'] >= $cutoff) {
            continue;
        }
        @unlink($item['file']);
        @unlink(SKYX_JOBS . '/' . $item['id'] . '.stop');
        @unlink(SKYX_LOGS . '/' . $item['id'] . '.log');
        $report = SKYX_REPORTS . '/' . $item['id'];
        if (!is_dir($report)) {
            continue;
        }
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($report, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($report);
        } catch (Throwable) {
            // Report rusak/tidak terbaca: biarkan, job tetap dipangkas.
        }
    }
}

function skyx_export_job(string $id, array $user): ?string
{
    $job = skyx_load_job($id);
    if ($job === null || !skyx_job_can_access($job, $user)) {
        return null;
    }
    // Remove internal fields for export
    $export = array_change_key_case($job, CASE_LOWER);
    unset($export['log'], $export['report'], $export['error'], $export['status'], $export['finished'], $export['pid'], $export['exit'], $export['started'], $export['created']);
    return json_encode($export, JSON_PRETTY_PRINT);
}

function skyx_import_job(string $json, bool $isAdmin): array
{
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Invalid JSON format'];
    }

    $result = skyx_normalize_imported_job($data, SKYX_COMMANDS, $isAdmin);
    if (empty($result['ok'])) {
        return ['ok' => false, 'error' => (string) $result['error']];
    }

    $job = $result['job'];
    $path = skyx_job_path((string) $job['id']);
    if (!skyx_atomic_write_json($path, $job)) {
        return ['ok' => false, 'error' => 'Gagal menyimpan job'];
    }

    return ['ok' => true, 'id' => (string) $job['id'], 'error' => ''];
}

function skyx_tail(string $path, int $maxLines = 160, int $maxBytes = 200000): string
{
    if (!is_file($path)) {
        return '';
    }
    $fp = fopen($path, 'rb');
    if (!$fp) {
        return '';
    }
    $size = (int) filesize($path);
    if ($size > $maxBytes) {
        fseek($fp, $size - $maxBytes);
    }
    $raw = (string) stream_get_contents($fp);
    fclose($fp);
    $lines = preg_split('/\r\n|\r|\n/', $raw);
    if (count($lines) > $maxLines) {
        $lines = array_slice($lines, -$maxLines);
    }
    return implode("\n", $lines);
}

function skyx_target_label(array $job): string
{
    $target = (string) ($job['target'] ?? '');
    return $target !== '' ? $target : t('skyx.list_scans');
}

/**
 * Validasi allowlist berkas wordlist (H-9): hanya dari folder wordlist
 * skyX, basis data SecCollection, atau direktori tambahan di env
 * SKYX_WORDLIST_DIRS. Mengembalikan realpath bila diizinkan, null bila tidak.
 */
function skyx_wordlist_allowed(string $path, $seccollectBaseReal): ?string
{
    $real = realpath($path);
    if ($real === false || !is_file($real) || !is_readable($real)) {
        return null;
    }
    $roots = [(getenv('SKYX_DATA') ?: SKYX_BASE) . '/wordlists'];
    if (is_string($seccollectBaseReal) && $seccollectBaseReal !== '') {
        $roots[] = $seccollectBaseReal;
    }
    foreach (explode(PATH_SEPARATOR, (string) getenv('SKYX_WORDLIST_DIRS')) as $extra) {
        if (trim($extra) !== '') {
            $roots[] = trim($extra);
        }
    }
    foreach ($roots as $root) {
        $rootReal = realpath($root);
        if ($rootReal === false) {
            continue;
        }
        if ($real === $rootReal || str_starts_with($real, rtrim($rootReal, '/') . '/')) {
            return $real;
        }
    }
    return null;
}

function skyx_nettacker_target_ok(string $target): bool
{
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

function skyx_severity_class(string $severity): string
{
    return match (strtolower($severity)) {
        'critical' => 'skyx-sev-critical',
        'high' => 'skyx-sev-high',
        'medium' => 'skyx-sev-medium',
        'low' => 'skyx-sev-low',
        default => 'skyx-sev-info',
    };
}

function skyx_settings(): array
{
    $path = SKYX_BASE . '/settings.json';
    $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (!is_array($data)) {
        $data = [];
    }
    return [
        'enabled' => $data['enabled'] ?? true,
        'updated' => $data['updated'] ?? null,
        'nettacker_bin' => trim((string) ($data['nettacker_bin'] ?? '')),
        'seccollection_path' => trim((string) ($data['seccollection_path'] ?? '')) ?: (dirname(dirname($path)) . '/seccollection'),
    ];
}

function skyx_status_class(string $status): string
{
    return match ($status) {
        'done' => 'skyx-ok',
        'failed' => 'skyx-bad',
        'running' => 'skyx-run',
        'cancelled' => 'skyx-wait',
        default => 'skyx-wait',
    };
}

function skyx_status_label(string $status): string
{
    return match ($status) {
        'done' => t('skyx.status_done'),
        'failed' => t('skyx.status_failed'),
        'running' => t('skyx.status_running'),
        'queued' => t('skyx.status_queued'),
        'cancelled' => t('skyx.status_cancelled'),
        default => t('skyx.status_other'),
    };
}

/**
 * Cek executable di PATH tanpa shell (pakai getenv('PATH'), bukan command -v).
 */
function skyx_bin_in_path(string $bin): bool
{
    if ($bin === '' || !preg_match('/^[a-zA-Z0-9@._-]{1,128}$/', $bin)) {
        return false;
    }
    $path = (string) getenv('PATH');
    if ($path === '') {
        return false;
    }
    foreach (explode(PATH_SEPARATOR, $path) as $dir) {
        if ($dir === '') {
            continue;
        }
        if (is_executable($dir . '/' . $bin)) {
            return true;
        }
    }
    return false;
}

$error = '';
$target = '';
$command = 'scan';
$threads = 10;
$format = 'json';
$modules = 'port_scan';
$wordlist = '';
$spec = '';
$verbose = false;
$skip = [];
$proxy = false;
$master = skyx_settings();
$masterOn = !empty($master['enabled']);
$seccollectBase = (string) ($master['seccollection_path'] ?? '');
$seccollectBaseReal = $seccollectBase !== '' ? realpath($seccollectBase) : false;
$seccollectFile = (string) ($_POST['seccollect_file'] ?? ($_GET['seccollect_file'] ?? ''));
$seccollectCats = [];
$seccollectTotalFiles = 0;
if ($seccollectBaseReal !== false) {
    $scSlug = static fn (string $s): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
    $scAddGroup = static function (string $key, string $label, string $relDir) use (&$seccollectCats, &$seccollectTotalFiles, $seccollectBaseReal): void {
        $dir = $seccollectBaseReal . '/' . $relDir;
        if (!is_dir($dir)) {
            return;
        }
        $files = [];
        foreach (scandir($dir) ?: [] as $fname) {
            if ($fname === '' || $fname[0] === '.') {
                continue;
            }
            $fp = $dir . '/' . $fname;
            if (!is_file($fp)) {
                continue;
            }
            $size = (int) filesize($fp);
            $files[] = ['name' => $fname, 'rel' => $relDir . '/' . $fname, 'size_h' => $size >= 1048576 ? number_format($size / 1048576, 1) . ' MB' : ($size >= 1024 ? number_format($size / 1024, 1) . ' KB' : $size . ' B')];
        }
        usort($files, static fn ($a, $b): int => strcmp($a['name'], $b['name']));
        if ($files === []) {
            return;
        }
        $seccollectCats[$key] = ['dir' => $relDir, 'label' => $label, 'files' => array_slice($files, 0, 250), 'total' => count($files)];
        $seccollectTotalFiles += count($files);
    };
    foreach (['Exploiting', 'Discovery-and-Fuzzing'] as $top) {
        $topPath = $seccollectBaseReal . '/' . $top;
        if (!is_dir($topPath)) {
            continue;
        }
        $scAddGroup($scSlug($top), $top, $top);
        foreach (scandir($topPath) ?: [] as $sub) {
            if ($sub === '' || $sub[0] === '.' || !is_dir($topPath . '/' . $sub)) {
                continue;
            }
            $scAddGroup($scSlug($top . '-' . $sub), $top . ' / ' . $sub, $top . '/' . $sub);
        }
    }
    $scAddGroup('subdomains-small', 'Subdomains / Small', 'Subdomains/Small');
    $scAddGroup('subdomains-medium', 'Subdomains / Medium', 'Subdomains/Medium');
    $scAddGroup('usernames', 'Usernames / Common', 'Usernames/Common');
    $scAddGroup('passwords', 'Passwords / Common-and-top', 'Passwords/Common-and-top');
}
$flash = $_SESSION['skyx_flash'] ?? null;
unset($_SESSION['skyx_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_job') {
    csrf_check();
    $did = (string) ($_POST['job'] ?? '');
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $did)) {
        $dJob = skyx_load_job($did);
        if (!is_array($dJob) || !skyx_job_can_access($dJob, $user)) {
            header('Location: /skyx');
            exit;
        }
        $dBase = SKYX_BASE;
        $dStatus = (string) ($dJob['status'] ?? '');
        if (!in_array($dStatus, ['queued', 'running'], true)) {
            @unlink($dBase . '/jobs/' . $did . '.json');
            @unlink($dBase . '/jobs/' . $did . '.stop');
            @unlink($dBase . '/logs/' . $did . '.log');
            $dReport = $dBase . '/reports/' . $did;
            if (is_dir($dReport)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dReport, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
                }
                @rmdir($dReport);
            }
        }
    }
    header('Location: /skyx');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_job') {
    csrf_check();
    $cid = (string) ($_POST['job'] ?? '');
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $cid)) {
        $cJob = skyx_load_job($cid);
        if (!is_array($cJob) || !skyx_job_can_access($cJob, $user)) {
            header('Location: /skyx');
            exit;
        }
        $jobsDir = SKYX_JOBS;
        if (!is_dir($jobsDir)) {
            mkdir($jobsDir, 0775, true);
        }
        @touch($jobsDir . '/' . $cid . '.stop');
    }
    header('Location: /skyx?job=' . rawurlencode($cid));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'export_job') {
    csrf_check();
    $cid = (string) ($_POST['job'] ?? '');
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $cid)) {
        $export = skyx_export_job($cid, $user);
        if ($export !== null) {
            echo $export;
        } else {
            echo json_encode(['error' => 'job_not_found']);
        }
    } else {
        echo json_encode(['error' => 'invalid_id']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_job') {
    csrf_check();
    if (!is_admin($user)) {
        http_response_code(403);
        echo json_encode(['error' => 'forbidden']);
        exit;
    }
    $json = (string) ($_POST['json'] ?? '');
    $result = skyx_import_job($json, true);
    if (!empty($result['ok'])) {
        echo json_encode(['id' => $result['id']]);
    } else {
        http_response_code(400);
        echo json_encode(['error' => $result['error']]);
    }
    exit;
}


if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'proxy_toggle') {
    csrf_check();
    if (!is_admin($user)) {
        http_response_code(403);
        echo json_encode(['error' => 'forbidden']);
        exit;
    }
    $enable = !empty($_POST['enable']);
    $helper = __DIR__ . '/../../skyx-engine/skyx_control.py';
    $output = [];
    $code = 0;
    // Argumen tetap (on/off) dan path helper; jalankan tanpa shell.
    $proc = @proc_open(['/usr/bin/python3', $helper, $enable ? 'on' : 'off'], [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (is_resource($proc)) {
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $output = preg_split('/\R/', trim($out)) ?: [];
    }
    $data = json_decode(implode("\n", $output), true);
    if (!is_array($data)) {
        $data = ['ok' => false, 'error' => 'control_failed'];
    }
    $_SESSION['skyx_flash'] = $data;
    header('Location: /skyx');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start') {
    csrf_check();

    $command = (string) ($_POST['command'] ?? 'scan');
    $target = trim((string) ($_POST['target'] ?? ''));
    $threads = (int) ($_POST['threads'] ?? 10);
    $telnetPort = (int) ($_POST['telnet_port'] ?? 23);
    $format = (string) ($_POST['format'] ?? 'json');
    $wordlist = trim((string) ($_POST['wordlist'] ?? ''));
    $spec = trim((string) ($_POST['spec'] ?? ''));
    $modules = trim((string) ($_POST['modules'] ?? ''));
    $verbose = !empty($_POST['verbose']);
    $proxy = !empty($_POST['proxy']);
    $skip = [];
    foreach (SKYX_SKIP_KEYS as $key) {
        if (!empty($_POST[$key])) {
            $skip[] = $key;
        }
    }
    $isHistory = $command === 'list-scans';
    $skill = null;
    $error = '';

    if (!$masterOn) {
        $error = t('skyx.master_off_error');
    } elseif (mb_strlen($wordlist) > SKYX_MAX_FIELD_CHARS
        || mb_strlen($spec) > SKYX_MAX_FIELD_CHARS
        || mb_strlen($seccollectFile) > SKYX_MAX_FIELD_CHARS) {
        // Nilai ini disimpan mentah ke job JSON; batasi supaya job tidak
        // bisa dipakai menulis berkas raksasa.
        $error = t('skyx.invalid_file');
    } elseif (skyx_is_admin_only_command($command) && !is_admin($user)) {
        $error = $command === 'nettacker'
            ? t('skyx.nettacker_admin_only')
            : t('skyx.admin_only_command');
    } elseif (!in_array($command, SKYX_COMMANDS, true)) {
        $error = t('skyx.invalid_command');
    } elseif ($command === 'skill') {
        $skillInput = [
            'name' => (string) ($_POST['skill_name'] ?? ''),
            'task' => (string) ($_POST['skill_task'] ?? ''),
            'runtime' => (string) ($_POST['skill_runtime'] ?? 'dry-run'),
            'timeout' => (string) ($_POST['skill_timeout'] ?? 300),
            'args' => (string) ($_POST['skill_args'] ?? '{}'),
            'tools' => $_POST['skill_tools'] ?? [],
        ];
        $norm = skyx_normalize_skill_job($skillInput);
        if (empty($norm['ok'])) {
            $error = $norm['error'];
        } else {
            $skill = $norm['job']['skill'];
            $target = $norm['job']['target'];
            $threads = 1;
            $format = 'json';
            $modules = '';
            $wordlist = '';
            $spec = '';
            $verbose = false;
            $skip = [];
            $proxy = false;
        }
    } elseif ($isHistory) {
        $target = '';
        $wordlist = '';
        $spec = '';
        $modules = '';
        $verbose = false;
        $skip = [];
        $proxy = false;
        $threads = 10;
        $format = 'json';
    } else {
        if ($command === 'terminal') {
            $target = trim($target);
            if ($target === '') {
                $target = __DIR__;
            }
            if (!is_dir($target)) {
                $error = t('skyx.directory_invalid');
            } else {
                $threads = 10;
                $format = 'json';
                $modules = '';
                $wordlist = '';
                $spec = '';
                $verbose = false;
                $skip = [];
                $proxy = false;
            }
        } elseif ($command === 'recon') {
            $reconHost = '';
            if (preg_match('/^(?=.{1,253}$)(?!-)[A-Za-z0-9-]{1,63}(?<!-)(\.[A-Za-z0-9-]{1,63}(?<!-))+$/', $target)) {
                $reconHost = strtolower($target);
            } else {
                $reconParts = parse_url($target);
                $reconScheme = strtolower((string) ($reconParts['scheme'] ?? ''));
                if (in_array($reconScheme, ['http', 'https'], true) && !empty($reconParts['host'])) {
                    $reconHost = strtolower((string) $reconParts['host']);
                }
            }
            if ($reconHost === '') {
                $error = t('skyx.invalid_target');
            } else {
                $target = $reconHost;
                $format = 'json';
                $modules = '';
                $spec = '';
                $verbose = false;
                $skip = [];
                $proxy = false;
                // skyXSS⁵ patch role: daftar SecCollection/manual dipertahankan
                // sebagai sumber injeksi refleksi di fase akhir rantai recon.
                if ($threads < 1 || $threads > 64) {
                    $error = t('skyx.invalid_threads');
                } elseif ($wordlist === '' && $seccollectFile !== '' && str_contains($seccollectFile, '|')) {
                    [$scCat, $scFile] = explode('|', $seccollectFile, 2);
                    if (isset($seccollectCats[$scCat]) && $seccollectBaseReal !== false) {
                        $candidate = realpath($seccollectBaseReal . '/' . $scFile);
                        $groupDir = realpath($seccollectBaseReal . '/' . $seccollectCats[$scCat]['dir']);
                        if ($candidate !== false && $groupDir !== false && str_starts_with($candidate, $groupDir) && is_file($candidate)) {
                            $wordlist = $candidate;
                        }
                    }
                }
                if ($error === '' && $wordlist !== '') {
                    $wordlistReal = skyx_wordlist_allowed($wordlist, $seccollectBaseReal);
                    if ($wordlistReal === null) {
                        $error = t('skyx.invalid_file');
                    } else {
                        $wordlist = $wordlistReal;
                    }
                }
            }
        } else {
            $targetShapeOk = mb_strlen($target) >= 4 && mb_strlen($target) <= 2048 && !preg_match('/[[:space:]]/', $target);
            if (!$targetShapeOk) {
                $error = t('skyx.invalid_target');
            } elseif ($command === 'nettacker') {
                if (!skyx_nettacker_target_ok($target)) {
                    $error = t('skyx.invalid_target');
                } elseif ($modules === '' || mb_strlen($modules) > 500 || preg_match('/[^A-Za-z0-9_.,:/-]/', $modules) || str_starts_with($modules, '-')) {
                    $error = t('skyx.invalid_modules');
                } elseif (!in_array($format, ['json', 'html', 'txt'], true)) {
                    $error = t('skyx.invalid_format');
                } elseif ($proxy) {
                    $error = t('skyx.nettacker_proxy_error');
                } elseif ($threads < 1 || $threads > 64) {
                    $error = t('skyx.invalid_threads');
                }
            } else {
                if ($wordlist === '' && $seccollectFile !== '' && in_array($command, ['scan', 'subdomains'], true) && str_contains($seccollectFile, '|')) {
                    [$scCat, $scFile] = explode('|', $seccollectFile, 2);
                    if (isset($seccollectCats[$scCat]) && $seccollectBaseReal !== false) {
                        $candidate = realpath($seccollectBaseReal . '/' . $scFile);
                        $groupDir = realpath($seccollectBaseReal . '/' . $seccollectCats[$scCat]['dir']);
                        if ($candidate !== false && $groupDir !== false && str_starts_with($candidate, $groupDir) && is_file($candidate)) {
                            $wordlist = $candidate;
                        }
                    }
                }
                $parts = parse_url($target);
                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                $host = (string) ($parts['host'] ?? '');
                if (in_array($command, ['scan', 'subdomains'], true) && $wordlist !== '') {
                    $wordlistReal = skyx_wordlist_allowed($wordlist, $seccollectBaseReal);
                    if ($wordlistReal === null) {
                        $error = t('skyx.invalid_file');
                    } else {
                        $wordlist = $wordlistReal;
                    }
                }
                if ($command === 'cve-2026-32746') {
                    // Target telnet boleh host/IP polos, host:port, telnet://host:port,
                    // atau URL biasa; port telnet dipilih terpisah di form.
                    $cveHost = (string) (parse_url(str_contains($target, '://') ? $target : '//' . $target, PHP_URL_HOST) ?? '');
                    if ($cveHost === '') {
                        $error = t('skyx.invalid_target');
                    } elseif ($telnetPort < 1 || $telnetPort > 65535) {
                        $error = t('skyx.invalid_port');
                    }
                } elseif (!in_array($scheme, ['http', 'https'], true) || $host === '') {
                    $error = t('skyx.invalid_target');
                } elseif (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
                    $error = t('skyx.invalid_port');
                } elseif ($threads < 1 || $threads > 64) {
                    $error = t('skyx.invalid_threads');
                } elseif ($command === 'scan' && !in_array($format, SKYX_FORMATS, true)) {
                    $error = t('skyx.invalid_format');
                } elseif ($proxy && $scheme === 'http') {
                    $error = t('skyx.http_proxy_error');
                } elseif ($command === 'api' && $spec !== '' && !preg_match('~^https?://~i', $spec) && (!is_file($spec) || !is_readable($spec))) {
                    $error = t('skyx.invalid_file');
                }
            }
        }
    }

    $ownerId = (string) ($user['id'] ?? '');
    if ($error === '') {
        // Kuota konkurensi per user: cegah satu akun membanjiri worker.
        if (skyx_owner_job_stats($ownerId)['active'] >= SKYX_MAX_ACTIVE_PER_USER) {
            $error = lang_current() === 'en'
                ? 'Too many active jobs (max ' . SKYX_MAX_ACTIVE_PER_USER . '). Wait for one to finish or cancel it.'
                : 'Terlalu banyak job aktif (maks ' . SKYX_MAX_ACTIVE_PER_USER . '). Tunggu salah satu selesai atau batalkan.';
        }
    }

    if ($error === '') {
        $id = 'sk' . gmdate('YmdHis') . bin2hex(random_bytes(4));
        $job = [
            'id' => $id,
            'owner_id' => $ownerId,
            'command' => $command,
            'target' => $target,
            'threads' => $threads,
            'telnet_port' => $command === 'cve-2026-32746' ? $telnetPort : null,
            'format' => $format,
            'modules' => $command === 'nettacker' ? $modules : '',
            'terminal' => $command === 'terminal' ? [
                'directory' => $target,
            ] : [],
            'skill' => $command === 'skill' ? ($skill ?? []) : [],
            'wordlist' => $wordlist,
            'seccollect' => $seccollectFile,
            'spec' => $spec,
            'verbose' => $verbose,
            'skip' => $skip,
            'proxy' => $proxy,
            'status' => 'queued',
            'pid' => null,
            'started' => null,
            'finished' => null,
            'exit' => null,
            'report' => null,
            'log' => null,
            'error' => null,
            'created' => date('c'),
        ];

        if (!is_dir(SKYX_JOBS)) {
            @mkdir(SKYX_JOBS, 0700, true);
        }
        if (!skyx_atomic_write_json(skyx_job_path($id), $job)) {
            $error = t('skyx.create_job_error');
        } else {
            skyx_prune_owner_jobs($ownerId);
            // Nettacker butuh executable eksternal. Bila container ini tidak
            // bisa menjalankannya, biarkan job queued: supervisor skyx_queue
            // di host (yang memiliki biner/wrapper-nya) yang mengeksekusi.
            $deferWorker = false;
            if ($command === 'nettacker') {
                $bin = (string) (getenv('NETTACKER_BIN') ?: skyx_settings()['nettacker_bin']);
                $runnable = $bin !== ''
                    ? is_executable($bin)
                    : skyx_bin_in_path('nettacker');
                $deferWorker = !$runnable;
            }
            if (!$deferWorker) {
                $worker = __DIR__ . '/../../skyx-engine/skyx_worker.py';
                // Tanpa shell: argv array + setsid sebagai executable, output ke
                // /dev/null, dan env SKYX_DATA diteruskan ke proses child.
                putenv('SKYX_DATA=' . SKYX_BASE);
                $desc = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
                $workerProc = @proc_open(['/usr/bin/setsid', '/usr/bin/python3', $worker, $id], $desc, $workerPipes);
                if (is_resource($workerProc)) {
                    foreach ($workerPipes as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                }
            }
            header('Location: /skyx?job=' . rawurlencode($id));
            exit;
        }
    }
}

$jobId = (string) ($_GET['job'] ?? '');
$job = null;
if ($jobId !== '') {
    $job = skyx_load_job($jobId);
    if ($job !== null && !skyx_job_can_access($job, $user)) {
        $error = (($job['command'] ?? '') === 'nettacker' && !$canUseNettacker)
            ? t('skyx.nettacker_admin_only')
            : t('skyx.job_not_found');
        $job = null;
    } elseif ($job === null && $error === '') {
        $error = t('skyx.job_not_found');
    }
}
$modal = (string) ($_GET['modal'] ?? '') === '1';
// Halaman tugas berdiri sendiri: hasil job tidak lagi menumpang di halaman engine.
$jobPage = $job !== null && !$modal;

$jobs = [];
if (is_dir(SKYX_JOBS)) {
    // Hanya baca berkas terbaru (mtime) sampai batas; isi direktori yang
    // tumbuh terus tidak lagi dibaca dan di-decode seluruhnya tiap request.
    $candidates = [];
    try {
        foreach (new FilesystemIterator(SKYX_JOBS, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'json') {
                $candidates[] = [$entry->getMTime(), $entry->getPathname()];
            }
        }
    } catch (Throwable) {
        // Direktori berubah saat dibaca: pakai kandidat yang sudah terkumpul.
    }
    usort($candidates, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
    foreach (array_slice($candidates, 0, SKYX_JOB_LIST_SCAN) as [, $file]) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data) && !empty($data['id'])) {
            $jobs[] = $data;
        }
    }
}
$jobs = array_values(array_filter($jobs, static fn (array $j): bool => skyx_job_can_access($j, $user)));
usort($jobs, static fn (array $a, array $b): int => strcmp((string) ($b['started'] ?? $b['created'] ?? ''), (string) ($a['started'] ?? $a['created'] ?? '')));
$jobs = array_slice($jobs, 0, 20);

$nettackerJobs = array_values(array_filter($jobs, static fn (array $j): bool => ($j['command'] ?? '') === 'nettacker'));
$jobsForTable = array_values(array_filter($jobs, static fn (array $j): bool => ($j['command'] ?? '') !== 'nettacker' || $canUseNettacker));
$nettackerFindings = [];
$nettackerFindingsPath = $job !== null ? skyx_local_data_path((string) ($job['nettacker_findings'] ?? '')) : '';
if ($job !== null && $canUseNettacker && ($job['command'] ?? '') === 'nettacker' && $nettackerFindingsPath !== '' && is_file($nettackerFindingsPath)) {
    $raw = json_decode((string) file_get_contents($nettackerFindingsPath), true);
    if (is_array($raw) && isset($raw['findings']) && is_array($raw['findings'])) {
        $nettackerFindings = $raw['findings'];
    }
}

$isHistory = $job !== null && ($job['command'] ?? '') === 'list-scans';
$reconData = null;
$reconJsIdx = 0;
$reconJsLines = [];
$reconReportPath = $job !== null ? skyx_local_data_path((string) ($job['recon_report'] ?? '')) : '';
if ($job !== null && ($job['command'] ?? '') === 'recon' && $reconReportPath !== '' && is_file($reconReportPath)) {
    $rawRecon = json_decode((string) file_get_contents($reconReportPath), true);
    if (is_array($rawRecon)) {
        $reconData = $rawRecon;
        $analysis = is_array($rawRecon['js_analysis'] ?? null) ? $rawRecon['js_analysis'] : [];
        $reconJsIdx = isset($_GET['js']) && is_numeric($_GET['js']) ? (int) $_GET['js'] : 0;
        if ($reconJsIdx < 0 || $reconJsIdx >= count($analysis)) {
            $reconJsIdx = 0;
        }
        if ($analysis && isset($analysis[$reconJsIdx]['file'])) {
            $jsName = basename((string) $analysis[$reconJsIdx]['file']);
            $jsPath = dirname($reconReportPath) . '/js/' . $jsName;
            if ($jsName !== '' && is_file($jsPath)) {
                $reconJsLines = preg_split('/\r\n|\r|\n/', (string) file_get_contents($jsPath)) ?: [];
            }
        }
    }
}
$logTail = $job && !empty($job['log']) ? skyx_tail(skyx_local_data_path((string) $job['log'])) : '';
$proxyUp = @fsockopen('127.0.0.1', 18080, $errno, $errstr, 0.5);
if ($proxyUp) {
    fclose($proxyUp);
}

$statusLabels = [
    'queued' => t('skyx.status_queued'),
    'running' => t('skyx.status_running'),
    'done' => t('skyx.status_done'),
    'failed' => t('skyx.status_failed'),
];

layout_header('skyX · racoon', $user, false, 'assets/racoon-icon.png', '', [], false);
?>
<style>
.skyx-wrap{max-width:1180px;margin:0 auto;padding:22px 18px 40px}
.skyx-head h1{margin:0 0 6px;font-size:26px}
.skyx-head-logo{display:block;height:76px;width:auto;max-width:min(340px,80vw);object-fit:contain;transition:filter .35s ease}
.skyx-ascii{margin:0 0 14px;padding:0;overflow-x:auto;font:11px/1.22 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre;opacity:.82}
.skyx-sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.skyx-head p{margin:0 0 18px;opacity:.72;max-width:960px;line-height:1.5}
.skyx-grid{display:grid;grid-template-columns:minmax(340px,440px) minmax(0,1fr);gap:18px;align-items:start}
@media(max-width:980px){.skyx-grid{grid-template-columns:minmax(0,1fr)}}
.skyx-card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:18px;margin-bottom:18px;min-width:0}
.skyx-console-card{background:color-mix(in srgb,var(--card) 55%,var(--bg));border-color:var(--line);padding:0;overflow:hidden}
.skyx-console-bar{display:flex;align-items:center;gap:8px;padding:10px 14px;background:var(--bg);border-bottom:1px solid var(--line)}
.skyx-dot{width:13px;height:13px;border-radius:50%;display:inline-block;flex:0 0 auto;border:0;padding:0;cursor:pointer;transition:transform .15s ease,filter .15s ease}
.skyx-dot:hover{transform:scale(1.18);filter:brightness(1.1)}
.skyx-dot:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.skyx-dot.red{background:var(--err)}.skyx-dot.yellow{background:#f59e0b}.skyx-dot.green{background:var(--ok)}
.skyx-console-card.is-min .skyx-console-body{display:none}
.skyx-console-card.is-max{grid-column:1/-1}
.skyx-console-restore{display:inline-flex;align-items:center;gap:8px;justify-self:start;background:color-mix(in srgb,var(--card) 55%,var(--bg));color:var(--muted);border:1px solid var(--line);border-radius:999px;padding:8px 14px;font:12px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;cursor:pointer}
.skyx-console-restore:hover{color:var(--text);border-color:var(--accent)}
.skyx-console-restore[hidden]{display:none}
.skyx-console-title{margin-left:6px;font:12px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:var(--muted);letter-spacing:.04em}
.skyx-console-badge{margin-left:auto;font:10.5px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:var(--accent);border:1px solid color-mix(in srgb,var(--accent) 45%,var(--line));border-radius:999px;padding:2px 9px;background:color-mix(in srgb,var(--card) 55%,var(--bg));letter-spacing:.08em;text-transform:uppercase}
.skyx-console-body{padding:16px 18px 20px}
.skyx-prompt{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 4px;font:12.5px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:color-mix(in srgb,var(--muted) 72%,var(--bg))}
.skyx-prompt .skyx-user{color:var(--accent)}
.skyx-prompt .skyx-path{color:#f472b6}
.skyx-prompt .skyx-cmd{color:var(--text)}
.skyx-form>[data-options] label:not(.skyx-check)::before,.skyx-console-body>form>label::before{content:"› ";color:var(--accent);opacity:.85}
.skyx-form .skyx-btn{width:100%;padding:12px 16px;font-size:14.5px;letter-spacing:.02em}
@media(max-width:700px){.skyx-table{display:block;width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}}
.skyx-card h2{margin:0 0 4px;font-size:18px}
.skyx-card h3{margin:20px 0 8px;font-size:15px}
.skyx-card-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap}
.skyx-form label{display:block;margin:12px 0 6px;font-size:13px;opacity:.85}
.skyx-form input[type=text],.skyx-form input[type=number],.skyx-form select,.skyx-form textarea{width:100%;box-sizing:border-box;background:var(--card-2);color:var(--text);border:1px solid var(--line);border-radius:9px;padding:10px 11px;font:inherit}
.skyx-form textarea{min-height:110px;resize:vertical;line-height:1.45}
.skyx-form input:focus,.skyx-form select:focus{outline:2px solid var(--accent);outline-offset:1px}
.skyx-check{display:flex!important;gap:8px;align-items:flex-start;margin:12px 0 0!important;font-size:13px;line-height:1.4}
.skyx-check input{margin-top:3px}
.skyx-fieldset{border:1px solid var(--line);border-radius:10px;padding:10px 12px;margin:12px 0 0}
.skyx-fieldset legend{font-size:12px;opacity:.75;padding:0 6px}
.skyx-fieldset label{display:inline-flex;gap:6px;align-items:center;margin:6px 12px 0 0;font-size:13px;opacity:.9}
.skyx-btn{display:inline-block;background:var(--accent);color:var(--on-accent);border:0;border-radius:10px;padding:11px 16px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
.skyx-btn:hover{background:color-mix(in srgb,var(--accent) 85%,var(--bg))}
.skyx-run-btn{display:flex!important;align-items:center;justify-content:center;gap:10px;font-size:14.5px!important}
.skyx-run-icon{width:30px;height:30px;display:inline-grid;place-items:center;flex:0 0 auto;border-radius:50%;background:rgba(255,255,255,.16);box-shadow:inset 0 0 0 1px rgba(255,255,255,.18)}
.skyx-run-icon svg{width:14px;height:14px;fill:currentColor}
.skyx-phases{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;padding:10px!important}
.skyx-phases legend{margin-left:4px}
.skyx-phases label{display:flex!important;flex-direction:column!important;align-items:center!important;justify-content:center!important;gap:7px!important;margin:0!important;padding:12px 6px!important;border:1px solid var(--line);border-radius:9px;background:var(--card);font-size:12px!important;text-align:center}
.skyx-phases label:hover{border-color:color-mix(in srgb,var(--accent) 55%,var(--line));background:color-mix(in srgb,var(--accent) 8%,var(--card))}
.skyx-phases label input{width:15px;height:15px;margin:0!important;accent-color:var(--accent)}
.skyx-output-detail{display:flex!important;align-items:center;gap:8px;margin:12px 0 0!important;padding:9px 10px;border:1px solid var(--line);border-radius:9px;background:var(--card)}
.skyx-output-detail input{margin:0!important;accent-color:var(--accent)}
@media(max-width:700px){.skyx-phases{grid-template-columns:repeat(2,minmax(0,1fr))}}
.skyx-hint{margin:12px 0 0;font-size:12px;opacity:.6;line-height:1.5}
.skyx-error{background:color-mix(in srgb,var(--err) 16%,var(--card));border:1px solid var(--err);color:color-mix(in srgb,var(--err) 60%,var(--text));border-radius:10px;padding:11px 13px;margin:0 0 18px;font-size:14px}
.skyx-notice{background:color-mix(in srgb,var(--accent) 12%,var(--card));border:1px solid color-mix(in srgb,var(--accent) 45%,var(--line));color:var(--text);border-radius:10px;padding:11px 13px;margin:0 0 18px;font-size:13px;line-height:1.5}
.skyx-seccollect{border:1px solid var(--line);border-left:3px solid var(--accent);border-radius:12px;padding:14px 16px;margin:16px 0 4px;background:color-mix(in srgb,var(--accent) 7%,var(--card-2))}
.skyx-seccollect-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:2px}
.skyx-seccollect-badge{display:inline-flex;align-items:center;padding:3px 12px;border-radius:999px;background:var(--accent);color:var(--on-accent);font-size:11.5px;font-weight:700;letter-spacing:.04em}
.skyx-seccollect label{margin-top:8px}
.skyx-seccollect select{width:100%}
.skyx-seccollect-resolved{font-family:var(--mono,monospace);color:var(--ok);word-break:break-all}
.skyx-side-select{position:relative;z-index:5}
.skyx-side-select.is-open{z-index:30}
.skyx-form select.skyx-side-native-hidden{display:none!important}
.skyx-side-trigger{width:100%;display:flex;align-items:center;justify-content:space-between;gap:10px;background:var(--card-2);color:var(--text);border:1px solid var(--line);border-radius:9px;padding:10px 11px;font:inherit;text-align:left;cursor:pointer;box-sizing:border-box}
.skyx-side-trigger:focus{outline:2px solid var(--accent);outline-offset:1px}
.skyx-side-value{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.skyx-side-chevron{flex:0 0 auto;transition:transform .18s ease}
.skyx-side-select.is-open .skyx-side-chevron{transform:rotate(180deg)}
.skyx-side-panel{position:absolute;top:calc(100% + 8px);left:0;right:0;width:auto;max-height:min(440px,72vh);overflow:auto;background:var(--card);border:1px solid var(--line);border-radius:12px;padding:6px;z-index:80;box-shadow:0 18px 50px rgba(0,0,0,.45)}
.skyx-side-panel[hidden]{display:none}
.skyx-side-option{width:100%;display:flex;justify-content:space-between;gap:8px;align-items:center;background:transparent;color:var(--text);border:0;border-radius:8px;padding:8px 9px;font:inherit;font-size:13px;text-align:left;cursor:pointer;box-sizing:border-box}
.skyx-side-option:hover,.skyx-side-option:focus{background:var(--card-2);outline:none}
.skyx-side-option.is-selected{background:color-mix(in srgb,var(--accent) 18%,var(--card))}
.skyx-side-option-label{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.skyx-side-check{flex:0 0 auto;color:var(--accent);visibility:hidden}
.skyx-side-option.is-selected .skyx-side-check{visibility:visible}
.skyx-side-group{padding:8px 9px 4px;font-size:11px;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);font-weight:700}
.skyx-cancel-btn{color:var(--err);border-color:color-mix(in srgb,var(--err) 55%,var(--line))}
.skyx-pill{display:inline-block;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap}
.skyx-ok{background:color-mix(in srgb,var(--ok) 16%,var(--card));color:color-mix(in srgb,var(--ok) 60%,var(--text));border:1px solid color-mix(in srgb,var(--ok) 55%,var(--line))}
.skyx-bad{background:color-mix(in srgb,var(--err) 16%,var(--card));color:color-mix(in srgb,var(--err) 60%,var(--text));border:1px solid color-mix(in srgb,var(--err) 55%,var(--line))}
.skyx-run{background:color-mix(in srgb,#f59e0b 16%,var(--card));color:color-mix(in srgb,#f59e0b 60%,var(--text));border:1px solid color-mix(in srgb,#f59e0b 55%,var(--line))}
.skyx-wait{background:color-mix(in srgb,var(--accent) 16%,var(--card));color:color-mix(in srgb,var(--accent) 60%,var(--text));border:1px solid color-mix(in srgb,var(--accent) 55%,var(--line))}
.skyx-table{width:100%;border-collapse:collapse;font-size:13px}
.skyx-table th{text-align:left;opacity:.65;font-weight:600;padding:9px 8px;border-bottom:1px solid var(--line);white-space:nowrap}
.skyx-table td{padding:10px 8px;border-bottom:1px solid var(--line);vertical-align:top}
.skyx-table tr:last-child td{border-bottom:0}
.skyx-table a{color:var(--accent);text-decoration:none}
.skyx-table a:hover{text-decoration:underline}
.skyx-target{max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.skyx-meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px 18px;font-size:13px;margin:12px 0 4px}
.skyx-meta div{opacity:.9}
.skyx-meta b{font-weight:600}
.skyx-findings{min-width:760px}
.skyx-sev{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700;text-transform:uppercase;white-space:nowrap}
.skyx-sev-critical{background:color-mix(in srgb,var(--err) 22%,var(--card));color:color-mix(in srgb,var(--err) 60%,var(--text));border:1px solid color-mix(in srgb,var(--err) 55%,var(--line))}
.skyx-sev-high{background:color-mix(in srgb,var(--err) 16%,var(--card));color:color-mix(in srgb,var(--err) 60%,var(--text));border:1px solid color-mix(in srgb,var(--err) 55%,var(--line))}
.skyx-sev-medium{background:color-mix(in srgb,#f59e0b 16%,var(--card));color:color-mix(in srgb,#f59e0b 60%,var(--text));border:1px solid color-mix(in srgb,#f59e0b 55%,var(--line))}
.skyx-sev-low{background:color-mix(in srgb,var(--accent) 16%,var(--card));color:color-mix(in srgb,var(--accent) 60%,var(--text));border:1px solid color-mix(in srgb,var(--accent) 55%,var(--line))}
.skyx-sev-info{background:color-mix(in srgb,var(--accent) 16%,var(--card));color:color-mix(in srgb,var(--accent) 60%,var(--text));border:1px solid color-mix(in srgb,var(--accent) 55%,var(--line))}
.skyx-actions{display:flex;gap:10px;flex-wrap:wrap;margin:12px 0 0}
.skyx-link{display:inline-block;background:var(--card-2);border:1px solid var(--line);border-radius:9px;padding:8px 12px;font-size:13px;color:var(--text);text-decoration:none}
.skyx-link:hover{background:color-mix(in srgb,var(--card-2) 72%,var(--text))}
.skyx-empty{padding:18px;opacity:.65;font-size:14px}
.skyx-muted{opacity:.65;font-size:12px}
.skyx-chips{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin:12px 0 0}
.skyx-chip{background:var(--card-2);border:1px solid var(--line);border-radius:10px;padding:10px 12px;min-width:0}
.skyx-chip .skyx-chip-label{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.04em;opacity:.65}
.skyx-chip strong{display:inline-block;font-size:18px;margin:2px 6px 0 0}
.recon-phases{display:flex;gap:10px;flex-wrap:wrap;margin:14px 0 4px}
.recon-phase{flex:1 1 220px;text-align:center;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--card-2);color:var(--text);font-weight:700;text-decoration:none}
.recon-phase.is-done{background:color-mix(in srgb,var(--ok) 16%,var(--card));border-color:var(--ok);color:color-mix(in srgb,var(--ok) 60%,var(--text))}
.recon-phase.is-active{background:color-mix(in srgb,var(--err) 16%,var(--card));border-color:var(--err);color:color-mix(in srgb,var(--err) 60%,var(--text))}
.recon-shots{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px;margin-top:10px}
.recon-shots figure{margin:0}
.recon-shots img{width:100%;height:auto;border:1px solid var(--line);border-radius:8px;display:block}
.recon-shots figcaption{font-size:12px;opacity:.75;margin-top:4px;word-break:break-all}
.recon-code{background:var(--card-2);border:1px solid var(--line);border-radius:10px;padding:12px;max-height:420px;overflow:auto}
.recon-code pre{margin:0;font-size:12px;line-height:1.5;white-space:pre-wrap;word-break:break-all}
.recon-mark-route{background:rgba(234,179,8,.28);color:#fde68a;border-radius:3px;padding:0 2px}
.recon-mark-secret{background:rgba(239,68,68,.28);color:#fecaca;border-radius:3px;padding:0 2px}
.recon-jslink{display:inline-block;margin:0 6px 6px 0;padding:4px 9px;border-radius:999px;border:1px solid var(--line);background:var(--card-2);color:var(--accent);font-size:12px;text-decoration:none}
.recon-jslink.is-active{background:color-mix(in srgb,var(--accent) 22%,var(--card));color:var(--text)}
.skyx-js-layout{display:grid;grid-template-columns:minmax(220px,300px) 1fr;gap:14px;margin-top:10px}
@media(max-width:760px){.skyx-js-layout{grid-template-columns:1fr}}
.skyx-js-list{display:flex;flex-direction:column;gap:4px;max-height:420px;overflow:auto;border:1px solid var(--line);border-radius:10px;padding:6px;background:var(--card-2)}
.skyx-js-item{display:flex;flex-direction:column;gap:2px;padding:7px 9px;border-radius:7px;text-decoration:none;color:inherit;border:1px solid transparent}
.skyx-js-item:hover{background:rgba(148,163,184,.12)}
.skyx-js-item.is-active{background:rgba(56,189,248,.14);border-color:rgba(56,189,248,.45)}
.skyx-js-name{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12px;word-break:break-all}
.skyx-js-meta{font-size:10px;opacity:.65;text-transform:uppercase;letter-spacing:.04em}
.skyx-js-detail{min-width:0}
.skyx-chip em{display:block;font-size:11px;font-style:normal;opacity:.7;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.skyx-chip[data-type=success]{border-color:color-mix(in srgb,var(--ok) 55%,var(--line))}
.skyx-chip[data-type=load]{border-color:color-mix(in srgb,#f59e0b 55%,var(--line))}
.skyx-chip[data-type=exploit]{border-color:color-mix(in srgb,var(--err) 55%,var(--line))}
.skyx-chip[data-type=error]{border-color:color-mix(in srgb,var(--err) 55%,var(--line))}
.skyx-terminal{margin-top:12px;background:color-mix(in srgb,var(--card) 55%,var(--bg));border:1px solid var(--line);border-radius:12px;overflow:hidden}
.skyx-term-head{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 12px;border-bottom:1px solid var(--line);background:var(--bg)}
.skyx-live{font-size:11px;opacity:.7;letter-spacing:.08em;text-transform:uppercase}
.skyx-terminal-output{height:420px;overflow:auto;padding:12px;font-size:12px;line-height:1.45;white-space:pre-wrap;word-break:break-word;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.skyx-console-banner{display:flex;align-items:center;gap:12px;color:var(--muted);margin:0 0 10px;line-height:1.35}
.skyx-console-mark{width:64px;height:64px;object-fit:contain;flex:0 0 auto}
.skyx-console-brand{display:flex;flex-direction:column;gap:2px;min-width:0}
.skyx-console-banner .b{color:var(--text);font-weight:600}
.skyx-console-banner .c{color:var(--accent)}
.skyx-console-banner .d{color:color-mix(in srgb,var(--muted) 72%,var(--bg))}
.skyx-prompt-line{color:var(--accent);font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.skyx-line{padding:1px 0;border-left:2px solid transparent;padding-left:8px}
.skyx-line.skyx-success{border-left-color:var(--ok)}
.skyx-line.skyx-load{border-left-color:#f59e0b}
.skyx-line.skyx-exploit{border-left-color:var(--err)}
.skyx-line.skyx-error{border-left-color:var(--err);background:rgba(239,68,68,.06)}
.skyx-log{background:color-mix(in srgb,var(--card) 55%,var(--bg));border:1px solid var(--line);border-radius:10px;padding:12px;max-height:420px;overflow:auto;font-size:12px;line-height:1.45;white-space:pre-wrap;word-break:break-word;opacity:.92}
.skyx-terminal{position:relative;overflow:hidden}
.skyx-terminal::before{content:'';position:absolute;top:0;left:-45%;width:45%;height:2px;background:linear-gradient(90deg,transparent,var(--accent),transparent);animation:skyx-scan 1.8s linear infinite;z-index:2;pointer-events:none;display:none}
.skyx-terminal.is-running::before{display:block}
@keyframes skyx-scan{0%{left:-45%}100%{left:105%}}
.skyx-spinner{width:14px;height:14px;border:2px solid var(--line);border-top-color:var(--accent);border-radius:50%;display:none;animation:skyx-spin .8s linear infinite;flex:0 0 auto}
.skyx-terminal.is-running .skyx-spinner{display:inline-block}
.skyx-term-running{display:inline-flex;align-items:center;gap:8px;flex:0 0 auto}
.skyx-term-racoon{width:20px;height:20px;object-fit:contain;flex:0 0 auto;opacity:.95}
@media (prefers-reduced-motion: no-preference){.skyx-terminal.is-running .skyx-term-racoon{animation:rac-blink 1s ease-in-out infinite}}
@keyframes skyx-spin{to{transform:rotate(360deg)}}
.skyx-progress{display:none;height:6px;border-radius:999px;background:var(--bg);overflow:hidden;margin:8px 0 0}
.skyx-terminal.is-running .skyx-progress{display:block}
.skyx-progress::after{content:'';display:block;height:100%;width:40%;background:linear-gradient(90deg,transparent,var(--accent),transparent);animation:skyx-progress 1.4s linear infinite}
@keyframes skyx-progress{0%{transform:translateX(-100%)}100%{transform:translateX(250%)}}
.skyx-processing{display:none;font-size:11px;color:var(--muted);margin-top:6px}
.skyx-terminal.is-running .skyx-processing{display:block}
.skyx-live::before{content:'';display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--ok);margin-right:6px;animation:skyx-pulse 1s ease-in-out infinite}
.skyx-live.is-done::before{animation:none;opacity:.35}
.skyx-terminal.is-done::before,.skyx-terminal.is-failed::before{display:none}
@keyframes skyx-pulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.35;transform:scale(.8)}}
.skyx-master-form{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:0 0 18px}
.skyx-toggle{display:inline-flex;align-items:center;gap:10px;background:var(--card-2);border:1px solid var(--line);color:var(--text);border-radius:999px;padding:8px 14px;font:inherit;font-size:13px;cursor:pointer}
.skyx-toggle:disabled{opacity:.6;cursor:not-allowed}
.skyx-switch{width:34px;height:18px;border-radius:999px;background:var(--line);position:relative;display:inline-block;transition:background .15s}
.skyx-switch::after{content:'';position:absolute;top:2px;left:2px;width:14px;height:14px;border-radius:50%;background:#fff;transition:transform .15s}
.skyx-toggle.toggle-off .skyx-switch{background:#b91c1c}
.skyx-toggle.toggle-off .skyx-switch::after{transform:translateX(16px)}
.skyx-toggle.toggle-on .skyx-switch{background:#15803d}
.skyx-toggle.toggle-on .skyx-switch::after{transform:translateX(16px)}
.skyx-master-state{font-size:12px;opacity:.75}
.skyx-modal-backdrop{position:fixed;inset:0;background:rgba(3,7,18,.82);z-index:9999;display:flex;align-items:center;justify-content:center;padding:24px}
.skyx-modal{width:min(1100px,100%);max-height:92vh;background:var(--card);border:1px solid var(--line);border-radius:16px;overflow:auto;box-shadow:0 24px 80px rgba(0,0,0,.6)}
.skyx-modal-bar{display:flex;justify-content:space-between;align-items:center;padding:12px 16px;background:var(--card-2);border-bottom:1px solid var(--line);font-weight:600;position:sticky;top:0;z-index:2}
.skyx-modal-close{color:var(--text);text-decoration:none;font-size:24px;line-height:1;padding:0 6px;margin-left:auto}
.skyx-banner{display:flex;gap:16px;align-items:flex-start;padding:16px;border-bottom:1px solid var(--line);background:var(--card-2)}
.skyx-banner-art{margin:0;flex:0 0 auto;display:flex;align-items:center;justify-content:center;background:var(--card-2);border:1px solid var(--line);border-radius:10px;padding:10px 14px}
.skyx-banner-logo{display:block;height:44px;width:auto;max-width:190px;object-fit:contain;filter:hue-rotate(-27deg);transition:filter .35s ease}
html[data-theme="dracula"] .skyx-banner-logo{filter:hue-rotate(21deg)}
html[data-theme="ares"] .skyx-banner-logo{filter:hue-rotate(147deg)}
html[data-theme="racoon"] .skyx-banner-logo{filter:hue-rotate(-5deg)}
.skyx-banner strong{display:block;font-size:16px;margin-bottom:4px}
@media(max-width:640px){.skyx-banner{flex-direction:column}}
</style>

<div class="skyx-wrap">
  <div class="skyx-head">
    <h1 class="skyx-sr-only"><?= e(t('skyx.title')) ?> · racoon / skyProxy</h1>
    <?php if ($jobPage): ?>
    <img class="skyx-head-logo" src="/assets/skyx-logo.png" alt="skyX">
    <?php else: ?>
    <div class="skyx-brand" aria-hidden="true">
      <img class="skyx-brand-mark" src="/assets/racoon-icon.png" alt="">
      <div class="skyx-brand-text">
        <span class="skyx-brand-line">// racoon⁵</span>
        <span class="skyx-brand-line skyx-brand-dim">// github.com/evlskyy/racoon5</span>
        <span class="skyx-brand-line skyx-brand-dim">Racoon⁵ © 2026 · Self-hosted - Made with 🖤️</span>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <?php if ($error !== ''): ?>
    <div class="skyx-error"><?= e($error) ?></div>
  <?php endif; ?>

  <?php if ($flash !== null): ?>
    <?php if (!empty($flash['ok'])): ?>
      <div class="skyx-notice"><?= e(t((string) ($flash['enabled'] ? 'skyx.toggle_on_done' : 'skyx.toggle_off_done'), ['count' => (int) ($flash['resumed'] ?? $flash['killed'] ?? 0)])) ?></div>
    <?php else: ?>
      <div class="skyx-error"><?= e((string) ($flash['error'] ?? '') === 'proxy_down' ? t('skyx.toggle_proxy_down') : t('skyx.toggle_error')) ?></div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if (!$jobPage): ?>
  <form method="post" action="skyx" class="skyx-master-form">
    <input type="hidden" name="action" value="proxy_toggle">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="enable" value="<?= $masterOn ? '0' : '1' ?>">
    <button type="submit" class="skyx-toggle <?= $masterOn ? 'toggle-off' : 'toggle-on' ?>">
      <span class="skyx-switch"></span>
      <span><?= e($masterOn ? t('skyx.proxy_off_btn') : t('skyx.proxy_on_btn')) ?></span>
    </button>
  </form>

  <div class="skyx-grid">
    <button type="button" class="skyx-console-restore" id="skyx-console-restore" hidden>▸ racoon⁵ ~ skyX · <?= e(t('skyx.win_reopen')) ?></button>
    <section class="skyx-card skyx-console-card">
      <div class="skyx-console-bar">
        <button type="button" class="skyx-dot red" id="skyx-dot-close" title="<?= e(t('skyx.win_close')) ?>" aria-label="<?= e(t('skyx.win_close')) ?>"></button>
        <button type="button" class="skyx-dot yellow" id="skyx-dot-min" title="<?= e(t('skyx.win_min')) ?>" aria-label="<?= e(t('skyx.win_min')) ?>" aria-pressed="false"></button>
        <button type="button" class="skyx-dot green" id="skyx-dot-max" title="<?= e(t('skyx.win_max')) ?>" aria-label="<?= e(t('skyx.win_max')) ?>" aria-pressed="false"></button>
        <span class="skyx-console-title">racoon⁵ ~ skyX</span>
        <span class="skyx-console-badge">engine</span>
      </div>
      <div class="skyx-console-body">
      <h2 class="skyx-sr-only"><?= e(t('skyx.run')) ?></h2>
      <p class="skyx-prompt" aria-hidden="true"><span class="skyx-user">racoon@skyx</span><span>:</span><span class="skyx-path">~</span><span class="skyx-cmd">$ skyx --run</span></p>
      <?php if (!$masterOn): ?>
        <div class="skyx-error"><?= e(t('skyx.master_off_error')) ?></div>
      <?php endif; ?>
      <form method="post" action="skyx" class="skyx-form" id="skyx-form">
        <input type="hidden" name="action" value="start">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

        <div id="skyx-target-wrap">
          <label for="skyx-target" id="skyx-target-label"><?= e(t('skyx.target')) ?></label>
          <input id="skyx-target" type="text" name="target" required maxlength="2048" placeholder="https://target.example.com" value="<?= e($target) ?>">
          <div class="skyx-hint" id="skyx-target-hint-url"><?= e(t('skyx.target_hint_url')) ?></div>
          <div class="skyx-hint" id="skyx-target-hint-dir" hidden><?= e(t('skyx.target_hint_dir')) ?></div>
        </div>

        <label for="skyx-command"><?= e(t('skyx.command')) ?></label>
        <select id="skyx-command" name="command">
          <option value="scan" <?= $command === 'scan' ? 'selected' : '' ?>><?= e(t('skyx.module_scan')) ?></option>
          <option value="vuln" <?= $command === 'vuln' ? 'selected' : '' ?>><?= e(t('skyx.module_vuln')) ?></option>
          <option value="cve-2026-32746" <?= $command === 'cve-2026-32746' ? 'selected' : '' ?>><?= e(t('skyx.module_cve_2026_32746')) ?></option>
          <option value="headers" <?= $command === 'headers' ? 'selected' : '' ?>><?= e(t('skyx.module_headers')) ?></option>
          <option value="fingerprint" <?= $command === 'fingerprint' ? 'selected' : '' ?>><?= e(t('skyx.module_fingerprint')) ?></option>
          <option value="api" <?= $command === 'api' ? 'selected' : '' ?>><?= e(t('skyx.module_api')) ?></option>
          <option value="subdomains" <?= $command === 'subdomains' ? 'selected' : '' ?>><?= e(t('skyx.module_subdomains')) ?></option>
          <option value="recon" <?= $command === 'recon' ? 'selected' : '' ?>><?= e(t('skyx.module_recon')) ?></option>
          <option value="terminal" <?= $command === 'terminal' ? 'selected' : '' ?>><?= e(t('skyx.terminal_title')) ?></option>
          <?php if (is_admin($user)): ?>
          <option value="skill" <?= $command === 'skill' ? 'selected' : '' ?>><?= e(t('skyx.command_skill')) ?></option>
          <?php endif; ?>
          <?php if ($canUseNettacker): ?>
          <option value="nettacker" <?= $command === 'nettacker' ? 'selected' : '' ?>><?= e(t('skyx.command_nettacker')) ?></option>
        <?php endif; ?>
          <option value="list-scans" <?= $command === 'list-scans' ? 'selected' : '' ?>><?= e(t('skyx.list_scans')) ?></option>
        </select>

        <?php if ($seccollectBaseReal !== false): ?>
        <div class="skyx-seccollect" id="skyx-seccollect-panel"<?= in_array($command, ['scan', 'subdomains', 'recon'], true) ? '' : ' style="display:none"' ?>>
          <div class="skyx-seccollect-head">
            <span class="skyx-seccollect-badge">SecCollection</span>
          </div>
          <label for="skyx-seccollect-file"><?= e(t('skyx.seccollect_pick')) ?></label>
          <select id="skyx-seccollect-file" name="seccollect_file">
            <option value=""><?= e(t('skyx.seccollect_none')) ?></option>
            <?php foreach ($seccollectCats as $catKey => $cat): ?>
              <?php if (!empty($cat['files'])): ?>
              <optgroup label="<?= e($cat['label']) ?>">
                <?php foreach ($cat['files'] as $f): ?>
                <option value="<?= e($catKey . '|' . $f['rel']) ?>" data-path="<?= e($f['rel']) ?>"<?= $seccollectFile === $catKey . '|' . $f['rel'] ? ' selected' : '' ?>><?= e($f['name']) ?> (<?= e($f['size_h']) ?>)</option>
                <?php endforeach; ?>
              </optgroup>
              <?php endif; ?>
            <?php endforeach; ?>
          </select>
          <div class="skyx-hint skyx-seccollect-resolved" id="skyx-seccollect-resolved" hidden></div>
          <div class="skyx-hint"><?= e(t('skyx.seccollect_hint')) ?></div>
        </div>
        <?php else: ?>
        <div class="skyx-hint"><?= e(t('skyx.seccollect_missing')) ?></div>
        <?php endif; ?>

        <div data-options="scan">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_scan')) ?></h3>
          <label for="skyx-threads"><?= e(t('skyx.threads')) ?></label>
          <input id="skyx-threads" type="number" name="threads" min="1" max="64" value="<?= (int) $threads ?>">

          <label for="skyx-wordlist"><?= e(t('skyx.wordlist')) ?></label>
          <input id="skyx-wordlist" type="text" name="wordlist" maxlength="500" placeholder="/path/wordlist.txt" value="<?= e($wordlist) ?>">
          <div class="skyx-hint"><?= e(t('skyx.wordlist_help')) ?></div>

          <label for="skyx-format"><?= e(t('skyx.format')) ?></label>
          <select id="skyx-format" name="format">
            <?php foreach (SKYX_FORMATS as $fmt): ?>
              <option value="<?= e($fmt) ?>" <?= $format === $fmt ? 'selected' : '' ?>><?= e($fmt) ?></option>
            <?php endforeach; ?>
          </select>

          <label class="skyx-output-detail"><input type="checkbox" name="verbose" value="1" <?= $verbose ? 'checked' : '' ?>> <span><?= e(t('skyx.verbose')) ?></span></label>

          <fieldset class="skyx-fieldset skyx-phases">
            <legend><?= e(t('skyx.skip')) ?></legend>
            <label><input type="checkbox" name="skip_subdomains" value="1" <?= in_array('skip_subdomains', $skip, true) ? 'checked' : '' ?>> <?= e(t('skyx.skip_subdomains')) ?></label>
            <label><input type="checkbox" name="skip_vuln" value="1" <?= in_array('skip_vuln', $skip, true) ? 'checked' : '' ?>> <?= e(t('skyx.skip_vuln')) ?></label>
            <label><input type="checkbox" name="skip_auth" value="1" <?= in_array('skip_auth', $skip, true) ? 'checked' : '' ?>> <?= e(t('skyx.skip_auth')) ?></label>
            <label><input type="checkbox" name="skip_api" value="1" <?= in_array('skip_api', $skip, true) ? 'checked' : '' ?>> <?= e(t('skyx.skip_api')) ?></label>
          </fieldset>
        </div>

        <div data-options="vuln">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_module')) ?></h3>
          <label for="skyx-threads-vuln"><?= e(t('skyx.threads')) ?></label>
          <input id="skyx-threads-vuln" type="number" name="threads" min="1" max="64" value="<?= (int) $threads ?>">
          <label class="skyx-check"><input type="checkbox" name="verbose" value="1" <?= $verbose ? 'checked' : '' ?>> <span><?= e(t('skyx.verbose')) ?></span></label>
        </div>

        <div data-options="cve-2026-32746">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_module')) ?></h3>
          <label for="skyx-telnet-port"><?= e(t('skyx.telnet_port')) ?></label>
          <input id="skyx-telnet-port" type="number" name="telnet_port" min="1" max="65535" value="23">
          <div class="skyx-hint"><?= e(t('skyx.cve32746_hint')) ?></div>
        </div>

        <div data-options="headers">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_module')) ?></h3>
          <label class="skyx-check"><input type="checkbox" name="verbose" value="1" <?= $verbose ? 'checked' : '' ?>> <span><?= e(t('skyx.verbose')) ?></span></label>
        </div>

        <div data-options="fingerprint">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_module')) ?></h3>
          <label class="skyx-check"><input type="checkbox" name="verbose" value="1" <?= $verbose ? 'checked' : '' ?>> <span><?= e(t('skyx.verbose')) ?></span></label>
        </div>

        <div data-options="api">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_module')) ?></h3>
          <label for="skyx-spec"><?= e(t('skyx.spec')) ?></label>
          <input id="skyx-spec" type="text" name="spec" maxlength="2048" placeholder="https://example.com/openapi.json / /path/spec.json" value="<?= e($spec) ?>">
          <div class="skyx-hint"><?= e(t('skyx.spec_help')) ?></div>
          <label class="skyx-check"><input type="checkbox" name="verbose" value="1" <?= $verbose ? 'checked' : '' ?>> <span><?= e(t('skyx.verbose')) ?></span></label>
        </div>

        <div data-options="subdomains">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_module')) ?></h3>
          <label for="skyx-threads-sub"><?= e(t('skyx.threads')) ?></label>
          <input id="skyx-threads-sub" type="number" name="threads" min="1" max="64" value="<?= (int) $threads ?>">
          <label for="skyx-wordlist-sub"><?= e(t('skyx.wordlist')) ?></label>
          <input id="skyx-wordlist-sub" type="text" name="wordlist" maxlength="500" placeholder="/path/wordlist.txt" value="<?= e($wordlist) ?>">
          <div class="skyx-hint"><?= e(t('skyx.wordlist_help')) ?></div>
          <label class="skyx-check"><input type="checkbox" name="verbose" value="1" <?= $verbose ? 'checked' : '' ?>> <span><?= e(t('skyx.verbose')) ?></span></label>
        </div>

        <div data-options="recon">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_module')) ?></h3>
          <label for="skyx-threads-recon"><?= e(t('skyx.threads')) ?></label>
          <input id="skyx-threads-recon" type="number" name="threads" min="1" max="64" value="<?= (int) $threads ?>">
          <label for="skyx-wordlist-recon"><?= e(t('skyx.wordlist')) ?></label>
          <input id="skyx-wordlist-recon" type="text" name="wordlist" maxlength="500" placeholder="/path/wordlist.txt" value="<?= e($wordlist) ?>">
          <div class="skyx-hint"><?= e(t('skyx.recon_patch_hint')) ?></div>
          <p class="skyx-hint"><?= e(t('skyx.recon_hint')) ?></p>
        </div>

        <div data-options="terminal">
          <p class="skyx-hint"><?= e(t('skyx.terminal_module_hint')) ?></p>
        </div>

        <div data-options="skill">
          <h3 style="margin-top:16px"><?= e(t('skyx.skill_panel_title')) ?></h3>
          <label for="skyx-skill-name"><?= e(t('skyx.skill_name')) ?></label>
          <input id="skyx-skill-name" type="text" name="skill_name" list="skyx-skill-list" maxlength="64" placeholder="subagent-driven-development" value="<?= e($skillName ?? '') ?>">
          <datalist id="skyx-skill-list">
            <option value="subagent-driven-development"></option>
            <option value="scrapling-official"></option>
          </datalist>
          <div class="skyx-hint"><?= e(t('skyx.skill_name_help')) ?></div>

          <label for="skyx-skill-task"><?= e(t('skyx.skill_task')) ?></label>
          <textarea id="skyx-skill-task" name="skill_task" rows="5" maxlength="8000" required placeholder="Tugas/lingkup untuk skill ini..."><?= e($skillTask ?? '') ?></textarea>
          <div class="skyx-hint"><?= e(t('skyx.skill_task_help')) ?></div>

          <label for="skyx-skill-runtime"><?= e(t('skyx.skill_runtime')) ?></label>
          <select id="skyx-skill-runtime" name="skill_runtime">
            <option value="dry-run" <?= ($skillRuntime ?? 'dry-run') === 'dry-run' ? 'selected' : '' ?>><?= e(t('skyx.skill_runtime_dry')) ?></option>
            <option value="openai" <?= ($skillRuntime ?? '') === 'openai' ? 'selected' : '' ?>><?= e(t('skyx.skill_runtime_openai')) ?></option>
          </select>

          <label for="skyx-skill-timeout"><?= e(t('skyx.skill_timeout')) ?></label>
          <input id="skyx-skill-timeout" type="number" name="skill_timeout" min="10" max="900" value="<?= (int) ($skillTimeout ?? 300) ?>">

          <label for="skyx-skill-args"><?= e(t('skyx.skill_args')) ?></label>
          <textarea id="skyx-skill-args" name="skill_args" rows="3" placeholder='{"focus":"contoh"}'><?= e($skillArgs ?? '') ?></textarea>
          <input type="hidden" name="skill_tools" value="[]">
          <div class="skyx-hint"><?= e(t('skyx.skill_tools_lock')) ?></div>
        </div>

        <div data-options="list-scans">
          <p class="skyx-hint"><?= e(t('skyx.history_note')) ?></p>
        </div>

        <div data-options="nettacker">
          <h3 style="margin-top:16px"><?= e(t('skyx.options_nettacker')) ?></h3>
          <label for="skyx-modules"><?= e(t('skyx.modules')) ?></label>
          <input id="skyx-modules" type="text" name="modules" list="skyx-module-list" maxlength="500" placeholder="port_scan,http_status_scan" value="<?= e($modules) ?>">
          <datalist id="skyx-module-list">
            <option value="port_scan"></option>
            <option value="http_status_scan"></option>
            <option value="http_headers_scan"></option>
            <option value="dns_records"></option>
            <option value="whois"></option>
            <option value="default_credentials"></option>
            <option value="sql_injection"></option>
            <option value="xss"></option>
            <option value="directory_brute_force"></option>
            <option value="all"></option>
          </datalist>
          <div class="skyx-hint"><?= e(t('skyx.modules_help')) ?></div>

          <label for="skyx-nettacker-threads"><?= e(t('skyx.threads')) ?></label>
          <input id="skyx-nettacker-threads" type="number" name="threads" min="1" max="64" value="<?= (int) $threads ?>">

          <label for="skyx-nettacker-format"><?= e(t('skyx.format')) ?></label>
          <select id="skyx-nettacker-format" name="format">
            <?php foreach (['json', 'html', 'txt'] as $fmt): ?>
              <option value="<?= e($fmt) ?>" <?= $format === $fmt ? 'selected' : '' ?>><?= e($fmt) ?></option>
            <?php endforeach; ?>
          </select>

          <div class="skyx-hint"><?= e(t('skyx.nettacker_note')) ?></div>
        </div>

        <div id="skyx-proxy-wrap">
          <label class="skyx-check">
            <input type="checkbox" name="proxy" value="1" <?= $proxy ? 'checked' : '' ?>>
            <span><?= e(t('skyx.proxy')) ?><br><span class="skyx-muted"><?= e(t('skyx.proxy_note')) ?></span></span>
          </label>
        </div>

        <button type="submit" class="skyx-btn skyx-run-btn" style="margin-top:16px" <?= $masterOn ? '' : 'disabled' ?>>
          <span class="skyx-run-icon" aria-hidden="true"><svg viewBox="0 0 20 20"><path d="M4 3.2v13.6c0 .7.8 1.1 1.4.7l9.8-6.8c.5-.4.5-1.1 0-1.4L5.4 2.5c-.6-.4-1.4 0-1.4.7z"></path></svg></span>
          <span><?= e(t('skyx.run')) ?></span>
        </button>
      </form>
      <p class="skyx-hint"><?= e(t('skyx.hint_authorized')) ?></p>
      </div>
    </section>

    <section class="skyx-card">
      <h2><?= e(t('skyx.jobs')) ?></h2>
      <?php if (!$jobs): ?>
        <div class="skyx-empty"><?= e(t('skyx.no_jobs')) ?></div>
      <?php else: ?>
        <div style="overflow:auto">
          <table class="skyx-table">
            <thead><tr><th><?= e(t('skyx.target')) ?></th><th><?= e(t('skyx.command_label')) ?></th><th><?= e(t('skyx.proxy_label')) ?></th><th><?= e(t('skyx.status')) ?></th><th><?= e(t('skyx.started')) ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($jobsForTable as $j): ?>
              <?php $jId = (string) ($j['id'] ?? ''); ?>
              <tr>
                <td><a href="skyx?job=<?= e(rawurlencode($jId)) ?>"><span class="skyx-target"><?= e(skyx_target_label($j)) ?></span></a></td>
                <td><?= e((string) ($j['command'] ?? '')) ?></td>
                <td><?= !empty($j['proxy']) ? e(t('skyx.local_proxy')) : e(t('skyx.direct')) ?></td>
                <td><span class="skyx-pill <?= e(skyx_status_class((string) ($j['status'] ?? ''))) ?>"><?= e(skyx_status_label((string) ($j['status'] ?? ''))) ?></span></td>
                <td class="skyx-muted"><?= e(substr((string) ($j['started'] ?? $j['created'] ?? '-'), 0, 19)) ?></td>
                <td>
                  <a href="skyx?job=<?= e(rawurlencode($jId)) ?>"><?= e(t('skyx.detail')) ?></a>
                  <?php if (!in_array((string) ($j['status'] ?? ''), ['queued', 'running'], true)): ?>
                  <form method="post" style="display:inline;margin-left:10px" data-confirm="<?= e(t('skyx.delete_confirm')) ?>">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="delete_job">
                    <input type="hidden" name="job" value="<?= e($jId) ?>">
                    <button class="btn ghost small skyx-cancel-btn" type="submit"><?= e(t('skyx.delete_job')) ?></button>
                  </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php if ($canUseNettacker && $nettackerJobs): ?>
        <h3><?= e(t('skyx.nettacker_results')) ?></h3>
        <p class="skyx-hint"><?= e(t('skyx.nettacker_panel_hint')) ?></p>
        <div style="overflow:auto">
          <table class="skyx-table">
            <thead><tr><th><?= e(t('skyx.target')) ?></th><th><?= e(t('skyx.modules')) ?></th><th><?= e(t('skyx.findings')) ?></th><th><?= e(t('skyx.status')) ?></th><th><?= e(t('skyx.report')) ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($nettackerJobs as $j): ?>
              <?php $jId = (string) ($j['id'] ?? ''); ?>
              <tr>
                <td><a href="skyx?job=<?= e(rawurlencode($jId)) ?>"><span class="skyx-target"><?= e(skyx_target_label($j)) ?></span></a></td>
                <td><code><?= e((string) ($j['modules'] ?? '-')) ?></code></td>
                <td><?= (int) ($j['findings_count'] ?? 0) ?></td>
                <td><span class="skyx-pill <?= e(skyx_status_class((string) ($j['status'] ?? ''))) ?>"><?= e(skyx_status_label((string) ($j['status'] ?? ''))) ?></span></td>
                <td><?php if (!empty($j['report'])): ?><a href="skyx_download.php?job=<?= e(rawurlencode($jId)) ?>&amp;type=report"><?= e(t('skyx.download_report')) ?></a><?php else: ?><?= e(t('skyx.no_report')) ?><?php endif; ?></td>
                <td><a href="skyx?job=<?= e(rawurlencode($jId)) ?>"><?= e(t('skyx.detail')) ?></a></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <?php endif; ?>

  <?php if ($job !== null): ?>
  <?php if ($modal): ?>
  <div class="skyx-modal-backdrop">
    <div class="skyx-modal">
      <div class="skyx-modal-bar">
        <a class="skyx-modal-close" href="skyx" aria-label="<?= e(t('skyx.modal_close')) ?>">×</a>
      </div>
      <div class="skyx-banner">
        <div class="skyx-banner-art" aria-hidden="true"><img class="skyx-banner-logo" src="/assets/skyx-logo.png" alt=""></div>
        <div>
          <strong><?= e(t('skyx.modal_welcome')) ?></strong>
          <div class="skyx-muted"><?= e(t('skyx.modal_note')) ?></div>
        </div>
      </div>
  <?php endif; ?>
    <section class="skyx-card" style="margin-top:18px">
      <div class="skyx-card-head">
        <div>
          <h2><?= e(skyx_target_label($job)) ?></h2>
          <div class="skyx-muted" style="margin-top:4px">
            <?= e((string) ($job['command'] ?? '')) ?> · ID <?= e((string) ($job['id'] ?? '')) ?>
          </div>
        </div>
        <span class="skyx-pill <?= e(skyx_status_class((string) ($job['status'] ?? ''))) ?>"><?= e(skyx_status_label((string) ($job['status'] ?? ''))) ?></span>
      </div>

      <div class="skyx-meta">
        <div><b><?= e(t('skyx.proxy_label')) ?>:</b> <?= !empty($job['proxy']) ? e(t('skyx.local_proxy')) : e(t('skyx.direct')) ?></div>
        <?php if (!$isHistory): ?>
        <div><b><?= e(t('skyx.threads_label')) ?>:</b> <?= e((string) ($job['threads'] ?? '-')) ?></div>
        <div><b><?= e(t('skyx.format_label')) ?>:</b> <?= e((string) ($job['format'] ?? '-')) ?></div>
        <?php if (!$isHistory && !empty($job['modules'])): ?><div><b><?= e(t('skyx.modules')) ?>:</b> <code><?= e((string) $job['modules']) ?></code></div><?php endif; ?>
        <?php endif; ?>
        <div><b><?= e(t('skyx.exit')) ?>:</b> <?= $job['exit'] === null ? '-' : e((string) $job['exit']) ?></div>
        <div><b><?= e(t('skyx.started')) ?>:</b> <?= e(substr((string) ($job['started'] ?? '-'), 0, 19)) ?></div>
        <div><b><?= e(t('skyx.finished')) ?>:</b> <?= e(substr((string) ($job['finished'] ?? '-'), 0, 19)) ?></div>
      </div>

      <?php if (!empty($job['wordlist']) || !empty($job['spec']) || !empty($job['verbose'])): ?>
        <div class="skyx-muted" style="margin-top:8px">
          <?php if (!empty($job['wordlist'])): ?><?= e(t('skyx.wordlist')) ?>: <code><?= e((string) $job['wordlist']) ?></code><?php endif; ?>
          <?php if (!empty($job['spec'])): ?><br><?= e(t('skyx.spec')) ?>: <code><?= e((string) $job['spec']) ?></code><?php endif; ?>
          <?php if (!empty($job['verbose'])): ?><br><?= e(t('skyx.verbose')) ?>: <?= e(t('skyx.yes')) ?><?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($job['error'])): ?>
        <div class="skyx-error" style="margin-top:14px"><?= e((string) $job['error']) ?></div>
      <?php endif; ?>

      <?php if (($job['command'] ?? '') === 'cve-2026-32746'): ?>
        <?php
          $cveVerdict = (string) ($job['cve_2026_32746'] ?? '');
          $cveReport = [];
          $cveReportPath = skyx_local_data_path((string) ($job['report'] ?? ''));
          if ($cveReportPath !== '' && is_file($cveReportPath)) {
              $cveRaw = json_decode((string) file_get_contents($cveReportPath), true);
              if (is_array($cveRaw)) {
                  $cveReport = $cveRaw;
              }
          }
          $cveClass = match ($cveVerdict) {
              'likely-vulnerable' => 'skyx-bad',
              'not-confirmed', 'not-exposed' => 'skyx-ok',
              default => 'skyx-wait',
          };
        ?>
        <h3>CVE-2026-32746</h3>
        <div class="skyx-meta">
          <div><b>Verdict:</b> <span class="skyx-pill <?= e($cveClass) ?>"><?= e($cveVerdict !== '' ? $cveVerdict : t('skyx.status_other')) ?></span></div>
          <?php if (isset($cveReport['host'])): ?><div><b>Target:</b> <code><?= e((string) $cveReport['host']) ?>:<?= (int) ($cveReport['port'] ?? 23) ?></code></div><?php endif; ?>
          <?php if (array_key_exists('baseline', $cveReport)): ?><div><b>Baseline:</b> <?= e((string) ($cveReport['baseline'] ?? '-')) ?></div><?php endif; ?>
          <?php if (array_key_exists('probe', $cveReport)): ?><div><b>Probe:</b> <?= e((string) ($cveReport['probe'] ?? '-')) ?></div><?php endif; ?>
        </div>
        <p class="skyx-hint"><?= e(t('skyx.cve32746_verdict_hint')) ?></p>
      <?php endif; ?>

      <?php if (($job['command'] ?? '') === 'nettacker'): ?>
        <h3><?= e(t('skyx.findings')) ?> (<?= (int) count($nettackerFindings) ?>)</h3>
        <?php if (!empty($job['nettacker_parse_error'])): ?>
          <div class="skyx-notice" style="margin-top:8px"><?= e((string) $job['nettacker_parse_error']) ?></div>
        <?php endif; ?>
        <?php if (!$nettackerFindings): ?>
          <div class="skyx-empty"><?= e(t('skyx.findings_empty')) ?></div>
        <?php else: ?>
          <div style="overflow:auto">
            <table class="skyx-table skyx-findings">
              <thead><tr><th><?= e(t('skyx.severity')) ?></th><th><?= e(t('skyx.module')) ?></th><th><?= e(t('skyx.finding')) ?></th><th><?= e(t('skyx.detail')) ?></th></tr></thead>
              <tbody>
              <?php foreach ($nettackerFindings as $f): ?>
                <?php $sev = (string) ($f['severity'] ?? 'info'); ?>
                <tr>
                  <td><span class="skyx-sev <?= e(skyx_severity_class($sev)) ?>"><?= e(strtoupper($sev)) ?></span></td>
                  <td><?= e((string) ($f['module'] ?? '-')) ?></td>
                  <td><?= e((string) ($f['title'] ?? '')) ?></td>
                  <td><?= e((string) ($f['description'] ?? '')) ?><?php if (!empty($f['target'])): ?><br><span class="skyx-muted"><?= e((string) $f['target']) ?><?= !empty($f['port']) ? ' :' . (int) $f['port'] : '' ?></span><?php endif; ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      <?php endif; ?>

      <?php if (($job['command'] ?? '') === 'recon'): ?>
        <?php
          $reconSteps = is_array($reconData['steps'] ?? null) ? $reconData['steps'] : [];
          $reconHosts = is_array($reconData['hosts'] ?? null) ? $reconData['hosts'] : [];
          $reconLive = array_values(array_filter($reconHosts, static fn (array $h): bool => !empty($h['live'])));
          $reconShots = is_array($reconData['screenshots'] ?? null) ? $reconData['screenshots'] : [];
          $reconDeleted = is_array($reconData['deleted'] ?? null) ? $reconData['deleted'] : [];
          $reconJsFiles = is_array($reconData['js_files'] ?? null) ? $reconData['js_files'] : [];
          $reconAnalysis = is_array($reconData['js_analysis'] ?? null) ? $reconData['js_analysis'] : [];
          $reconHidden = is_array($reconData['hidden'] ?? null) ? $reconData['hidden'] : [];
          $reconNuclei = is_array($reconData['nuclei'] ?? null) ? $reconData['nuclei'] : [];
          $reconFindings = is_array($reconNuclei['findings'] ?? null) ? $reconNuclei['findings'] : [];
          $reconDone = ($job['status'] ?? '') === 'done';
          $reconCount = static fn (string $k): int => (int) ($reconSteps[$k]['count'] ?? 0);
        ?>
        <div class="recon-phases">
          <span class="recon-phase <?= $reconDone ? 'is-done' : 'is-active' ?>"><?= e(t('skyx.recon_phase1')) ?><?= $reconDone ? ' ✓' : '' ?></span>
          <a class="recon-phase" href="flows"><?= e(t('skyx.recon_phase2')) ?></a>
        </div>
        <div class="skyx-actions">
          <a class="skyx-link" href="flows"><?= e(t('skyx.recon_phase2_link')) ?></a>
        </div>
        <?php if ($reconData === null): ?>
          <div class="skyx-notice" style="margin-top:12px"><?= e(t('skyx.recon_no_data')) ?></div>
        <?php else: ?>
          <div class="skyx-chips">
            <div class="skyx-chip"><span class="skyx-chip-label"><?= e(t('skyx.recon_cat_subdomains')) ?></span><strong><?= $reconCount('subfinder') ?></strong></div>
            <div class="skyx-chip"><span class="skyx-chip-label"><?= e(t('skyx.recon_cat_live')) ?></span><strong><?= count($reconLive) ?></strong></div>
            <div class="skyx-chip"><span class="skyx-chip-label"><?= e(t('skyx.recon_cat_deleted')) ?></span><strong><?= count($reconDeleted) ?></strong></div>
            <div class="skyx-chip"><span class="skyx-chip-label"><?= e(t('skyx.recon_cat_js')) ?></span><strong><?= count($reconJsFiles) ?></strong></div>
            <div class="skyx-chip"><span class="skyx-chip-label"><?= e(t('skyx.recon_cat_hidden')) ?></span><strong><?= count($reconHidden) ?></strong></div>
            <div class="skyx-chip"><span class="skyx-chip-label"><?= e(t('skyx.recon_cat_bugs')) ?></span><strong><?= count($reconFindings) ?></strong></div>
            <div class="skyx-chip"><span class="skyx-chip-label"><?= e(t('skyx.recon_cat_patch')) ?></span><strong><?= $reconCount('skyxss_patch') ?></strong></div>
          </div>

          <h3><?= e(t('skyx.recon_steps')) ?></h3>
          <div style="overflow:auto">
            <table class="skyx-table">
              <thead><tr><th>#</th><th>Tool</th><th><?= e(t('skyx.status')) ?></th><th><?= e(t('skyx.recon_count')) ?></th><th><?= e(t('skyx.detail')) ?></th></tr></thead>
              <tbody>
              <?php $stepNo = 0; foreach ($reconSteps as $stepKey => $step): $stepNo++; ?>
                <tr>
                  <td><?= $stepNo ?></td>
                  <td><code><?= e((string) ($step['tool'] ?? $stepKey)) ?></code></td>
                  <td><span class="skyx-pill <?= ($step['status'] ?? '') === 'done' ? 'skyx-ok' : (($step['status'] ?? '') === 'missing' ? 'skyx-run' : 'skyx-bad') ?>"><?= e(strtoupper((string) ($step['status'] ?? '-'))) ?></span></td>
                  <td><?= (int) ($step['count'] ?? 0) ?></td>
                  <td><?= e((string) ($step['note'] ?? '')) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <h3><?= e(t('skyx.recon_hosts')) ?> (<?= count($reconHosts) ?>)</h3>
          <?php if (!$reconHosts): ?>
            <div class="skyx-empty"><?= e(t('skyx.recon_no_data')) ?></div>
          <?php else: ?>
            <div style="overflow:auto">
              <table class="skyx-table">
                <thead><tr><th>Host</th><th>Status</th><th>HTTP</th><th>Title</th></tr></thead>
                <tbody>
                <?php foreach ($reconHosts as $h): ?>
                  <tr>
                    <td><code><?= e((string) ($h['host'] ?? '-')) ?></code></td>
                    <td><span class="skyx-pill <?= !empty($h['live']) ? 'skyx-ok' : 'skyx-wait' ?>"><?= e(!empty($h['live']) ? t('skyx.recon_live') : t('skyx.recon_dead')) ?></span></td>
                    <td><?= (int) ($h['status'] ?? 0) ?></td>
                    <td><?= e((string) ($h['title'] ?? '')) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>

          <?php if ($reconShots): ?>
            <h3><?= e(t('skyx.recon_screenshots')) ?> (<?= count($reconShots) ?>)</h3>
            <div class="recon-shots">
              <?php foreach ($reconShots as $shot): ?>
                <figure>
                  <img src="skyx_download.php?job=<?= e(rawurlencode((string) $job['id'])) ?>&amp;type=shot&amp;name=<?= e(rawurlencode((string) ($shot['file'] ?? ''))) ?>" alt="<?= e((string) ($shot['host'] ?? '')) ?>" loading="lazy">
                  <figcaption><?= e((string) ($shot['host'] ?? '')) ?><?php if (!empty($shot['anomalous'])): ?> <span class="skyx-pill skyx-run">ANOMALY<?= !empty($shot['tags']) ? ': ' . e(implode(', ', (array) $shot['tags'])) : '' ?></span><?php endif; ?></figcaption>
                </figure>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <?php if ($reconDeleted): ?>
            <h3><?= e(t('skyx.recon_deleted')) ?> (<?= count($reconDeleted) ?>)</h3>
            <div class="skyx-muted" style="font-family:ui-monospace,Menlo,Consolas,monospace;word-break:break-all">
              <?php foreach (array_slice($reconDeleted, 0, 40) as $dead): ?>
                <div><?= e((string) $dead) ?></div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <?php if ($reconAnalysis): ?>
            <?php $cur = $reconAnalysis[$reconJsIdx] ?? null; ?>
            <section id="js-analysis" class="skyx-js">
              <h3><?= e(t('skyx.recon_js')) ?> <span class="skyx-muted">(<?= count($reconAnalysis) ?>)</span></h3>
              <div class="skyx-js-layout">
                <nav class="skyx-js-list" aria-label="<?= e(t('skyx.recon_js')) ?>">
                  <?php foreach ($reconAnalysis as $ai => $a): ?>
                    <?php
                      $aRoutes = is_array($a['routes'] ?? null) ? count($a['routes']) : 0;
                      $aSecrets = is_array($a['secrets'] ?? null) ? count($a['secrets']) : 0;
                    ?>
                    <a class="skyx-js-item <?= $ai === $reconJsIdx ? 'is-active' : '' ?>" href="skyx?job=<?= e(rawurlencode((string) $job['id'])) ?>&amp;js=<?= $ai ?>#js-analysis">
                      <span class="skyx-js-name"><?= e((string) ($a['file'] ?? ('js-' . $ai))) ?></span>
                      <span class="skyx-js-meta"><?= $aRoutes ?> route · <?= $aSecrets ?> secret</span>
                    </a>
                  <?php endforeach; ?>
                </nav>
                <div class="skyx-js-detail">
            <?php if ($cur): ?>
              <div class="skyx-meta">
                <div><b>URL:</b> <code><?= e((string) ($cur['url'] ?? '-')) ?></code></div>
                <div><b><?= e(t('skyx.recon_routes')) ?>:</b> <?= count($cur['routes'] ?? []) ?></div>
                <div><b><?= e(t('skyx.recon_secrets')) ?>:</b> <?= count($cur['secrets'] ?? []) ?></div>
              </div>
              <?php if (!empty($cur['routes'])): ?>
                <div class="skyx-muted" style="margin-top:6px">
                  <?php foreach ($cur['routes'] as $r): ?><code><?= e((string) ($r['path'] ?? '')) ?></code> <span>(line <?= (int) ($r['line'] ?? 0) ?>)</span> · <?php endforeach; ?>
                </div>
              <?php endif; ?>
              <?php if (!empty($cur['secrets'])): ?>
                <div class="skyx-muted" style="margin-top:4px">
                  <?php foreach ($cur['secrets'] as $s): ?><code><?= e((string) ($s['kind'] ?? '')) ?>: <?= e((string) ($s['value'] ?? '')) ?></code> <span>(line <?= (int) ($s['line'] ?? 0) ?>)</span> · <?php endforeach; ?>
                </div>
              <?php endif; ?>
              <?php if ($reconJsLines): ?>
                <?php
                  $routePaths = array_column($cur['routes'] ?? [], 'path');
                  $secretVals = array_column($cur['secrets'] ?? [], 'value');
                ?>
                <div class="recon-code" style="margin-top:10px"><pre><?php foreach ($reconJsLines as $ln => $line): $esc = e($line); foreach ($routePaths as $rp) { if ($rp !== '') { $esc = str_replace(e($rp), '<mark class="recon-mark-route">' . e($rp) . '</mark>', $esc); } } foreach ($secretVals as $sv) { if ($sv !== '') { $esc = str_replace(e($sv), '<mark class="recon-mark-secret">' . e($sv) . '</mark>', $esc); } } ?><?= $ln + 1 ?>  <?= $esc ?>\n<?php endforeach; ?></pre></div>
              <?php endif; ?>
            <?php endif; ?>
                </div>
              </div>
            </section>
          <?php endif; ?>

          <?php if ($reconHidden): ?>
            <h3><?= e(t('skyx.recon_hidden')) ?> (<?= count($reconHidden) ?>)</h3>
            <div style="overflow:auto">
              <table class="skyx-table">
                <thead><tr><th>URL</th><th>HTTP</th></tr></thead>
                <tbody>
                <?php foreach ($reconHidden as $h): ?>
                  <tr><td><code><?= e((string) ($h['url'] ?? '-')) ?></code></td><td><?= (int) ($h['status'] ?? 0) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>

          <h3><?= e(t('skyx.recon_findings')) ?> (<?= count($reconFindings) ?>)</h3>
          <?php if (($reconNuclei['status'] ?? '') === 'missing'): ?>
            <div class="skyx-notice"><?= e(t('skyx.recon_nuclei_missing')) ?></div>
          <?php elseif (!$reconFindings): ?>
            <div class="skyx-empty"><?= e(t('skyx.findings_empty')) ?></div>
          <?php else: ?>
            <div style="overflow:auto">
              <table class="skyx-table">
                <thead><tr><th><?= e(t('skyx.severity')) ?></th><th><?= e(t('skyx.finding')) ?></th><th>Target</th></tr></thead>
                <tbody>
                <?php foreach ($reconFindings as $f): ?>
                  <?php $sev = (string) ($f['severity'] ?? 'info'); ?>
                  <tr>
                    <td><span class="skyx-sev <?= e(skyx_severity_class($sev)) ?>"><?= e(strtoupper($sev)) ?></span></td>
                    <td><?= e((string) ($f['name'] ?? '')) ?> <span class="skyx-muted"><?= e((string) ($f['template'] ?? '')) ?></span></td>
                    <td><?= e((string) ($f['matched'] ?? $f['host'] ?? '')) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      <?php endif; ?>

      

      

      <div class="skyx-actions">
        <?php if (!empty($job['report'])): ?>
          <a id="skyx-report-link" class="skyx-link" href="skyx_download.php?job=<?= e(rawurlencode((string) $job['id'])) ?>&amp;type=report"><?= e(t('skyx.download_report')) ?></a>
        <?php else: ?>
          <a id="skyx-report-link" class="skyx-link" href="#" style="display:none"><?= e(t('skyx.download_report')) ?></a>
        <?php endif; ?>
        <?php if (!empty($job['report_markdown'])): ?>
          <a class="skyx-link" href="skyx_download.php?job=<?= e(rawurlencode((string) $job['id'])) ?>&amp;type=report-md">Markdown</a>
        <?php endif; ?>
        <?php if (!empty($job['report_json'])): ?>
          <a class="skyx-link" href="skyx_download.php?job=<?= e(rawurlencode((string) $job['id'])) ?>&amp;type=report-json">JSON</a>
        <?php endif; ?>
        <a class="skyx-link" href="skyx_download.php?job=<?= e(rawurlencode((string) $job['id'])) ?>&amp;type=log"><?= e(t('skyx.download_log')) ?></a>
        <?php if (!empty($job['nettacker_findings'])): ?>
          <a class="skyx-link" href="skyx_download.php?job=<?= e(rawurlencode((string) $job['id'])) ?>&amp;type=findings"><?= e(t('skyx.download_findings')) ?></a>
        <?php endif; ?>
        <a class="skyx-link" href="skyx"><?= e(t('skyx.back')) ?></a>
      </div>

      <h3><?= e(t('skyx.events')) ?></h3>
      <div class="skyx-chips">
        <div class="skyx-chip" data-type="success"><span class="skyx-chip-label"><?= e(t('skyx.event_success')) ?></span><strong data-count="success">0</strong><em data-latest="success">—</em></div>
        <div class="skyx-chip" data-type="load"><span class="skyx-chip-label"><?= e(t('skyx.event_load')) ?></span><strong data-count="load">0</strong><em data-latest="load">—</em></div>
        <div class="skyx-chip" data-type="exploit"><span class="skyx-chip-label"><?= e(t('skyx.event_exploit')) ?></span><strong data-count="exploit">0</strong><em data-latest="exploit">—</em></div>
        <div class="skyx-chip" data-type="error"><span class="skyx-chip-label"><?= e(t('skyx.event_error')) ?></span><strong data-count="error">0</strong><em data-latest="error">—</em></div>
      </div>

      <?php
        $jobStatus = (string) ($job['status'] ?? '');
        $jobActive = in_array($jobStatus, ['queued', 'running'], true);
        $jobFinished = in_array($jobStatus, ['done', 'failed', 'cancelled'], true);
        $streamLabel = $jobFinished
            ? ($jobStatus === 'failed' || $jobStatus === 'cancelled' ? t('skyx.stream_error') : t('skyx.stream_done'))
            : t('skyx.stream_live');
      ?>
      <h3><?= e(t('skyx.terminal')) ?></h3>
      <div class="skyx-terminal<?= $jobActive ? ' is-running' : '' ?>">
        <div class="skyx-term-head">
          <span id="skyx-state" class="skyx-pill <?= e(skyx_status_class($jobStatus)) ?>"><?= e(skyx_status_label($jobStatus)) ?></span>
          <span class="skyx-term-running"><span class="skyx-spinner" aria-hidden="true"></span><img class="skyx-term-racoon" src="/assets/racoon-icon.png" alt="" aria-hidden="true"></span>
          <?php if ($jobActive): ?>
          <form method="post" style="margin:0">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="cancel_job">
            <input type="hidden" name="job" value="<?= e((string) ($job['id'] ?? '')) ?>">
            <button class="btn ghost small skyx-cancel-btn" type="submit" id="skyx-cancel-btn"><?= e(t('skyx.cancel_job')) ?> (Ctrl+C)</button>
          </form>
          <?php endif; ?>
          <span id="skyx-live" class="skyx-live<?= $jobFinished ? ' is-done' : '' ?>"><?= e($streamLabel) ?></span>
        </div>
        <div class="skyx-progress" aria-hidden="true"></div>
        <div class="skyx-processing"><?= e(t('skyx.processing')) ?></div>
        <div id="skyx-output" class="skyx-terminal-output">
          <div class="skyx-console-banner" aria-hidden="true">
            <img class="skyx-console-mark" src="/assets/racoon-icon.png" alt="">
            <div class="skyx-console-brand">
              <span class="b">// racoon⁵</span>
              <span class="d">// github.com/evlskyy/racoon5</span>
              <span class="d">Racoon⁵ © 2026 · Self-hosted - Made with 🖤️</span>
            </div>
          </div>
          <div class="skyx-line skyx-prompt-line" aria-hidden="true">racoon@skyx:~$ skyx <?= e((string) ($job['command'] ?? '')) ?> <?= e((string) ($job['target'] ?? '')) ?></div>
          <div class="skyx-line skyx-muted" data-placeholder="1"><?= e($jobFinished && $logTail === '' ? t('skyx.log_empty') : t('skyx.stream_wait')) ?></div>
        </div>
      </div>
      <noscript><pre class="skyx-log" style="margin-top:12px"><?= e($logTail !== '' ? $logTail : t('skyx.log_empty')) ?></pre></noscript>

      <?php if (!empty($job['status']) && in_array($job['status'], ['queued', 'running'], true)): ?>
        <p class="skyx-hint"><?= e(t('skyx.running_hint')) ?></p>
      <?php endif; ?>
    </section>
  <?php if ($modal): ?>
  </div></div>
  <?php endif; ?>
<?php endif; ?>
</div>

<script>
(function () {
  try { localStorage.removeItem('skyx.scc.v1'); } catch (e) {}
  var command = document.getElementById('skyx-command');
  if (!command) return;

  var sideWidgets = [];
  function sideCloseAll(except) {
    sideWidgets.forEach(function (w) {
      if (w !== except) w.close();
    });
  }
  function sideBuild(select) {
    if (!select || select.getAttribute('data-skyx-side-built') === '1') return;
    select.setAttribute('data-skyx-side-built', '1');

    var wrapper = document.createElement('div');
    wrapper.className = 'skyx-side-select';

    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'skyx-side-trigger';
    button.id = select.id + '-side-trigger';
    button.setAttribute('aria-haspopup', 'listbox');
    button.setAttribute('aria-expanded', 'false');
    var fieldLabel = document.querySelector('label[for="' + select.id + '"]');
    if (fieldLabel) {
      button.setAttribute('aria-label', fieldLabel.textContent.trim());
      fieldLabel.setAttribute('for', button.id);
    }

    var valueEl = document.createElement('span');
    valueEl.className = 'skyx-side-value';
    var chevron = document.createElement('span');
    chevron.className = 'skyx-side-chevron';
    chevron.textContent = '▾';
    chevron.setAttribute('aria-hidden', 'true');
    button.appendChild(valueEl);
    button.appendChild(chevron);

    var panel = document.createElement('div');
    panel.className = 'skyx-side-panel';
    panel.setAttribute('role', 'listbox');
    panel.hidden = true;

    var optionItems = [];
    function addOption(opt) {
      var item = document.createElement('button');
      item.type = 'button';
      item.className = 'skyx-side-option';
      item.setAttribute('role', 'option');
      item.setAttribute('aria-selected', 'false');
      var labelEl = document.createElement('span');
      labelEl.className = 'skyx-side-option-label';
      labelEl.textContent = opt.textContent.trim();
      var checkEl = document.createElement('span');
      checkEl.className = 'skyx-side-check';
      checkEl.textContent = '✓';
      checkEl.setAttribute('aria-hidden', 'true');
      item.appendChild(labelEl);
      item.appendChild(checkEl);
      item.addEventListener('click', function () {
        selectOption(opt.value);
      });
      panel.appendChild(item);
      optionItems.push({el: item, value: opt.value});
    }
    Array.prototype.forEach.call(select.children, function (child) {
      if (child.tagName === 'OPTGROUP') {
        var heading = document.createElement('div');
        heading.className = 'skyx-side-group';
        heading.textContent = child.label || child.getAttribute('label') || '';
        panel.appendChild(heading);
        Array.prototype.forEach.call(child.children, function (opt) { addOption(opt); });
      } else if (child.tagName === 'OPTION') {
        addOption(child);
      }
    });

    if (select.parentNode) select.parentNode.insertBefore(wrapper, select);
    wrapper.appendChild(button);
    wrapper.appendChild(panel);
    wrapper.appendChild(select);
    select.classList.add('skyx-side-native-hidden');
    select.setAttribute('tabindex', '-1');
    select.setAttribute('aria-hidden', 'true');

    var widget = {select: select, button: button, valueEl: valueEl, panel: panel, wrapper: wrapper, options: optionItems};

    function refresh() {
      var opt = select.options[select.selectedIndex];
      valueEl.textContent = opt ? opt.textContent.trim() : '';
      optionItems.forEach(function (item) {
        var selected = item.value === select.value;
        item.el.classList.toggle('is-selected', selected);
        item.el.setAttribute('aria-selected', selected ? 'true' : 'false');
      });
    }
    function open() {
      sideCloseAll(widget);
      refresh();
      panel.hidden = false;
      wrapper.classList.add('is-open');
      button.setAttribute('aria-expanded', 'true');
      var target = null;
      optionItems.forEach(function (item) { if (item.value === select.value) target = item.el; });
      if (!target && optionItems.length) target = optionItems[0].el;
      if (target) {
        target.focus();
        if (target.scrollIntoView) target.scrollIntoView({block: 'nearest'});
      }
    }
    function close(refocus) {
      panel.hidden = true;
      wrapper.classList.remove('is-open');
      button.setAttribute('aria-expanded', 'false');
      if (refocus) button.focus();
    }
    function selectOption(nextValue) {
      for (var i = 0; i < select.options.length; i++) {
        if (select.options[i].value === nextValue) { select.selectedIndex = i; break; }
      }
      refresh();
      close(false);
      select.dispatchEvent(new Event('change', {bubbles: true}));
      button.focus();
    }

    widget.refresh = refresh;
    widget.open = open;
    widget.close = close;

    button.addEventListener('click', function (ev) {
      ev.stopPropagation();
      if (panel.hidden) open();
      else close(false);
    });
    button.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowDown' || ev.key === 'Enter' || ev.key === ' ') {
        if (panel.hidden) { ev.preventDefault(); open(); }
      }
    });
    panel.addEventListener('keydown', function (ev) {
      var idx = -1;
      optionItems.forEach(function (item, i) { if (item.el === document.activeElement) idx = i; });
      if (ev.key === 'Escape') { ev.preventDefault(); close(true); }
      else if (ev.key === 'ArrowDown') {
        ev.preventDefault();
        if (optionItems.length) optionItems[Math.min(optionItems.length - 1, idx + 1)].el.focus();
      } else if (ev.key === 'ArrowUp') {
        ev.preventDefault();
        if (optionItems.length) optionItems[Math.max(0, idx - 1)].el.focus();
      } else if (ev.key === 'Home') {
        ev.preventDefault();
        if (optionItems.length) optionItems[0].el.focus();
      } else if (ev.key === 'End') {
        ev.preventDefault();
        if (optionItems.length) optionItems[optionItems.length - 1].el.focus();
      }
    });
    document.addEventListener('click', function (ev) {
      if (!wrapper.contains(ev.target)) close(false);
    });

    sideWidgets.push(widget);
    refresh();
    return widget;
  }
  sideBuild(command);
  sideBuild(document.getElementById('skyx-seccollect-file'));
  window.__skyxSideRefresh = function () {
    sideWidgets.forEach(function (w) { w.refresh(); });
  };
  var TARGET_LABEL_URL = <?= json_encode(t('skyx.target'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var TARGET_LABEL_DIR = <?= json_encode(t('skyx.directory_label'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var DEFAULT_DIR = <?= json_encode(__DIR__, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  function sync() {
    var value = command.value;
    var isTerminal = value === 'terminal';
    var isHistory = value === 'list-scans';
    var isNettacker = value === 'nettacker';
    var isSkill = value === 'skill';
    var isAgent = isTerminal;
    document.querySelectorAll('[data-options]').forEach(function (group) {
      var groupName = group.getAttribute('data-options');
      var active = groupName === value;
      group.style.display = active ? '' : 'none';
      group.querySelectorAll('input,select,textarea').forEach(function (el) { el.disabled = !active; });
    });
    var targetWrap = document.getElementById('skyx-target-wrap');
    var proxyWrap = document.getElementById('skyx-proxy-wrap');
    if (targetWrap) {
      targetWrap.style.display = (isHistory || isSkill) ? 'none' : '';
      var targetInput = targetWrap.querySelector('input');
      var targetLabel = document.getElementById('skyx-target-label');
      var targetHintUrl = document.getElementById('skyx-target-hint-url');
      var targetHintDir = document.getElementById('skyx-target-hint-dir');
      if (targetInput) {
        targetInput.disabled = isHistory || isSkill;
        targetInput.placeholder = isAgent ? DEFAULT_DIR : 'https://target.example.com';
        if (isAgent) {
          var curTarget = targetInput.value.trim();
          if (curTarget === '' || /^https?:\/\//i.test(curTarget)) {
            targetInput.value = DEFAULT_DIR;
          }
        }
      }
      if (targetLabel) targetLabel.textContent = isAgent ? TARGET_LABEL_DIR : TARGET_LABEL_URL;
      if (targetHintUrl) targetHintUrl.hidden = isAgent;
      if (targetHintDir) targetHintDir.hidden = !isAgent;
    }
    if (proxyWrap) {
      proxyWrap.style.display = (isHistory || isNettacker || isAgent || isSkill) ? 'none' : '';
      var proxyInput = proxyWrap.querySelector('input');
      if (proxyInput) proxyInput.disabled = isHistory || isNettacker || isAgent || isSkill;
    }
    if (scPanel) scPanel.style.display = scApplicable(value) ? '' : 'none';
    scSyncPath();
    if (window.__skyxSideRefresh) window.__skyxSideRefresh();
  }
  var scPanel = document.getElementById('skyx-seccollect-panel');
  var scSelect = document.getElementById('skyx-seccollect-file');
  var scResolved = document.getElementById('skyx-seccollect-resolved');

  function scApplicable(m) { return m === 'scan' || m === 'subdomains' || m === 'recon'; }
  function scSyncPath() {
    if (!scSelect || !scResolved) return;
    var opt = scSelect.options[scSelect.selectedIndex];
    var p = opt ? opt.getAttribute('data-path') : '';
    if (p) { scResolved.textContent = '→ seccollection/' + p; scResolved.hidden = false; }
    else { scResolved.hidden = true; }
  }
  if (scSelect) {
    scSelect.addEventListener('change', function () {
      var v = scSelect.value || '';
      if (v !== '') {
        var explo = v.split('|')[0].indexOf('exploiting') === 0;
        var cur = command.value;
        if (explo) { if (cur !== 'recon') { command.value = 'recon'; sync(); } }
        else if (cur === 'recon') { command.value = 'scan'; sync(); }
        else if (!scApplicable(cur)) { command.value = 'scan'; sync(); }
      }
      scSyncPath();
    });
  }
  command.addEventListener('change', sync);
  sync();
})();
(function () {
  var card = document.querySelector('.skyx-console-card');
  if (!card) return;
  var closeBtn = document.getElementById('skyx-dot-close');
  var minBtn = document.getElementById('skyx-dot-min');
  var maxBtn = document.getElementById('skyx-dot-max');
  var restore = document.getElementById('skyx-console-restore');
  if (!closeBtn || !minBtn || !maxBtn || !restore) return;
  function syncPressed() {
    minBtn.setAttribute('aria-pressed', card.classList.contains('is-min') ? 'true' : 'false');
    maxBtn.setAttribute('aria-pressed', card.classList.contains('is-max') ? 'true' : 'false');
  }
  closeBtn.addEventListener('click', function () {
    card.hidden = true;
    restore.hidden = false;
    restore.focus();
  });
  restore.addEventListener('click', function () {
    card.hidden = false;
    restore.hidden = true;
    closeBtn.focus();
  });
  minBtn.addEventListener('click', function () {
    if (card.hidden) return;
    var min = card.classList.toggle('is-min');
    if (min) card.classList.remove('is-max');
    syncPressed();
  });
  maxBtn.addEventListener('click', function () {
    if (card.hidden) return;
    var max = card.classList.toggle('is-max');
    if (max) card.classList.remove('is-min');
    syncPressed();
  });
})();
</script>

<?php if ($job !== null): ?>
<script>
(function () {
  const JOB_ID = <?= json_encode((string) $job['id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const INITIAL_STATUS = <?= json_encode($jobStatus, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const INITIAL_DONE = <?= $jobFinished ? 'true' : 'false' ?>;
  const STATUS_LABEL = <?= json_encode($statusLabels + ['other' => t('skyx.status_other')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const NO_OUTPUT = <?= json_encode(t('skyx.stream_no_output'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const out = document.getElementById('skyx-output');
  const stateEl = document.getElementById('skyx-state');
  const liveEl = document.getElementById('skyx-live');
  const terminalEl = out ? out.closest('.skyx-terminal') : null;
  const reportLink = document.getElementById('skyx-report-link');
  const cancelForm = document.getElementById('skyx-cancel-btn')?.closest('form');
  if (cancelForm) {
    function scheduleCancelReload() {
      // Server menolak tugas dan mengredirect ke halaman yang sama; reload
      // memastikan header/state tidak macet di status "Berjalan".
      setTimeout(function () { window.location.reload(); }, 2000);
    }
    cancelForm.addEventListener('submit', scheduleCancelReload);
    document.getElementById('skyx-cancel-btn')?.addEventListener('click', scheduleCancelReload);
  }
  document.addEventListener('keydown', function (ev) {
    if (!ev.ctrlKey && !ev.metaKey) return;
    if (String(ev.key || '').toLowerCase() !== 'c') return;
    var t = ev.target;
    if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT')) return;
    var btn = document.getElementById('skyx-cancel-btn');
    if (!btn || btn.disabled || btn.offsetParent === null) return;
    ev.preventDefault();
    btn.click();
  });
  if (!out || !stateEl || !liveEl) return;

  const counts = {success: 0, load: 0, exploit: 0, error: 0};
  const latest = {success: '', load: '', exploit: '', error: ''};
  let offset = -1;
  let lineBuf = '';
  let timer = null;
  let stopped = false;
  let failStreak = 0;
  let gotOutput = false;

  function clearPlaceholder() {
    const ph = out.querySelector('[data-placeholder="1"]');
    if (ph) ph.remove();
  }

  function addMuted(text) {
    clearPlaceholder();
    const div = document.createElement('div');
    div.className = 'skyx-line skyx-muted';
    div.textContent = text;
    out.appendChild(div);
    out.scrollTop = out.scrollHeight;
  }

  function stripAnsi(value) {
    return String(value).replace(/\u001b\[[0-9;]*[A-Za-z]/g, '');
  }

  function classify(line) {
    if (/❌|✖|ERROR|Traceback|Fatal|failed/i.test(line)) return 'error';
    if (/💥|EXPLOIT|Vulnerabilit(?:y|ies) Found|CVE-/i.test(line)) return 'exploit';
    if (/✅|✔|SUCCESS|Complete|report:|No vulnerabilit/i.test(line)) return 'success';
    if (/Phase|Testing|LOAD|loading|⏳|\[\*\]/i.test(line)) return 'load';
    return null;
  }

  function renderChips() {
    for (const type of ['success', 'load', 'exploit', 'error']) {
      const countEl = document.querySelector('[data-count="' + type + '"]');
      const latestEl = document.querySelector('[data-latest="' + type + '"]');
      if (countEl) countEl.textContent = String(counts[type]);
      if (latestEl) latestEl.textContent = counts[type] > 0 && latest[type] ? latest[type].slice(0, 180) : '—';
    }
  }

  function addLine(line) {
    const text = stripAnsi(line);
    if (text === '') return;
    gotOutput = true;
    clearPlaceholder();
    const type = classify(text);
    if (type) {
      counts[type] += 1;
      latest[type] = text;
      renderChips();
    }
    const div = document.createElement('div');
    div.className = 'skyx-line' + (type ? ' skyx-' + type : '');
    div.textContent = text;
    out.appendChild(div);
    while (out.childElementCount > 600) {
      out.removeChild(out.firstChild);
    }
    out.scrollTop = out.scrollHeight;
  }

  function appendChunk(text) {
    const combined = lineBuf + stripAnsi(text);
    const parts = combined.split('\n');
    lineBuf = parts.pop();
    for (const part of parts) addLine(part);
  }

  function t_status_live() { return <?= json_encode(t('skyx.stream_live'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>; }
  function t_status_done() { return <?= json_encode(t('skyx.stream_done'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>; }
  function t_status_error() { return <?= json_encode(t('skyx.stream_error'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>; }
  function t_status_other() { return <?= json_encode(t('skyx.status_other'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>; }

  function setStatus(status, done) {
    stateEl.textContent = STATUS_LABEL[status] || t_status_other();
    stateEl.className = 'skyx-pill ' + (status === 'done' ? 'skyx-ok' : status === 'failed' ? 'skyx-bad' : status === 'running' ? 'skyx-run' : 'skyx-wait');
    liveEl.textContent = done ? (status === 'failed' ? t_status_error() : t_status_done()) : t_status_live();
    const finished = done || status === 'done' || status === 'failed' || status === 'cancelled';
    const active = !finished && (status === 'running' || status === 'queued');
    if (terminalEl) {
      terminalEl.classList.toggle('is-running', active);
      terminalEl.classList.toggle('is-done', finished && status !== 'failed');
      terminalEl.classList.toggle('is-failed', finished && status === 'failed');
    }
  }

  function showReport() {
    if (!reportLink) return;
    reportLink.href = 'skyx_download.php?job=' + encodeURIComponent(JOB_ID) + '&type=report';
    reportLink.style.display = 'inline-block';
  }

  async function poll() {
    if (stopped) return;
    try {
      const resp = await fetch('skyx_stream.php?job=' + encodeURIComponent(JOB_ID) + '&offset=' + offset, {
        credentials: 'same-origin',
        cache: 'no-store'
      });
      if (!resp.ok) throw new Error('HTTP ' + resp.status);
      const data = await resp.json();
      failStreak = 0;
      if (data.chunk) appendChunk(data.chunk);
      offset = Number(data.offset) || 0;
      if (data.done) {
        if (lineBuf) addLine(lineBuf);
        lineBuf = '';
        if (!gotOutput) addMuted(NO_OUTPUT);
        setStatus(data.status, true);
        if (data.report) showReport();
        stopped = true;
        if (timer) clearInterval(timer);
        return;
      }
      setStatus(data.status, false);
      renderMetrics(data);
      timer = setTimeout(poll, 1200);
    } catch (err) {
      // Log yang sudah tidak ada (404) bukan kegagalan koneksi: untuk job
      // yang sudah selesai, tampilkan status final sekali lalu berhenti.
      if (String(err && err.message) === 'HTTP 404' && INITIAL_DONE) {
        if (!gotOutput) addMuted(NO_OUTPUT);
        setStatus(INITIAL_STATUS, true);
        stopped = true;
        if (timer) clearInterval(timer);
        return;
      }
      failStreak += 1;
      if (failStreak >= 4) {
        liveEl.textContent = <?= json_encode(t('skyx.stream_failed'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      }
      if (timer) clearInterval(timer);
      timer = setTimeout(poll, 3000);
    }
  }

  setStatus(INITIAL_STATUS, INITIAL_DONE);
  renderChips();
  poll();


// Add notification container CSS
document.addEventListener('DOMContentLoaded', function() {
  const style = document.createElement('style');
  style.textContent = `
    .skyx-notification-container { position:fixed;top:20px;right:20px;z-index:9999;display:flex;flex-direction:column;gap:8px; }
    .skyx-notification { background:var(--rac-card-bg);border-left:3px solid;color:var(--rac-text);padding:12px 16px;border-radius:8px;min-width:300px;animation:slideIn 0.3s ease;flex-shrink:0; }
    .skyx-notification-icon { width:20px;flex-shrink:0;margin-right:12px; }
    .skyx-notification-title { font-weight:600;margin-bottom:4px; }
    .skyx-notification-close { background:none;border:none;color:inherit;font-size:1.25rem;cursor:pointer;padding:0;line-height:1; }
    @keyframes slideIn { from { opacity:0; transform:translateX(10px); } to { opacity:1; transform:translateX(0); } }
  `;
  document.head.appendChild(style);
});

// Render metrics line in the status area
function renderMetrics(job) {
  const el = document.getElementById('skyx-metrics');
  if (!el) return;
  const status = job.status ?? 'queued';
  const done = ['done', 'failed', 'cancelled'].includes(status);
  if (done) {
    el.textContent = 'Selesai: ' + (job.exit === 0 ? 'success' : 'gagal');
    el.className = 'skyx-status-done';
    return;
  }
  const elapsed = job.elapsed !== undefined ? Math.round(job.elapsed) : '?';
  const throughput = job.throughput !== undefined ? job.throughput : '';
  el.textContent = 'Waktu: ' + elapsed + 's ' + (throughput || '') + ' | ' + (job.phase || '');
  el.className = 'skyx-status-running';
}

// Add metrics element to the UI
document.addEventListener('DOMContentLoaded', function() {
  const statusBar = document.querySelector('.skyx-status-bar');
  if (statusBar) {
    const metricsEl = document.createElement('span');
    metricsEl.id = 'skyx-metrics';
    metricsEl.className = 'skyx-status-running';
    metricsEl.title = 'Metrik progres job';
    statusBar.appendChild(metricsEl);
  }

  // Export/Import Job Configuration
  function exportJob(id) {
    fetch('/skyx/export/' + id)
      .then(r => r.json())
      .then(data => {
        if (data.startsWith('Invalid') || data.startsWith('Missing') || data.startsWith('Gagal')) {
          alert(data);
          return;
        }
        const blob = new Blob([data], {type: 'application/json'});
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'skyx-job-' + id + '.json';
        a.click();
        URL.revokeObjectURL(url);
      })
      .catch(err => console.error('Export error:', err));
  }

  function importJob() {
    const json = prompt('Masukkan JSON job konfigurasi:', '');
    if (!json) return;
    fetch('/skyx', {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: new URLSearchParams({
        action: 'import_job',
        csrf: '<?= e(csrf_token()) ?>',
        json: json
      })
    })
    .then(r => r.json())
    .then(data => {
      if (data && data.error) {
        alert(data.error);
        return;
      }
      if (data && data.id) {
        location.reload();
        return;
      }
      alert('Gagal import job');
    })
    .catch(err => console.error('Import error:', err));
  }

  // Add buttons to the skyX controls
  const controls = document.querySelector('.skyx-controls');
  if (controls) {
    const expBtn = document.createElement('button');
    expBtn.className = 'skyx-btn small';
    expBtn.title = 'Export job configuration';
    expBtn.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24"><path d="M19 9H15.5L10.5 14H9V9H5v6h8l-1.5 5H19v-6z"/><path d="M0 0h24v24H0V0z"/><path d="M14 2H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-4-4zm15-1h-2l-3-3H7l-3 3H4c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h10c1.1 0 2-.9 2-2V8l-3-3h10c1.1 0 2-.9 2-2v-2z"/></svg>';
    expBtn.onclick = function() { exportJob('<?php echo isset($_GET['job']) ? htmlspecialchars($_GET['job']) : ''; ?>'); };
    
    const impBtn = document.createElement('button');
    impBtn.className = 'skyx-btn small';
    impBtn.title = 'Import job configuration';
    impBtn.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5c-1.1 0-2 .9-2 2v4h2v-4c0-1.1.9-2 2-2h4v2h6v-4h2v4c0 1.1.9 2 2 2h4v-2h6v-2c0-1.1-.9-2-2-2zM7 7h2v2H7V7zm3 4h2v2h-2V11zm3-4h-2v2h2V7z"/></svg>';
    impBtn.onclick = function() { if (!<?= is_admin($user) ? 'true' : 'false' ?>) { alert('Import job hanya untuk admin'); return; } importJob(); };
    
    controls.insertBefore(expBtn, controls.firstChild);
    controls.insertBefore(impBtn, controls.firstChild);
  }
});
})();
</script>
<?php endif; ?>
<?php layout_footer(); ?>