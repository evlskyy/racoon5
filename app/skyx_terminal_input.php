<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/skyx_jobs.php';

boot();
$user = require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

csrf_check();

$id = (string) ($_POST['job'] ?? '');
if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'job_not_found']);
    exit;
}

$jobFile = DATA_DIR . '/skyx/jobs/' . $id . '.json';
$job = is_file($jobFile) ? json_decode((string) file_get_contents($jobFile), true) : null;
if (!is_array($job)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'job_not_found']);
    exit;
}
if (($job['command'] ?? '') !== 'terminal') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'not_a_terminal_job']);
    exit;
}
if (!skyx_job_can_access($job, $user)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'job_not_found']);
    exit;
}

$action = (string) ($_POST['action'] ?? 'input');
if (!in_array($action, ['input', 'resize', 'kill'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_action']);
    exit;
}

$status = (string) ($job['status'] ?? '');
if ($action === 'kill') {
    if ($status !== 'running') {
        echo json_encode(['ok' => false, 'error' => 'not_running']);
        exit;
    }
} elseif ($status !== 'running') {
    echo json_encode(['ok' => false, 'error' => 'not_running']);
    exit;
}

$data = (string) ($_POST['data'] ?? '');
if ($action === 'input' && strlen($data) > 65536) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'input_too_large']);
    exit;
}

$cols = isset($_POST['cols']) ? (int) $_POST['cols'] : 0;
$rows = isset($_POST['rows']) ? (int) $_POST['rows'] : 0;
if ($action === 'resize' && ($cols < 2 || $cols > 1000 || $rows < 1 || $rows > 1000)) {
    echo json_encode(['ok' => false, 'error' => 'invalid_size']);
    exit;
}

$skyxLogs = DATA_DIR . '/skyx/logs';
$control = (string) ($job['terminal_control'] ?? '');
if ($control === '') {
    $control = $skyxLogs . '/' . $id . '.ctrl.sock';
}
if (!str_starts_with($control, $skyxLogs . '/') || !str_ends_with($control, '.ctrl.sock') || !file_exists($control)) {
    echo json_encode(['ok' => false, 'error' => 'control_socket_missing']);
    exit;
}

$payload = json_encode([
    'type' => $action,
    'data' => $data,
    'cols' => $cols,
    'rows' => $rows,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$fp = @stream_socket_client('unix://' . $control, $errno, $errstr, 2);
if (!$fp) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'control_unavailable']);
    exit;
}

fwrite($fp, $payload . "\n");
$response = (string) stream_get_contents($fp);
fclose($fp);

$result = json_decode($response, true);
if (!is_array($result)) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'control_bad_response']);
    exit;
}

echo json_encode(['ok' => true, 'response' => $result], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);