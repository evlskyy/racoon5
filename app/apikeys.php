<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/api_keys.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_login();
$uid = (string) ($user['id'] ?? '');
$newToken = null;
$keys = api_keys_for_user($uid);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($name === '') {
            flash(t('api.invalid'), 'err');
            header('Location: /apikeys');
            exit;
        }
        $created = api_key_create($uid, $name);
        $newToken = (string) ($created['token'] ?? '');
        audit_log('api_key.create', [
            'id' => (string) ($created['id'] ?? ''),
            'name' => $name,
        ], $user);
        flash(t('api.created_notice'));
    }

    if ($action === 'delete') {
        $id = (string) ($_POST['id'] ?? '');
        $key = api_keys_store()->find($id);
        if (api_key_delete($id, $uid)) {
            audit_log('api_key.delete', ['id' => $id, 'name' => (string) ($key['name'] ?? '')], $user);
            flash(t('api.deleted'));
        } else {
            flash(t('api.invalid'), 'err');
        }
        header('Location: /apikeys');
        exit;
    }
}

$keys = api_keys_for_user($uid);
layout_header(t('api.title'), $user, false, 'assets/racoon-icon.png', '', ['assets/apikeys-polish.css?v=1'], false);
?>
<div class="page-head">
  <h1><?= e(t('api.title')) ?></h1>
  <div class="actions">
    <?php if (is_admin($user)): ?><a class="btn ghost small" href="admin.php"><?= e(t('nav.admin')) ?></a><?php endif; ?>
  </div>
</div>

<?php if ($newToken !== null): ?>
  <div class="alert ok">
    <strong><?= e(t('api.token')) ?>:</strong>
    <code class="mono"><?= e($newToken) ?></code>
    <p class="small"><?= e(t('api.created_notice')) ?></p>
  </div>
<?php endif; ?>

<div class="card">
  <h2><?= e(t('api.create')) ?></h2>
  <form method="post" class="form inline-form">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="create">
    <label><?= e(t('api.name')) ?><input name="name" placeholder="my-integration" required></label>
    <button class="btn" type="submit"><?= e(t('api.create')) ?></button>
  </form>
</div>

<div class="card">
  <div class="card-head"><h2><?= e(t('api.list')) ?></h2></div>
  <?php if (!$keys): ?>
    <p class="muted"><?= e(t('api.empty')) ?></p>
  <?php else: ?>
    <table class="tbl">
      <thead><tr><th><?= e(t('api.name')) ?></th><th><?= e(t('api.created')) ?></th><th><?= e(t('api.last_used')) ?></th><th class="right"><?= e(t('api.delete')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($keys as $key): ?>
        <tr>
          <td><?= e((string) ($key['name'] ?? '')) ?></td>
          <td class="small muted"><?= e((string) ($key['created_at'] ?? '-')) ?></td>
          <td class="small muted"><?= e((string) ($key['last_used_at'] ?? '-')) ?></td>
          <td class="right">
            <form method="post" data-confirm="<?= e(t('api.delete_confirm')) ?>">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= e((string) ($key['id'] ?? '')) ?>">
              <button class="btn ghost small danger" type="submit"><?= e(t('api.delete')) ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted small"><?= e(t('api.no_token')) ?></p>
  <?php endif; ?>
</div>

<div class="card">
  <h2><code>curl</code></h2>
  <pre class="code">curl -H "Authorization: Bearer &lt;TOKEN&gt;" "<?= e(rtrim((string) APP_URL, '/') . '/api.php?surface=reports') ?>"</pre>
</div>

<?php layout_footer(); ?>