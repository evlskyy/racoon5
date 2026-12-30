<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
boot();



function dashboard_theme(): string
{
    $theme = $_COOKIE['racoon_theme'] ??  'racoon';
    if ($theme === 'cobra') {
        $theme = 'racoon';
    }
    return in_array($theme, ['dracula',  'racoon', 'ares', 'racoon'], true) ? $theme :  'racoon';
}

function layout_header(string $title, array $user, bool $compact = false, string $brandIcon = 'assets/racoon-icon.png', string $brandClass = '', array $styles = [], bool $showPageTitle = true): void
{
    lang_boot();
    $theme = dashboard_theme();
    $themeNames = ['dracula' => 'Dracula', 'racoon' => 'RaCoon', 'ares' => 'Ares', 'racoon' => 'racoon'];
    $themeName = $themeNames[$theme] ?? 'RaCoon';

    $lang = lang_current();
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $active = static fn (string $page): string => $script === $page ? 'active' : '';
    $profileUser = e((string) ($user['username'] ?? ''));
    $displayName = e(user_display_name($user));
    $csrf = e(csrf_token());
    $ico = static fn (string $paths): string => '<svg class="nav-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
    $icons = [
        'grid' => $ico('<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>'),
        'target' => $ico('<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>'),
        'activity' => $ico('<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>'),
        'shield' => $ico('<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>'),
        'droplet' => $ico('<path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>'),
        'note' => $ico('<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>'),
        'eye' => $ico('<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>'),
        'flask' => $ico('<line x1="9" y1="3" x2="15" y2="3"/><path d="M10 3v6L4.6 18a2 2 0 0 0 1.8 3h11.2a2 2 0 0 0 1.8-3L14 9V3"/>'),
        'lock' => $ico('<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>'),
        'shuffle' => $ico('<polyline points="16 3 21 3 21 8"/><line x1="4" y1="20" x2="21" y2="3"/><polyline points="21 16 21 21 16 21"/><line x1="15" y1="15" x2="21" y2="21"/><line x1="4" y1="4" x2="9" y2="9"/>'),
        'list' => $ico('<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>'),
        'filesearch' => $ico('<path d="M15 2H6a1 1 0 0 0-1 1v13"/><path d="M16 3H8a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8l-5-5z"/><path d="M16 3v5h5"/><path d="M15 11h4M15 14h4M15 17h4"/><circle cx="10" cy="15" r="4"/><path d="M7.2 17.8L4.5 20.5"/>'),
        'hex' => $ico('<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>'),
        'box' => $ico('<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>'),
        'monitor' => $ico('<rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/>'),
        'crosshair' => $ico('<circle cx="12" cy="12" r="9"/><line x1="12" y1="3" x2="12" y2="7"/><line x1="12" y1="17" x2="12" y2="21"/><line x1="3" y1="12" x2="7" y2="12"/><line x1="17" y1="12" x2="21" y2="12"/>'),
        'monitor' => $ico('<rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/>'),
        'bell' => $ico('<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>'),
        'code' => $ico('<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>'),
        'checkfile' => $ico('<polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>'),
        'gear' => $ico('<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1.51 1 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>'),
        'user' => $ico('<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>'),
        'github' => $ico('<path d="M9 19c-5 1.5-5-2.5-7-3m14 6v-3.87a3.37 3.37 0 0 0-.94-2.61c3.14-.35 6.44-1.54 6.44-7A5.44 5.44 0 0 0 20 4.77 5.07 5.07 0 0 0 19.91 1S18.73.65 16 2.48a13.38 13.38 0 0 0-7 0C6.27.65 5.09 1 5.09 1A5.07 5.07 0 0 0 5 4.77a5.44 5.44 0 0 0-1.5 3.78c0 5.42 3.3 6.61 6.44 7A3.37 3.37 0 0 0 9 18.13V22"/>'),
    ];
    // Slot brand: nav bar compact (login) pakai ikon saja,
    // header utama aplikasi pakai logo horizontal transparan.
    // Caller yang mengirim icon custom di luar default tetap dihormati.
    $brandIsDefault = in_array($brandIcon, ['assets/racoon-icon.png', 'assets/racoon⁵.svg', 'assets/racoonwan⁵.svg', 'assets/racoonclone⁵.svg'], true);
    if ($brandIsDefault && !$compact) {
        $brandIcon = 'assets/racoon-header.png';
        $brandClass = trim($brandClass . ' brand-mark-header');
    } elseif ($brandIsDefault && $compact) {
        $brandIcon = 'assets/racoon-icon.png';
        $brandClass = trim($brandClass . ' brand-mark-icon');
    }
    $brandSrc = str_starts_with($brandIcon, 'assets/') ? '/' . $brandIcon : $brandIcon;
    $brandMark = '<span class="brand-mark' . ($brandClass !== '' ? ' ' . e($brandClass) : '') . '" aria-hidden="true"><img src="' . e($brandSrc) . '" alt=""></span>';

    $langSwitch = static function () use ($lang): string {
        return '<div class="lang-switch">'
            . '<button type="button" class="lang-trigger" data-toggle aria-expanded="false" aria-controls="lang-dropdown" aria-label="' . e(t('lang.label')) . '">'
            . '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M3 12h18M12 3c2.5 2.7 3.8 6.1 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-6.1-3.8-9S9.5 5.7 12 3z"></path></svg>'
            . '<span>' . ($lang === 'en' ? 'EN' : 'ID') . '</span>'
            . '</button>'
            . '<div class="lang-dropdown" id="lang-dropdown" hidden>'
            . '<a href="' . e(lang_url('id')) . '">' . e(t('lang.id')) . '</a>'
            . '<a href="' . e(lang_url('en')) . '">' . e(t('lang.en')) . '</a>'
            . '</div>'
            . '</div>';
    };
    ?>
<!doctype html>
<html lang="<?= $lang === 'en' ? 'en' : 'id' ?>" data-theme="<?= e($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= ($title === '' || $title === APP_NAME) ? e(APP_NAME) : e($title) . ' · ' . e(APP_NAME) ?></title>
<link rel="icon" href="/assets/favicon.ico?v=5" sizes="32x32">
<link rel="icon" href="/assets/favicon.svg?v=5" type="image/svg+xml">
<link rel="icon" href="/assets/favicon-32x32.png?v=5" sizes="32x32" type="image/png">
<link rel="icon" href="/assets/favicon-16x16.png?v=5" sizes="16x16" type="image/png">
<link rel="apple-touch-icon" href="/assets/apple-touch-icon.png?v=5">
<link rel="manifest" href="/site.webmanifest?v=5">
<meta name="theme-color" content="<?= $theme === 'ares' ? '#0a0605' : (($theme ===  'dracula' || $theme === 'racoon') ? ($theme ===  'dracula' ? '#020203' : '#23284b') : '#0d1117') ?>">
<link rel="stylesheet" href="/assets/style.css?v=33">
<link rel="stylesheet" href="/assets/app.css?v=8">
<?php foreach ($styles as $style): ?>
<link rel="stylesheet" href="<?= e(str_starts_with($style, 'assets/') ? '/' . $style : $style) ?>">
<?php endforeach; ?>
<link rel="stylesheet" href="/assets/theme-v5.css?v=9">
<link rel="stylesheet" href="/assets/app-polish.css?v=2">
<script>
(function () {
  try {
    var theme = document.documentElement.getAttribute('data-theme') ||  'racoon';
    if (theme === 'cobra') theme = 'racoon';
    if (['dracula',  'racoon', 'ares', 'racoon'].indexOf(theme) === -1) theme =  'racoon';
    document.documentElement.setAttribute('data-theme', theme);
    var select = document.getElementById('theme-select');
    if (select && select.value !== theme) select.value = theme;
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.content = theme === 'ares' ? '#0a0605' : (theme ===  'dracula' ? '#020203' : (theme === 'racoon' ? '#23284b' : '#0d1117'));
  } catch (e) {}
})();
</script>
</head>
<body>
<div id="racoon-task-loader" class="task-loader" aria-hidden="true"><img class="task-loader-icon" src="/assets/racoon-icon.png" alt=""></div>
<noscript><style>.task-loader{display:none!important}</style></noscript>
<a class="skip-link" href="#main-content">Lewati ke konten utama</a>
<?php if (!$compact): ?>
<header class="topbar rac-topbar">
  <div class="topbar__inner">
    <div class="brand">
      <?= $brandMark ?>
    </div>
    <nav class="topnav topbar-nav" aria-label="Primary">
      <a href="/dashboard" class="<?= $active('index.php') ?>"><?= $icons['grid'] ?><?= e(t('nav.dashboard')) ?></a>
      <a href="/payloads" class="<?= $active('payloads.php') ?>"><?= $icons['target'] ?><?= e(t('nav.payloads')) ?></a>
      <a href="/reports" class="<?= in_array($script, ['reports.php', 'report.php'], true) ? 'active' : '' ?>"><?= $icons['filesearch'] ?><?= e(t('reports.title')) ?></a>
      <a href="/sessions" class="<?= $active('sessions.php') ?>"><?= $icons['activity'] ?><?= e(t('nav.sessions')) ?></a>
      <a href="/waf" target="_blank" rel="noopener"><?= $icons['shield'] ?>racoonWAF</a>
      <div class="nav-group">
        <button type="button" class="nav-group-btn <?= in_array($script, ['proxy.php', 'flows.php', 'nexus.php', 'plugins.php', 'skyx.php'], true) ? 'active' : '' ?>" data-toggle aria-expanded="false" aria-controls="nav-lab-dropdown"><?= $icons['flask'] ?>Lab <span aria-hidden="true">▾</span></button>
        <div class="nav-group-menu" id="nav-lab-dropdown" hidden>
          <a href="proxy" class="<?= $active('proxy.php') ?>"><?= $icons['shuffle'] ?><?= e(t('nav.proxy')) ?></a>
          <a href="flows" class="<?= $active('flows.php') ?>"><?= $icons['list'] ?><?= e(t('nav.flows')) ?></a>
          <?php if (is_admin($user)): ?>
          <a href="nexus" class="<?= $active('nexus.php') ?>"><?= $icons['hex'] ?><?= e(t('nav.nexus')) ?></a>
          <?php endif; ?>
          <a href="plugins" class="<?= $active('plugins.php') ?>"><?= $icons['box'] ?><?= e(t('nav.plugins')) ?></a>
          <a href="skyx" class="<?= $active('skyx.php') ?>"><?= $icons['crosshair'] ?>skyX</a>
        </div>
      </div>
    </nav>
    <div class="topbar__right">
      <button type="button" class="iconbtn" id="cmdp-open" aria-label="<?= e(t('nav.search')) ?> (Ctrl+K)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></button>
    <?= $langSwitch() ?>
    <div class="profile-menu" id="profile-menu">
      <button type="button" class="profile-trigger" data-toggle aria-expanded="false" aria-controls="profile-dropdown">
        <?= avatar_html($user, 28) ?>
        <span class="chevron" aria-hidden="true">▾</span>
      </button>
      <div class="profile-dropdown" id="profile-dropdown" hidden>
        <div class="profile-head">
          <?= avatar_html($user, 40) ?>
          <div class="profile-head-text">
            <div class="profile-name strong"><?= e($user['username'] ?? '') ?></div>
            <div class="muted small">self-host</div>
            <?php if ($displayName !== '' && $displayName !== $profileUser): ?>
            <div class="muted small"><?= $displayName ?></div>
            <?php endif; ?>
          </div>
        </div>
        <div class="profile-section"><?= e(t('profile.admin_section')) ?></div>
        <a href="/pengaturan" class="<?= $active('pengaturan.php') ?>"><?= $icons['gear'] ?><?= e(t('nav.settings')) ?></a>
        <a href="alerts" class="<?= $active('alerts.php') ?>"><?= $icons['bell'] ?><?= e(t('nav.alerts')) ?></a>
        <a href="apikeys" class="<?= $active('apikeys.php') ?>"><?= $icons['code'] ?><?= e(t('nav.api')) ?></a>
        <?php if (is_admin($user)): ?>
        <a href="audit" class="<?= $active('audit.php') ?>"><?= $icons['checkfile'] ?><?= e(t('audit.title')) ?></a>
        <a href="admin" class="<?= $active('admin.php') ?>"><?= $icons['lock'] ?><?= e(t('nav.admin')) ?></a>
        <?php endif; ?>
        <div class="profile-section"><?= e(t('profile.personal_section')) ?></div>
        <a href="/profil" class="<?= $active('profil.php') ?>"><?= $icons['user'] ?><?= e(t('nav.profile')) ?></a>
        <a href="/notes" class="<?= $active('notes.php') ?>"><?= $icons['note'] ?><?= e(t('nav.notes')) ?></a>
        <button type="button" class="profile-menu-btn profile-theme-toggle" id="theme-panel-toggle" aria-expanded="false" aria-controls="theme-panel"><?= $icons['droplet'] ?><?= e(t('theme.title')) ?><span class="theme-current muted small" id="theme-current-label"><?= e($themeName) ?></span></button>
        <button type="button" class="profile-menu-btn" id="version-pop-open"><?= $icons['github'] ?><?= e(t('profile.version_status')) ?></button>
        <form method="post" action="/logout.php">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <button class="dropdown-logout" type="submit"><?= e(t('nav.logout')) ?></button>
        </form>
      </div>
      <div class="theme-panel" id="theme-panel" hidden role="dialog" aria-label="<?= e(t('theme.title')) ?>">
        <div class="theme-panel-head"><?= e(t('theme.title')) ?></div>
        <div class="theme-grid">
          <?php foreach ($themeNames as $themeValue => $themeLabel): ?>
          <button type="button" class="theme-box<?= $theme === $themeValue ? ' active' : '' ?>" data-theme-value="<?= e($themeValue) ?>" aria-pressed="<?= $theme === $themeValue ? 'true' : 'false' ?>">
            <span class="theme-box__preview" aria-hidden="true"><span class="pv-card"></span><span class="pv-accent"></span><span class="pv-text"></span></span>
            <span class="theme-box__name"><?= e($themeLabel) ?></span>
            <span class="theme-box__check" aria-hidden="true">✓</span>
          </button>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    </div>
  </div>
</header>
<?php endif; ?>
<?php if (!$compact): ?>
<div class="version-pop" id="racoon-version-pop" hidden role="dialog" aria-label="<?= e(t('version.title')) ?>">
  <div class="version-pop-head">
    <span><?= e(t('version.title')) ?></span>
    <button type="button" class="version-pop-close" data-version-close aria-label="Tutup">×</button>
  </div>
  <pre class="version-pop-art"><?php
    $versionArt = <<<'ART'
// racoon⁵
// github.com/evlskyy/racoon5

⠀⠀⠀⠀⠀⣰⡾⠿⢷⣦⡀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢀⣴⡾⠻⢷⡄⠀⠀⠀⠀
⠀⠀⠀⠀⠀⢿⡇⠀⠀⠙⢷⡶⠿⠛⠛⠛⠛⠛⠿⢶⡿⠋⠀⠀⣸⡇⠀⠀⠀⠀
⠀⠀⠀⠀⠀⠘⣿⣴⡿⠃⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠘⢷⣦⡿⠁⠀⠀⠀⠀
⠀⠀⠀⠀⠀⣰⣿⣯⣴⡶⠾⠟⠛⣷⡀⠀⢠⣿⠛⠻⠷⢶⣦⣽⣿⡄⠀⠀⠀⠀
⠀⠀⠀⠀⣰⡿⠛⢉⣠⣤⣤⣶⡾⢿⡇⠀⣸⡿⢶⣶⣤⣤⣄⡉⠛⢿⡆⠀⠀⠀
⠀⠀⠀⢀⣿⣡⡾⠟⠉⠁⠀⣤⡄⠸⣷⠀⣿⠃⢠⣄⠀⠈⠙⠻⣷⣜⣿⠀⠀⠀
⠀⠀⠀⢸⣿⠋⠀⠀⠀⠀⠀⠈⣀⣼⡿⠶⢿⣦⣈⠁⠀⠀⠀⠀⠈⠻⣿⡇⠀⠀
⠀⠀⠀⠈⠻⠷⠶⠶⠶⠶⣶⣴⡟⠁⣠⣤⣀⠈⢻⣦⡶⠶⠶⠶⠶⠾⠟⠀⠀⠀
⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠙⢷⣾⣏⠉⣹⣷⡿⠋⠀⠀
⠀⠀⢀⣠⣶⣾⡿⠿⠷⣦⣄⣀⠀⠉⠛⠛⠛⠉⠀⠀⠀

666d666  6666b.   .d6666b  .d66b.     .d66b.   66666b.
666P"      "66b  d66P"    d66""66b   d66""66b  666 "66b
666    .d666666  666     666    666 666    666 666  666
666    666  666  Y66b.    Y66..66P   Y66..66P  666  666
666    "Y666666   "Y6666P  "Y66P"     "Y66P"   666  666

Racoon⁵ © 2026
Self-hosted - Made with 🖤️
ART;
    $racoonHue = 0;
    $wordHue = 0;
    foreach (explode("\n", $versionArt) as $line) {
        if ($line === '') {
            echo "\n";
        } elseif (str_starts_with($line, '// github.com/')) {
            echo '<a class="vp-gh" href="https://github.com/evlskyy/racoon5" target="_blank" rel="noopener">' . e($line) . "</a>\n";
        } elseif (str_starts_with($line, '//')) {
            echo '<span class="vp-comment">' . e($line) . "</span>\n";
        } elseif (preg_match('/^[⠀-⣿]/u', $line)) {
            echo '<span class="vp-racoon" style="--h:' . ((165 + $racoonHue * 22) % 360) . '">' . e($line) . "</span>\n";
            $racoonHue++;
        } elseif (str_starts_with($line, '666')) {
            echo '<span class="vp-word" style="--h:' . ((330 + $wordHue * 14) % 360) . '">' . e($line) . "</span>\n";
            $wordHue++;
        } elseif (str_starts_with($line, '<script')) {
            echo '<span class="vp-script">' . e($line) . "</span>\n";
        } elseif (str_starts_with($line, 'Self-hosted')) {
            echo '<span class="vp-made">' . e($line) . "</span>\n";
        } else {
            echo '<span class="vp-copy">' . e($line) . "</span>\n";
        }
    }
  ?></pre>
</div>
<script>
(function () {
  var pop = document.getElementById('racoon-version-pop');
  var open = document.getElementById('version-pop-open');
  if (!pop) return;
  if (open) open.addEventListener('click', function () {
    pop.hidden = false;
    var dd = document.getElementById('profile-dropdown');
    var tr = document.querySelector('[data-toggle][aria-controls="profile-dropdown"]');
    if (dd) dd.hidden = true;
    if (tr) tr.setAttribute('aria-expanded', 'false');
  });
  pop.querySelectorAll('[data-version-close]').forEach(function (b) {
    b.addEventListener('click', function () { pop.hidden = true; });
  });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') pop.hidden = true; });
})();
</script>
<?php endif; ?>
<main id="main-content">
<?php if (!$compact && $showPageTitle): ?>
<div class="pagehead">
  <h1 class="pagetitle"><?= str_replace(['SkyProxy⁵', 'SKYPROXY⁵'], '<img class="pagetitle-icon" src="/assets/skyproxy-logo.png" alt="skyProxy⁵">', e(preg_replace('/\s*·\s*racoon⁵$/u', '', $title))) ?></h1>
</div>
<?php endif; ?>
    <?php
}

