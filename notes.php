<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_login();
$store = notes_store();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $action = (string)($_POST['action'] ?? 'create');

    if ($action === 'delete') {
        $id = (string)($_POST['id'] ?? '');
        $note = $store->find($id);
        if ($note && ($note['user_id'] ?? '') === $user['id']) {
            $store->delete($id);
            flash(t('notes.deleted'));
        }
        header('Location: notes.php');
        exit;
    }

    $title = trim((string)($_POST['title'] ?? ''));
    $body = (string)($_POST['body'] ?? '');

    if ($title === '') {
        flash(t('notes.required_title'), 'err');
    } else {
        $store->add([
            'user_id' => $user['id'],
            'title' => $title,
            'body' => $body,
            'created_at' => date('c'),
            'updated_at' => date('c'),
        ]);
        flash(t('notes.saved'));
    }

    header('Location: notes.php');
    exit;
}

$notes = [];
foreach ($store->all() as $note) {
    if (($note['user_id'] ?? '') === $user['id']) {
        $notes[] = $note;
    }
}
usort($notes, static function (array $a, array $b): int {
    return strcmp((string)($b['updated_at'] ?? ''), (string)($a['updated_at'] ?? ''));
});

layout_header(t('notes.title'), $user);
$f = take_flash();
if ($f) {
    echo '<div class="alert ' . e($f['type']) . '">' . e($f['msg']) . '</div>';
}
?>
<div class="page-head">
  <a class="btn" href="note.php?new=1" style="margin-left:auto"><?= e(t('notes.new')) ?></a>
</div>

<?php if (!$notes): ?>
  <div class="card">
    <div class="empty">
      <div class="empty-icon">✎</div>
      <div class="strong"><?= e(t('notes.empty')) ?></div>
      <p class="muted small"><?= e(t('notes.empty_text')) ?></p>
      <a class="btn small" href="note.php?new=1"><?= e(t('notes.create')) ?></a>
    </div>
  </div>
<?php else: ?>
  <div class="notes-grid">
    <?php foreach ($notes as $note): ?>
      <?php
        $when = (string)($note['updated_at'] ?? $note['created_at'] ?? '');
        $time = $when !== '' ? e(date('d M Y H:i', strtotime($when))) : '';
        $label = t('notes.updated', ['time' => $time]);
      ?>
      <div class="note-card">
        <a class="note-card-main" href="note.php?id=<?= e($note['id']) ?>">
          <div class="note-card-title"><?= e($note['title']) ?></div>
          <div class="note-preview"><?= e((string)($note['body'] ?? '')) ?></div>
        </a>
        <div class="note-meta">
          <span><?= $label ?></span>
          <div class="note-actions">
            <a class="btn ghost small" href="note.php?id=<?= e($note['id']) ?>"><?= e(t('common.edit')) ?></a>
            <form method="post" action="notes.php" data-confirm="<?= e(t('notes.delete_confirm')) ?>">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= e($note['id']) ?>">
              <button class="btn ghost small" type="submit"><?= e(t('common.delete')) ?></button>
            </form>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php layout_footer(); ?>