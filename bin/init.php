<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../app/config.php';
require_once __DIR__ . '/../app/lib/store.php';

function hiddenLine(string $prompt): string
{
    if (!function_exists('stream_isatty') || !stream_isatty(STDIN)) {
        return trim((string)fgets(STDIN));
    }

    fwrite(STDOUT, $prompt);
    shell_exec('stty -echo');
    $line = fgets(STDIN);
    shell_exec('stty echo');
    fwrite(STDOUT, "\n");
    return trim((string)$line);
}

$args = array_slice($argv, 1);
$update = in_array('--update', $args, true);
$positional = array_values(array_filter($args, static fn (string $a): bool => $a !== '--update'));

if (count($positional) > 1) {
    fwrite(STDERR, "Password tidak boleh dikirim sebagai argumen (bisa terlihat di ps dan shell history).\n");
    fwrite(STDERR, "Pakai prompt interaktif atau pipe password ke stdin.\n");
    exit(1);
}

$username = $positional[0] ?? null;
$password = null;

if (!$username) {
    fwrite(STDERR, "Pemakaian: php bin/init.php <username> [--update]\n");
    fwrite(STDERR, "  Password diminta interaktif/stdin; jangan lewat argumen.\n");
    fwrite(STDERR, "  --update: reset sandi akun yang sudah ada.\n");
    exit(1);
}

if ($password === null) {
    $password = hiddenLine('Sandi: ');
}

if ($password === '') {
    fwrite(STDERR, "Sandi tidak boleh kosong.\n");
    exit(1);
}
if (strlen($password) < 8) {
    fwrite(STDERR, "Sandi minimal 8 karakter.\n");
    exit(1);
}

$users = new Store('users');
$existing = null;
foreach ($users->all() as $user) {
    if (hash_equals((string)$user['username'], $username)) {
        $existing = $user;
        break;
    }
}

if ($existing !== null && !$update) {
    fwrite(STDERR, "User sudah ada: $username\nPakai --update untuk mereset sandi.\n");
    exit(1);
}
if ($existing === null && $update) {
    fwrite(STDERR, "User tidak ditemukan: $username\n");
    exit(1);
}

$pass = password_hash($password, PASSWORD_DEFAULT);

if ($existing !== null) {
    $fields = ['pass' => $pass];
    if (($existing['role'] ?? '') === '') {
        // User lama tanpa role tidak dianggap admin oleh is_admin().
        $fields['role'] = 'admin';
    }
    $users->update((string)$existing['id'], $fields);
    fwrite(STDOUT, "Sandi '$username' diperbarui.\n");
} else {
    $users->add(['username' => $username, 'pass' => $pass, 'role' => 'admin']);
    fwrite(STDOUT, "Admin '$username' dibuat.\n");
}

// Bila dijalankan sebagai root (mis. docker compose exec tanpa -u), file store
// jadi milik root dan PHP web (www-data) tidak bisa membukanya -> login 500.
// Kembalikan kepemilikan ke www-data bila user itu ada.
if (function_exists('posix_geteuid') && posix_geteuid() === 0
    && function_exists('posix_getpwnam') && posix_getpwnam('www-data') !== false) {
    foreach ([DATA_DIR . '/users.json', DATA_DIR . '/users.json.lock'] as $file) {
        if (file_exists($file)) {
            @chown($file, 'www-data');
            @chgrp($file, 'www-data');
        }
    }
}