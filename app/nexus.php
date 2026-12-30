<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/../nexus/i18n.php';

boot();
$user = require_login();

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

const NEXUS_ROOT = DATA_DIR . '/nexus';
const NEXUS_APP = __DIR__ . '/../nexus';
const NEXUS_PY = '/usr/bin/python3';
const NEXUS_FLOWS_DB = DATA_DIR . '/skyproxy-flows-lab.sqlite3';

function nexus_run(string $script, array $args = []): array
{
    $command = array_merge([NEXUS_PY, NEXUS_APP . '/' . $script], $args);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return ['ok' => false, 'exit' => 127, 'stdout' => '', 'stderr' => 'proc_open failed'];
    }
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return ['ok' => $exit === 0, 'exit' => $exit, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

function nexus_json_output(array $result): array
{
    $raw = trim((string) ($result['stdout'] ?? ''));
    $decoded = null;
    if ($raw !== '') {
        $offset = 0;
        while (($pos = strpos($raw, '{', $offset)) !== false) {
            $candidate = json_decode(substr($raw, $pos), true);
            if (is_array($candidate) && array_key_exists('ok', $candidate)) {
                $decoded = $candidate;
                break;
            }
            $offset = $pos + 1;
        }
    }
    if (!is_array($decoded)) {
        $decoded = [
            'ok' => (int) ($result['exit'] ?? 1) === 0,
            'raw' => $raw,
        ];
    }
    return $decoded;
}

function nexus_error(array $result, array $data): string
{
    $message = (string) ($data['error'] ?? '');
    if ($message === '') {
        $message = trim((string) ($result['stderr'] ?? ''));
    }
    if ($message === '') {
        $message = trim((string) ($data['raw'] ?? ''));
    }
    return $message !== '' ? $message : nx('error.unknown');
}

function nexus_safe_path(string $path): string
{
    $real = realpath($path);
    $root = realpath(NEXUS_ROOT);
    if ($real === false || $root === false) {
        throw new RuntimeException(nx('error.file_not_found'));
    }
    if (strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
        throw new RuntimeException(nx('error.path_denied'));
    }
    return $real;
}

function nexus_domain_valid(string $domain): bool
{
    $domain = trim($domain);
    return (bool) preg_match('/^(?=.{1,253}$)(?!-)[A-Za-z0-9-]{1,63}(?<!-)(?:\.[A-Za-z0-9-]{1,63}(?<!-))*$/', $domain);
}

function nexus_attack_path(string $domain): string
{
    $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $domain);
    return NEXUS_ROOT . '/attack/' . $safe . '.json';
}

function nexus_load_attack(string $domain): ?array
{
    $path = nexus_attack_path($domain);
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data) || !isset($data['nodes']) || !is_array($data['nodes'])) {
        return null;
    }
    $data['_path'] = $path;
    return $data;
}

function nexus_latest_attack(): ?array
{
    $files = glob(NEXUS_ROOT . '/attack/*.json') ?: [];
    if ($files === []) {
        return null;
    }
    usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
    $data = json_decode((string) file_get_contents($files[0]), true);
    if (!is_array($data) || !isset($data['nodes']) || !is_array($data['nodes'])) {
        return null;
    }
    $data['_path'] = $files[0];
    return $data;
}

function nexus_severity_class(string $value): string
{
    $value = strtolower(trim($value));
    return match ($value) {
        'critical' => 'critical',
        'high' => 'high',
        'medium' => 'medium',
        'low' => 'low',
        'info' => 'info',
        default => 'info',
    };
}

function nexus_status_badge(string $status): string
{
    $status = trim($status);
    $class = $status === '' || $status === '—' || $status === '-' ? 'info' : ($status === '200' ? 'ok' : 'err');
    return '<span class="nexus-badge ' . e($class) . '">' . e($status !== '' ? $status : '—') . '</span>';
}

function nexus_badge(string $value, string $class = ''): string
{
    $severity = $value;
    $severityLabels = [
        'Critical' => nx('severity.critical'),
        'High'     => nx('severity.high'),
        'Medium'   => nx('severity.medium'),
        'Low'      => nx('severity.low'),
        'Info'     => nx('severity.info'),
    ];
    if (isset($severityLabels[$value])) {
        $value = $severityLabels[$value];
    }
    $class = $class !== '' ? $class : nexus_severity_class($severity);
    return '<span class="nexus-badge ' . e($class) . '">' . e($value) . '</span>';
}

