<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';

boot();

$user = require_login();

$dbPath = DATA_DIR . '/page_monitor.sqlite3';
$pdo = null;
$dbError = null;

if (is_file($dbPath)) {
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_TIMEOUT, 2);
    } catch (Throwable $e) {
        $pdo = null;
        $dbError = $e->getMessage();
    }
}

$latest = [];
$changes = [];
$history = [];

if ($pdo !== null) {
    try {
        $latest = $pdo->query(
            "SELECT s.* FROM snapshots s "
            . "JOIN (SELECT url, MAX(id) AS id FROM snapshots GROUP BY url) last "
            . "ON last.id = s.id ORDER BY s.url"
        )->fetchAll(PDO::FETCH_ASSOC);

        $changes = $pdo->query(
            "SELECT * FROM snapshots WHERE changed=1 AND challenge=0 "
            . "ORDER BY id DESC LIMIT 20"
        )->fetchAll(PDO::FETCH_ASSOC);

        $history = $pdo->query(
            "SELECT * FROM snapshots ORDER BY id DESC LIMIT 30"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }
}

$totalChanges = 0;
if ($pdo !== null && $dbError === null) {
    $totalChanges = (int) $pdo->query(
        "SELECT COUNT(*) FROM snapshots WHERE changed=1 AND challenge=0"
    )->fetchColumn();
}

/** @param array<string,mixed> $row */
function monitor_state_label(array $row, bool $isEn): string
{
    if (($row['challenge'] ?? 0) == 1) {
        return 'Challenge';
    }
    if (($row['error'] ?? null) !== null && ($row['error'] ?? '') !== '') {
        return $isEn ? 'Error' : 'Galat';
    }
    return ($row['changed'] ?? 0) == 1
        ? ($isEn ? 'Changed' : 'Berubah')
        : ($isEn ? 'Stable' : 'Stabil');
}

function monitor_similarity(mixed $sim): string
{
    if ($sim === null || $sim === '') {
        return '-';
    }
    if (is_string($sim) && !is_numeric($sim)) {
        return '-';
    }
    return number_format(((float) $sim) * 100, 2) . '%';
}

function monitor_samples(?string $json): array
{
    if ($json === null || $json === '') {
        return [];
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return [];
    }
    return [
        'added' => array_slice((array) ($data['added'] ?? []), 0, 3),
        'removed' => array_slice((array) ($data['removed'] ?? []), 0, 3),
    ];
}

$lang = function_exists('lang_current') ? lang_current() : 'id';
$isEn = $lang === 'en';

layout_header(t('monitor.title'), $user, false, 'assets/racoon-icon.png', '', ['assets/page-monitor.css'], false);
?>
<div class="page-head">
  <div>
    <h1 class="page-title"><?= e(t('monitor.title')) ?></h1>
    <p class="muted small"><?= e(t('monitor.subtitle')) ?></p>
  </div>
  <span class="muted small" style="max-width:46ch;text-align:right"><?= e(t('monitor.run_hint')) ?></span>
</div>

<?php if ($dbError !== null): ?>
  <div class="card">
    <div class="empty">
      <div class="empty-icon">!</div>
      <div class="strong"><?= e($dbError) ?></div>
    </div>
  </div>
<?php elseif ($pdo === null || $latest === []): ?>
  <div class="card">
    <div class="empty">
      <div class="empty-icon">◉</div>
      <div class="strong"><?= e(t('monitor.empty')) ?></div>
    </div>
  </div>
<?php else: ?>
  <div class="cards-row">
    <div class="card stat">
      <div class="muted small"><?= e(t('monitor.recent')) ?></div>
      <div class="stat-value"><?= count($latest) ?></div>
    </div>
    <div class="card stat">
      <div class="muted small"><?= e(t('monitor.changed')) ?></div>
      <div class="stat-value"><?= (int) $totalChanges ?></div>
    </div>
  </div>

  <div class="card">
    <div class="card-head">
      <strong><?= e(t('monitor.recent')) ?></strong>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th><?= e(t('monitor.status')) ?></th>
            <th>URL</th>
            <th><?= e(t('monitor.similarity')) ?></th>
            <th><?= e(t('monitor.last_check')) ?></th>
            <th><?= e(t('monitor.error')) ?></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($latest as $row): ?>
          <?php
            $label = monitor_state_label($row, $isEn);
            $isChanged = ($row['changed'] ?? 0) == 1 && ($row['challenge'] ?? 0) != 1;
            $isError = ($row['error'] ?? '') !== '' && ($row['error'] ?? null) !== null;
            $isChallenge = ($row['challenge'] ?? 0) == 1;
          ?>
          <tr>
            <td>
              <span class="pill <?= $isChanged ? 'pill-warn' : ($isError || $isChallenge ? 'pill-bad' : '') ?>">
                <?= e($label) ?>
              </span>
            </td>
            <td class="mono-small"><?= e((string) ($row['url'] ?? '')) ?></td>
            <td><?= e(monitor_similarity($row['similarity'] ?? null)) ?></td>
            <td class="small"><?= e((string) ($row['ts'] ?? '')) ?></td>
            <td class="small muted"><?= e((string) ($row['error'] ?? '')) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-head">
      <strong><?= e(t('monitor.recent_changes')) ?></strong>
    </div>
    <?php if ($changes === []): ?>
      <div class="empty small"><?= e(t('monitor.no_changes')) ?></div>
    <?php else: ?>
      <div class="changes-list">
        <?php foreach ($changes as $row): ?>
          <?php $samples = monitor_samples($row['diff_samples'] ?? null); ?>
          <div class="change-item">
            <div class="change-head">
              <span class="pill pill-warn"><?= e(t('monitor.changed')) ?></span>
              <span class="mono-small"><?= e((string) ($row['url'] ?? '')) ?></span>
              <span class="muted small"><?= e((string) ($row['ts'] ?? '')) ?></span>
              <span class="muted small">
                <?= e(t('monitor.similarity')) ?> <?= e(monitor_similarity($row['similarity'] ?? null)) ?>
              </span>
            </div>
            <?php if ($samples['added'] || $samples['removed']): ?>
              <div class="change-samples">
                <?php foreach ($samples['added'] as $sample): ?>
                  <div class="sample-add">+ <?= e((string) $sample) ?></div>
                <?php endforeach; ?>
                <?php foreach ($samples['removed'] as $sample): ?>
                  <div class="sample-remove">- <?= e((string) $sample) ?></div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head">
      <strong><?= e(t('monitor.recent')) ?> · <?= e(t('monitor.samples')) ?></strong>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>Waktu</th>
            <th>URL</th>
            <th>Status</th>
            <th>Similarity</th>
            <th>Perubahan</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach (array_slice($history, 0, 30) as $row): ?>
          <?php $changed = (int) ($row['changed'] ?? 0) === 1 && (int) ($row['challenge'] ?? 0) !== 1; ?>
          <tr>
            <td class="small"><?= e((string) ($row['ts'] ?? '')) ?></td>
            <td class="mono-small"><?= e((string) ($row['url'] ?? '')) ?></td>
            <td class="small"><?= e((string) ($row['status'] ?? '-')) ?></td>
            <td><?= e(monitor_similarity($row['similarity'] ?? null)) ?></td>
            <td class="small">
              <?php if ($changed): ?>
                <span class="pill pill-warn"><?= e(t('monitor.changed')) ?></span>
              <?php elseif ((int) ($row['challenge'] ?? 0) === 1): ?>
                <span class="pill"><?= e(t('monitor.challenge')) ?></span>
              <?php else: ?>
                <span class="muted"><?= e(t('monitor.stable')) ?></span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>
<?php layout_footer(); ?>