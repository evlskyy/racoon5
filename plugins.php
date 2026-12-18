<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/plugins.php';

boot();
$user = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $id = (string) ($_POST['id'] ?? '');
    if (preg_match('/\A[a-z0-9][a-z0-9._-]{2,127}\Z/', $id) !== 1) {
        flash(t('plugins.action_error'));
        header('Location: plugins.php');
        exit;
    }

    $result = racoon_plugin_set_enabled($id, $action === 'enable');
    if (empty($result['ok'])) {
        flash(t('plugins.action_error'));
    } else {
        flash(t('plugins.saved'));
    }
    header('Location: plugins.php');
    exit;
}

$plugins = racoon_plugin_list();
$selectedId = (string) ($_GET['plugin'] ?? ($plugins[0]['id'] ?? ''));
$info = $selectedId !== '' ? racoon_plugin_get($selectedId) : null;
$logs = $info !== null ? racoon_plugin_logs($info['id'], 120) : ['ok' => false, 'error' => ''];

layout_header('Plugins', $user, false, 'assets/racoon-icon.png', '', ['assets/plugin.css']);
?>
<main class="page page-wide">
  <div class="page-head">
    <div>
      <p class="muted"><?= e(t('plugins.subtitle')) ?></p>
    </div>
    <div class="page-actions">
      <a class="btn small ghost" href="pengaturan.php"><?= e(t('nav.settings')) ?></a>
    </div>
  </div>

  <?php $flash = take_flash(); ?>
  <?php if ($flash !== null): ?>
    <div class="alert <?= ($flash['type'] ?? 'ok') === 'error' ? 'error' : 'warn' ?>"><?= e((string) ($flash['msg'] ?? '')) ?></div>
  <?php endif; ?>

  <div class="plugin-grid">
    <aside class="card plugin-list" aria-label="<?= e(t('plugins.title')) ?>">
      <h2 class="card-title"><?= e(t('plugins.title')) ?></h2>
      <?php if ($plugins === []): ?>
        <p class="muted small"><?= e(t('plugins.empty')) ?></p>
      <?php else: ?>
        <nav class="plugin-nav">
          <?php foreach ($plugins as $p): ?>
            <a class="plugin-nav-item <?= $p['id'] === $selectedId ? 'active' : '' ?>"
               href="plugins.php?plugin=<?= e(urlencode($p['id'])) ?>">
              <span class="plugin-nav-name"><?= e($p['name']) ?></span>
              <span class="status-pill <?= $p['enabled'] ? 'ok' : '' ?>">
                <?= $p['enabled'] ? e(t('plugins.active')) : e(t('plugins.inactive')) ?>
              </span>
            </a>
          <?php endforeach; ?>
        </nav>
      <?php endif; ?>
    </aside>

    <section class="card plugin-detail">
      <?php if ($info === null): ?>
        <p class="muted"><?= e(t('plugins.empty')) ?></p>
      <?php else: ?>
        <div class="plugin-head">
          <div>
            <h2><?= e($info['name']) ?></h2>
            <p class="muted small">
              <span class="mono"><?= e($info['id']) ?></span>
              <span class="sep">·</span>
              <?= e($info['version']) ?>
              <span class="sep">·</span>
              <?= e($info['host']) ?>
            </p>
          </div>
          <div class="actions">
            <form method="post" class="inline">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="id" value="<?= e($info['id']) ?>">
              <input type="hidden" name="action" value="<?= $info['enabled'] ? 'disable' : 'enable' ?>">
              <button class="btn small <?= $info['enabled'] ? 'ghost' : '' ?>" type="submit">
                <?= $info['enabled'] ? e(t('plugins.disable')) : e(t('plugins.enable')) ?>
              </button>
            </form>
          </div>
        </div>

        <?php if ($info['errors'] !== []): ?>
          <div class="alert error" style="margin-top:12px">
            <strong><?= e(t('plugins.errors')) ?></strong>
            <ul class="small">
              <?php foreach ($info['errors'] as $error): ?>
                <li><?= e($error) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <p class="small" style="margin-top:14px"><?= e($info['description']) ?></p>

        <div class="grid2 plugin-meta">
          <div>
            <div class="lbl"><?= e(t('plugins.permissions')) ?></div>
            <div class="small">
              <?php if ($info['permissions'] === []): ?>
                <span class="muted">—</span>
              <?php else: ?>
                <?php foreach ($info['permissions'] as $permission): ?>
                  <span class="pill"><?= e((string) $permission) ?></span>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
          <div>
            <div class="lbl"><?= e(t('plugins.hooks')) ?></div>
            <div class="small mono">
              <?php if ($info['hooks'] === []): ?>
                <span class="muted">—</span>
              <?php else: ?>
                <?php foreach ($info['hooks'] as $hook => $method): ?>
                  <div><?= e((string) $hook) ?> → <?= e((string) $method) ?></div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <h3 style="margin-top:18px"><?= e(t('plugins.settings')) ?></h3>
        <pre class="code plugin-settings"><?= e(json_encode($info['settings'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre>

        <h3 style="margin-top:18px"><?= e(t('plugins.logs')) ?></h3>
        <?php if (empty($logs['ok'])): ?>
          <p class="muted small"><?= e($logs['error'] ?? t('plugins.no_log')) ?></p>
        <?php else: ?>
          <pre class="code plugin-log"><?= e(implode("\n", $logs['lines'])) ?></pre>
        <?php endif; ?>

        <p class="muted tiny" style="margin-top:14px">
          <?= e(t('plugins.updated')) ?>: <span class="mono"><?= e(date('c')) ?></span>
        </p>
      <?php endif; ?>
    </section>
  </div>
</main>
<?php layout_footer(); ?>