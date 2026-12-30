<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/layout.php';
boot();
panel_guard();

$loginPath = defined('RAC_LOGIN_PATH') ? trim((string) RAC_LOGIN_PATH, '/') : 'login.php';
$loginAction = '/' . ltrim($loginPath, '/');
$requestPath = trim((string) preg_replace('/[?#].*$/', '', (string) ($_SERVER['REQUEST_URI'] ?? '')), '/');
// Apache menormalkan dot-segment, slash ganda dan path-info sebelum memetakan
// file, jadi path mentah dinormalkan sama dulu sebelum dibandingkan.
$requestPath = rawurldecode($requestPath);
$pathSegments = [];
foreach (explode('/', $requestPath) as $segment) {
    if ($segment === '' || $segment === '.') {
        continue;
    }
    if ($segment === '..') {
        array_pop($pathSegments);
        continue;
    }
    $pathSegments[] = $segment;
}
$requestPath = implode('/', $pathSegments);
if ($loginPath !== 'login.php'
    && ($requestPath === 'login.php' || str_starts_with($requestPath, 'login.php/'))) {
    http_response_code(404);
    exit;
}

if (current_user()) {
    header('Location: /dashboard');
    exit;
}

$isAjax = (string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
$step = (string)($_POST['step'] ?? '');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (isset($_POST['cancel'])) {
        unset($_SESSION['pending_2fa']);
        header('Location: /' . $loginPath);
        exit;
    }

    if ($step === '2fa') {
        $pendingBefore = $_SESSION['pending_2fa'] ?? null;
        $u = complete_2fa((string)($_POST['code'] ?? ''));
        if ($u) {
            $okIp = client_ip();
            login_throttle_scope_clear('user', login_throttle_key($okIp, (string) $u['username']));
            login_throttle_scope_clear('ip', login_throttle_ip_key($okIp));
            audit_log('auth.login_success_2fa', ['username' => (string) $u['username']], $u);
            security_alert('login_success_2fa', ['username' => (string) $u['username']]);
            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => true, 'redirect' => '/dashboard']);
                exit;
            }
            header('Location: /dashboard');
            exit;
        }

        $alertUser = is_array($pendingBefore) ? (string) ($pendingBefore['username'] ?? '') : '';
        audit_log('auth.login_2fa_failed', ['username' => $alertUser]);
        security_alert('login_2fa_failed', ['username' => $alertUser]);

        // Hitung kegagalan 2FA ke throttle persisten yang sama dengan login,
        // supaya tebakan kode tidak bisa diulang tanpa batas.
        $alertIp = client_ip();
        if ($alertUser !== '') {
            login_throttle_scope_fail('user', login_throttle_key($alertIp, $alertUser));
        }
        login_throttle_scope_fail('ip', login_throttle_ip_key($alertIp));

        $error = t('login.invalid_2fa');
        if ($isAjax) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $error]);
            exit;
        }

        if (pending_2fa_user() === null) {
            header('Location: /' . $loginPath);
            exit;
        }
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $ip = client_ip();
        $throttleKey = login_throttle_key($ip, $username);
        $ipKey = login_throttle_ip_key($ip);
        // Cek dan catat dalam satu lock: request paralel tidak boleh berbagi
        // satu increment, kalau tidak batas per-user/per-IP bisa dilewati.
        $throttled = !login_throttle_attempt([
            'ip' => ['key' => $ipKey, 'max' => 30, 'window' => 900],
            'user' => ['key' => $throttleKey, 'max' => 10, 'window' => 900],
        ]);
        $u = $throttled ? null : authenticate_user($username, $password);

        if ($u && !empty($u['totp_enabled'])) {
            begin_2fa($u);
            security_alert('login_pending_2fa', ['username' => (string) $u['username']]);
            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => true,
                    'requires_2fa' => true,
                    'message' => t('login.2fa_required'),
                ]);
                exit;
            }
            header('Location: /' . $loginPath);
            exit;
        }

        if ($u) {
            login_throttle_scope_clear('user', $throttleKey);
            login_throttle_scope_clear('ip', $ipKey);
            start_session($u);
            audit_log('auth.login_success', ['username' => (string) $u['username']], $u);
            security_alert('login_success', ['username' => (string) $u['username']]);
            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => true, 'redirect' => '/dashboard']);
                exit;
            }
            header('Location: /dashboard');
            exit;
        }

        // Percobaan sudah dicatat atomik oleh login_throttle_attempt().
        audit_log('auth.login_failed', ['username' => $username, 'throttled' => $throttled ? 1 : 0]);
        security_alert($throttled ? 'login_throttled' : 'login_failed', [
            'username' => $username,
            'throttled' => $throttled ? 1 : 0,
        ]);
        $error = $throttled ? t('login.locked') : t('login.error');
        if ($throttled) {
            http_response_code(429);
        }
        if ($isAjax) {
            http_response_code($throttled ? 429 : 401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $error]);
            exit;
        }
    }
}

$pending = !$isAjax ? pending_2fa_user() : null;
$show2fa = $pending !== null;