function nexus_graph_svg(array $attack): string
{
    $nodes = array_values(array_filter(
        $attack['nodes'] ?? [],
        static fn ($node): bool => is_array($node) && !empty($node['subdomain'])
    ));
    if ($nodes === []) {
        return '<div class="nexus-empty">' . e(nx('graph.empty')) . '</div>';
    }

    $count = count($nodes);
    $w = 960;
    $h = 420;
    $cx = $w / 2;
    $cy = $h / 2;
    $ringSize = 10;
    $rings = (int) max(1, (int) ceil($count / $ringSize));
    $radiusX = min(360, max(140, 90 + ($count * 10)));
    $radiusY = min(150, max(90, 60 + ($count * 4)));
    if ($rings > 1) {
        $h = 420 + (($rings - 1) * 90);
        $cy = $h / 2;
        $radiusY = min(220, max(110, 70 + ($count * 2)));
    }
    $positions = [];
    foreach ($nodes as $index => $node) {
        $ring = (int) floor($index / $ringSize);
        $inRing = $index % $ringSize;
        $ringCount = min($ringSize, $count - ($ring * $ringSize));
        $ringFactor = 1 + ($ring * 0.38);
        $angle = (2 * M_PI * $inRing / max(1, $ringCount)) - (M_PI / 2);
        if ($count === 1) {
            $x = $cx + 150;
            $y = $cy;
        } else {
            $x = $cx + ($radiusX * $ringFactor) * cos($angle);
            $y = $cy + ($radiusY * $ringFactor) * sin($angle);
        }
        $positions[(string) $node['subdomain']] = [$x, $y];
    }

    // Compute layout bounds including node radii and the hub.
    $maxRadius = 34;
    foreach ($nodes as $node) {
        $r = !empty($node['new']) ? 28 : 24;
        $maxRadius = max($maxRadius, $r);
    }
    $margin = (int) ($maxRadius + 24);
    $minX = $cx - $maxRadius - $margin;
    $maxX = $cx + $maxRadius + $margin;
    foreach ($positions as $pos) {
        $minX = min($minX, $pos[0] - $maxRadius);
        $maxX = max($maxX, $pos[0] + $maxRadius);
    }
    $minY = $cy - $maxRadius - $margin;
    $maxY = $cy + $maxRadius + $margin;
    foreach ($positions as $pos) {
        $minY = min($minY, $pos[1] - $maxRadius);
        $maxY = max($maxY, $pos[1] + $maxRadius);
    }
    $minX = (int) floor($minX);
    $minY = (int) floor($minY);
    $maxX = (int) ceil($maxX);
    $maxY = (int) ceil($maxY);
    $w = max(960, $maxX - $minX + 1);
    $h = max(420, $maxY - $minY + 1);
    // shift so bounds start at 0
    $shiftX = $minX;
    $shiftY = $minY;
    foreach ($positions as $key => $pos) {
        $positions[$key][0] -= $shiftX;
        $positions[$key][1] -= $shiftY;
    }
    // hub moves with the same shift
    $hubX = $cx - $shiftX;
    $hubY = $cy - $shiftY;

    $id = 'nexus-bubble-' . substr(sha1((string) ($attack['domain'] ?? '') . '|' . $count), 0, 8);
    $isEn = function_exists('lang_current') ? (lang_current() === 'en') : false;
    $hint = $isEn ? 'Drag / scroll to explore' : 'Drag / scroll untuk jelajah';
    $clickHint = $isEn ? 'Click a bubble to see node details.' : 'Klik bubble untuk lihat detail node.';
    $labels = [
        'host' => $isEn ? 'Host' : 'Host',
        'ip' => 'IP',
        'status' => $isEn ? 'Status' : 'Status',
        'sources' => $isEn ? 'Sources' : 'Sumber',
        'new' => $isEn ? 'New' : 'Baru',
        'last_seen' => $isEn ? 'Last seen' : 'Terakhir dilihat',
        'yes' => $isEn ? 'Yes' : 'Ya',
        'no' => $isEn ? 'No' : 'Tidak',
        'empty' => $clickHint,
    ];
    $svg = '<div class="nexus-bubble" id="' . e($id) . '" data-nexus-bubble data-labels="' . htmlspecialchars(json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', ENT_QUOTES, 'UTF-8') . '">'
        . '<div class="nexus-bubble-toolbar">'
        . '<span class="nexus-muted nexus-small">' . e($hint) . '</span>'
        . '<div class="nexus-bubble-actions">'
        . '<button type="button" class="nexus-btn tiny" data-bubble-zoom="in">+</button>'
        . '<button type="button" class="nexus-btn tiny" data-bubble-zoom="out">−</button>'
        . '<button type="button" class="nexus-btn tiny" data-bubble-reset>Reset</button>'
        . '</div></div>'
        . '<div class="nexus-bubble-wrap">'
        . '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . e(nx('graph.aria_label')) . '" data-bubble-svg>'
        . '<g data-bubble-stage>';

    // center hub
    $domain = (string) ($attack['domain'] ?? 'target');
    $svg .= '<circle class="nexus-node hub" cx="' . round($hubX) . '" cy="' . round($hubY) . '" r="34" fill="rgba(88,166,255,.18)" stroke="#58a6ff"></circle>';
    $svg .= '<text class="nexus-node-label hub" x="' . round($hubX) . '" y="' . round($hubY + 4) . '" text-anchor="middle">' . e(mb_substr($domain, 0, 18)) . '</text>';

    // edges
    foreach ($nodes as $node) {
        $host = (string) $node['subdomain'];
        [$x, $y] = $positions[$host];
        $svg .= '<line class="nexus-edge" x1="' . round($hubX) . '" y1="' . round($hubY) . '" x2="' . round($x) . '" y2="' . round($y) . '" />';
    }

    // bubbles
    foreach ($nodes as $node) {
        $host = (string) $node['subdomain'];
        [$x, $y] = $positions[$host];
        $isNew = !empty($node['new']);
        $status = (string) ($node['status'] ?? '');
        $color = $isNew ? '#7ee787' : ($status === '200' ? '#58a6ff' : '#8b949e');
        $sources = is_array($node['sources'] ?? null) ? implode(', ', $node['sources']) : (string) ($node['sources'] ?? '—');
        $ip = (string) ($node['ip'] ?? '—');
        $seen = (string) ($node['last_seen'] ?? $node['first_seen'] ?? '—');
        $r = $isNew ? 28 : 24;
        $label = mb_substr($host, 0, 28);
        $payload = htmlspecialchars(json_encode([
            'host' => $host,
            'ip' => $ip,
            'status' => $status !== '' ? $status : '—',
            'sources' => $sources,
            'new' => $isNew,
            'last_seen' => $seen,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', ENT_QUOTES, 'UTF-8');
        $svg .= '<g class="nexus-bubble-node" tabindex="0" data-node="' . $payload . '">'
            . '<circle class="nexus-node" cx="' . round($x) . '" cy="' . round($y) . '" r="' . $r . '" fill="' . $color . '" fill-opacity="0.22" stroke="' . $color . '" stroke-width="2"></circle>'
            . '<circle cx="' . round($x) . '" cy="' . round($y) . '" r="' . max(6, (int) round($r / 3)) . '" fill="' . $color . '"></circle>'
            . '<text class="nexus-node-label" x="' . round($x) . '" y="' . round($y + $r + 16) . '" text-anchor="middle">' . e($label) . '</text>'
            . '</g>';
    }

    $svg .= '</g></svg></div>'
        . '<div class="nexus-bubble-detail" data-bubble-detail>'
        . '<div class="nexus-muted nexus-small">' . e($clickHint) . '</div>'
        . '</div></div>';
    return $svg;
}

function nexus_attack_table(array $attack): string
{
    $nodes = $attack['nodes'] ?? [];
    if ($nodes === []) {
        return '<div class="nexus-empty">' . e(nx('table.empty_nodes')) . '</div>';
    }
    $rows = '';
    foreach ($nodes as $node) {
        $host = (string) ($node['subdomain'] ?? '');
        $ip = (string) ($node['ip'] ?? '—');
        $status = (string) ($node['status'] ?? '—');
        $sources = is_array($node['sources'] ?? null) ? implode(', ', $node['sources']) : (string) ($node['sources'] ?? '—');
        $seen = (string) ($node['last_seen'] ?? $node['first_seen'] ?? '—');
        $new = !empty($node['new']);
        $rows .= '<tr>'
            . '<td><strong>' . e($host) . '</strong></td>'
            . '<td class="nexus-mono">' . e($ip) . '</td>'
            . '<td>' . nexus_status_badge($status) . '</td>'
            . '<td class="nexus-small">' . e($sources) . '</td>'
            . '<td>' . ($new ? nexus_badge(nx('col_new'), 'new') : '<span class="nexus-muted">—</span>') . '</td>'
            . '<td class="nexus-small nexus-muted">' . e($seen) . '</td>'
            . '</tr>';
    }
    return '<div class="nexus-table-wrap"><table class="nexus-table">'
        . '<thead><tr><th>' . nx('col_host') . '</th><th>IP</th><th>' . nx('col_status') . '</th><th>' . nx('col_sources') . '</th><th>' . nx('col_new') . '</th><th>' . nx('col_last_seen') . '</th></tr></thead>'
        . '<tbody>' . $rows . '</tbody></table></div>';
}

function nexus_plans(): array
{
    $path = NEXUS_ROOT . '/agent/plans.json';
    if (!is_file($path)) {
        return [];
    }
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function nexus_redirect(array $query): void
{
    header('Location: nexus.php?' . http_build_query($query), true, 303);
    exit;
}

$tab = (string) ($_GET['tab'] ?? 'overview');
if (!in_array($tab, ['overview', 'surface', 'js', 'report', 'lab', 'telemetry', 'agent'], true)) {
    $tab = 'overview';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'delete_attack') {
            if (!is_admin($user)) {
                throw new RuntimeException(nx('auth.admin_required'));
            }
            $file = basename(trim((string) ($_POST['file'] ?? '')));
            if ($file === '' || !preg_match('/^[A-Za-z0-9._-]+\.json$/', $file)) {
                throw new RuntimeException(nx('error.invalid_file'));
            }
            $baseDir = NEXUS_ROOT . '/attack';
            $path = $baseDir . '/' . $file;
            $real = realpath($path);
            $base = realpath($baseDir);
            if ($real === false || $base === false || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) {
                throw new RuntimeException(nx('error.file_not_found'));
            }
            if (!unlink($real)) {
                throw new RuntimeException(nx('error.delete_failed'));
            }
            flash(nx('overview.delete_ok', ['file' => $file]), 'ok');
            nexus_redirect(['tab' => 'overview']);
        }

        if ($action === 'pipeline') {
            $domain = trim((string) ($_POST['domain'] ?? ''));
            if (!nexus_domain_valid($domain)) {
                throw new RuntimeException(nx('error.invalid_domain'));
            }
            $args = ['--domain', $domain];
            if (($_POST['ptf'] ?? '') === '1') {
                $args[] = '--ptf';
            }
            $result = nexus_run('nexus_pipeline.py', $args);
            $data = nexus_json_output($result);
            if (($data['ok'] ?? false) === true) {
                $total = (int) ($data['total'] ?? 0);
                flash(nx('flash.generic') . $domain . ' · ' . $total . nx('flash.pipeline_saved'), 'ok');
            } else {
                flash(nx('flash.pipeline_error') . nexus_error($result, $data), 'error');
            }
            nexus_redirect(['tab' => 'surface', 'domain' => $domain]);
        }

        if ($action === 'js') {
            $url = trim((string) ($_POST['url'] ?? ''));
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                throw new RuntimeException(nx('error.invalid_url'));
            }
            $result = nexus_run('js_api_miner.py', [$url]);
            $data = nexus_json_output($result);
            $file = (string) ($data['path'] ?? '');
            if (($data['ok'] ?? false) === true && $file !== '') {
                flash(nx('flash.js_prefix') . nx('flash.js_ok_params', [
                    'endpoints' => (int) ($data['stats']['endpoints'] ?? 0),
                    'params' => (int) ($data['stats']['params'] ?? 0),
                    'secrets' => (int) ($data['stats']['secrets'] ?? 0),
                ]), 'ok');
            } else {
                flash(nx('flash.js_error') . nexus_error($result, $data), 'error');
            }
            nexus_redirect(['tab' => 'js', 'file' => $file]);
        }

        if ($action === 'report') {
            $input = trim((string) ($_POST['input'] ?? ''));
            $safe = nexus_safe_path($input);
            $title = trim((string) ($_POST['title'] ?? '')) ?: nx('form.report_title_default');
            $severity = trim((string) ($_POST['severity'] ?? 'High')) ?: 'High';
            $affected = trim((string) ($_POST['affected'] ?? '—'));
            $result = nexus_run('report_builder.py', [
                '--input', $safe,
                '--title', $title,
                '--severity', $severity,
                '--affected', $affected,
            ]);
            $data = nexus_json_output($result);
            if (($data['ok'] ?? false) === true) {
                $outputs = $data['outputs'] ?? [];
                flash(nx('flash.report_created') . (count($outputs) ? implode('; ', $outputs) : 'file'), 'ok');
            } else {
                flash(nx('flash.report_error') . nexus_error($result, $data), 'error');
            }
            nexus_redirect(['tab' => 'report']);
        }

        if ($action === 'lab') {
            $result = nexus_run('lab_calibrate.py');
            $data = nexus_json_output($result);
            if (($data['ok'] ?? false) === true) {
                flash(nx('flash.lab_ok') . count($data['findings'] ?? []) . nx('flash.findings_suffix'), 'ok');
            } else {
                flash(nx('flash.lab_error') . nexus_error($result, $data), 'error');
            }
            nexus_redirect(['tab' => 'lab']);
        }

        if ($action === 'snapshot') {
            $since = trim((string) ($_POST['since'] ?? ''));
            $until = trim((string) ($_POST['until'] ?? ''));
            $out = NEXUS_ROOT . '/snapshots/flow-' . date('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 8) . '.json';
            $args = ['snapshot', '--db', NEXUS_FLOWS_DB, '--out', $out];
            if ($since !== '') {
                $args[] = '--since';
                $args[] = $since;
            }
            if ($until !== '') {
                $args[] = '--until';
                $args[] = $until;
            }
            $result = nexus_run('nexus_diff.py', $args);
            $data = nexus_json_output($result);
            if (($data['ok'] ?? false) === true) {
                $snapshots = glob(NEXUS_ROOT . '/snapshots/*.json') ?: [];
                usort($snapshots, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
                $previous = null;
                foreach ($snapshots as $candidate) {
                    if ($candidate !== $out) {
                        $previous = $candidate;
                        break;
                    }
                }
                if ($previous !== null) {
                    $diffOut = NEXUS_ROOT . '/snapshots/diff-' . date('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 8) . '.json';
                    $diff = nexus_run('nexus_diff.py', ['diff', '--old', $previous, '--new', $out, '--out', $diffOut]);
                    $diffData = nexus_json_output($diff);
                    if (($diffData['ok'] ?? false) === true) {
                        flash(nx('flash.snapshot_diff_ok'), 'ok');
                        nexus_redirect(['tab' => 'telemetry', 'snapshot' => $out, 'diff' => $diffOut]);
                    }
                }
                flash(nx('flash.snapshot_ok'), 'ok');
                nexus_redirect(['tab' => 'telemetry', 'snapshot' => $out]);
            }
            flash(nx('flash.snapshot_error') . nexus_error($result, $data), 'error');
            nexus_redirect(['tab' => 'telemetry']);
        }

        if ($action === 'diff') {
            $old = trim((string) ($_POST['old'] ?? ''));
            $new = trim((string) ($_POST['new'] ?? ''));
            $safeOld = nexus_safe_path($old);
            $safeNew = nexus_safe_path($new);
            $out = NEXUS_ROOT . '/snapshots/diff-' . date('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 8) . '.json';
            $result = nexus_run('nexus_diff.py', ['diff', '--old', $safeOld, '--new', $safeNew, '--out', $out]);
            $data = nexus_json_output($result);
            if (($data['ok'] ?? false) === true) {
                flash(nx('flash.diff_ok'), 'ok');
                nexus_redirect(['tab' => 'telemetry', 'diff' => $out]);
            }
            flash(nx('flash.diff_error') . nexus_error($result, $data), 'error');
            nexus_redirect(['tab' => 'telemetry']);
        }

        if ($action === 'plan') {
            $attack = trim((string) ($_POST['attack'] ?? ''));
            $safe = nexus_safe_path($attack);
            $note = trim((string) ($_POST['note'] ?? ''));
            $args = ['plan', '--attack', $safe];
            if ($note !== '') {
                $args[] = '--note';
                $args[] = $note;
            }
            $result = nexus_run('agent_plan.py', $args);
            $data = nexus_json_output($result);
            if (($data['ok'] ?? false) === true) {
                flash(nx('flash.plan_ok'), 'ok');
            } else {
                flash(nx('flash.plan_error') . nexus_error($result, $data), 'error');
            }
            nexus_redirect(['tab' => 'agent']);
        }

        if ($action === 'execute') {
            $id = trim((string) ($_POST['id'] ?? ''));
            if (!preg_match('/^[a-f0-9]{12}$/', $id)) {
                throw new RuntimeException(nx('error.invalid_plan'));
            }
            $result = nexus_run('agent_plan.py', ['execute', $id]);
            $data = nexus_json_output($result);
            flash(($data['ok'] ?? false) === true ? nx('flash.plan_executing') : nx('flash.failed') . nexus_error($result, $data), ($data['ok'] ?? false) === true ? 'ok' : 'error');
            nexus_redirect(['tab' => 'agent']);
        }

        if ($action === 'approve' || $action === 'reject') {
            $id = trim((string) ($_POST['id'] ?? ''));
            if (!preg_match('/^[a-f0-9]{12}$/', $id)) {
                throw new RuntimeException(nx('error.invalid_plan'));
            }
            $result = nexus_run('agent_plan.py', [$action, $id]);
            $data = nexus_json_output($result);
            flash(($data['ok'] ?? false) === true ? nx('flash.action_ok') . ($action === 'approve' ? nx('agent.approve') : nx('agent.reject')) . nx('flash.action_done') : nx('flash.failed') . nexus_error($result, $data), ($data['ok'] ?? false) === true ? 'ok' : 'error');
            nexus_redirect(['tab' => 'agent']);
        }
    } catch (Throwable $exception) {
        flash(nx('flash.generic') . $exception->getMessage(), 'error');
        nexus_redirect(['tab' => $tab]);
    }
}

$flash = take_flash();
$flashMsg = (string) ($flash['msg'] ?? '');
$flashType = (string) ($flash['type'] ?? 'ok');

$domain = trim((string) ($_GET['domain'] ?? ''));
if (!nexus_domain_valid($domain)) {
    $domain = '';
}
$attack = $domain !== '' ? nexus_load_attack($domain) : null;
if ($attack === null) {
    $attack = nexus_latest_attack();
}
$attackDomain = (string) ($attack['domain'] ?? $domain);

$file = trim((string) ($_GET['file'] ?? ''));
if ($file !== '') {
    try {
        $file = nexus_safe_path($file);
    } catch (Throwable $exception) {
        $file = '';
    }
}

$reportFile = trim((string) ($_GET['report'] ?? ''));
if ($reportFile !== '') {
    try {
        $reportFile = nexus_safe_path($reportFile);
    } catch (Throwable $exception) {
        $reportFile = '';
    }
}

$snapshotFile = trim((string) ($_GET['snapshot'] ?? ''));
if ($snapshotFile !== '') {
    try {
        $snapshotFile = nexus_safe_path($snapshotFile);
    } catch (Throwable $exception) {
        $snapshotFile = '';
    }
}

$diffFile = trim((string) ($_GET['diff'] ?? ''));
if ($diffFile !== '') {
    try {
        $diffFile = nexus_safe_path($diffFile);
    } catch (Throwable $exception) {
        $diffFile = '';
    }
}

$planId = trim((string) ($_GET['plan'] ?? ''));
$plans = nexus_plans();
$selectedPlan = null;
if ($planId !== '') {
    foreach ($plans as $plan) {
        if (($plan['id'] ?? '') === $planId) {
            $selectedPlan = $plan;
            break;
        }
    }
}

$attackFiles = glob(NEXUS_ROOT . '/attack/*.json') ?: [];
usort($attackFiles, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
$jsFiles = glob(NEXUS_ROOT . '/js/*.json') ?: [];
usort($jsFiles, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
$reportFiles = glob(NEXUS_ROOT . '/reports/*.md') ?: [];
usort($reportFiles, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
$snapshotFiles = glob(NEXUS_ROOT . '/snapshots/*.json') ?: [];
usort($snapshotFiles, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

$flowResult = nexus_run('nexus_diff.py', ['flows', '--db', NEXUS_FLOWS_DB, '--limit', '20']);
$flowData = nexus_json_output($flowResult);
$flows = is_array($flowData['flows'] ?? null) ? $flowData['flows'] : [];
$flowTotal = (int) ($flowData['count'] ?? 0);

$jsData = null;
if ($file !== '' && is_file($file)) {
    $decoded = json_decode((string) file_get_contents($file), true);
    if (is_array($decoded)) {
        $jsData = $decoded;
    }
}
if ($jsData === null && $jsFiles !== []) {
    $decoded = json_decode((string) file_get_contents($jsFiles[0]), true);
    if (is_array($decoded)) {
        $jsData = $decoded;
        $file = $jsFiles[0];
    }
}

$lab = null;
$labPath = NEXUS_ROOT . '/lab/calibration.json';
if (is_file($labPath)) {
    $decoded = json_decode((string) file_get_contents($labPath), true);
    if (is_array($decoded)) {
        $lab = $decoded;
    }
}

$reportData = null;
if ($reportFile !== '' && is_file($reportFile)) {
    $reportData = (string) file_get_contents($reportFile);
}

$snapshotData = null;
if ($snapshotFile !== '' && is_file($snapshotFile)) {
    $decoded = json_decode((string) file_get_contents($snapshotFile), true);
    if (is_array($decoded)) {
        $snapshotData = $decoded;
    }
}

$diffData = null;
if ($diffFile !== '' && is_file($diffFile)) {
    $decoded = json_decode((string) file_get_contents($diffFile), true);
    if (is_array($decoded)) {
        $diffData = $decoded;
    }
}

$csrf = e(csrf_token());
$deleteConfirm = e(nx('overview.delete_confirm'));
?>
<?php layout_header(t('nav.nexus'), $user, false, 'assets/racoon-icon.png', '', ['assets/nexus.css?v=4'], false); ?>
<div class="nexus-shell">
    <div class="nexus-hero">
        <div>
            <h1><?= nx('hero.title') ?></h1>
            <p><?= nx('hero.subtitle') ?></p>
        </div>
    </div>

    <nav class="nexus-tabs" aria-label="Nexus">
        <a class="nexus-tab <?= $tab === 'overview' ? 'active' : '' ?>" href="nexus.php?tab=overview"><?= nx('tab.overview') ?></a>
        <a class="nexus-tab <?= $tab === 'surface' ? 'active' : '' ?>" href="nexus.php?tab=surface"><?= nx('nav.surface') ?></a>
        <a class="nexus-tab <?= $tab === 'js' ? 'active' : '' ?>" href="nexus.php?tab=js"><?= nx('nav.js') ?></a>
        <a class="nexus-tab <?= $tab === 'report' ? 'active' : '' ?>" href="nexus.php?tab=report"><?= nx('nav.report') ?></a>
        <a class="nexus-tab <?= $tab === 'lab' ? 'active' : '' ?>" href="nexus.php?tab=lab"><?= nx('nav.lab') ?></a>
        <a class="nexus-tab <?= $tab === 'telemetry' ? 'active' : '' ?>" href="nexus.php?tab=telemetry"><?= nx('nav.telemetry') ?></a>
        <a class="nexus-tab <?= $tab === 'agent' ? 'active' : '' ?>" href="nexus.php?tab=agent"><?= nx('nav.agent') ?></a>
    </nav>

    <?php if ($flashMsg !== ''): ?>
        <div class="nexus-flash <?= e($flashType) ?>"><?= e($flashMsg) ?></div>
    <?php endif; ?>

    <?php if ($tab === 'overview'): ?>
        <div class="nexus-grid">
            <div class="nexus-card">
                <div class="nexus-stat-label"><?= nx('overview.attack_surfaces') ?></div>
                <div class="nexus-stat"><?= count($attackFiles) ?></div>
                <p><?= nx('overview.attack_note_prefix') ?> <code>nexus/attack/</code>.</p>
            </div>
            <div class="nexus-card">
                <div class="nexus-stat-label"><?= nx('overview.plans_pending') ?></div>
                <div class="nexus-stat"><?= count(array_filter($plans, static fn ($plan): bool => ($plan['status'] ?? '') === 'pending')) ?></div>
                <p><?= nx('overview.plans_note') ?></p>
            </div>
            <div class="nexus-card">
                <div class="nexus-stat-label"><?= nx('overview.reports') ?></div>
                <div class="nexus-stat"><?= count($reportFiles) ?></div>
                <p><?= nx('overview.reports_note') ?></p>
            </div>
            <div class="nexus-card">
                <div class="nexus-stat-label"><?= nx('overview.lab_findings') ?></div>
                <div class="nexus-stat"><?= is_array($lab['findings'] ?? null) ? count($lab['findings']) : 0 ?></div>
                <p><?= nx('overview.lab_note') ?></p>
            </div>
            <div class="nexus-card">
                <div class="nexus-stat-label"><?= nx('overview.flows') ?></div>
                <div class="nexus-stat"><?= $flowTotal ?></div>
                <p><?= nx('overview.flows_note') ?></p>
            </div>
            <div class="nexus-card">
                <div class="nexus-stat-label"><?= nx('overview.snapshots') ?></div>
                <div class="nexus-stat"><?= count($snapshotFiles) ?></div>
                <p><?= nx('overview.snapshots_note') ?></p>
            </div>
            <div class="nexus-card nexus-brandcard">
                <img src="/assets/nexus-logo.png" alt="Nexus⁵">
            </div>
        </div>

        <div class="nexus-split">
            <section class="nexus-card">
                <h2><?= nx('overview.latest') ?></h2>
                <?php if ($attack !== null): ?>
                    <p><strong><?= e($attackDomain) ?></strong> · <?= e((string) ($attack['generated_at'] ?? '—')) ?></p>
                    <p><?= e(nx('overview.stats_line', [
                        'total' => (int) ($attack['stats']['total'] ?? count($attack['nodes'])),
                        'new' => (int) ($attack['stats']['new'] ?? 0),
                        'edges' => (int) ($attack['stats']['edges'] ?? 0),
                    ])) ?></p>
                    <a class="nexus-btn" href="nexus.php?tab=surface&domain=<?= e(rawurlencode($attackDomain)) ?>"><?= nx('overview.open_surface') ?></a>
                <?php else: ?>
                    <div class="nexus-empty"><?= nx('overview.empty') ?></div>
                <?php endif; ?>
            </section>
            <section class="nexus-card">
                <h2><?= nx('overview.quick') ?></h2>
                <p><?= nx('overview.steps') ?></p>
                <div class="nexus-plan-actions">
                    <a class="nexus-btn primary" href="nexus.php?tab=surface"><?= nx('overview.pipeline_cta') ?></a>
                    <a class="nexus-btn" href="nexus.php?tab=js"><?= nx('overview.js_cta') ?></a>
                    <a class="nexus-btn" href="nexus.php?tab=report"><?= nx('nav.report') ?></a>
                    <a class="nexus-btn" href="nexus.php?tab=lab"><?= nx('nav.lab') ?></a>
                    <a class="nexus-btn" href="nexus.php?tab=telemetry"><?= nx('nav.telemetry') ?></a>
                    <a class="nexus-btn" href="nexus.php?tab=agent"><?= nx('nav.agent') ?></a>
                </div>
            </section>
        </div>

        <section class="nexus-card">
            <h2><?= nx('overview.recent') ?></h2>
            <?php if ($attackFiles === []): ?>
                <div class="nexus-empty"><?= nx('overview.recent_empty') ?></div>
            <?php else: ?>
                <div class="nexus-table-wrap">
                    <table class="nexus-table">
                        <thead><tr><th><?= nx('overview.col_domain') ?></th><th><?= nx('overview.col_file') ?></th><th><?= nx('overview.col_nodes') ?></th><th><?= nx('overview.col_generated') ?></th><th><?= nx('overview.open') ?></th><th><?= nx('overview.col_delete') ?></th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($attackFiles, 0, 10) as $attackFile): ?>
                            <?php
                            $data = json_decode((string) file_get_contents($attackFile), true);
                            if (!is_array($data)) {
                                continue;
                            }
                            $name = basename($attackFile, '.json');
                            ?>
                            <tr>
                                <td><?= e((string) ($data['domain'] ?? $name)) ?></td>
                                <td class="nexus-mono nexus-small"><?= e(basename($attackFile)) ?></td>
                                <td><?= count($data['nodes'] ?? []) ?></td>
                                <td class="nexus-small"><?= e((string) ($data['generated_at'] ?? '—')) ?></td>
                                <td><a class="nexus-btn tiny" href="nexus.php?tab=surface&domain=<?= e(rawurlencode((string) ($data['domain'] ?? $name))) ?>"><?= e(nx('overview.open')) ?></a></td>
                                <td>
                                    <form method="post" action="nexus.php" style="display:inline" class="nexus-delete-form" data-nexus-confirm="<?= $deleteConfirm ?>">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="action" value="delete_attack">
                                        <input type="hidden" name="file" value="<?= e(basename($attackFile)) ?>">
                                        <button type="submit" class="nexus-btn tiny danger"><?= nx('overview.col_delete') ?></button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php elseif ($tab === 'surface'): ?>
        <section class="nexus-card">
            <h2><?= nx('surface.title') ?></h2>
            <p class="nexus-small"><?= nx('surface.description') ?></p>
            <form method="post" action="nexus.php" class="nexus-form">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="pipeline">
                <div>
                    <label for="nexus-domain"><?= nx('form.domain') ?></label>
                    <input id="nexus-domain" name="domain" value="<?= e($attackDomain) ?>" placeholder="<?= e(nx('form.domain_placeholder')) ?>" required>
                </div>
                <div>
                    <label for="nexus-ptf"><?= nx('form.ptf') ?></label>
                    <select id="nexus-ptf" name="ptf">
                        <option value="0"><?= nx('form.ptf_off') ?></option>
                        <option value="1"><?= nx('form.ptf_on') ?></option>
                    </select>
                </div>
                <button class="nexus-btn primary" type="submit"><?= nx('form.run') ?></button>
            </form>
        </section>

        <?php if ($attack !== null): ?>
            <div class="nexus-grid">
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.total') ?></div>
                    <div class="nexus-stat"><?= (int) ($attack['stats']['total'] ?? count($attack['nodes'])) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.resolved') ?></div>
                    <div class="nexus-stat"><?= (int) ($attack['stats']['resolved'] ?? 0) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.http_2xx') ?></div>
                    <div class="nexus-stat"><?= (int) ($attack['stats']['http_2xx'] ?? 0) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.new') ?></div>
                    <div class="nexus-stat"><?= (int) ($attack['stats']['new'] ?? 0) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.edges') ?></div>
                    <div class="nexus-stat"><?= (int) ($attack['stats']['edges'] ?? count($attack['edges'] ?? [])) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.ptf_tools') ?></div>
                    <div class="nexus-stat"><?= (int) ($attack['stats']['ptf_tools'] ?? 0) ?></div>
                </div>
            </div>

            <section class="nexus-card">
                <h2><?= nx('surface.graph') ?></h2>
                <div class="nexus-graph"><?= nexus_graph_svg($attack) ?></div>
                <div class="nexus-legend">
                    <span><i style="background:#7ee787"></i><?= nx('legend.new') ?></span>
                    <span><i style="background:#58a6ff"></i><?= nx('legend.http200') ?></span>
                    <span><i style="background:#8b949e"></i><?= nx('legend.other') ?></span>
                </div>
            </section>

            <section class="nexus-card">
                <h2><?= nx('surface.nodes') ?></h2>
                <?= nexus_attack_table($attack) ?>
            </section>
        <?php else: ?>
            <div class="nexus-empty"><?= nx('surface.empty') ?></div>
        <?php endif; ?>
    <?php elseif ($tab === 'js'): ?>
        <section class="nexus-card">
            <h2><?= nx('js.title') ?></h2>
            <p class="nexus-small"><?= nx('js.description') ?></p>
            <form method="post" action="nexus.php" class="nexus-form">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="js">
                <div style="grid-column: 1 / -1;">
                    <label for="nexus-url"><?= nx('form.url') ?></label>
                    <input id="nexus-url" name="url" type="url" placeholder="https://target.com" required>
                </div>
                <button class="nexus-btn primary" type="submit"><?= nx('form.mine') ?></button>
            </form>
        </section>

        <?php if ($jsData !== null): ?>
            <div class="nexus-grid">
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.endpoints') ?></div>
                    <div class="nexus-stat"><?= (int) ($jsData['stats']['endpoints'] ?? count($jsData['endpoints'] ?? [])) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.parameters') ?></div>
                    <div class="nexus-stat"><?= (int) ($jsData['stats']['params'] ?? count($jsData['params'] ?? [])) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.secrets') ?></div>
                    <div class="nexus-stat"><?= (int) ($jsData['stats']['secrets'] ?? count($jsData['secrets'] ?? [])) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.js_files') ?></div>
                    <div class="nexus-stat"><?= (int) ($jsData['stats']['js_files'] ?? count($jsData['js_files'] ?? [])) ?></div>
                </div>
            </div>

            <section class="nexus-card">
                <h2><?= nx('js.endpoints') ?></h2>
                <?php $endpoints = $jsData['endpoints'] ?? []; ?>
                <?php if ($endpoints === []): ?>
                    <div class="nexus-empty"><?= nx('js.empty_endpoints') ?></div>
                <?php else: ?>
                    <div class="nexus-table-wrap">
                        <table class="nexus-table">
                            <thead><tr><th><?= nx('col_url') ?></th><th><?= nx('col_kind') ?></th><th><?= nx('col_sources') ?></th></tr></thead>
                            <tbody>
                            <?php foreach (array_slice($endpoints, 0, 100) as $endpoint): ?>
                                <tr>
                                    <td class="nexus-mono nexus-small"><?= e((string) ($endpoint['url'] ?? '')) ?></td>
                                    <td><?= e((string) ($endpoint['kind'] ?? 'endpoint')) ?></td>
                                    <td class="nexus-small"><?= e(implode(', ', (array) ($endpoint['sources'] ?? []))) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <div class="nexus-split">
                <section class="nexus-card">
                    <h2><?= nx('js.parameters') ?></h2>
                    <?php $params = $jsData['params'] ?? []; ?>
                    <?php if ($params === []): ?>
                        <div class="nexus-empty"><?= nx('js.empty_parameters') ?></div>
                    <?php else: ?>
                        <div class="nexus-table-wrap">
                            <table class="nexus-table">
                                <thead><tr><th><?= nx('col_name') ?></th><th><?= nx('col_used_by') ?></th></tr></thead>
                                <tbody>
                                <?php foreach (array_slice($params, 0, 100) as $param): ?>
                                    <tr>
                                        <td class="nexus-mono"><?= e((string) ($param['name'] ?? '')) ?></td>
                                        <td class="nexus-small"><?= e(implode(', ', (array) ($param['used_by'] ?? []))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="nexus-card">
                    <h2><?= nx('js.secrets') ?></h2>
                    <?php $secrets = $jsData['secrets'] ?? []; ?>
                    <?php if ($secrets === []): ?>
                        <div class="nexus-empty"><?= nx('js.empty_secrets') ?></div>
                    <?php else: ?>
                        <div class="nexus-table-wrap">
                            <table class="nexus-table">
                                <thead><tr><th><?= nx('col_name') ?></th><th><?= nx('col_masked') ?></th><th><?= nx('col_length') ?></th><th><?= nx('js.source') ?></th></tr></thead>
                                <tbody>
                                <?php foreach (array_slice($secrets, 0, 100) as $secret): ?>
                                    <tr>
                                        <td class="nexus-mono"><?= e((string) ($secret['name'] ?? '')) ?></td>
                                        <td class="nexus-mono"><?= e((string) ($secret['masked'] ?? '')) ?></td>
                                        <td><?= (int) ($secret['length'] ?? 0) ?></td>
                                        <td class="nexus-small"><?= e((string) ($secret['source'] ?? '')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>

            <section class="nexus-card">
                <h2><?= nx('js.files') ?></h2>
                <?php $jsFilesList = $jsData['js_files'] ?? []; ?>
                <?php if ($jsFilesList === []): ?>
                    <div class="nexus-empty"><?= nx('js.empty_files') ?></div>
                <?php else: ?>
                    <ul class="nexus-small">
                        <?php foreach (array_slice($jsFilesList, 0, 50) as $jsFile): ?>
                            <li><code class="nexus-mono"><?= e((string) $jsFile) ?></code></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p class="nexus-small nexus-muted"><?= nx('js.source') ?>: <?= e((string) ($jsData['source_url'] ?? '—')) ?> · <?= e((string) ($jsData['generated_at'] ?? '—')) ?></p>
            </section>
        <?php else: ?>
            <div class="nexus-empty"><?= nx('js.empty_result') ?></div>
        <?php endif; ?>

        <?php if ($jsFiles !== []): ?>
            <section class="nexus-card">
                <h2><?= nx('js.recent') ?></h2>
                <div class="nexus-table-wrap">
                    <table class="nexus-table">
                        <thead><tr><th><?= nx('overview.col_file') ?></th><th><?= nx('stat.endpoints') ?></th><th><?= nx('overview.col_generated') ?></th><th><?= nx('overview.open') ?></th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($jsFiles, 0, 20) as $jsFile): ?>
                            <?php
                            $data = json_decode((string) file_get_contents($jsFile), true);
                            if (!is_array($data)) {
                                continue;
                            }
                            ?>
                            <tr>
                                <td class="nexus-mono nexus-small"><?= e(basename($jsFile)) ?></td>
                                <td><?= (int) ($data['stats']['endpoints'] ?? count($data['endpoints'] ?? [])) ?></td>
                                <td class="nexus-small"><?= e((string) ($data['generated_at'] ?? '—')) ?></td>
                                <td><a class="nexus-btn tiny" href="nexus.php?tab=js&file=<?= e(rawurlencode($jsFile)) ?>"><?= e(nx('overview.open')) ?></a></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    <?php elseif ($tab === 'report'): ?>
        <section class="nexus-card">
            <h2><?= nx('report.title') ?></h2>
            <p class="nexus-small"><?= nx('report.description') ?></p>
            <form method="post" action="nexus.php" class="nexus-form">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="report">
                <div style="grid-column: 1 / -1;">
                    <label for="nexus-report-input"><?= nx('form.input') ?></label>
                    <input id="nexus-report-input" name="input" type="text" value="<?= e(NEXUS_ROOT . '/lab/calibration.json') ?>" required>
                </div>
                <div>
                    <label for="nexus-report-title"><?= nx('form.report_title') ?></label>
                    <input id="nexus-report-title" name="title" value="<?= e(nx('form.report_title_default')) ?>">
                </div>
                <div>
                    <label for="nexus-report-severity"><?= nx('form.severity') ?></label>
                    <select id="nexus-report-severity" name="severity">
                        <option value="Critical"><?= nx('severity.critical') ?></option>
                        <option value="High" selected><?= nx('severity.high') ?></option>
                        <option value="Medium"><?= nx('severity.medium') ?></option>
                        <option value="Low"><?= nx('severity.low') ?></option>
                        <option value="Info"><?= nx('severity.info') ?></option>
                    </select>
                </div>
                <div>
                    <label for="nexus-report-affected"><?= nx('form.affected') ?></label>
                    <input id="nexus-report-affected" name="affected" value="—">
                </div>
                <button class="nexus-btn primary" type="submit"><?= nx('form.build') ?></button>
            </form>
        </section>

        <section class="nexus-card">
            <h2><?= nx('report.reports') ?></h2>
            <?php if ($reportFiles === []): ?>
                <div class="nexus-empty"><?= nx('report.empty') ?></div>
            <?php else: ?>
                <div class="nexus-table-wrap">
                    <table class="nexus-table">
                        <thead><tr><th><?= nx('overview.col_file') ?></th><th><?= nx('overview.col_generated') ?></th><th><?= nx('overview.open') ?></th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($reportFiles, 0, 30) as $report): ?>
                            <tr>
                                <td class="nexus-mono nexus-small"><?= e(basename($report)) ?></td>
                                <td class="nexus-small"><?= e(date('Y-m-d H:i:s', filemtime($report))) ?></td>
                                <td>
                                    <a class="nexus-btn tiny" href="nexus.php?tab=report&report=<?= e(rawurlencode($report)) ?>"><?= nx('report.read') ?></a>
                                    <a class="nexus-btn tiny" href="nexus_download.php?file=<?= e(rawurlencode($report)) ?>"><?= nx('report.download') ?></a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($reportData !== null): ?>
            <section class="nexus-card">
                <h2><?= e(basename($reportFile)) ?></h2>
                <div class="nexus-pre"><?= e($reportData) ?></div>
                <?php $htmlReport = preg_replace('/\.md$/', '.html', $reportFile); ?>
                <?php if (is_file($htmlReport)): ?>
                    <p><a class="nexus-btn" href="nexus_download.php?file=<?= e(rawurlencode($htmlReport)) ?>"><?= nx('report.download_html') ?></a></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php elseif ($tab === 'lab'): ?>
        <section class="nexus-card">
            <h2><?= nx('lab.title') ?></h2>
            <p class="nexus-small"><?= nx('lab.description') ?></p>
            <form method="post" action="nexus.php">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="lab">
                <button class="nexus-btn primary" type="submit"><?= nx('form.run_calibration') ?></button>
            </form>
        </section>

        <?php if ($lab !== null): ?>
            <div class="nexus-grid">
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.ok') ?></div>
                    <div class="nexus-stat"><?= !empty($lab['ok']) ? nx('stat.yes') : nx('stat.no') ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('stat.exit') ?></div>
                    <div class="nexus-stat"><?= (int) ($lab['exit'] ?? 0) ?></div>
                </div>
                <div class="nexus-card">
                    <div class="nexus-stat-label"><?= nx('lab.findings') ?></div>
                    <div class="nexus-stat"><?= count($lab['findings'] ?? []) ?></div>
                </div>
            </div>

            <section class="nexus-card">
                <h2><?= nx('lab.findings') ?></h2>
                <?php $findings = $lab['findings'] ?? []; ?>
                <?php if ($findings === []): ?>
                    <div class="nexus-empty"><?= nx('lab.empty') ?></div>
                <?php else: ?>
                    <div class="nexus-table-wrap">
                        <table class="nexus-table">
                            <thead><tr><th><?= nx('col_title') ?></th><th><?= nx('form.severity') ?></th><th><?= nx('col_param') ?></th><th><?= nx('col_url') ?></th></tr></thead>
                            <tbody>
                            <?php foreach (array_slice($findings, 0, 100) as $finding): ?>
                                <tr>
                                    <td><?= e((string) ($finding['title'] ?? '')) ?></td>
                                    <td><?= nexus_badge((string) ($finding['severity'] ?? 'Info'), nexus_severity_class((string) ($finding['severity'] ?? 'Info'))) ?></td>
                                    <td class="nexus-mono"><?= e((string) ($finding['param'] ?? '—')) ?></td>
                                    <td class="nexus-mono nexus-small"><?= e((string) ($finding['url'] ?? '—')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="nexus-card">
                <h2><?= nx('lab.latest_report') ?></h2>
                <?php $labReports = array_values(array_filter($reportFiles, static fn (string $file): bool => stripos(basename($file), 'Lab-Calibration') !== false)); ?>
                <?php if ($labReports === []): ?>
                    <div class="nexus-empty"><?= nx('report.empty_lab') ?></div>
                <?php else: ?>
                    <?php $latestLab = $labReports[0]; ?>
                    <p class="nexus-small"><?= e(basename($latestLab)) ?> · <?= e(date('Y-m-d H:i:s', filemtime($latestLab))) ?></p>
                    <a class="nexus-btn" href="nexus.php?tab=report&report=<?= e(rawurlencode($latestLab)) ?>"><?= nx('lab.open_report') ?></a>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <div class="nexus-empty"><?= nx('lab.empty_result') ?></div>
        <?php endif; ?>
    <?php elseif ($tab === 'telemetry'): ?>
        <section class="nexus-card">
            <h2><?= nx('telemetry.flows') ?></h2>
            <p class="nexus-small"><?= nx('telemetry.description') ?><code><?= e(NEXUS_FLOWS_DB) ?></code> · <?= e(nx('telemetry.total', ['count' => $flowTotal])) ?>.</p>
            <?php if ($flows === []): ?>
                <div class="nexus-empty"><?= nx('telemetry.empty') ?></div>
            <?php else: ?>
                <div class="nexus-table-wrap">
                    <table class="nexus-table">
                        <thead><tr><th><?= nx('col_method') ?></th><th><?= nx('col_host') ?></th><th><?= nx('col_path') ?></th><th><?= nx('col_status') ?></th><th><?= nx('col_time') ?></th><th><?= nx('col_bytes') ?></th><th><?= nx('col_latency') ?></th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($flows, 0, 50) as $flow): ?>
                            <tr>
                                <td><span class="nexus-badge"><?= e(strtoupper((string) ($flow['method'] ?? 'GET'))) ?></span></td>
                                <td class="nexus-mono nexus-small"><?= e((string) ($flow['host'] ?? '—')) ?></td>
                                <td class="nexus-mono nexus-small"><?= e((string) ($flow['path'] ?? '—')) ?></td>
                                <td><?= nexus_status_badge((string) ($flow['status'] ?? '—')) ?></td>
                                <td class="nexus-small"><?= e((string) ($flow['started_at'] ?? '—')) ?></td>
                                <td><?= (int) ($flow['bytes'] ?? 0) ?></td>
                                <td><?= (int) ($flow['latency_ms'] ?? 0) ?> ms</td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <div class="nexus-split">
            <section class="nexus-card">
                <h2><?= nx('telemetry.snapshot') ?></h2>
                <form method="post" action="nexus.php" class="nexus-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="snapshot">
                    <div>
                        <label for="nexus-since"><?= nx('form.since') ?></label>
                        <input id="nexus-since" name="since" type="datetime-local">
                    </div>
                    <div>
                        <label for="nexus-until"><?= nx('form.until') ?></label>
                        <input id="nexus-until" name="until" type="datetime-local">
                    </div>
                    <button class="nexus-btn primary" type="submit"><?= nx('form.snapshot') ?></button>
                </form>
                <p class="nexus-small nexus-muted"><?= nx('telemetry.snapshot_note') ?></p>
            </section>

            <section class="nexus-card">
                <h2><?= nx('telemetry.diff_manual') ?></h2>
                <form method="post" action="nexus.php" class="nexus-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="diff">
                    <div style="grid-column: 1 / -1;">
                        <label for="nexus-old"><?= nx('form.old_snapshot') ?></label>
                        <input id="nexus-old" name="old" type="text" value="<?= e($snapshotFiles[0] ?? '') ?>">
                    </div>
                    <div style="grid-column: 1 / -1;">
                        <label for="nexus-new"><?= nx('form.new_snapshot') ?></label>
                        <input id="nexus-new" name="new" type="text" value="<?= e($snapshotFiles[1] ?? '') ?>">
                    </div>
                    <button class="nexus-btn" type="submit"><?= nx('form.build_diff') ?></button>
                </form>
            </section>
        </div>

        <?php if ($snapshotData !== null): ?>
            <section class="nexus-card">
                <h2><?= nx('telemetry.snapshot') ?></h2>
                <div class="nexus-grid">
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.count') ?></div><div class="nexus-stat"><?= (int) ($snapshotData['count'] ?? 0) ?></div></div>
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.hosts') ?></div><div class="nexus-stat"><?= count($snapshotData['hosts'] ?? []) ?></div></div>
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.paths') ?></div><div class="nexus-stat"><?= count($snapshotData['paths'] ?? []) ?></div></div>
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.endpoints') ?></div><div class="nexus-stat"><?= count($snapshotData['endpoints'] ?? []) ?></div></div>
                </div>
                <p class="nexus-small"><?= e((string) ($snapshotData['generated_at'] ?? '—')) ?></p>
            </section>
        <?php endif; ?>

        <?php if ($diffData !== null): ?>
            <section class="nexus-card">
                <h2><?= nx('telemetry.diff_title') ?></h2>
                <div class="nexus-grid">
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.added_hosts') ?></div><div class="nexus-stat"><?= count($diffData['added_hosts'] ?? []) ?></div></div>
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.removed_hosts') ?></div><div class="nexus-stat"><?= count($diffData['removed_hosts'] ?? []) ?></div></div>
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.added_paths') ?></div><div class="nexus-stat"><?= count($diffData['added_paths'] ?? []) ?></div></div>
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.removed_paths') ?></div><div class="nexus-stat"><?= count($diffData['removed_paths'] ?? []) ?></div></div>
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.added_endpoints') ?></div><div class="nexus-stat"><?= (int) ($diffData['added_endpoints'] ?? 0) ?></div></div>
                    <div class="nexus-card"><div class="nexus-stat-label"><?= nx('stat.removed_endpoints') ?></div><div class="nexus-stat"><?= (int) ($diffData['removed_endpoints'] ?? 0) ?></div></div>
                </div>
                <?php if (!empty($diffData['added_params'])): ?>
                    <div class="nexus-table-wrap">
                        <table class="nexus-table">
                            <thead><tr><th><?= nx('col_key') ?></th><th><?= nx('col_added_params') ?></th></tr></thead>
                            <tbody>
                            <?php foreach (array_slice($diffData['added_params'], 0, 30) as $key => $values): ?>
                                <tr><td class="nexus-mono"><?= e((string) $key) ?></td><td class="nexus-small"><?= e(implode(', ', (array) $values)) ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="nexus-card">
            <h2><?= nx('telemetry.snapshots') ?></h2>
            <?php if ($snapshotFiles === []): ?>
                <div class="nexus-empty"><?= nx('telemetry.empty_snapshots') ?></div>
            <?php else: ?>
                <div class="nexus-table-wrap">
                    <table class="nexus-table">
                        <thead><tr><th><?= nx('overview.col_file') ?></th><th><?= nx('col_created') ?></th><th><?= nx('overview.open') ?></th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($snapshotFiles, 0, 20) as $snapshot): ?>
                            <tr>
                                <td class="nexus-mono nexus-small"><?= e(basename($snapshot)) ?></td>
                                <td class="nexus-small"><?= e(date('Y-m-d H:i:s', filemtime($snapshot))) ?></td>
                                <td><a class="nexus-btn tiny" href="nexus.php?tab=telemetry&snapshot=<?= e(rawurlencode($snapshot)) ?>"><?= e(nx('overview.open')) ?></a></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php elseif ($tab === 'agent'): ?>
        <section class="nexus-card">
            <h2><?= nx('agent.title') ?></h2>
            <p class="nexus-small"><?= nx('agent.description') ?></p>
            <form method="post" action="nexus.php" class="nexus-form">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="plan">
                <div style="grid-column: 1 / -1;">
                    <label for="nexus-plan-attack"><?= nx('form.attack') ?></label>
                    <input id="nexus-plan-attack" name="attack" type="text" value="<?= e($attack['_path'] ?? ($attackFiles[0] ?? '')) ?>">
                </div>
                <div style="grid-column: 1 / -1;">
                    <label for="nexus-plan-note"><?= nx('form.note') ?></label>
                    <input id="nexus-plan-note" name="note" type="text" placeholder="<?= e(nx('form.note_placeholder')) ?>">
                </div>
                <button class="nexus-btn primary" type="submit"><?= nx('form.create_plan') ?></button>
            </form>
        </section>

        <section class="nexus-card">
            <h2><?= nx('agent.plans') ?></h2>
            <?php if ($plans === []): ?>
                <div class="nexus-empty"><?= nx('agent.empty') ?></div>
            <?php else: ?>
                <div class="nexus-table-wrap">
                    <table class="nexus-table">
                        <thead><tr><th><?= nx('col_id') ?></th><th><?= nx('overview.col_domain') ?></th><th><?= nx('col_status') ?></th><th><?= nx('col_actions') ?></th><th><?= nx('col_created') ?></th><th><?= nx('col_approve_reject') ?></th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($plans, 0, 30) as $plan): ?>
                            <?php $status = (string) ($plan['status'] ?? 'pending'); ?>
                            <tr>
                                <td class="nexus-mono nexus-small"><?= e((string) ($plan['id'] ?? '')) ?></td>
                                <td><?= e((string) ($plan['domain'] ?? '—')) ?></td>
                                <td><?= nexus_badge($status, ($status === 'approved' || $status === 'executed') ? 'ok' : (($status === 'rejected' || $status === 'failed') ? 'err' : 'medium')) ?></td>
                                <td><?= count($plan['actions'] ?? []) ?></td>
                                <td class="nexus-small"><?= e((string) ($plan['created_at'] ?? '—')) ?></td>
                                <td class="nexus-small">
                                    <?php if ($status === 'pending'): ?>
                                        <form method="post" action="nexus.php" class="nexus-inline" style="display:inline-flex;gap:6px;">
                                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                            <input type="hidden" name="action" value="approve">
                                            <input type="hidden" name="id" value="<?= e((string) ($plan['id'] ?? '')) ?>">
                                            <button class="nexus-btn tiny primary" type="submit"><?= nx('agent.approve') ?></button>
                                        </form>
                                        <form method="post" action="nexus.php" class="nexus-inline" style="display:inline-flex;gap:6px;">
                                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                            <input type="hidden" name="action" value="reject">
                                            <input type="hidden" name="id" value="<?= e((string) ($plan['id'] ?? '')) ?>">
                                            <button class="nexus-btn tiny danger" type="submit"><?= nx('agent.reject') ?></button>
                                        </form>
                                    <?php elseif ($status === 'approved'): ?>
                                        <form method="post" action="nexus.php" class="nexus-inline" style="display:inline-flex;gap:6px;">
                                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                            <input type="hidden" name="action" value="execute">
                                            <input type="hidden" name="id" value="<?= e((string) ($plan['id'] ?? '')) ?>">
                                            <button class="nexus-btn tiny primary" type="submit"><?= nx('agent.execute') ?></button>
                                        </form>
                                    <?php else: ?>
                                        <span class="nexus-muted">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($selectedPlan !== null): ?>
            <section class="nexus-card">
                <h2><?= nx('agent.plan_title') ?> <?= e((string) ($selectedPlan['id'] ?? '')) ?></h2>
                <p class="nexus-small"><?= e((string) ($selectedPlan['domain'] ?? '—')) ?> · <?= e((string) ($selectedPlan['status'] ?? '—')) ?> · <?= e((string) ($selectedPlan['created_at'] ?? '—')) ?></p>
                <?php if (!empty($selectedPlan['note'])): ?>
                    <p class="nexus-small"><?= nx('agent.note') ?> <?= e((string) $selectedPlan['note']) ?></p>
                <?php endif; ?>
                <?php $actions = $selectedPlan['actions'] ?? []; ?>
                <?php if ($actions === []): ?>
                    <div class="nexus-empty"><?= nx('agent.empty_actions') ?></div>
                <?php else: ?>
                    <div class="nexus-table-wrap">
                        <table class="nexus-table">
                            <thead><tr><th><?= nx('col_type') ?></th><th><?= nx('col_target') ?></th><th><?= nx('col_priority') ?></th><th><?= nx('col_reason') ?></th><th><?= nx('col_approval') ?></th></tr></thead>
                            <tbody>
                            <?php foreach (array_slice($actions, 0, 100) as $action): ?>
                                <tr>
                                    <td><?= e((string) ($action['type'] ?? '')) ?></td>
                                    <td class="nexus-mono nexus-small"><?= e((string) ($action['target'] ?? '')) ?></td>
                                    <td><?= e((string) ($action['priority'] ?? '')) ?></td>
                                    <td class="nexus-small"><?= e((string) ($action['reason'] ?? '')) ?></td>
                                    <td><?= nexus_badge(nx('agent.required'), 'medium') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php elseif ($planId !== ''): ?>
            <div class="nexus-empty"><?= nx('agent.not_found') ?></div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<div class="nexus-modal" id="nexus-confirm-modal" hidden aria-hidden="true">
  <div class="nexus-modal-backdrop" data-modal-close></div>
  <div class="nexus-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="nexus-confirm-title">
    <h3 id="nexus-confirm-title" class="nexus-modal-title"><?= nx('overview.col_delete') ?></h3>
    <p class="nexus-modal-body" id="nexus-confirm-message"></p>
    <div class="nexus-modal-actions">
      <button type="button" class="nexus-btn" data-modal-close><?= nx('overview.cancel') ?></button>
      <button type="button" class="nexus-btn danger" id="nexus-confirm-yes"><?= nx('overview.col_delete') ?></button>
    </div>
  </div>
</div>
<script>
(function(){
  var modal=document.getElementById('nexus-confirm-modal');
  if(modal){
    var msg=document.getElementById('nexus-confirm-message');
    var yes=document.getElementById('nexus-confirm-yes');
    var pendingForm=null;
    var lastFocus=null;
    function openModal(form, text){
      pendingForm=form;
      lastFocus=document.activeElement;
      if(msg) msg.textContent=text || '';
      modal.hidden=false;
      modal.setAttribute('aria-hidden','false');
      document.body.style.overflow='hidden';
      if(yes) yes.focus();
    }
    function closeModal(){
      pendingForm=null;
      modal.hidden=true;
      modal.setAttribute('aria-hidden','true');
      document.body.style.overflow='';
      if(lastFocus && lastFocus.focus) lastFocus.focus();
      lastFocus=null;
    }
    document.querySelectorAll('form.nexus-delete-form[data-nexus-confirm]').forEach(function(form){
      form.addEventListener('submit', function(e){
        if(form.dataset.nexusConfirmed==='1'){ form.dataset.nexusConfirmed=''; return; }
        e.preventDefault();
        openModal(form, form.getAttribute('data-nexus-confirm') || '');
      });
    });
    modal.querySelectorAll('[data-modal-close]').forEach(function(el){
      el.addEventListener('click', closeModal);
    });
    if(yes) yes.addEventListener('click', function(){
      if(!pendingForm) return closeModal();
      var f=pendingForm;
      closeModal();
      f.dataset.nexusConfirmed='1';
      if(f.requestSubmit) f.requestSubmit(); else f.submit();
    });
    document.addEventListener('keydown', function(e){
      if(!modal.hidden && e.key==='Escape') closeModal();
    });
  }

  function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];});}
  document.querySelectorAll('[data-nexus-bubble]').forEach(function(root){
    var svg=root.querySelector('[data-bubble-svg]');
    var stage=root.querySelector('[data-bubble-stage]');
    var detail=root.querySelector('[data-bubble-detail]');
    var wrap=root.querySelector('.nexus-bubble-wrap');
    if(!svg||!stage||!detail||!wrap) return;
    var labels={}; try{ labels=JSON.parse(root.getAttribute('data-labels')||'{}'); }catch(e){}
    var scale=1, tx=0, ty=0, dragging=false, start=null;
    function apply(){ stage.setAttribute('transform','translate('+tx+' '+ty+') scale('+scale+')'); }
    function svgPoint(clientX, clientY){
      var pt=svg.createSVGPoint(); pt.x=clientX; pt.y=clientY;
      var ctm=svg.getScreenCTM();
      if(!ctm) return {x:0,y:0};
      var p=pt.matrixTransform(ctm.inverse());
      return {x:p.x,y:p.y};
    }
    function zoomAt(factor, clientX, clientY){
      var next=Math.min(4, Math.max(0.4, scale*factor));
      if(next===scale) return;
      var p = (clientX!=null && clientY!=null) ? svgPoint(clientX,clientY) : {x:480,y:210};
      var nextTx = p.x - ((p.x - tx) * (next/scale));
      var nextTy = p.y - ((p.y - ty) * (next/scale));
      tx = nextTx; ty = nextTy; scale=next;
      if(dragging && start){ start.tx=tx; start.ty=ty; }
      apply();
    }
    function setActive(node){
      root.querySelectorAll('.nexus-bubble-node.active').forEach(function(n){n.classList.remove('active');});
      if(node) node.classList.add('active');
    }
    function show(node){
      var raw=node.getAttribute('data-node')||'{}';
      var d={}; try{ d=JSON.parse(raw); }catch(e){}
      setActive(node);
      detail.innerHTML='<div class="nexus-bubble-detail-grid">'
        +'<div><span class="k">'+esc(labels.host||'Host')+'</span><div class="v nexus-mono">'+esc(d.host||'-')+'</div></div>'
        +'<div><span class="k">'+esc(labels.ip||'IP')+'</span><div class="v nexus-mono">'+esc(d.ip||'-')+'</div></div>'
        +'<div><span class="k">'+esc(labels.status||'Status')+'</span><div class="v">'+esc(d.status||'-')+'</div></div>'
        +'<div><span class="k">'+esc(labels.sources||'Sources')+'</span><div class="v">'+esc(d.sources||'-')+'</div></div>'
        +'<div><span class="k">'+esc(labels.new||'New')+'</span><div class="v">'+esc(d.new?(labels.yes||'Yes'):(labels.no||'No'))+'</div></div>'
        +'<div><span class="k">'+esc(labels.last_seen||'Last seen')+'</span><div class="v">'+esc(d.last_seen||'-')+'</div></div>'
        +'</div>';
    }
    root.querySelectorAll('.nexus-bubble-node').forEach(function(node){
      node.addEventListener('click',function(){ show(node); });
      node.addEventListener('keydown',function(e){ if(e.key==='Enter'||e.key===' '){ e.preventDefault(); show(node); } });
    });
    root.querySelectorAll('[data-bubble-zoom]').forEach(function(btn){
      btn.addEventListener('click',function(){
        var dir=btn.getAttribute('data-bubble-zoom');
        var rect=svg.getBoundingClientRect();
        zoomAt(dir==='in'?1.18:0.85, rect.left + rect.width/2, rect.top + rect.height/2);
      });
    });
    var reset=root.querySelector('[data-bubble-reset]');
    if(reset) reset.addEventListener('click',function(){ scale=1; tx=0; ty=0; apply(); setActive(null); detail.innerHTML='<div class="nexus-muted nexus-small">'+esc(labels.empty||'Click a bubble to see node details.')+'</div>'; });
    wrap.addEventListener('wheel',function(e){
      e.preventDefault();
      zoomAt(e.deltaY < 0 ? 1.12 : 0.9, e.clientX, e.clientY);
    }, {passive:false});
    wrap.addEventListener('pointerdown',function(e){
      if(e.target.closest('.nexus-bubble-node')) return;
      dragging=true; wrap.classList.add('dragging');
      var p=svgPoint(e.clientX,e.clientY);
      start={x:p.x,y:p.y,tx:tx,ty:ty}; wrap.setPointerCapture(e.pointerId);
    });
    wrap.addEventListener('pointermove',function(e){
      if(!dragging||!start) return;
      var p=svgPoint(e.clientX,e.clientY);
      tx=start.tx + (p.x-start.x);
      ty=start.ty + (p.y-start.y);
      apply();
    });
    function endDrag(e){ dragging=false; start=null; wrap.classList.remove('dragging'); }
    wrap.addEventListener('pointerup',endDrag);
    wrap.addEventListener('pointerleave',endDrag);
    wrap.addEventListener('pointercancel',endDrag);
  });
})();
</script>
<?php layout_footer(); ?>