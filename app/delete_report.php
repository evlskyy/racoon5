<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/layout.php';
boot();

require_once __DIR__ . '/lib/report_access.php';

$user = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

csrf_check();

$id = (string)($_POST['id'] ?? '');
$existing = reports_store()->find($id);
if ($existing === null) {
    http_response_code(404);
    flash(t('report.not_found'), 'err');
    exit;
} elseif (!report_can_manage($existing, $user)) {
    http_response_code(403);
    flash(t('payloads.forbidden'), 'err');
    exit;
} elseif (!reports_store()->delete($id)) {
    flash(t('report.delete_failed'), 'err');
} else {
    audit_log('report.delete', [
        'id' => $id,
        'pid' => (string) ($existing['pid'] ?? ''),
    ], $user);
    flash(t('report.deleted'), 'ok');
}
header('Location: index.php');
exit;