function layout_footer(array $scripts = []): void
{
    ?>
</main>
<?php foreach ($scripts as $script): ?>
<script src="<?= e(str_starts_with($script, 'assets/') ? '/' . $script : $script) ?>"></script>
<?php endforeach; ?>
<script>window.RACOON_CONFIRM_I18N = <?= json_encode(['title' => t('confirm.title'), 'cancel' => t('common.cancel'), 'confirm' => t('confirm.yes')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script>
(function () {
  var loader = document.getElementById('racoon-task-loader');
  if (!loader) return;
  var shownAt = Date.now(), safety = null;
  function hide() {
    if (safety) { clearTimeout(safety); safety = null; }
    if (!loader.isConnected) return;
    var wait = Math.max(0, 450 - (Date.now() - shownAt));
    setTimeout(function () {
      loader.classList.add('is-done');
      setTimeout(function () { loader.remove(); }, 400);
    }, wait);
  }
  function show() {
    shownAt = Date.now();
    loader.classList.remove('is-done');
    if (!loader.isConnected && document.body) document.body.appendChild(loader);
    if (safety) clearTimeout(safety);
    safety = setTimeout(hide, 3500);
  }
  if (document.readyState === 'complete') hide();
  else window.addEventListener('load', hide);
  window.addEventListener('pageshow', function (ev) { if (ev.persisted && loader.isConnected) hide(); });
  setTimeout(hide, 4000);
  document.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
    if (!a || a.target === '_blank' || a.hasAttribute('download') || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    var href = a.getAttribute('href') || '';
    if (!href || href.charAt(0) === '#') return;
    try { if (new URL(a.href, location.href).origin !== location.origin) return; } catch (e) { return; }
    show();
  });
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f || !f.getAttribute) return;
    setTimeout(function () { if (!ev.defaultPrevented) show(); }, 250);
  }, true);
})();
</script>
<script src="/assets/confirm.js?v=2"></script>
<script src="/assets/app.js"></script>
<div id="racoon-command-palette" hidden>
  <div class="cmdp-backdrop" data-cmdp-close></div>
  <div class="cmdp-box" role="dialog" aria-modal="true" aria-label="<?= e(t('cmdp.title')) ?>">
    <div class="cmdp-title"><?= e(t('cmdp.title')) ?></div>
    <input id="cmdp-input" type="search" placeholder="<?= e(t('cmdp.placeholder')) ?>" autocomplete="off">
    <div id="cmdp-list"></div>
    <div class="cmdp-hint"><?= e(t('cmdp.hint')) ?></div>
  </div>
