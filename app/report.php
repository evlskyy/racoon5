<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/shares.php';
require_once __DIR__ . '/lib/i18n.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/report-v5.php';
require_once __DIR__ . '/lib/report_access.php';
boot();
lang_boot();
$lang = lang_current();

$user = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $reportId = (string) ($_POST['id'] ?? $_GET['id'] ?? '');

    if ($action === 'share_create') {
        $report = reports_store()->find($reportId);
        if ($report === null) {
            flash(t('share.not_found'), 'err');
            header('Location: report.php?id=' . e(rawurlencode($reportId)));
            exit;
        }
        if (!report_can_manage($report, $user)) {
            http_response_code(403);
            flash(t('payloads.forbidden'), 'err');
            exit;
        }
        $expires = match ((string) ($_POST['expires'] ?? 'never')) {
            '1h' => date('c', time() + 3600),
            '24h' => date('c', time() + 86400),
            '7d' => date('c', time() + 604800),
            default => '',
        };
        $share = share_create($reportId, (array) ($_POST['columns'] ?? []), $expires, (string) ($user['id'] ?? ''));
        if ($share === null) {
            flash(t('share.invalid_columns'), 'err');
        } else {
            audit_log('report.share_create', [
                'report_id' => $reportId,
                'share_id' => (string) ($share['id'] ?? ''),
                'columns' => $share['columns'] ?? [],
                'expires_at' => (string) ($share['expires_at'] ?? ''),
            ], $user);
            flash(t('share.created'));
        }
        header('Location: report.php?id=' . e(rawurlencode($reportId)));
        exit;
    }

    if ($action === 'share_delete') {
        $shareId = (string) ($_POST['share_id'] ?? '');
        if (!report_share_can_manage($shareId, $user)) {
            http_response_code(403);
            flash(t('payloads.forbidden'), 'err');
            exit;
        }
        if (share_delete($shareId)) {
            audit_log('report.share_revoke', ['report_id' => $reportId, 'share_id' => $shareId], $user);
            flash(t('share.revoked'));
        } else {
            flash(t('share.not_found'), 'err');
        }
        header('Location: report.php?id=' . e(rawurlencode($reportId)));
        exit;
    }

    if ($action === 'archive') {
        $report = reports_store()->find($reportId);
        if ($report === null) {
            flash(t('report.not_found'), 'err');
        } elseif (!report_can_manage($report, $user)) {
            http_response_code(403);
            flash(t('payloads.forbidden'), 'err');
            exit;
        } else {
            $archive = empty($report['archive']) ? 1 : 0;
            reports_store()->update($reportId, ['archive' => $archive]);
            audit_log('report.archive', ['report_id' => $reportId, 'archive' => $archive], $user);
            flash(t('report.archived'));
        }
        header('Location: report.php?id=' . e(rawurlencode($reportId)));
        exit;
    }
}

$seqParam = (string) ($_GET['seq'] ?? '');
$report = ($seqParam !== '' && ctype_digit($seqParam))
    ? reports_store()->findBySeq((int) $seqParam)
    : reports_store()->find((string) ($_GET['id'] ?? ''));
// Jangan bocorkan keberadaan/urutan laporan milik user lain: perlakukan
// sebagai tidak ditemukan sebelum redirect seq.
if ($report !== null && !report_can_manage($report, $user)) {
    $report = null;
}
if ($report && $seqParam === '' && !empty($report['seq'])) {
    header('Location: /reports/' . (int) $report['seq'], true, 302);
    exit;
}

if (!$report) {
    http_response_code(404);
    $notFound = t('report.not_found');
    $card = '<div class="card"><div class="card__head freport__head"><h2 class="card__title">' . e($notFound) . '</h2></div>'
        . '<div class="freport"><p class="field-hint">' . e($notFound) . '</p></div></div>';
    echo '<!doctype html><html lang="' . e($lang) . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($notFound) . ' · racoon⁵</title>'
        . '<style>.brand__bug{height:34px;width:auto}</style>'
        . '</head><body class="shareview">'
        . '<header class="shareview__top"><div class="brand">'
        . '<img class="brand__bug" src="/assets/racoon-icon.png" alt="racoon⁵ clone">'
        . '</div><span class="tag tag--muted">' . e(t('report.heading')) . '</span></header>'
        . '<main class="shareview__main"><div class="shareview__report">' . $card . '</main>'
        . '<script src="/assets/report-copy.js"></script>'
        . '</body></html>';
    exit;
}

$p = null;
$shares = shares_for_report((string) ($report['id'] ?? ''));
$canManage = report_can_manage($report, $user);
$view = report_v5_normalize($report);
$columns = report_v5_allowed_columns();
$legacy = report_v5_is_legacy($report);

