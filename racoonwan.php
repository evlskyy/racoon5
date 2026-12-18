<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
boot();

// Telemetri & Flows kini menjadi tab di konsol WAF standalone (waf.php).
// URL lama tetap bekerja sebagai pengalih agar tautan/bookmark lama tidak rusak;
// gerbang admin dipertahankan sama seperti halaman aslinya.
$user = require_admin();

$target = '/waf.php?tab=telemetry';
$decision = isset($_GET['decision']) && in_array($_GET['decision'], ['block', 'allow'], true) ? (string) $_GET['decision'] : null;
$reason = isset($_GET['reason']) && preg_match('/^[a-z0-9_-]+$/', (string) $_GET['reason']) ? (string) $_GET['reason'] : null;
if ($decision !== null || $reason !== null) {
    $target = '/waf.php?tab=events';
    if ($decision !== null) {
        $target .= '&decision=' . rawurlencode($decision);
    }
    if ($reason !== null) {
        $target .= '&reason=' . rawurlencode($reason);
    }
}
header('Location: ' . $target, true, 302);
