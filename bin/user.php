#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI only\n');
}

require_once __DIR__ . '/../app/config.php';
require_once __DIR__ . '/../app/lib/store.php';

function hiddenLine(string $prompt): string
{
    if (!function_exists('stream_isatty') || !stream_isatty(STDIN)) {
        return trim((string) fgets(STDIN));
    }

    fwrite(STDOUT, $prompt);
    shell_exec('stty -echo');
    $line = fgets(STDIN);
    shell_exec('stty echo');
    fwrite(STDOUT, "\n");
    return trim((string) $line);
}

$args = array_slice($argv, 1);
$command = $args[0] ?? 'help';
$positional = array_values(array_filter(array_slice($args, 1), static fn (string $a): bool => $a !== '--yes'));
$force = in_array('--yes', $args, true);

if (!in_array($command, ['list', 'create', 'reset', 'delete', 'help'], true)) {
    $command = 'help';
}

$users = new Store('users');

switch ($command) {
    case 'list':
        $all = $users->all();
        if ($all === []) {
            echo "Belum ada user.\n";
            exit(0);
        }
        echo sprintf("%-20s %s\n", 'USERNAME', 'ID');
        echo str_repeat('-', 60) . "\n";
        foreach ($all as $user) {
            echo sprintf("%-20s %s\n", (string) $user['username'], (string) ($user['id'] ?? ''));
        }
        break;

    case 'create':
    case 'reset':
        $username = $positional[0] ?? null;
        if ($username === null) {
            fwrite(STDERR, "Pemakaian: php bin/user.php {create|reset} <username>\n");
            exit(1);
        }
        if ($command === 'reset') {
            $existing = null;
            foreach ($users->all() as $user) {
                if (hash_equals((string) $user['username'], $username)) {
                    $existing = $user;
                    break;
                }
            }
            if ($existing === null) {
                fwrite(STDERR, "User tidak ditemukan: $username\n");
                exit(1);
            }
        }

        $password = hiddenLine('Sandi baru: ');
        if ($password === '') {
            fwrite(STDERR, "Sandi tidak boleh kosong.\n");
            exit(1);
        }
        if (strlen($password) < 8) {
            fwrite(STDERR, "Sandi minimal 8 karakter.\n");
            exit(1);
        }

        $pass = password_hash($password, PASSWORD_DEFAULT);
        if ($command === 'reset') {
            $users->update((string) $existing['id'], ['pass' => $pass]);
            echo "Sandi '$username' diperbarui.\n";
        } else {
            $exists = false;
            foreach ($users->all() as $user) {
                if (hash_equals((string) $user['username'], $username)) {
                    $exists = true;
                    break;
                }
            }
            if ($exists) {
                fwrite(STDERR, "User sudah ada: $username\nPakai reset untuk mengganti sandi.\n");
                exit(1);
            }
            $users->add(['username' => $username, 'pass' => $pass, 'role' => 'admin']);
            echo "Admin '$username' dibuat.\n";
        }
        break;

    case 'delete':
        $username = $positional[0] ?? null;
        if ($username === null) {
            fwrite(STDERR, "Pemakaian: php bin/user.php delete <username> --yes\n");
            exit(1);
        }
        $found = null;
        foreach ($users->all() as $user) {
            if (hash_equals((string) $user['username'], $username)) {
                $found = $user;
                break;
            }
        }
        if ($found === null) {
            fwrite(STDERR, "User tidak ditemukan: $username\n");
            exit(1);
        }
        if (!$force) {
            $answer = hiddenLine("Hapus akun '$username'? Ketik nama akun untuk mengonfirmasi: ");
            if (!hash_equals($username, $answer)) {
                fwrite(STDERR, "Dibatalkan.\n");
                exit(1);
            }
        }
        $users->delete((string) $found['id']);
        echo "Akun '$username' dihapus.\n";
        break;

    default:
        echo "Pemakaian:\n";
        echo "  php bin/user.php list\n";
        echo "  php bin/user.php create <username>\n";
        echo "  php bin/user.php reset  <username>\n";
        echo "  php bin/user.php delete <username> --yes\n";
        echo "Password diminta interaktif/stdin; jangan lewat argumen.\n";
}