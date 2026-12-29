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

layout_header(t('login.title'), [], true, 'assets/racoon-icon.png');
?>
<style>
.login-brand-toggle{display:flex;align-items:center;justify-content:center;width:32px;height:32px;margin:0 auto 8px;padding:0;border:1px solid var(--line);border-radius:999px;background:transparent;color:var(--muted);cursor:pointer;transition:color .15s ease,border-color .15s ease,transform .15s ease}
.login-brand-toggle:hover{color:var(--text);border-color:var(--line-strong,var(--muted))}
.login-brand-toggle:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.login-brand-toggle__icon{width:16px;height:16px;transition:transform .18s ease}
.login-brand-toggle[aria-expanded="true"] .login-brand-toggle__icon{transform:rotate(180deg)}
.login-logo[hidden]{display:none!important}
.login-logo.login-logo--compact{margin:4px 0 10px}
.login-logo.login-logo--compact .login-logo-mark img.login-logo-img{width:96px!important;height:96px!important}
.login-mascot-frame{display:flex;align-items:center;justify-content:center;width:180px;height:180px;margin:0 auto;text-decoration:none}
.login-mascot-frame:focus-visible{outline:2px solid var(--accent);outline-offset:3px;border-radius:16px}
.login-mascot .racoon-mascot.racoon-mascot-dead{width:100%;height:100%;max-width:180px;object-fit:contain;animation:racoon-dead 2.8s ease-in-out infinite;transform-origin:50% 80%;will-change:transform;opacity:1}
@keyframes racoon-dead{
  0%,100%{transform:translateY(0) rotate(0deg)}
  25%{transform:translateY(-2px) rotate(-1.2deg)}
  75%{transform:translateY(-1px) rotate(1.2deg)}
}
@media (prefers-reduced-motion: reduce){
  .login-mascot .racoon-mascot.racoon-mascot-dead{animation:none}
}
@media (max-width:560px){
  .login-mascot-frame{width:160px;height:160px}
  .login-logo.login-logo--compact .login-logo-mark img.login-logo-img{width:84px!important;height:84px!important}
}
</style>
<div class="login-wrap">
  <div class="card login">
    <button type="button" class="login-brand-toggle" id="login-brand-toggle" aria-expanded="false" aria-controls="login-brand" aria-label="Tampilkan logo racoon⁵">
      <svg class="login-brand-toggle__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><polyline points="18 15 12 9 6 15"></polyline></svg>
    </button>
    <div class="login-logo login-logo--compact" id="login-brand" hidden>
      <span class="login-logo-mark"><img class="login-logo-img" src="/assets/racoon⁵.png" alt="racoon⁵" width="1248" height="832"></span>
    </div>
    <div class="login-mascot">
      <a class="login-mascot-frame" href="/assets/maskot/viewer.html?pose=mati&action=diam" title="racun" aria-label="<?= e(t('mascot.viewer_label')) ?>">
        <img class="racoon-mascot sm racoon-mascot-dead" src="/assets/maskot/pura-pura-mati.png" alt="Maskot racoon pura-pura mati" width="700" height="700" loading="eager" decoding="async">
      </a>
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
<script>
(function () {
  var btn = document.getElementById('login-brand-toggle');
  var panel = document.getElementById('login-brand');
  if (!btn || !panel) return;
  btn.addEventListener('click', function () {
    var open = btn.getAttribute('aria-expanded') === 'true';
    btn.setAttribute('aria-expanded', open ? 'false' : 'true');
    panel.hidden = open;
  });
})();
</script>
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