layout_header(APP_NAME, [], true, 'assets/racoon-icon.png');
?>
<style>
.login-hero{display:flex;align-items:center;justify-content:center;gap:8px;margin:2px 0 10px;flex-wrap:nowrap}
.login-brand-icon,.login-hero-extra{display:flex;align-items:center;justify-content:center;flex:0 1 120px;min-width:0}
.login-brand-icon-img,.login-hero-extra-img{display:block;width:100%;max-width:120px;height:auto;object-fit:contain}
.login-hero .login-mascot{margin:0;flex:0 0 auto;order:2}
.login-brand-icon{order:1}
.login-hero-extra{order:3}
.login-hero .login-mascot-frame{width:120px;height:120px}
.login-mascot-frame{display:flex;align-items:center;justify-content:center;width:180px;height:180px;margin:0 auto;text-decoration:none}
.login-mascot-frame:focus-visible{outline:2px solid var(--accent);outline-offset:3px;border-radius:16px}
.login-mascot .racoon-mascot.racoon-mascot-dead{width:100%;height:100%;max-width:180px;object-fit:contain;animation:none;opacity:1}
@media (max-width:560px){
  .login-hero{gap:6px}
  .login-brand-icon,.login-hero-extra{flex-basis:96px}
  .login-brand-icon-img,.login-hero-extra-img{max-width:96px}
  .login-hero .login-mascot-frame{width:96px;height:96px}
}
</style>
<div class="login-wrap">
  <div class="card login">
    <div class="login-hero">
      <div class="login-brand-icon">
        <img class="login-brand-icon-img" src="/assets/racoon5-brand.png" alt="racoon⁵" width="747" height="516" loading="eager" decoding="async">
      </div>
      <div class="login-mascot">
        <a class="login-mascot-frame" href="/assets/maskot/viewer.html" title="racun" aria-label="<?= e(t('mascot.viewer_label')) ?>">
          <img class="racoon-mascot sm racoon-mascot-dead" src="/assets/maskot/pura-pura-mati.png" alt="Maskot racoon pura-pura mati" width="700" height="700" loading="eager" decoding="async">
        </a>
      </div>
      <div class="login-hero-extra">
        <img class="login-hero-extra-img" src="/assets/maskot/racun-duduk.png" alt="Maskot racoon duduk" width="747" height="516" loading="eager" decoding="async">
      </div>
    </div>

    <?php if ($show2fa): ?>
      <form id="login-form-2fa" method="post" action="<?= e($loginAction) ?>" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="2fa">
        <label for="login-code"><?= e(t('login.2fa_label')) ?></label>
        <input id="login-code" name="code" type="text" autocomplete="one-time-code"
               autocapitalize="characters" spellcheck="false" maxlength="32"
               placeholder="123456" required aria-describedby="login-code-hint">
        <p class="field-hint" id="login-code-hint"><?= e(t('login.2fa_help')) ?></p>

        <p class="message" id="login-message" role="status" aria-live="polite" aria-atomic="true"><?= e($error) ?></p>

        <button class="btn login-submit" type="submit" id="login-submit-2fa"><?= e(t('login.verify_2fa')) ?></button>
        <button type="submit" name="cancel" value="1" formnovalidate
                style="background:none;border:0;padding:0;color:inherit;font:inherit;cursor:pointer;text-decoration:underline"><?= e(t('login.cancel')) ?></button>
      </form>
    <?php else: ?>
      <?php if ($error !== '' && !$isAjax): ?>
        <div class="alert err" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <form id="login-form" method="post" action="<?= e($loginAction) ?>" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input id="login-username" name="username" type="text" autocomplete="username"
               autocapitalize="none" spellcheck="false" placeholder="<?= e(t('login.placeholder_username')) ?>"
               aria-label="<?= e(t('login.username')) ?>"
               minlength="3" maxlength="50" required>

        <input id="login-password" name="password" type="password" autocomplete="current-password"
               autocapitalize="off" placeholder="<?= e(t('login.password')) ?>"
               aria-label="<?= e(t('login.password')) ?>" minlength="8" required>

        <p class="message" id="login-message" role="status" aria-live="polite" aria-atomic="true"></p>

        <div class="login-actions">
          <button class="btn login-submit" type="submit" id="login-submit"><?= e(t('login.submit')) ?></button>
          <nav class="login-lang" aria-label="<?= e(t('lang.label')) ?>">
            <a href="<?= e(lang_url('id')) ?>"<?= lang_current() === 'id' ? ' class="active" aria-current="true"' : '' ?>><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M3 12h18M12 3c2.5 2.7 3.8 6.1 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-6.1-3.8-9S9.5 5.7 12 3z"></path></svg><span>Indonesia</span></a>
            <span class="sep" aria-hidden="true">|</span>
            <a href="<?= e(lang_url('en')) ?>"<?= lang_current() === 'en' ? ' class="active" aria-current="true"' : '' ?>>English</a>
          </nav>
        </div>
      </form>
    <?php endif; ?>
  </div>
</div>
<?php
$loginStrings = [
    'requiredUsername' => t('login.required_username'),
    'usernameLength' => t('login.username_length'),
    'requiredPassword' => t('login.required_password'),
    'passwordLength' => t('login.password_length'),
    'checking' => t('login.checking'),
    'submit' => t('login.submit'),
    'failed' => t('login.failed'),
    'connection' => t('login.connection_error'),
    'invalid2fa' => t('login.invalid_2fa'),
    'verify2fa' => t('login.verify_2fa'),
    'checking2fa' => t('login.checking_2fa'),
    'required2fa' => t('login.required_2fa'),
];
?>
<script>window.LOGIN_STRINGS = <?= json_encode($loginStrings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;</script>
<?php
layout_footer(['assets/login.js']);