<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_admin();
$entries = audit_recent(200);
$verify = audit_verify();
$total = audit_count();

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="audit-' . date('YmdHis') . '.csv"');
    header('Cache-Control: no-store');
    echo audit_export_csv();
    exit;
}

layout_header(t('audit.title'), $user);
?>
<div class="page-head">
  <div>
    <p class="muted small"><?= e(t('audit.subtitle')) ?></p>
  </div>
  <div class="actions">
    <a class="btn ghost small" href="audit.php?export=csv"><?= e(t('audit.export', ['count' => $total])) ?></a>
    <a class="btn ghost small" href="admin.php"><?= e(t('admin.title')) ?></a>
  </div>
</div>

<div class="kpi-row">
  <div class="kpi">
    <div class="kpi-label"><?= e(t('audit.total')) ?></div>
    <div class="kpi-num"><?= $total ?></div>
    <div class="kpi-foot"><?= e(t('audit.verified')) ?>: <?= (int) ($verify['checked'] ?? 0) ?></div>
  </div>
  <div class="kpi">
    <div class="kpi-label"><?= e(t('audit.showing', ['count' => count($entries)])) ?></div>
    <div class="kpi-num"><?= count($entries) ?></div>
    <div class="kpi-foot">JSONL · 0600</div>
  </div>
</div>

<?php if (($verify['ok'] ?? false) !== true): ?>
  <div class="alert err">
    <?= e(t('audit.chain_broken')) ?>
    <?php if (!empty($verify['broken_at'])): ?>
      <strong>#<?= (int) $verify['broken_at'] ?></strong>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="alert ok"><?= e(t('audit.chain_ok')) ?></div>
<?php endif; ?>

<div class="card">
  <?php if (!$entries): ?>
    <p class="muted"><?= e(t('audit.empty')) ?></p>
  <?php else: ?>
    <table class="tbl audit">
      <thead>
      <tr>
        <th><?= e(t('audit.time')) ?></th>
        <th><?= e(t('audit.actor')) ?></th>
        <th><?= e(t('audit.action')) ?></th>
        <th><?= e(t('audit.ip')) ?></th>
        <th><?= e(t('audit.user_agent')) ?></th>
        <th><?= e(t('audit.detail')) ?></th>
      </tr>
      </thead>
      <tbody>
      <?php foreach (array_reverse($entries) as $entry): ?>
        <tr>
          <td class="small muted nowrap"><?= e((string) ($entry['ts'] ?? '-')) ?></td>
          <td><?= e((string) ($entry['actor_username'] ?? '-')) ?></td>
          <td><span class="pill"><?= e((string) ($entry['action'] ?? '-')) ?></span></td>
          <td class="mono small"><?= e((string) ($entry['ip'] ?? '-')) ?></td>
          <td class="small muted"><?= e(mb_substr((string) ($entry['ua'] ?? '-'), 0, 80)) ?></td>
          <td class="small">
            <pre class="code small" style="max-height:220px;overflow:auto"><?= e(json_encode($entry['detail'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php layout_footer(); ?>