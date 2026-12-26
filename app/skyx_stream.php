<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/skyx_jobs.php';

boot();
$user = require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$SKYX_LOGS = DATA_DIR . '/skyx/logs';
$SKYX_JOBS = DATA_DIR . '/skyx/jobs';

$id = (string) ($_GET['job'] ?? '');
$offset = (int) ($_GET['offset'] ?? -1);

if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    exit;
}

$jobFile = $SKYX_JOBS . '/' . $id . '.json';
$job = null;
for ($try = 0; $try < 4; $try++) {
    if (!is_file($jobFile)) {
        break;
    }
    $job = json_decode((string) file_get_contents($jobFile), true);
    if (is_array($job)) {
        break;
    }
    usleep(150000);
}
if (!is_array($job)) {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    exit;
}
if (!skyx_job_can_access($job, $user)) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$log = skyx_safe_job_log($id, (string) ($job['log'] ?? ''), $SKYX_LOGS);
if ($log === '') {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    exit;
}
$size = is_file($log) ? (int) filesize($log) : 0;

if ($offset < 0) {
    $start = max(0, $size - 200000);
    if ($start > 0 && is_file($log)) {
        $fp = fopen($log, 'rb');
        if ($fp) {
            fseek($fp, $start);
            $probe = (string) fread($fp, 200001);
            fclose($fp);
            $newline = strpos($probe, "\n");
            if ($newline !== false) {
                $start = $start + $newline + 1;
            }
        }
    }
    $offset = $size;
} else {
    $start = min(max(0, $offset), $size);
}

$chunk = '';
if ($size > $start) {
    $fp = fopen($log, 'rb');
    if ($fp) {
        fseek($fp, $start);
        $chunk = (string) fread($fp, min(512000, $size - $start));
        fclose($fp);
    }
}

// Banner bawaan skyX di awal log diganti banner racoon⁵ milik konsol web
// (skyx.php). Hanya dilewati bila potongan dimulai dari awal berkas, baris
// terakhir sebelum panel kotak rich adalah "skyX", dan footer banner ikut
// terpotong; selain itu apa adanya.
$skipped = 0;
if ($start === 0 && $chunk !== '') {
    $boxStart = strpos($chunk, '╭');
    if ($boxStart !== false && $boxStart < 4096) {
        $prefix = preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]/', '', substr($chunk, 0, $boxStart));
        $prefixLines = preg_split('/\R/', trim((string) $prefix));
        $lastLine = trim((string) end($prefixLines));
        $boxEnd = strpos($chunk, '╰', $boxStart);
        $footer = $boxEnd === false ? false : strpos($chunk, 'Self-hosted', $boxEnd);
        $cutPos = $footer !== false ? $footer : $boxEnd;
        $lineEnd = $cutPos === false ? false : strpos($chunk, "\n", $cutPos);
        if ($lastLine === 'skyX' && $lineEnd !== false) {
            $skipped = $lineEnd + 1;
            while (preg_match('/\G(?:\r?\n)+/', $chunk, $m, 0, $skipped)) {
                $skipped += strlen($m[0]);
            }
            $chunk = substr($chunk, $skipped);
        }
    }
}
$offset = $start + $skipped + strlen($chunk);

$status = (string) ($job['status'] ?? 'queued');
$done = in_array($status, ['done', 'failed', 'cancelled'], true);

$started = $job['started'] ?? null;
$finished = $job['finished'] ?? null;
$elapsed = 0;
if ($started && $finished) {
    $s = strtotime($started);
    $f = strtotime($finished);
    $elapsed = max(0, $f - $s);
} elseif ($started) {
    $elapsed = time() - strtotime($started);
}

$exit = $job['exit'] ?? null;
$phase = (string) ($job['phase'] ?? 'unknown');

// Estimate throughput if we have some data
$throughput = null;
if ($elapsed > 0 && isset($job['tested']) && is_numeric($job['tested'])) {
    $t = min($elapsed, 3600); // cap at 1 hour
    $per_sec = (int) ($job['tested'] / $t);
    $throughput = "$per_sec test/s";
}

echo json_encode([
    'chunk' => $chunk,
    'offset' => $offset,
    'status' => $status,
    'done' => $done,
    'exit' => $exit,
    'report' => !empty($job['report']) ? $job['report'] : null,
    'error' => $job['error'] ?? null,
    'elapsed' => $elapsed,
    'throughput' => $throughput,
    'phase' => $phase,
], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);