<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_login();

$notes = [];
foreach (notes_store()->all() as $note) {
    if (($note['user_id'] ?? '') === $user['id']) {
        $notes[] = $note;
    }
}

$isAdmin = is_admin($user);
$payloadCount = count(array_filter(
    payloads_store()->all(),
    static fn (array $p): bool => $isAdmin || (string) ($p['owner_id'] ?? '') === (string) ($user['id'] ?? '')
));
$reportCount = count(array_filter(
    reports_store()->all(),
    static fn (array $r): bool => $isAdmin || (string) ($r['owner_id'] ?? '') === (string) ($user['id'] ?? '')
));
$member = $user['created_at'] ?? '';
$memberLabel = $member !== '' ? e(date('d M Y', strtotime((string) $member))) : '—';

layout_header(t('profile.title'), $user);
?>
<div class="page-head">
  <div>
    <p class="muted small"><?= e(t('profile.member_since')) . ': ' . $memberLabel ?></p>
  </div>
  <a class="btn ghost" href="pengaturan.php"><?= e(t('profile.to_settings')) ?></a>
</div>

<div class="card profile-hero">
  <?= avatar_html($user, 84) ?>
  <div>
    <h2 class="profile-title"><?= e(user_display_name($user)) ?></h2>
    <p class="profile-sub muted small">@<?= e((string) $user['username']) ?></p>
  </div>
  <div class="profile-links">
    <a class="btn ghost small" href="notes.php"><?= e(t('profile.to_notes')) ?></a>
  </div>
</div>

<div class="profile-stats">
  <div class="card profile-stat">
    <strong><?= count($notes) ?></strong>
    <span><?= e(t('profile.notes_count', ['count' => count($notes)])) ?></span>
  </div>
  <div class="card profile-stat">
    <strong><?= $payloadCount ?></strong>
    <span><?= e(t('profile.payloads_count', ['count' => $payloadCount])) ?></span>
  </div>
  <div class="card profile-stat">
    <strong><?= $reportCount ?></strong>
    <span><?= e(t('profile.reports_count', ['count' => $reportCount])) ?></span>
  </div>
</div>
<?php layout_footer(); ?>