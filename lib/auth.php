<?php
declare(strict_types=1);

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/telegram.php';

function boot(): void
{
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/store.php';

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || stripos((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), '"scheme=https"') !== false;

    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode', '1');
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $secure,
        ]);
        session_start();
    }

    // Proses ?lang= sejak awal request agar judul halaman yang memakai t()
    // sebelum layout_header() tidak tertinggal satu request saat ganti bahasa.
    lang_boot();

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; font-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'");
}

function users_store(): Store { return new Store('users'); }
function payloads_store(): Store { return new Store('payloads'); }
function reports_store(): Store { return new Store('reports', true); }
function notes_store(): Store { return new Store('notes'); }

function user_display_name(array $u): string
{
    $name = trim((string)($u['display_name'] ?? ''));
    return $name !== '' ? $name : (string)($u['username'] ?? '');
}

function user_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = strtoupper(substr((string) ($parts[0] ?? '?'), 0, 1));
    $last  = strtoupper(substr((string) (end($parts) ?: ''), 0, 1));
    return $first . ($last !== $first ? $last : '');
}

function avatar_html(array $u, int $size = 32): string
{
    if (!empty($u['avatar']) && is_file(DATA_DIR . '/avatars/' . $u['avatar'])) {
        return '<img class="avatar" src="/avatar.php?f=' . e(rawurlencode((string) $u['avatar'])) . '" alt="" width="' . $size . '" height="' . $size . '">';
    }

    $size = max(24, $size);
    $font = max(10, (int) round($size * 0.42));
    return '<span class="avatar avatar-fallback" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . $font . 'px" aria-hidden="true">'
        . e(user_initials(user_display_name($u)))
        . '</span>';
}

function current_user(): ?array
{
    $id = $_SESSION['uid'] ?? null;
    if (!$id) {
        return null;
    }
    $u = users_store()->find((string)$id);
    if (!$u) {
        return null;
    }
    return $u;
}

function authenticate_user(string $username, string $password): ?array
{
    $username = trim($username);
    foreach (users_store()->all() as $u) {
        if (hash_equals((string) $u['username'], $username) && password_verify($password, (string) $u['pass'])) {
            return $u;
        }
    }
    return null;
}

function login_throttle_key(string $ip, string $username): string
{
    return hash('sha256', $ip . '|' . strtolower(trim($username)));
}

function login_throttle_read(?string $dataDir = null): array
{
    $file = rtrim($dataDir ?? DATA_DIR, '/') . '/.login_throttle.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return ['failures' => []];
    }
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $data = json_decode((string) $raw, true);
    if (!is_array($data) || !isset($data['failures']) || !is_array($data['failures'])) {
        $data = ['failures' => []];
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $data;
}

function login_throttle_write(array $data, ?string $dataDir = null): void
{
    $file = rtrim($dataDir ?? DATA_DIR, '/') . '/.login_throttle.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return;
    }
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

function login_throttle_prune(array $data, int $window): array
{
    $now = time();
    foreach ($data['failures'] as $key => $times) {
        $times = array_values(array_filter(
            is_array($times) ? $times : [],
            static fn ($t): bool => is_int($t) && $t > $now - $window
        ));
        if ($times === []) {
            unset($data['failures'][$key]);
        } else {
            $data['failures'][$key] = $times;
        }
    }
    return $data;
}

function login_throttle_blocked(string $key, int $max = 10, int $window = 900): bool
{
    $data = login_throttle_prune(login_throttle_read(), $window);
    $count = count($data['failures'][$key] ?? []);
    if ($count >= $max) {
        login_throttle_write($data);
    }
    return $count >= $max;
}

function login_throttle_fail(string $key, int $window = 900): void
{
    $data = login_throttle_prune(login_throttle_read(), $window);
    $data['failures'][$key][] = time();
    login_throttle_write($data);
}

function login_throttle_clear(string $key): void
{
    $data = login_throttle_read();
    unset($data['failures'][$key]);
    login_throttle_write($data);
}

function login_throttle_scope_prune(array $data, string $scope, int $window): array
{
    $now = time();
    if (!isset($data[$scope]) || !is_array($data[$scope])) {
        $data[$scope] = [];
        return $data;
    }
    foreach ($data[$scope] as $key => $times) {
        $times = array_values(array_filter(
            is_array($times) ? $times : [],
            static fn ($t): bool => is_int($t) && $t > $now - $window
        ));
        if ($times === []) {
            unset($data[$scope][$key]);
        } else {
            $data[$scope][$key] = $times;
        }
    }
    return $data;
}

