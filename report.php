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
        . '<link rel="stylesheet" href="/assets/ezxss/app.css?v=6">'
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
?>
<!doctype html>
<html lang="<?= e($lang) ?>" data-theme="<?= e($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e(t('report.page_title')) ?></title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/assets/ezxss/app.css?v=6">
<?php if ($theme !== 'ezXSS.ui'): ?>
<link rel="stylesheet" href="/assets/style.css?v=2">
<link rel="stylesheet" href="/assets/theme.css?v=2">
<?php endif; ?>
<style>
  <?php if ($theme !== 'ezXSS.ui'): ?>
  html[data-theme="dracula"], html[data-theme="racoon"], html[data-theme="ares"] {
    --color-paper: var(--bg);
    --color-surface: var(--card);
    --color-surface-2: var(--card-2);
    --color-surface-3: var(--card-2);
    --color-overlay: rgba(0, 0, 0, .62);
    --color-border: var(--line);
    --color-border-soft: var(--line);
    --color-border-strong: var(--line);
    --color-text: var(--text);
    --color-text-soft: var(--muted);
    --color-text-mute: var(--muted);
    --color-text-faint: var(--muted);
    --color-text-on-accent: #ffffff;
    --color-chip: var(--card-2);
    --color-chip-ink: var(--text);
    --color-accent: var(--accent);
    --color-accent-hover: var(--accent);
    --color-accent-press: var(--accent);
    --color-accent-weak: rgba(99, 102, 241, .14);
    --color-accent-ring: rgba(99, 102, 241, .40);
    --color-success: var(--ok);
    --color-success-weak: rgba(52, 211, 153, .14);
    --color-warning: #d9892b;
    --color-warning-weak: rgba(217, 137, 43, .14);
    --color-danger: var(--err);
    --color-danger-ink: #2a0f12;
    --color-info: var(--accent);
    --hue-violet: #8a6ad3;
    --color-focus: var(--accent);
    --color-console-bg: var(--card-2);
    --color-console-ink: var(--text);
  }
  <?php endif; ?>
  :root {
    --space-xs: .5rem;
    --space-sm: .75rem;
    --space-md: 1rem;
    --space-lg: 1.5rem;
    --radius-md: 8px;
    --text-sm: .8125rem;
    --color-border-soft: var(--line);
  }
  .shareview { background: var(--color-paper, var(--bg)); color: var(--color-text, var(--text)); min-height: 100vh; }
  .shareview__top {
    display: flex; align-items: center; justify-content: space-between; gap: 16px;
    padding: 14px 22px; border-bottom: 1px solid var(--color-border-soft, var(--line));
    background: var(--color-surface, var(--card));
  }
  .shareview__main { max-width: 1100px; margin: 0 auto; padding: 24px 22px 64px; }
  .tagrow { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
  .tag {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 5px 9px; border: 1px solid var(--color-border-soft, var(--line)); border-radius: 999px;
    background: var(--color-surface-2, var(--card-2)); color: var(--color-text-mute, var(--muted)); font-size: 11.5px;
  }
  .brand { display: inline-flex; align-items: center; gap: 9px; font-weight: 700; }
  .brand__bug { height: 34px; width: auto; }
  .filter-box { border: 1px solid var(--color-border-soft); border-radius: var(--radius-md); padding: var(--space-sm) var(--space-md); margin: 0 0 var(--space-md); flex: 1 1 100%; }
  .filter-box legend { padding: 0 6px; font-size: var(--text-xs); text-transform: uppercase; letter-spacing: var(--tracking-wide); color: var(--color-text-mute); }
  .share-columns { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 6px 18px; }
  .filter-box .check { display: flex; flex-direction: row; align-items: center; gap: 8px; margin: 0; font-size: var(--text-sm); flex: 0 1 auto; text-align: left; }
  .check input { accent-color: var(--color-accent); }
  .share-table { width: 100%; border-collapse: collapse; font-size: var(--text-sm); }
  .share-table th, .share-table td { text-align: left; padding: 10px 8px; border-bottom: 1px solid var(--color-border-soft); vertical-align: top; }
  .share-table th { font-size: var(--text-xs); text-transform: uppercase; letter-spacing: var(--tracking-wide); color: var(--color-text-faint); }
  .share-table tr:last-child td { border-bottom: 0; }
  .report-nav { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: var(--space-md); }
  .report-nav .is-disabled { opacity: .45; pointer-events: none; }
  .report-detail-head { margin-bottom: var(--space-md); }
  .report-title-row { display: flex; align-items: center; gap: 10px; }
  .report-backbtn { width: 38px; height: 38px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--color-border-soft); border-radius: 10px; background: var(--color-surface); color: var(--color-text); }
  .report-backbtn svg { width: 18px; height: 18px; }
  .report-seq-title { margin: 0; font-size: 1.375rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--color-text); }
  .report-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 12px; justify-content: flex-end; }
  .report-position { display: inline-flex; align-items: center; gap: 8px; padding: 4px 12px 4px 8px; }
  .brand-home { display: inline-flex; align-items: center; }
  .brand__bug-sm { display: block; height: 20px; width: auto; }
  .share-url { overflow-wrap: anywhere; }
  .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: var(--space-md); align-items: end; }
  .form-grid label { display: flex; flex-direction: column; gap: 6px; font-size: var(--text-sm); }
  .form-grid select { min-height: var(--control-h); }
  .msg--warn { color: #f0c36d; background: rgba(217, 137, 43, .12); border: 1px solid rgba(217, 137, 43, .3); padding: 10px 12px; border-radius: var(--radius-sm); font-size: var(--text-sm); }
</style>
</head>
<body class="shareview">
<main class="shareview__main" style="max-width:1100px">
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
        <a class="btn ghost small" href="#report-share"><?= e(t('share.title')) ?></a>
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

  <div class="card" id="report-share" style="margin-top:var(--space-lg)">
    <div class="card__head">
      <h2 class="card__title"><?= e(t('share.title')) ?></h2>
    </div>

    <?php if ($canManage): ?>
    <form method="post" class="form">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="id" value="<?= e($report['id']) ?>">
      <input type="hidden" name="action" value="share_create">
      <fieldset class="filter-box">
        <legend><?= e(t('share.columns')) ?></legend>
        <div class="share-columns">
        <?php foreach (report_v5_columns() as $column => $label): ?>
          <label class="check">
            <input type="checkbox" name="columns[]" value="<?= e($column) ?>" checked>
            <span><?= e($label) ?></span>
          </label>
        <?php endforeach; ?>
        </div>
      </fieldset>
      <div class="form-grid">
        <label>
          <?= e(t('share.expires')) ?>
          <select name="expires">
            <option value="1h"><?= e(t('share.1h')) ?></option>
            <option value="24h" selected><?= e(t('share.24h')) ?></option>
            <option value="7d"><?= e(t('share.7d')) ?></option>
            <option value="never"><?= e(t('share.never')) ?></option>
          </select>
        </label>
        <button class="btn" type="submit"><?= e(t('share.create')) ?></button>
      </div>
    </form>
    <?php else: ?>
      <p class="muted small" style="margin-top:var(--space-md)"><?= e(t('payloads.forbidden')) ?></p>
    <?php endif; ?>

    <?php if (!$shares): ?>
      <p class="muted small" style="margin-top:var(--space-md)"><?= e(t('share.empty')) ?></p>
    <?php else: ?>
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
    <?php endif; ?>
  </div>

</main>
<script>window.RACOON_CONFIRM_I18N = <?= json_encode(['title' => t('confirm.title'), 'cancel' => t('common.cancel'), 'confirm' => t('confirm.yes')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="/assets/report-copy.js"></script>
<script src="/assets/confirm.js?v=2"></script>
</body>
</html>