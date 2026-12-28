<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/layout.php';
boot();

require_once __DIR__ . '/lib/report_access.php';

$user = require_login();
$store = reports_store();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $ids = array_values(array_filter(array_map('strval', (array) ($_POST['ids'] ?? [])), static fn ($v): bool => $v !== ''));
    $done = 0;
    $skipped = 0;
    foreach ($ids as $id) {
        $report = $store->find($id);
        if ($report === null || !report_can_manage($report, $user)) {
            $skipped++;
            continue;
        }
        if ($action === 'bulk_archive') {
            if ($store->update($id, ['archive' => 1]) !== null) $done++;
        } elseif ($action === 'bulk_delete') {
            if ($store->delete($id)) $done++;
        }
    }
    if ($done > 0) {
        audit_log('reports.' . $action, ['count' => $done, 'ids' => $ids, 'skipped' => $skipped], $user);
        flash(t($action === 'bulk_delete' ? 'reports.bulk_deleted' : 'reports.bulk_archived', ['count' => $done]));
    } elseif ($skipped > 0) {
        flash(t('payloads.forbidden'), 'err');
    }
    $target = (($_POST['archived'] ?? '') === '1') ? '/reports?archived=1' : '/reports';
    header('Location: ' . $target);
    exit;
}

$archivedTab = (($_GET['archived'] ?? '') === '1');
$all = $store->all();
if (!is_admin($user)) {
    $all = array_filter($all, static fn (array $r): bool => report_can_manage($r, $user));
}
uasort($all, static fn ($a, $b): int => ((int) ($b['seq'] ?? 0)) <=> ((int) ($a['seq'] ?? 0)));

$payloads = payloads_store()->all();
$payloadName = static function (string $slug) use ($payloads): string {
    foreach ($payloads as $p) {
        if ((string) ($p['slug'] ?? '') === $slug) {
            return (string) ($p['name'] ?? $slug);
        }
    }
    return $slug !== '' ? $slug : '-';
};

function eco_browser(string $ua): string
{
    $browser = '-';
    if (preg_match('/Edg\/(\d+)/', $ua, $m)) $browser = 'Edge ' . $m[1];
    elseif (preg_match('/Firefox\/(\d+)/', $ua, $m)) $browser = 'Firefox ' . $m[1];
    elseif (preg_match('/Chrome\/(\d+)/', $ua, $m)) $browser = 'Chrome ' . $m[1];
    elseif (preg_match('/Version\/(\d+).*Safari/', $ua, $m)) $browser = 'Safari ' . $m[1];
    $os = '-';
    if (stripos($ua, 'Android') !== false) $os = 'Android';
    elseif (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) $os = 'iOS';
    elseif (stripos($ua, 'Windows') !== false) $os = 'Windows';
    elseif (stripos($ua, 'Mac OS') !== false) $os = 'macOS';
    elseif (stripos($ua, 'Linux') !== false) $os = 'Linux';
    return $browser . ' · ' . $os;
}

function eco_rel_time(string $iso): string
{
    $t = strtotime($iso);
    if ($t === false) return '-';
    $s = time() - $t;
    if ($s < 60) return t('dashboard.just_now');
    if ($s < 3600) return floor($s / 60) . ' ' . t('dashboard.minutes');
    if ($s < 86400) return floor($s / 3600) . ' ' . t('dashboard.hours');
    if ($s < 172800) return t('dashboard.one_day');
    return floor($s / 86400) . ' ' . t('dashboard.days');
}

$q = trim((string) ($_GET['q'] ?? ''));
$payloadFilter = trim((string) ($_GET['payload'] ?? ''));
$probeMode = (($_GET['probe'] ?? '') === 'all') ? 'all' : ((($_GET['probe'] ?? '') === 'main') ? 'main' : 'real');
$isProbe = static fn (array $r): bool => (string) ($r['probe'] ?? '') !== '' || (string) ($r['kind'] ?? '') === 'probe';
$isRealDom = static fn (array $r): bool => empty($r['dom_error']) && trim((string) ($r['dom'] ?? '')) !== '';
$candidate = [];
foreach ($all as $r) {
    $isArchived = !empty($r['archive']);
    if ($archivedTab !== $isArchived) {
        continue;
    }
    if ($payloadFilter !== '' && (string) ($r['pid'] ?? '') !== $payloadFilter) {
        continue;
    }
    if ($q !== '') {
        $hay = strtolower((string) ($r['seq'] ?? '') . ' ' . (string) ($r['url'] ?? '') . ' ' . (string) ($r['ip'] ?? '') . ' ' . $payloadName((string) ($r['pid'] ?? '')));
        if (strpos($hay, strtolower($q)) === false) {
            continue;
        }
    }
    $candidate[] = $r;
}
$baseFiltered = $probeMode === 'all'
    ? $candidate
    : array_values(array_filter($candidate, static fn (array $r): bool => !$isProbe($r)));
