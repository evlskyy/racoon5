<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/alerts.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_login();
$config = alerts_get((string) ($user['id'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $result = alerts_save((string) ($user['id'] ?? ''), $_POST);
        if (($result['ok'] ?? false) === true) {
            audit_log('alerts.save', ['channels' => alerts_enabled_channels(alerts_get((string) ($user['id'] ?? '')))], $user);
            flash(t('alerts.saved'));
        } else {
            flash(t('alerts.error'), 'err');
        }
        header('Location: alerts.php');
        exit;
    }

    if ($action === 'test') {
        $config = alerts_get((string) ($user['id'] ?? ''));
        $result = alerts_test($config);
        audit_log('alerts.test', [
            'ok' => $result['ok'] ? 1 : 0,
            'sent' => $result['sent'] ?? [],
            'failed' => $result['failed'] ?? [],
        ], $user);
        if (($result['ok'] ?? false) === true) {
            flash(t('alerts.test_sent', ['channels' => e(implode(', ', $result['sent']))]));
        } elseif (($result['message'] ?? '') === 'none') {
            flash(t('alerts.test_none'), 'err');
        } else {
            flash(t('alerts.test_failed', ['channels' => e(implode(', ', $result['failed']))]), 'err');
        }
        header('Location: alerts.php');
        exit;
    }
}

$public = alerts_public($config);
layout_header(t('alerts.title'), $user);
?>
<div class="card">
  <form method="post" class="form" id="alerts-settings-form">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="settings_form" value="1">

    <div class="alert-grid">
      <section class="settings-card alert-col">
        <h2><?= e(t('alerts.email')) ?></h2>
        <label class="check">
          <input type="checkbox" name="email_enabled" value="1" <?= !empty($public['email_enabled']) ? 'checked' : '' ?>>
          <span><?= e(t('alerts.enabled')) ?></span>
        </label>
        <label><?= e(t('alerts.email_value')) ?>
          <input type="email" name="email" value="<?= e((string) ($public['email'] ?? '')) ?>" placeholder="you@example.com">
        </label>
      </section>

      <section class="settings-card alert-col">
        <h2><?= e(t('alerts.telegram')) ?></h2>
        <label class="check">
          <input type="checkbox" name="telegram_enabled" value="1" <?= !empty($public['telegram_enabled']) ? 'checked' : '' ?>>
          <span><?= e(t('alerts.enabled')) ?></span>
        </label>
        <label><?= e(t('alerts.bot_token')) ?>
          <input type="password" name="telegram_bot_token" value="" placeholder="<?= $public['telegram_bot_token'] !== '' ? e(t('alerts.secret_mask')) : e(t('alerts.secret_empty')) ?>" autocomplete="new-password">
        </label>
        <label><?= e(t('alerts.chat_id')) ?>
          <input type="text" name="telegram_chat_id" value="<?= e((string) ($public['telegram_chat_id'] ?? '')) ?>" placeholder="-1001234567890">
        </label>
      </section>

      <section class="settings-card alert-col">
        <h2><?= e(t('alerts.slack')) ?></h2>
        <label class="check">
          <input type="checkbox" name="slack_enabled" value="1" <?= !empty($public['slack_enabled']) ? 'checked' : '' ?>>
          <span><?= e(t('alerts.enabled')) ?></span>
        </label>
        <label><?= e(t('alerts.slack_webhook')) ?>
          <input type="password" name="slack_webhook" value="" placeholder="<?= $public['slack_webhook'] !== '' ? e(t('alerts.secret_mask')) : e(t('alerts.secret_empty')) ?>" autocomplete="new-password">
        </label>
      </section>
    </div>

    <div class="alert-grid alert-grid-2">
      <section class="settings-card alert-col">
        <h2><?= e(t('alerts.discord')) ?></h2>
        <label class="check">
          <input type="checkbox" name="discord_enabled" value="1" <?= !empty($public['discord_enabled']) ? 'checked' : '' ?>>
          <span><?= e(t('alerts.enabled')) ?></span>
        </label>
        <label><?= e(t('alerts.discord_webhook')) ?>
          <input type="password" name="discord_webhook" value="" placeholder="<?= $public['discord_webhook'] !== '' ? e(t('alerts.secret_mask')) : e(t('alerts.secret_empty')) ?>" autocomplete="new-password">
        </label>
      </section>

      <section class="settings-card alert-col">
        <h2><?= e(t('alerts.callback')) ?></h2>
        <label class="check">
          <input type="checkbox" name="callback_enabled" value="1" <?= !empty($public['callback_enabled']) ? 'checked' : '' ?>>
          <span><?= e(t('alerts.enabled')) ?></span>
        </label>
        <label><?= e(t('alerts.callback_url')) ?>
          <input type="password" name="callback_url" value="" placeholder="<?= $public['callback_url'] !== '' ? e(t('alerts.secret_mask')) : e(t('alerts.secret_empty')) ?>" autocomplete="new-password">
        </label>
      </section>
    </div>
  </form>

  <div class="alerts-foot">
    <button class="btn" type="submit" form="alerts-settings-form"><?= e(t('alerts.save')) ?></button>
    <form method="post" class="alerts-test-form">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="test">
      <button class="btn ghost" type="submit"><?= e(t('alerts.test')) ?></button>
    </form>
  </div>
</div>

<?php layout_footer(); ?>