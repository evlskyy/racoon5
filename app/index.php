<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/report-v5.php';
require_once __DIR__ . '/lib/report_access.php';
boot();

// URL kanonis dashboard adalah /dashboard; akses langsung ke file index.php
// dialihkan ke sana. Rewrite internal /dashboard -> index.php tidak
// terpengaruh karena REQUEST_URI tetap /dashboard.
if (($_SERVER['REQUEST_URI'] ?? '') !== '' && parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/index.php') {
    $qs = trim((string) ($_SERVER['QUERY_STRING'] ?? ''));
    header('Location: /dashboard' . ($qs !== '' ? '?' . $qs : ''));
    exit;
}

$user = require_login();
$reports = reports_store()->all();
if (!is_admin($user)) {
    $reports = array_filter($reports, static fn (array $r): bool => report_can_manage($r, $user));
}
uasort($reports, fn($a, $b) => ($b['at'] <=> $a['at']));
$allReports = $reports;
$first = $allReports ? reset($allReports) : null;

$total = count($allReports);
$recent24 = count(array_filter($allReports, fn($r) => ($r['at'] ?? '') >= date('c', strtotime('-24 hours'))));

$domains = [];
$byPayload = [];
$byHour = array_fill(0, 24, 0);

foreach ($allReports as $r) {
    $d = parse_url($r['url'] ?? '', PHP_URL_HOST) ?: '-';
    $domains[$d] = ($domains[$d] ?? 0) + 1;
    $byPayload[$r['pid'] ?? '?'] = ($byPayload[$r['pid']] ?? 0) + 1;
    $t = strtotime((string)($r['at'] ?? ''));
    if ($t !== false) {
        $h = (int)date('H', $t);
        $byHour[$h] = ($byHour[$h] ?? 0) + 1;
    }
}
arsort($domains);
arsort($byPayload);

$pstore = payloads_store();
$payloadBySlug = [];
foreach ($pstore->all() as $p) {
    $payloadBySlug[(string)($p['slug'] ?? '')] = $p;
}

$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $matched = [];
    foreach ($reports as $r) {
        $p = $payloadBySlug[(string)($r['pid'] ?? '')] ?? null;
        $hay = ' ' . strtolower((string)($r['url'] ?? '') . ' ' . ($r['ip'] ?? '') . ' ' . ($r['ua'] ?? '') . ' ' . ($r['referer'] ?? '') . ' ' . ($p['name'] ?? '') . ' ' . ($p['slug'] ?? ''));
        if (stripos($hay, $q) !== false) {
            $matched[] = $r;
        }
    }
    $reports = $matched;
}

$label = static function (string $slug) use ($pstore): string {
    foreach ($pstore->all() as $p) {
        if (($p['slug'] ?? '') === $slug) {
            return (string) $p['name'];
        }
    }
    return $slug !== '' ? $slug : '-';
};

$byIp = [];
$pathSet = [];
$clientSet = [];
$last7 = 0;
$prev7 = 0;
foreach ($allReports as $r) {
    $byIp[(string) ($r['ip'] ?? '-')] = ($byIp[(string) ($r['ip'] ?? '-')] ?? 0) + 1;
    $pathSet[(string) (parse_url((string) ($r['url'] ?? ''), PHP_URL_PATH) ?: '/')] = true;
    $clientSet[(string) ($r['ip'] ?? '') . '|' . (string) ($r['ua'] ?? '')] = true;
    $ts = strtotime((string) ($r['at'] ?? ''));
    if ($ts !== false) {
        if ($ts >= strtotime('-7 days')) $last7++;
        elseif ($ts >= strtotime('-14 days')) $prev7++;
    }
}
arsort($byIp);
$mcTop = static function (array $counts, int $limit = 6): array {
    $out = [];
    foreach ($counts as $k => $v) {
        $out[] = [(string) $k, (int) $v];
        if (count($out) >= $limit) break;
    }
    return $out;
};
$mcOrigins = $mcTop($domains);
$mcIps = $mcTop($byIp);
$mcPayloads = [];
foreach ($mcTop($byPayload) as [$slug, $n]) {
    $mcPayloads[] = [$label($slug), $n];
}
$delta7 = $last7 - $prev7;

function rel_time(string $iso): string
{
    $t = strtotime($iso);
    if ($t === false) {
        return '-';
    }
    $s = time() - $t;
    if ($s < 60) return t('dashboard.just_now');
    if ($s < 3600) return floor($s / 60) . ' ' . t('dashboard.minutes');
    if ($s < 86400) return floor($s / 3600) . ' ' . t('dashboard.hours');
    if ($s < 172800) return t('dashboard.one_day');
    return floor($s / 86400) . ' ' . t('dashboard.days');
}

