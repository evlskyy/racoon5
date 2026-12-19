<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/skyx_jobs.php';

boot();
$user = require_login();

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$SKYX_LOGS = DATA_DIR . '/skyx/logs';
$SKYX_REPORTS = DATA_DIR . '/skyx/reports';

$id = (string) ($_GET['job'] ?? '');
$type = (string) ($_GET['type'] ?? 'log');

if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || !in_array($type, ['log', 'report', 'report-md', 'report-json', 'findings', 'file', 'shot'], true)) {
    http_response_code(404);
    exit;
}

$jobFile = DATA_DIR . '/skyx/jobs/' . $id . '.json';
$job = is_file($jobFile) ? json_decode((string) file_get_contents($jobFile), true) : null;
if (!is_array($job)) {
    http_response_code(404);
    exit;
}
if (!skyx_job_can_access($job, $user)) {
    http_response_code(403);
    exit;
}

$path = null;
$root = null;
if ($type === 'log') {
    $path = $SKYX_LOGS . '/' . $id . '.log';
    $root = $SKYX_LOGS;
} elseif ($type === 'report') {
    $path = skyx_local_data_path((string) ($job['report'] ?? ''));
    $root = $SKYX_REPORTS;
} elseif ($type === 'report-md') {
    $path = skyx_local_data_path((string) ($job['report_markdown'] ?? ''));
    $root = $SKYX_REPORTS;
} elseif ($type === 'report-json') {
    $path = skyx_local_data_path((string) ($job['report_json'] ?? ''));
    $root = $SKYX_REPORTS;
} elseif ($type === 'findings') {
    $path = skyx_local_data_path((string) ($job['nettacker_findings'] ?? ''));
    $root = $SKYX_REPORTS;
} elseif ($type === 'shot') {
    $requested = (string) ($_GET['name'] ?? '');
    $name = basename($requested);
    if ($requested === '' || $name !== $requested || !str_ends_with($name, '.png')) {
        http_response_code(404);
        exit;
    }
    $report = skyx_local_data_path((string) (($job['recon_report'] ?? '') !== '' ? $job['recon_report'] : ($job['report'] ?? '')));
    if ($report === '' || !is_file($report)) {
        http_response_code(404);
        exit;
    }
    $root = dirname($report) . '/shots';
    $path = $root . '/' . $name;
} else {
    $requested = (string) ($_GET['name'] ?? '');
    $name = basename($requested);
    if ($requested === '' || $name !== $requested) {
        http_response_code(404);
        exit;
    }
    $report = skyx_local_data_path((string) ($job['report'] ?? ''));
    if ($report === '' || !is_file($report)) {
        http_response_code(404);
        exit;
    }
    $root = dirname($report);
    $path = $root . '/' . $name;
}

if ($path === '' || !is_file($path)) {
    http_response_code(404);
    exit;
}

$root = $root ?? ($type === 'log' ? $SKYX_LOGS : $SKYX_REPORTS);
$real = realpath($path);
$realRoot = realpath($root);
if ($real === false || $realRoot === false || !str_starts_with($real, rtrim($realRoot, '/') . '/')) {
    http_response_code(404);
    exit;
}

$name = basename($real);
if ($type === 'shot') {
    header('Content-Type: image/png');
    header('Content-Disposition: inline; filename="' . $name . '"');
} else {
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
}
header('Content-Length: ' . filesize($real));
readfile($real);