<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/layout.php';
boot();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $u = current_user();
    logout_user();
    audit_log('auth.logout', [], $u);
    header('Location: /' . (defined('RAC_LOGIN_PATH') ? trim((string) RAC_LOGIN_PATH, '/') : 'login.php'));
    exit;
}

$u = current_user();
layout_header(t('nav.logout'), $u ?? ['username' => '']);
?>
<div class="card login">
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <button class="btn" type="submit"><?= e(t('logout.confirm')) ?></button>
  </form>
</div>
<?php layout_footer();