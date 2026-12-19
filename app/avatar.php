<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';

boot();
$user = require_login();

$file = basename((string)($_GET['f'] ?? ''));
if ($file === '' || !hash_equals((string)($user['avatar'] ?? ''), $file)) {
    http_response_code(404);
    exit;
}

$path = DATA_DIR . '/avatars/' . $file;
if (!is_file($path)) {
    http_response_code(404);
    exit;
}

$mimes = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!isset($mimes[$ext])) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mimes[$ext]);
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);