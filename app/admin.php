<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/settings.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'killswitch') {
        $enable = !racoon_killswitch_enabled();
        racoon_set_killswitch($enable);
        audit_log('admin.killswitch', ['enabled' => $enable ? 1 : 0], $user);
        flash(t('admin.killswitch_saved'));
        header('Location: /admin');
        exit;
    }
}

$on = racoon_killswitch_enabled();
layout_header(t('admin.title'), $user, false, 'assets/racoon-icon.png', '', [], false);
?>
<div class="page-head">
  <h1><?= e(t('admin.title')) ?></h1>
  <div class="actions">
    <a class="btn ghost small" href="audit.php"><?= e(t('audit.title')) ?></a>
    <a class="btn ghost small" href="alerts.php"><?= e(t('nav.alerts')) ?></a>
    <a class="btn ghost small" href="apikeys.php"><?= e(t('nav.api')) ?></a>
  </div>
</div>

<div class="card">
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="killswitch">
    <button class="btn <?= $on ? 'ghost' : '' ?>" type="submit">
      <?= e($on ? t('admin.killswitch_disable') : t('admin.killswitch_enable')) ?>
    </button>
  </form>
</div>

<div class="card">
  <h2><?= e(t('admin.users')) ?></h2>
  <?php
  $users = users_store()->all();
  if (!$users): ?>
    <p class="muted"><?= e(t('admin.empty_users')) ?></p>
  <?php else: ?>
    <table class="tbl users">
      <thead><tr><th><?= e(t('admin.role')) ?></th><th><?= e(t('profile.username')) ?></th><th><?= e(t('api.created')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($users as $u): ?>
        <tr>
          <td><span class="pill"><?= e((($u['role'] ?? '') === 'admin' || ($u['username'] ?? '') === 'admin') ? t('admin.admin') : t('admin.user')) ?></span></td>
          <td><?= e((string) ($u['username'] ?? '')) ?></td>
          <td class="small muted"><?= e((string) ($u['created_at'] ?? '-')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php layout_footer(); ?>