</div>
<script>
(function () {
  var box = document.getElementById('racoon-command-palette');
  var input = document.getElementById('cmdp-input');
  var list = document.getElementById('cmdp-list');
  if (!box || !input || !list) return;
  var seen = {}, items = [];
  document.querySelectorAll('.topbar .topnav a[href]').forEach(function (a) {
    if (!seen[a.getAttribute('href')]) { seen[a.getAttribute('href')] = 1; items.push({ label: a.textContent.trim(), href: a.getAttribute('href') }); }
  });
  var activeIndex = 0, current = [];
  function render() {
    var q = input.value.trim().toLowerCase();
    current = items.filter(function (it) { return !q || it.label.toLowerCase().indexOf(q) !== -1 || it.href.toLowerCase().indexOf(q) !== -1; });
    if (activeIndex >= current.length) activeIndex = 0;
    list.innerHTML = '';
    current.forEach(function (it, i) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'cmdp-item' + (i === activeIndex ? ' active' : '');
      b.innerHTML = '<span></span><small></small>';
      b.children[0].textContent = it.label; b.children[1].textContent = it.href;
      b.addEventListener('click', function () { location.href = it.href; });
      list.appendChild(b);
    });
    if (!current.length) list.innerHTML = '<div class="cmdp-hint"></div>';
    if (!current.length) list.firstChild.textContent = <?= json_encode(t('cmdp.empty'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  }
  function open() { box.hidden = false; input.value = ''; activeIndex = 0; render(); input.focus(); }
  var cmdpBtn = document.getElementById('cmdp-open'); if (cmdpBtn) cmdpBtn.addEventListener('click', function () { open(); });
  function close() { box.hidden = true; }
  document.addEventListener('keydown', function (ev) {
    if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') { ev.preventDefault(); box.hidden ? open() : close(); return; }
    if (box.hidden) return;
    if (ev.key === 'Escape') close();
    else if (ev.key === 'ArrowDown') { ev.preventDefault(); activeIndex = Math.min(activeIndex + 1, current.length - 1); render(); }
    else if (ev.key === 'ArrowUp') { ev.preventDefault(); activeIndex = Math.max(activeIndex - 1, 0); render(); }
    else if (ev.key === 'Enter' && current[activeIndex]) { location.href = current[activeIndex].href; }
  });
  input.addEventListener('input', function () { activeIndex = 0; render(); });
  box.querySelector('[data-cmdp-close]').addEventListener('click', close);
})();
</script>
<script>
(function () {
  var select = document.getElementById('theme-select');
  var valid = ['dracula',  'racoon', 'ares', 'racoon'];

  function cookieTheme() {
    var m = document.cookie.match(/(?:^|;\s*)racoon_theme=([^;]+)/);
    if (!m) return null;
    try { m[1] = decodeURIComponent(m[1]); } catch (e) { return null; }
    if (m[1] === 'cobra') return 'racoon';
    return valid.indexOf(m[1]) !== -1 ? m[1] : null;
  }

  function apply(theme, persist) {
    if (valid.indexOf(theme) === -1) return;
    document.documentElement.setAttribute('data-theme', theme);
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.content = theme === 'ares' ? '#0a0605' : (theme ===  'dracula' ? '#020203' : (theme === 'racoon' ? '#23284b' : '#0d1117'));
    if (select && select.value !== theme) select.value = theme;
    syncThemePanel(theme);
    if (persist) {
      document.cookie = 'racoon_theme=' + encodeURIComponent(theme) + '; path=/; max-age=31536000; SameSite=Lax';
      try { localStorage.setItem('racoon_theme', theme); } catch (e) {}
    }
  }

  var initial = cookieTheme();
  if (!initial) {
    try { initial = localStorage.getItem('racoon_theme'); } catch (e) {}
  }
  if (initial === 'cobra') initial = 'racoon';
  if (valid.indexOf(initial) === -1) initial = 'racoon';
  function syncThemePanel(theme) {
    var labels = { dracula: 'Dracula', racoon: 'RaCoon', ares: 'Ares', 'racoon': 'racoon' };
    document.querySelectorAll('.theme-box').forEach(function (box) {
      var on = box.getAttribute('data-theme-value') === theme;
      box.classList.toggle('active', on);
      box.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    var current = document.getElementById('theme-current-label');
    if (current) current.textContent = labels[theme] || theme;
  }

  apply(initial, false);
  if (select) select.addEventListener('change', function () { apply(select.value, true); });

  // Panel tema: layer kedua di samping dropdown profil. Sengaja tidak
  // memakai data-toggle generik (app.js) karena handler itu menutup
  // dropdown profil setiap kali ada trigger lain diklik.
  var themeToggle = document.getElementById('theme-panel-toggle');
  var themePanel = document.getElementById('theme-panel');
  var profileDropdown = document.getElementById('profile-dropdown');
  function setThemePanel(open) {
    if (!themePanel) return;
    themePanel.hidden = !open;
    if (themeToggle) themeToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  if (themeToggle && themePanel) {
    themeToggle.addEventListener('click', function (event) {
      event.stopPropagation();
      setThemePanel(themePanel.hidden);
    });
    themePanel.addEventListener('click', function (event) { event.stopPropagation(); });
    document.querySelectorAll('.theme-box').forEach(function (box) {
      box.addEventListener('click', function (event) {
        event.stopPropagation();
        apply(box.getAttribute('data-theme-value'), true);
      });
    });
    window.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && !themePanel.hidden) {
        event.stopPropagation();
        setThemePanel(false);
      }
    }, true);
    if (profileDropdown && window.MutationObserver) {
      new MutationObserver(function () {
        if (profileDropdown.hidden) setThemePanel(false);
      }).observe(profileDropdown, { attributes: true, attributeFilter: ['hidden'] });
    }
  }
})();
</script>
</body>
</html>
    <?php
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
}

function take_flash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}