function login_throttle_scope_blocked(
    string $scope,
    string $key,
    int $max = 10,
    int $window = 900,
    ?string $dataDir = null
): bool {
    $data = login_throttle_scope_prune(login_throttle_read($dataDir), $scope, $window);
    $count = count($data[$scope][$key] ?? []);
    if ($count >= $max) {
        login_throttle_write($data, $dataDir);
    }
    return $count >= $max;
}

function login_throttle_scope_fail(
    string $scope,
    string $key,
    int $window = 900,
    ?string $dataDir = null
): void {
    $data = login_throttle_scope_prune(login_throttle_read($dataDir), $scope, $window);
    $data[$scope][$key][] = time();
    login_throttle_write($data, $dataDir);
}

function login_throttle_scope_clear(string $scope, string $key, ?string $dataDir = null): void
{
    $data = login_throttle_read($dataDir);
    unset($data[$scope][$key]);
    login_throttle_write($data, $dataDir);
}

function login_throttle_ip_key(string $ip): string
{
    return hash('sha256', 'ip|' . $ip);
}

function login_throttle_global_key(): string
{
    return hash('sha256', 'global');
}

function start_session(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (string) $u['id'];
}

function login_user(string $username, string $password): bool
{
    $u = authenticate_user($username, $password);
    if (!$u || !empty($u['totp_enabled'])) {
        return false;
    }
    start_session($u);
    return true;
}

function begin_2fa(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['pending_2fa'] = [
        'uid' => (string) $u['id'],
        'username' => (string) $u['username'],
        'expires' => time() + 300,
        'attempts' => 0,
    ];
}

function pending_2fa_user(): ?array
{
    $pending = $_SESSION['pending_2fa'] ?? null;
    if (!is_array($pending) || empty($pending['uid']) || (int) ($pending['expires'] ?? 0) < time()) {
        unset($_SESSION['pending_2fa']);
        return null;
    }

    $u = users_store()->find((string) $pending['uid']);
    if (!$u || empty($u['totp_enabled'])) {
        unset($_SESSION['pending_2fa']);
        return null;
    }

    return $u;
}

function verify_password(array $u, string $password): bool
{
    return password_verify($password, (string) ($u['pass'] ?? ''));
}

function verify_second_factor(array $u, string $code, bool $consume = true): bool
{
    $code = trim($code);

    if (preg_match('/^\d{6}$/', $code) === 1) {
        $step = null;
        if (!totp_verify((string) ($u['totp_secret'] ?? ''), $code, 1, $step)) {
            return false;
        }
        if ($step <= (int) ($u['totp_last_step'] ?? 0)) {
            return false;
        }
        if ($consume) {
            users_store()->update((string) $u['id'], ['totp_last_step' => $step]);
        }
        return true;
    }

    $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    $stored = $u['recovery_codes'] ?? [];
    if (!is_array($stored)) {
        return false;
    }

    foreach ($stored as $i => $hash) {
        if (!is_string($hash)) {
            continue;
        }
        if (password_verify($normalized, $hash)) {
            if ($consume) {
                $remaining = [];
                foreach ($stored as $k => $value) {
                    if ((string) $k !== (string) $i) {
                        $remaining[] = $value;
                    }
                }
                users_store()->update((string) $u['id'], ['recovery_codes' => $remaining]);
            }
            return true;
        }
    }

    return false;
}

function complete_2fa(string $code): ?array
{
    $u = pending_2fa_user();
    if (!$u) {
        return null;
    }

    $pending = $_SESSION['pending_2fa'] ?? ['attempts' => 0];
    if ((int) ($pending['attempts'] ?? 0) >= 5) {
        unset($_SESSION['pending_2fa']);
        return null;
    }

    if (!verify_second_factor($u, $code, true)) {
        $_SESSION['pending_2fa']['attempts'] = (int) ($pending['attempts'] ?? 0) + 1;
        return null;
    }

    session_regenerate_id(true);
    unset($_SESSION['pending_2fa']);
    $_SESSION['uid'] = (string) $u['id'];

    return users_store()->find((string) $u['id']);
}

function logout_user(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        header('Location: ' . (defined('RAC_LOGIN_PATH') ? '/' . trim((string) RAC_LOGIN_PATH, '/') : '/login.php'));
        exit;
    }
    return $u;
}

function is_admin(array $user): bool
{
    return ($user['role'] ?? '') === 'admin';
}

function require_admin(): array
{
    $u = require_login();
    if (!is_admin($u)) {
        http_response_code(403);
        echo '<!doctype html><meta charset="utf-8"><title>Forbidden</title><main><h1>403</h1><p>' . e(t('admin.forbidden')) . '</p></main>';
        exit;
    }
    return $u;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): void
{
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
        http_response_code(403);
        exit('CSRF token tidak valid');
    }
}