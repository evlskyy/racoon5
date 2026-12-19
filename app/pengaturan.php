<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_login();
$users = users_store();
$newRecoveryCodes = $_SESSION['new_recovery_codes'] ?? null;
unset($_SESSION['new_recovery_codes']);
$errors = [];
$displayName = trim((string)($_POST['display_name'] ?? ($user['display_name'] ?? $user['username'])));
$member = $user['created_at'] ?? '';
$memberLabel = $member !== '' ? e(date('d M Y', strtotime((string) $member))) : '—';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === '2fa_start') {
        if (!empty($user['totp_enabled'])) {
            $errors[] = t('settings.2fa_already_active');
        } elseif (!verify_password($user, (string) ($_POST['password'] ?? ''))) {
            $errors[] = t('settings.password_invalid');
        } else {
            $secret = totp_secret();
            $users->update((string) $user['id'], [
                'totp_pending_secret' => $secret,
                'totp_pending_at' => time(),
            ]);
            flash(t('settings.2fa_started'));
            header('Location: pengaturan.php#2fa');
            exit;
        }
    }

    if ($action === '2fa_confirm') {
        $code = (string) ($_POST['code'] ?? '');
        $pendingSecret = (string) ($user['totp_pending_secret'] ?? '');
        $pendingAt = (int) ($user['totp_pending_at'] ?? 0);
        if ($pendingSecret === '' || time() - $pendingAt > 900) {
            $users->update((string) $user['id'], [
                'totp_pending_secret' => '',
                'totp_pending_at' => 0,
            ]);
            $errors[] = t('settings.2fa_pending_expired');
        } else {
            $step = null;
            if (totp_verify($pendingSecret, $code, 1, $step)) {
                $plain = recovery_codes(8);
                $hashes = array_map(static fn (string $c): string => recovery_code_hash($c), $plain);
                $users->update((string) $user['id'], [
                    'totp_secret' => $pendingSecret,
                    'totp_enabled' => true,
                    'totp_last_step' => 0,
                    'totp_pending_secret' => '',
                    'totp_pending_at' => 0,
                    'recovery_codes' => $hashes,
                ]);
                $_SESSION['new_recovery_codes'] = $plain;
                audit_log('auth.2fa_enabled', ['username' => (string) $user['username']], $user);
                security_alert('2fa_enabled', ['username' => (string) $user['username']]);
                header('Location: pengaturan.php#2fa');
                exit;
            }
            $errors[] = t('settings.2fa_invalid_code');
        }
    }

    if ($action === '2fa_cancel') {
        $users->update((string) $user['id'], [
            'totp_pending_secret' => '',
            'totp_pending_at' => 0,
        ]);
        flash(t('settings.2fa_cancelled'));
        header('Location: pengaturan.php#2fa');
        exit;
    }

    if ($action === '2fa_disable') {
        $password = (string) ($_POST['password'] ?? '');
        $code = (string) ($_POST['code'] ?? '');
        if (!verify_password($user, $password)) {
            $errors[] = t('settings.password_invalid');
        } elseif (!verify_second_factor($user, $code, true)) {
            $errors[] = t('settings.2fa_invalid_code');
        } else {
            $users->update((string) $user['id'], [
                'totp_enabled' => false,
                'totp_secret' => '',
                'totp_last_step' => 0,
                'totp_pending_secret' => '',
                'totp_pending_at' => 0,
                'recovery_codes' => [],
            ]);
            audit_log('auth.2fa_disabled', ['username' => (string) $user['username']], $user);
            security_alert('2fa_disabled', ['username' => (string) $user['username']]);
            flash(t('settings.2fa_disabled'));
            header('Location: pengaturan.php#2fa');
            exit;
        }
    }

    if ($action === '2fa_regenerate') {
        if (empty($user['totp_enabled'])) {
            $errors[] = t('settings.2fa_not_active');
        } elseif (!verify_password($user, (string) ($_POST['password'] ?? ''))) {
            $errors[] = t('settings.password_invalid');
        } elseif (!verify_second_factor($user, (string) ($_POST['code'] ?? ''), true)) {
            $errors[] = t('settings.2fa_invalid_code');
        } else {
            $plain = recovery_codes(8);
            $hashes = array_map(static fn (string $c): string => recovery_code_hash($c), $plain);
            $users->update((string) $user['id'], ['recovery_codes' => $hashes]);
            $_SESSION['new_recovery_codes'] = $plain;
            audit_log('auth.2fa_codes_regenerated', ['username' => (string) $user['username']], $user);
            flash(t('settings.2fa_codes_regenerated'));
            header('Location: pengaturan.php#2fa');
            exit;
        }
    }

    if ($action === 'profile') {
        $name = trim((string)($_POST['display_name'] ?? ''));
        if ($name === '') {
            $errors[] = t('profile.name_required');
        } elseif (mb_strlen($name) > 100) {
            $errors[] = t('profile.name_invalid');
        } else {
            $users->update((string) $user['id'], ['display_name' => $name]);
            $user = $users->find((string) $user['id']) ?? $user;
            audit_log('profile.display_name', ['length' => mb_strlen($name)], $user);
            flash(t('profile.name_updated'));
            header('Location: pengaturan.php');
            exit;
        }
    }

    if ($action === 'remove_avatar') {
        if (!empty($user['avatar'])) {
            $old = DATA_DIR . '/avatars/' . $user['avatar'];
            if (is_file($old)) {
                @unlink($old);
            }
            $users->update((string) $user['id'], ['avatar' => '']);
            $user = $users->find((string) $user['id']) ?? $user;
            flash(t('profile.photo_removed'));
        }
        header('Location: pengaturan.php');
        exit;
    }

    if ($action === 'avatar') {
        $file = $_FILES['avatar'] ?? null;
        if (!$file || empty($file['name']) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $errors[] = t('profile.avatar_upload_error');
        } elseif ((int) $file['error'] === UPLOAD_ERR_INI_SIZE || (int) $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            $errors[] = t('profile.avatar_too_large');
        } elseif ((int) $file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = t('profile.avatar_upload_error');
        } else {
            $allowed = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/gif' => 'gif',
                'image/webp' => 'webp',
            ];
            $mime = '';
            if (class_exists('finfo')) {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file((string) $file['tmp_name']) ?: '';
            } else {
                $mime = (string) ($file['type'] ?? '');
            }
            $info = @getimagesize((string) $file['tmp_name']);

            if ($info === false || !isset($allowed[$mime])) {
                $errors[] = t('profile.avatar_invalid');
            } elseif ((int) $file['size'] > 2 * 1024 * 1024) {
                $errors[] = t('profile.avatar_too_large');
            } else {
                $dir = DATA_DIR . '/avatars';
                if (!is_dir($dir)) {
                    mkdir($dir, 0700, true);
                }
                $name = (string) $user['id'] . '.' . $allowed[$mime];
                if (!move_uploaded_file((string) $file['tmp_name'], $dir . '/' . $name)) {
                    $errors[] = t('profile.avatar_upload_error');
                } else {
                    if (!empty($user['avatar']) && $user['avatar'] !== $name) {
                        $old = $dir . '/' . $user['avatar'];
                        if (is_file($old)) {
                            @unlink($old);
                        }
                    }
                    $users->update((string) $user['id'], ['avatar' => $name]);
                    $user = $users->find((string) $user['id']) ?? $user;
                    flash(t('profile.photo_updated'));
                    header('Location: pengaturan.php');
                    exit;
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = $users->find((string) $user['id']) ?? $user;
}

layout_header(t('settings.title'), $user);
$f = take_flash();
if ($f) {
    echo '<div class="alert ' . e($f['type']) . '">' . e($f['msg']) . '</div>';
}
if ($errors) {
    echo '<div class="alert err" role="alert">' . e(implode(' ', $errors)) . '</div>';
}
?>
<div class="page-head">
  <div>
    <p class="muted small"><?= e(t('settings.subtitle')) ?></p>
  </div>
</div>

<div class="settings-grid">
  <section class="settings-card">
    <h2><?= e(t('settings.photo')) ?></h2>
    <div class="avatar-preview">
      <?= avatar_html($user, 64) ?>
      <div>
        <div class="strong small"><?= e(t('settings.current_photo')) ?></div>
        <div class="muted small"><?= e(t('settings.avatar_help')) ?></div>
      </div>
    </div>

    <form method="post" enctype="multipart/form-data" class="photo-form">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="avatar">
      <input type="file" name="avatar" accept="image/jpeg,image/png,image/gif,image/webp" required>
      <button class="btn small" type="submit"><?= e(t('settings.avatar_upload')) ?></button>
    </form>

    <form method="post" class="actions" style="margin-top:10px">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="remove_avatar">
      <button class="btn ghost small" type="submit" <?= empty($user['avatar']) ? 'disabled' : '' ?>><?= e(t('settings.delete_photo')) ?></button>
    </form>

    <form method="post" class="stack" style="margin-top:22px">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="profile">
      <label class="field">
        <span><?= e(t('profile.display_name')) ?></span>
        <input type="text" name="display_name" value="<?= e($displayName) ?>" maxlength="100" required>
      </label>
      <div class="actions">
        <button class="btn small" type="submit"><?= e(t('settings.save')) ?></button>
      </div>
    </form>
  </section>

  <div class="settings-col">
  <section class="settings-card">
    <h2><?= e(t('settings.account')) ?></h2>
    <div class="grid2">
      <div>
        <div class="lbl"><?= e(t('settings.username')) ?></div>
        <div class="num mono"><?= e((string) $user['username']) ?></div>
      </div>
      <div>
        <div class="lbl"><?= e(t('profile.member_since')) ?></div>
        <div class="num small"><?= $memberLabel ?></div>
      </div>
    </div>
    <p class="muted small" style="margin-top:16px"><?= e(t('settings.name_help')) ?></p>
  </section>

  <section class="settings-card" id="2fa">
    <h2><?= e(t('settings.two_factor')) ?></h2>

    <?php if (!empty($user['totp_enabled'])): ?>
      <p class="muted small"><?= e(t('settings.2fa_enabled_help')) ?></p>

      <form method="post" class="stack" style="margin-top:12px">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="2fa_disable">
        <label class="field"><span><?= e(t('settings.current_password')) ?></span>
          <input id="disable2fa-password" type="password" name="password" autocomplete="current-password" required>
        </label>
        <label class="field"><span><?= e(t('settings.current_2fa_code')) ?></span>
          <input id="disable2fa-code" type="text" name="code" autocomplete="one-time-code"
                 autocapitalize="characters" spellcheck="false" maxlength="32" required>
        </label>
        <div class="actions"><button class="btn small ghost" type="submit"><?= e(t('settings.disable_2fa')) ?></button></div>
      </form>

      <form method="post" class="stack" style="margin-top:12px">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="2fa_regenerate">
        <label class="field"><span><?= e(t('settings.current_password')) ?></span>
          <input id="regenerate2fa-password" type="password" name="password" autocomplete="current-password" required>
        </label>
        <label class="field"><span><?= e(t('settings.current_2fa_code')) ?></span>
          <input id="regenerate2fa-code" type="text" name="code" autocomplete="one-time-code"
                 autocapitalize="characters" spellcheck="false" maxlength="32" required>
        </label>
        <div class="actions"><button class="btn small ghost" type="submit"><?= e(t('settings.regenerate_2fa_codes')) ?></button></div>
      </form>
    <?php elseif (!empty($user['totp_pending_secret']) && time() - (int) ($user['totp_pending_at'] ?? 0) <= 900): ?>
      <p class="muted small"><?= e(t('settings.2fa_pending_help')) ?></p>
      <div class="secret-box">
        <code class="mono small"><?= e((string) $user['totp_pending_secret']) ?></code>
      </div>
      <p class="muted tiny"><?= e(t('settings.2fa_secret_hint')) ?></p>

      <form method="post" class="stack" style="margin-top:12px">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="2fa_confirm">
        <label class="field"><span><?= e(t('settings.current_2fa_code')) ?></span>
          <input id="confirm2fa-code" type="text" name="code" autocomplete="one-time-code"
                 autocapitalize="characters" spellcheck="false" maxlength="32" required>
        </label>
        <div class="actions"><button class="btn small" type="submit"><?= e(t('settings.2fa_confirm')) ?></button></div>
      </form>

      <form method="post" class="actions" style="margin-top:10px">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="2fa_cancel">
        <button class="btn small ghost" type="submit"><?= e(t('settings.2fa_cancel')) ?></button>
      </form>
    <?php else: ?>
      <p class="muted small"><?= e(t('settings.2fa_off_help')) ?></p>
      <form method="post" class="stack" style="margin-top:12px">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="2fa_start">
        <label class="field"><span><?= e(t('settings.current_password')) ?></span>
          <input id="enable2fa-password" type="password" name="password" autocomplete="current-password" required>
        </label>
        <div class="actions"><button class="btn small" type="submit"><?= e(t('settings.start_2fa')) ?></button></div>
      </form>
    <?php endif; ?>

    <?php if (is_array($newRecoveryCodes) && $newRecoveryCodes): ?>
      <div class="alert warn" style="margin-top:14px">
        <strong><?= e(t('settings.recovery_codes_title')) ?></strong>
        <div class="small"><?= e(t('settings.recovery_codes_help')) ?></div>
        <ul class="recovery-codes">
          <?php foreach ($newRecoveryCodes as $code): ?>
            <li><code><?= e((string) $code) ?></code></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
  </section>
  </div>

  </div>
<?php layout_footer(); ?>