$seqList = [];
foreach (reports_store()->all() as $seqRow) {
    if (!empty($seqRow['seq']) && report_can_manage($seqRow, $user)) {
        $seqList[] = (int) $seqRow['seq'];
    }
}
sort($seqList);
$seqTotal = count($seqList);
$curSeq = (int) ($report['seq'] ?? 0);

$appUrl = defined('APP_URL') && trim((string) APP_URL) !== ''
    ? rtrim((string) APP_URL, '/')
    : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');

$flash = take_flash();
$theme = dashboard_theme();

layout_header(t('report.page_title'), $user, false, 'assets/racoon-icon.png', '', ['assets/report-detail-v5.css'], false);
?>
<div class="report-detail-shell">
  <?php if ($flash): ?>
    <div class="msg msg--<?= $flash['type'] === 'err' ? 'error' : 'ok' ?>" style="margin-bottom:var(--space-md)"><?= e($flash['msg']) ?></div>
  <?php endif; ?>

  <div class="report-detail-head">
    <div class="report-title-row">
      <a class="report-backbtn" href="/index.php" title="<?= e(t('report.back')) ?>" aria-label="<?= e(t('report.back')) ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg></a>
      <img class="brand__bug-sm" src="/assets/racoon-icon.png" alt="" aria-hidden="true" style="width:28px;height:28px;object-fit:contain;flex-shrink:0">
      <h1 class="report-seq-title"><?= $curSeq > 0 ? 'REPORT #' . $curSeq : e(t('report.heading')) ?></h1>
    </div>
    <div class="report-actions" style="align-items:center;justify-content:space-between">
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <?php if ($canManage): ?>
        <form method="post" action="/delete_report.php" class="inline" data-confirm="<?= e(t('report.delete_confirm')) ?>">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="id" value="<?= e($report['id']) ?>">
          <button class="btn ghost small" type="submit"><?= e(t('report.delete')) ?></button>
        </form>
        <form method="post" class="inline">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="id" value="<?= e($report['id']) ?>">
          <input type="hidden" name="action" value="archive">
          <button class="btn ghost small" type="submit"><?= e(!empty($report['archive']) ? t('report.unarchive') : t('report.archive')) ?></button>
        </form>
        <?php else: ?>
          <span class="small muted"><?= e(t('payloads.forbidden')) ?></span>
        <?php endif; ?>
        <?php if ($shares): ?>
        <a class="btn ghost small" href="#report-share"><?= e(t('share.title')) ?></a>
        <?php endif; ?>
      </div>
      <?php if ($curSeq > 0): ?>
      <span class="tag tag--muted report-position"><?= e(sprintf(t('report.seq_of'), $curSeq, $seqTotal)) ?></span>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($legacy): ?>
    <div class="msg msg--warn" style="margin-bottom:var(--space-md)">
      <strong><?= e(t('report.legacy')) ?></strong> <?= e(t('report.legacy_text')) ?>
    </div>
  <?php endif; ?>

  <?= report_v5_render_card($view, $columns, t('report.heading'), report_v5_payload($report)) ?>

  <?php if ($shares): ?>
  <div class="card" id="report-share" style="margin-top:var(--space-lg)">
    <div class="card__head">
      <h2 class="card__title"><?= e(t('share.title')) ?></h2>
    </div>

    <table class="share-table" style="margin-top:var(--space-md)">
      <thead><tr><th><?= e(t('share.link')) ?></th><th><?= e(t('share.expires')) ?></th><th class="right"><?= e(t('share.revoke')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($shares as $share):
          $active = share_find_active((string) ($share['id'] ?? ''));
          $url = $appUrl . '/public_share.php?slug=' . e((string) ($share['id'] ?? ''));
      ?>
        <tr>
          <td class="share-url"><a href="<?= e($url) ?>" target="_blank" rel="noopener"><?= e($url) ?></a></td>
          <td class="small muted">
            <?= e($active ? t('share.active') : t('share.expired')) ?>
            <?php if (!empty($share['expires_at'])): ?>
              <br><?= e((string) ($share['expires_at'] ?? '')) ?>
            <?php endif; ?>
          </td>
          <td class="right">
            <?php if (report_share_can_manage((string) ($share['id'] ?? ''), $user)): ?>
            <form method="post" data-confirm="<?= e(t('share.revoke_confirm')) ?>">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="id" value="<?= e($report['id']) ?>">
              <input type="hidden" name="action" value="share_delete">
              <input type="hidden" name="share_id" value="<?= e((string) ($share['id'] ?? '')) ?>">
              <button class="btn ghost small danger" type="submit"><?= e(t('share.revoke')) ?></button>
            </form>
            <?php else: ?>
              <span class="small muted">-</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

</div>
<?php
layout_footer([
    'assets/report-copy.js',
]);