<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/shares.php';
require_once __DIR__ . '/lib/report-v5.php';
require_once __DIR__ . '/lib/i18n.php';
boot();
lang_boot();
$lang = lang_current();

$slug = preg_replace('/[^a-f0-9]/', '', (string) ($_GET['slug'] ?? ''));
$share = share_find_active($slug);

function public_share_head(string $title): string
{
    $mapping = 'html[data-theme="racoon"] {'
        . '--color-paper: var(--bg);'
        . '--color-surface: var(--card);'
        . '--color-surface-2: var(--card-2);'
        . '--color-surface-3: var(--card-2);'
        . '--color-overlay: rgba(0, 0, 0, .62);'
        . '--color-border: var(--line);'
        . '--color-border-soft: var(--line);'
        . '--color-border-strong: var(--line);'
        . '--color-text: var(--text);'
        . '--color-text-soft: var(--muted);'
        . '--color-text-mute: var(--muted);'
        . '--color-text-faint: var(--muted);'
        . '--color-text-on-accent: #ffffff;'
        . '--color-chip: var(--card-2);'
        . '--color-chip-ink: var(--text);'
        . '--color-accent: var(--accent);'
        . '--color-accent-hover: var(--accent);'
        . '--color-accent-press: var(--accent);'
        . '--color-accent-weak: rgba(99, 102, 241, .14);'
        . '--color-accent-ring: rgba(99, 102, 241, .40);'
        . '--color-success: var(--ok);'
        . '--color-success-weak: rgba(52, 211, 153, .14);'
        . '--color-warning: #d9892b;'
        . '--color-warning-weak: rgba(217, 137, 43, .14);'
        . '--color-danger: var(--err);'
        . '--color-danger-ink: #2a0f12;'
        . '--color-info: var(--accent);'
        . '--hue-violet: #8a6ad3;'
        . '--color-focus: var(--accent);'
        . '--color-console-bg: var(--card-2);'
        . '--color-console-ink: var(--text);'
        . '}';
    return '<!doctype html><html lang="' . e(lang_current()) . '" data-theme="racoon">'
        . '<head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . e($title) . ' · racoon⁵</title>'
        . '<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">'
        . '<link rel="stylesheet" href="/assets/style.css?v=2">'
        . '<link rel="stylesheet" href="/assets/theme.css?v=2">'
        . '<link rel="stylesheet" href="/assets/report.css?v=1">'
        . '<link rel="stylesheet" href="/assets/report-polish.css?v=1">'
        . '<style>' . $mapping . '.brand__bug{height:34px;width:auto}</style>'
        . '</head>';
}

function public_share_missing(string $message, string $title = ''): void
{
    if ($title === '') {
        $title = t('share.not_found');
    }
    http_response_code(404);
    $chip = '-';
    $card = '<div class="card"><div class="card__head freport__head">'
        . '<h2 class="card__title">' . e($title) . '</h2>'
        . '<span class="chip-id">' . e($chip) . '</span>'
        . '</div><div class="freport"><p class="field-hint">' . e($message) . '</p></div></div>';
    echo public_share_head($title)
        . '<body class="shareview">'
        . '<header class="shareview__top"><div class="brand">'
        . '<img class="brand__bug" src="/assets/racoon-icon.png" alt="racoon⁵ clone">'
        . '</div><span class="tag tag--muted">' . e(t('report.shared')) . '</span></header>'
        . '<main class="shareview__main"><div class="shareview__report">' . $card . '</main>'
        . '<script src="/assets/report-copy.js"></script>'
        . '</body></html>';
    exit;
}

if ($share === null) {
    public_share_missing(t('share.invalid'), t('share.not_found'));
}

$report = reports_store()->find((string) ($share['report_id'] ?? ''));
if ($report === null) {
    public_share_missing(t('share.invalid'), t('share.not_found'));
}

$columns = report_v5_normalize_columns((array) ($share['columns'] ?? []));
if ($columns === []) {
    public_share_missing(t('share.no_fields'), t('share.not_found'));
}

$view = report_v5_normalize($report);
$legacy = report_v5_is_legacy($report);

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/s/[a-f0-9]+$#i', $requestPath)) {
    $shareUrl = $scheme . '://' . $host . $requestPath;
} else {
    $shareUrl = $scheme . '://' . $host . '/public_share.php?slug=' . rawurlencode($slug);
}
$view['payload'] = $shareUrl;

$accept = $_SERVER['HTTP_ACCEPT'] ?? '';
if (isset($_GET['json']) || stripos($accept, 'application/json') !== false) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(report_v5_json($view, $columns), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
?>
<?= public_share_head(t('report.shared')) ?>
<body class="shareview">
<header class="shareview__top">
  <div class="brand">
    <img class="brand__bug" src="/assets/racoon-icon.png" alt="racoon⁵ clone">
  </div>
  <span class="tag tag--muted"><?= e(t('report.shared')) ?></span>
</header>
<main class="shareview__main">
  <div id="share-root" class="shareview__report">
    <?php if ($legacy): ?>
      <p class="field-hint" style="margin-bottom:var(--space-md)"><strong><?= e(t('report.legacy')) ?></strong> <?= e(t('report.legacy_text')) ?></p>
    <?php endif; ?>
    <?= report_v5_render_card($view, $columns, t('report.shared'), $shareUrl) ?>
  </div>
</main>
<script src="/assets/report-copy.js"></script>
</body>
</html>