$filtered = $probeMode === 'real'
    ? array_values(array_filter($baseFiltered, static fn (array $r): bool => $isRealDom($r)))
    : $baseFiltered;
$probeHidden = count($candidate) - count($filtered);

$total = count($filtered);
$perPage = 25;
$pageCount = max(1, (int) ceil($total / $perPage));
$page = max(1, min((int) ($_GET['page'] ?? 1), $pageCount));
$visible = array_slice($filtered, ($page - 1) * $perPage, $perPage);
$rangeFrom = $total === 0 ? 0 : ($page - 1) * $perPage + 1;
$rangeTo = min($total, $page * $perPage);
$queryBase = array_filter(['q' => $q, 'payload' => $payloadFilter, 'probe' => $probeMode === 'real' ? '' : $probeMode, 'archived' => $archivedTab ? '1' : ''], static fn ($v): bool => $v !== '');

layout_header(t('reports.title'), $user, false, 'assets/racoon-icon.png', '', ['assets/dashboard-reports-v4.css']);
if ($f = take_flash()) {
    echo '<div class="alert ' . e($f['type']) . '">' . e($f['msg']) . '</div>';
}
?>
<div class="reports-top">
  <div class="reports-tabs" role="tablist" aria-label="<?= e(t('reports.title')) ?>">
    <a href="/reports" class="<?= !$archivedTab ? 'active' : '' ?>" role="tab" aria-selected="<?= !$archivedTab ? 'true' : 'false' ?>"><?= e(t('reports.inbox')) ?></a>
    <a href="/reports?archived=1" class="<?= $archivedTab ? 'active' : '' ?>" role="tab" aria-selected="<?= $archivedTab ? 'true' : 'false' ?>"><?= e(t('reports.archived')) ?></a>
  </div>

