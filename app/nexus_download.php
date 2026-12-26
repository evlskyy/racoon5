<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';

boot();
$user = require_admin();

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

const NEXUS_ROOT = DATA_DIR . '/nexus';

$file = (string) ($_GET['file'] ?? '');
$root = realpath(NEXUS_ROOT);
$real = realpath($file);
if ($root === false || $real === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(404);
    echo 'Not found';
    exit;
}
if (!is_file($real)) {
    http_response_code(404);
    echo 'Not found';
    exit;
}

$name = basename($real);
$downloadName = preg_replace('/[^\w.\-]+/', '_', $name) ?: 'download';
$lower = strtolower($name);
if (str_ends_with($lower, '.md')) {
    $mime = 'text/markdown; charset=utf-8';
} elseif (str_ends_with($lower, '.html')) {
    $mime = 'application/octet-stream';
} else {
    $mime = 'application/octet-stream';
}

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $downloadName . '"');
header('Content-Length: ' . filesize($real));
readfile($real);