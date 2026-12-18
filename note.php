<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_login();
$store = notes_store();
$id = (string)($_GET['id'] ?? '');
$isNew = $id === '' && (string)($_GET['new'] ?? '') === '1';

$note = null;
$errors = [];

if (!$isNew) {
    $note = $store->find($id);
    if (!$note || ($note['user_id'] ?? '') !== $user['id']) {
        http_response_code(404);
        layout_header(t('notes.not_found'), $user);
        echo '<div class="page-head"><div><h1>' . e(t('notes.not_found')) . '</h1></div></div>';
        echo '<p><a href="notes.php">' . e(t('notes.back')) . '</a></p>';
        layout_footer();
        exit;
    }
}

$title = $isNew ? '' : (string)($note['title'] ?? '');
$body = $isNew ? '' : (string)($note['body'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $action = (string)($_POST['action'] ?? ($isNew ? 'create' : 'update'));
    $title = trim((string)($_POST['title'] ?? ''));
    $body = (string)($_POST['body'] ?? '');

    if ($title === '') {
        $errors[] = t('notes.required_title');
    }

    if (!$errors) {
        if ($action === 'create') {
            $store->add([
                'user_id' => $user['id'],
                'title' => $title,
                'body' => $body,
                'created_at' => date('c'),
                'updated_at' => date('c'),
            ]);
            flash(t('notes.saved'));
            header('Location: notes.php');
            exit;
        }

        if ($action === 'update' && $note) {
            $store->update($note['id'], [
                'title' => $title,
                'body' => $body,
                'updated_at' => date('c'),
            ]);
            flash(t('notes.saved'));
            header('Location: notes.php');
            exit;
        }

        if ($action === 'delete' && $note) {
            $store->delete($note['id']);
            flash(t('notes.deleted'));
            header('Location: notes.php');
            exit;
        }
    }
}

layout_header($isNew ? t('notes.new_mode') : t('notes.edit_mode'), $user);
?>
<p><a href="notes.php"><?= e(t('notes.back')) ?></a></p>

<?php if ($errors): ?>
  <div class="alert err" role="alert"><?= e(implode(' ', $errors)) ?></div>
<?php endif; ?>

<form method="post" action="note.php<?= $isNew ? '?new=1' : '?id=' . e($note['id']) ?>" class="note-editor">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <input type="hidden" name="action" value="<?= $isNew ? 'create' : 'update' ?>">
  <div class="stack">
    <label class="field">
      <span><?= e(t('notes.title_field')) ?></span>
      <input type="text" name="title" value="<?= e($title) ?>" placeholder="<?= e(t('notes.title_placeholder')) ?>" maxlength="120" required>
    </label>
    <label class="field">
      <span><?= e(t('notes.body_field')) ?></span>
      <textarea id="note-body" name="body" placeholder="<?= e(t('notes.body_placeholder')) ?>"><?= e($body) ?></textarea>
    </label>
    <p class="muted small"><?= e(t('notes.body_help')) ?></p>
    <div class="actions">
      <button class="btn" type="submit"><?= e(t('common.save')) ?></button>
      <?php if (!$isNew): ?>
        <a class="btn ghost" href="notes.php"><?= e(t('common.cancel')) ?></a>
      <?php endif; ?>
    </div>
  </div>
  <aside class="preview-box">
    <div class="preview-label"><?= e(t('notes.preview')) ?></div>
    <pre class="ascii-art" data-note-preview="note-body"><?= e($body) ?></pre>
  </aside>
</form>

<?php if (!$isNew): ?>
  <form method="post" action="note.php?id=<?= e($note['id']) ?>" class="actions" data-confirm="<?= e(t('notes.delete_confirm')) ?>">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="delete">
    <button class="btn ghost" type="submit"><?= e(t('notes.delete')) ?></button>
  </form>
<?php endif; ?>
<?php layout_footer(); ?>