<form class="reports-toolbar" method="get" action="/reports" role="search">
  <?php if ($archivedTab): ?><input type="hidden" name="archived" value="1"><?php endif; ?>
  <select name="payload" aria-label="<?= e(t('payloads.col_payload')) ?>" onchange="this.form.submit()">
    <option value=""><?= e(t('reports.all_payloads')) ?></option>
    <?php foreach ($payloads as $p): ?>
      <option value="<?= e((string) ($p['slug'] ?? '')) ?>"<?= $payloadFilter === (string) ($p['slug'] ?? '') ? ' selected' : '' ?>><?= e((string) ($p['name'] ?? '') === '' ? (string) ($p['slug'] ?? '') : (string) $p['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="probe" aria-label="<?= e(t('reports.probe_filter_label')) ?>" onchange="this.form.submit()">
    <option value="real" <?= $probeMode === 'real' ? 'selected' : '' ?>><?= e(t('reports.real_only')) ?></option>
    <option value="main" <?= $probeMode === 'main' ? 'selected' : '' ?>><?= e(t('reports.only_main')) ?></option>
    <option value="all" <?= $probeMode === 'all' ? 'selected' : '' ?>><?= e(t('reports.all_incl_probe')) ?></option>
  </select>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= e(t('reports.search_placeholder')) ?>" aria-label="<?= e(t('reports.search_placeholder')) ?>">
  <?php if ($q !== '' || $payloadFilter !== '' || $probeMode !== 'real'): ?>
    <a class="btn ghost small" href="/reports<?= $archivedTab ? '?archived=1' : '' ?>"><?= e(t('common.reset')) ?></a>
  <?php endif; ?>
</form>
</div>

<form method="post" id="reports-bulk-form">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <?php if ($archivedTab): ?><input type="hidden" name="archived" value="1"><?php endif; ?>
  <div class="reports-bulkbar" id="reports-bulkbar" hidden>
    <span class="muted small" id="reports-selected-count"></span>
    <?php if (!$archivedTab): ?>
      <button class="btn ghost small" type="submit" name="action" value="bulk_archive"><?= e(t('reports.bulk_archive')) ?></button>
    <?php endif; ?>
    <button class="btn ghost small danger" type="submit" name="action" value="bulk_delete" data-confirm="<?= e(t('reports.bulk_delete_confirm')) ?>"><?= e(t('reports.bulk_delete')) ?></button>
  </div>

  <section class="card reports-card">
    <?php if ($visible === []): ?>
      <?php if ($probeMode === 'real' && $probeHidden > 0 && $total === 0): ?>
        <p class="muted"><?= e(t('reports.no_real_dom')) ?></p>
      <?php elseif ($probeMode === 'main' && $probeHidden > 0 && $total === 0): ?>
        <p class="muted"><?= e(t('reports.no_main')) ?></p>
      <?php else: ?>
        <p class="muted"><?= e(t('reports.empty')) ?></p>
      <?php endif; ?>
    <?php else: ?>
      <div class="rac-reports-wrap">
        <table class="tbl rac-reports reports-table">
          <thead>
            <tr>
              <th class="col-check"><input type="checkbox" id="reports-check-all" aria-label="Pilih semua"></th>
              <th>URL</th>
              <th><?= e(t('payloads.col_payload')) ?></th>
              <th><?= e(t('report.ip')) ?></th>
              <th><?= e(t('reports.col_browser')) ?></th>
              <th><?= e(t('report.time')) ?></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($visible as $r): ?>
            <?php $host = parse_url((string) ($r['url'] ?? ''), PHP_URL_HOST) ?: '-'; $path = parse_url((string) ($r['url'] ?? ''), PHP_URL_PATH) ?: '/'; ?>
            <tr data-href="<?= e(report_url($r)) ?>">
              <td class="col-check"><input type="checkbox" name="ids[]" value="<?= e((string) ($r['id'] ?? '')) ?>" class="report-check" aria-label="#<?= (int) ($r['seq'] ?? 0) ?>"></td>
              <td>
                <div class="strong"><?= e($host) ?></div>
                <div class="muted small mono"><?= e($path) ?></div>
                <?php if ($isProbe($r)): ?><span class="pill small is-probe" title="<?= e(t('reports.probe_hint')) ?>"><?= e(t('reports.probe_badge')) ?></span><?php endif; ?>
              </td>
              <td><span class="pill"><?= e($payloadName((string) ($r['pid'] ?? ''))) ?></span></td>
              <td class="mono small"><?= e((string) ($r['ip'] ?? '-')) ?></td>
              <td class="muted small"><?= e(eco_browser((string) ($r['ua'] ?? ''))) ?></td>
              <td class="muted small nowrap">
                <?= e(eco_rel_time((string) ($r['at'] ?? ''))) ?>
                <?php if (!empty($r['seq'])): ?><span class="muted">#<?= (int) $r['seq'] ?></span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <div class="reports-pager">
      <span class="muted small"><?= e(sprintf(t('reports.range'), $rangeFrom, $rangeTo, $total)) ?></span>
      <span>
        <?php if ($page > 1): ?>
          <a class="btn ghost small" href="/reports?<?= e(http_build_query($queryBase + ['page' => $page - 1])) ?>">←</a>
        <?php endif; ?>
        <span class="muted small"><?= $page ?> / <?= $pageCount ?></span>
        <?php if ($page < $pageCount): ?>
          <a class="btn ghost small" href="/reports?<?= e(http_build_query($queryBase + ['page' => $page + 1])) ?>">→</a>
        <?php endif; ?>
      </span>
    </div>
  </section>
</form>

<script>
(function () {
  var form = document.getElementById('reports-bulk-form');
  var bar = document.getElementById('reports-bulkbar');
  var count = document.getElementById('reports-selected-count');
  var all = document.getElementById('reports-check-all');
  if (!form || !bar) return;
  function sync() {
    var checks = form.querySelectorAll('.report-check:checked');
    bar.hidden = checks.length === 0;
    if (count) count.textContent = checks.length + ' dipilih';
    if (all) {
      var boxes = form.querySelectorAll('.report-check');
      all.checked = boxes.length > 0 && checks.length === boxes.length;
    }
  }
  form.querySelectorAll('.report-check').forEach(function (c) { c.addEventListener('change', sync); });
  if (all) all.addEventListener('change', function () {
    form.querySelectorAll('.report-check').forEach(function (c) { c.checked = all.checked; });
    sync();
  });
  form.querySelectorAll('tr[data-href]').forEach(function (row) {
    row.addEventListener('click', function (ev) {
      if (ev.target.closest('input, button, a, select, textarea, label')) return;
      window.location.href = row.getAttribute('data-href');
    });
  });
  sync();
})();
</script>

<?php layout_footer(); ?>