layout_header(t('dashboard.title'), $user, false, 'assets/racoon-icon.png', '', ['assets/dashboard-reports-v4.css']);

if ($f = take_flash()) {
    echo '<div class="alert ' . e($f['type']) . '">' . e($f['msg']) . '</div>';
}
?>
<?php if ($total === 0): ?>
  <section class="card empty-mascot" style="margin-bottom:16px">
    <img class="racoon-mascot sm" src="/assets/maskot/dadah.png" alt="Maskot racoon menyapa" width="700" height="700" loading="lazy" decoding="async">
    <div class="strong"><?= e(t('dashboard.welcome_title')) ?></div>
    <p class="muted small"><?= e(t('dashboard.welcome_text')) ?></p>
  </section>
<?php endif; ?>
<div class="rac-stats">
  <section class="card statcard">
    <div class="card-head">
      <h2><?= e(t('reports.title')) ?></h2>
      <span class="delta-chip">+<?= (int) $last7 ?> · 7d</span>
    </div>
    <div class="statnums">
      <div class="statnum">
        <span class="statfig"><?= $total ?></span>
        <span class="statlab"><?= e(t('dashboard.total_reports')) ?></span>
      </div>
      <div class="statnum">
        <span class="statfig"><?= count($domains) ?></span>
        <span class="statlab"><?= e(t('dashboard.domains')) ?></span>
      </div>
    </div>
    <div class="statsubs">
      <span><?= e(t('dashboard.last_activity')) ?> <?= e(rel_time((string) ($first['at'] ?? ''))) ?></span>
      <span><?= count($pathSet) ?> <?= e(t('dashboard.pages_word')) ?></span>
    </div>
  </section>
  <section class="card statcard">
    <div class="card-head">
      <h2><?= e(t('nav.sessions')) ?></h2>
    </div>
    <div class="statnums">
      <div class="statnum">
        <span class="statfig"><?= count($clientSet) ?></span>
        <span class="statlab"><?= e(t('dashboard.clients')) ?></span>
      </div>
      <div class="statnum">
        <span class="statfig"><?= $total ?></span>
        <span class="statlab"><?= e(t('dashboard.requests')) ?></span>
      </div>
    </div>
    <div class="statsubs">
      <span><?= e(t('dashboard.used')) ?> <?= count($byPayload) ?></span>
      <span><?= e(t('dashboard.last_activity')) ?> <?= e(rel_time((string) ($first['at'] ?? ''))) ?></span>
    </div>
  </section>
</div>

<div class="rac-common">
  <?php foreach (['origins', 'ips', 'payloads'] as $mc): ?>
  <section class="card">
    <div class="card-head">
      <h2><?= e(t('dashboard.most_common')) ?></h2>
      <select class="mc-select" data-mc-select="<?= e($mc) ?>" aria-label="<?= e(t('dashboard.most_common')) ?>">
        <option value="origins"<?= $mc === 'origins' ? ' selected' : '' ?>><?= e(t('dashboard.mc_origins')) ?></option>
        <option value="ips"<?= $mc === 'ips' ? ' selected' : '' ?>><?= e(t('dashboard.mc_ips')) ?></option>
        <option value="payloads"<?= $mc === 'payloads' ? ' selected' : '' ?>><?= e(t('dashboard.mc_payloads')) ?></option>
      </select>
    </div>
    <ol class="mc-list" id="mc-list-<?= e($mc) ?>"></ol>
  </section>
  <?php endforeach; ?>
</div>


<script>
(function () {
  var data = <?= json_encode(['origins' => $mcOrigins, 'ips' => $mcIps, 'payloads' => $mcPayloads], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  function render(sel) {
    var list = document.getElementById('mc-list-' + sel.getAttribute('data-mc-select'));
    if (!list) return;
    list.innerHTML = '';
    ((data[sel.value]) || []).forEach(function (it, i) {
      var li = document.createElement('li');
      var rank = document.createElement('span'); rank.className = 'mc-rank'; rank.textContent = i + 1;
      var lab = document.createElement('span'); lab.className = 'mc-label'; lab.textContent = it[0];
      var cnt = document.createElement('span'); cnt.className = 'mc-count'; cnt.textContent = it[1];
      li.appendChild(rank); li.appendChild(lab); li.appendChild(cnt);
      list.appendChild(li);
    });
  }
  document.querySelectorAll('[data-mc-select]').forEach(function (s) { render(s); s.addEventListener('change', function () { render(s); }); });
})();
</script>

<?php layout_footer(['assets/report-copy.js']); ?>