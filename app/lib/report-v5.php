<?php
declare(strict_types=1);
require_once __DIR__ . '/csp.php';

// Model tampilan read-only + renderer untuk laporan bersama bergaya asal.
// Markup dan nama class sengaja meniru v5 asal agar kloning
// tampil dan berperilaku seperti halaman rujukan (baris field, tombol salin,
// blok data, grid key/value untuk objek "extra" fingerprint).

function report_v5_columns(): array
{
    return [
        'uri'            => t('report.url'),
        'origin'         => t('report.origin'),
        'ip'             => t('report.ip'),
        'referer'        => t('report.referer'),
        'payload'        => t('report.payload'),
        'useragent'      => t('report.user_agent'),
        'cookies'        => t('report.cookies'),
        'dom'            => t('report.dom'),
        'localstorage'   => t('report.local_storage'),
        'sessionstorage' => t('report.session_storage'),
        'csp'            => t('report.csp'),
        'headers'          => t('report.headers'),
        'screenshot'     => t('report.screenshot'),
        'created_at'     => t('report.captured'),
        'extra'          => t('report.extra'),
    ];
}

function report_v5_allowed_columns(): array
{
    return array_keys(report_v5_columns());
}

// Share lama memakai nama kolom pendek kloning. Petakan ke nama asal
// agar tautan lama tetap berfungsi.
function report_v5_map_column(string $column): string
{
    $map = [
        'url' => 'uri',
        'ua'  => 'useragent',
        'ls'  => 'localstorage',
        'ss'  => 'sessionstorage',
    ];
    return $map[$column] ?? $column;
}

function report_v5_normalize_columns(array $columns): array
{
    $allowed = report_v5_allowed_columns();
    $out = [];
    foreach ($columns as $column) {
        $column = report_v5_map_column((string) $column);
        if (in_array($column, $allowed, true) && !in_array($column, $out, true)) {
            $out[] = $column;
        }
    }
    return $out;
}

function report_v5_origin(string $url): string
{
    $p = parse_url($url);
    if ($p === false) {
        return '-';
    }
    if (empty($p['scheme'])) {
        return $p['host'] ?? '-';
    }
    $scheme = (string) $p['scheme'];
    $host = (string) ($p['host'] ?? '');
    if ($host === '') {
        return $scheme . '://';
    }
    $port = isset($p['port']) ? ':' . (int) $p['port'] : '';
    return $scheme . '://' . $host . $port;
}

function report_v5_is_legacy(array $report): bool
{
    if (!array_key_exists('extra', $report) || $report['extra'] === null) {
        return true;
    }

    $raw = $report['extra'];
    if (is_array($raw)) {
        return $raw === [];
    }

    $raw = trim((string) $raw);
    if ($raw === '' || $raw === '{}' || $raw === '[]') {
        return true;
    }

    $decoded = json_decode($raw, true);
    return !is_array($decoded) || $decoded === [];
}

function report_v5_payload(array $report): string
{
    if (!empty($report['payload'])) {
        return (string) $report['payload'];
    }
    $pid = (string) ($report['pid'] ?? '');
    if ($pid === '') {
        return '-';
    }
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . $host . '/p.php?slug=' . rawurlencode($pid);
}

function report_v5_normalize(array $report): array
{
    $rawExtra = $report['extra'] ?? '';
    if (is_array($rawExtra)) {
        $extra = $rawExtra;
    } else {
        $extra = json_decode((string) $rawExtra, true);
        if (!is_array($extra)) {
            $extra = [];
        }
    }

    // Fallback for old reports that only kept flat top-level values.
    if ($extra === []) {
        $flat = [];
        foreach (['platform', 'language', 'vendor', 'screen', 'viewport', 'capabilities', 'hardware', 'browser', 'webglFingerprint', 'canvasFingerprint', 'fonts'] as $key) {
            if (array_key_exists($key, $report)) {
                $flat[$key] = $report[$key];
            }
        }
        if ($flat !== []) {
            $extra = $flat;
        }
    }

    // Legacy screen was stored as "WIDTHxHEIGHT".
    if (isset($extra['screen']) && is_string($extra['screen'])) {
        if (preg_match('/(\d+)\s*[x×]\s*(\d+)/', $extra['screen'], $m)) {
            $extra['screen'] = [
                'width'  => (int) $m[1],
                'height' => (int) $m[2],
            ];
        }
    }

    $created = isset($report['created_at']) ? (int) $report['created_at'] : strtotime((string) ($report['at'] ?? ''));
    if ($created === false) {
        $created = time();
    }

    $url = (string) ($report['url'] ?? '');
    $origin = isset($report['origin']) && (string) $report['origin'] !== '' ? (string) $report['origin'] : report_v5_origin($url);

    return [
        'uri'            => $url,
        'ip'             => (string) ($report['ip'] ?? ''),
        'origin'         => $origin,
        'referer'        => (string) ($report['referer'] ?? ''),
        'payload'        => report_v5_payload($report),
        'useragent'      => (string) ($report['ua'] ?? ''),
        'cookies'        => (string) ($report['cookies'] ?? ''),
        'dom'            => (string) ($report['dom'] ?? ''),
        'localstorage'   => (string) ($report['ls'] ?? ''),
        'sessionstorage' => (string) ($report['ss'] ?? ''),
        'csp'            => (string) ($report['csp'] ?? ''),
        'headers'          => csp_format_headers($report['headers'] ?? ''),
        'screenshot'     => $report['screenshot'] ?? null,
        'created_at'     => $created,
        'extra'          => $extra,
    ];
}

function report_v5_browser(string $ua): array
{
    $ua = (string) $ua;
    $name = '';
    $version = '';

    if (preg_match('/Edg\/(\d+)/', $ua, $m)) {
        $name = 'Edge';
        $version = $m[1];
    } elseif (preg_match('/OPR\/(\d+)/', $ua, $m)) {
        $name = 'Opera';
        $version = $m[1];
    } elseif (preg_match('/Firefox\/(\d+)/', $ua, $m)) {
        $name = 'Firefox';
        $version = $m[1];
    } elseif (preg_match('/Chrome\/(\d+)/', $ua, $m)) {
        $name = 'Chrome';
        $version = $m[1];
    } elseif (preg_match('/Version\/(\d+).*Safari/', $ua, $m)) {
        $name = 'Safari';
        $version = $m[1];
    } elseif (preg_match('/MSIE |Trident/', $ua)) {
        $name = 'Internet Explorer';
    }

    $os = '';
    if (preg_match('/iPhone|iPad|iPod/', $ua)) {
        $os = 'iOS';
    } elseif (preg_match('/Android/', $ua)) {
        $os = 'Android';
    } elseif (preg_match('/Windows/', $ua)) {
        $os = 'Windows';
    } elseif (preg_match('/Mac OS X|Macintosh/', $ua)) {
        $os = 'macOS';
    } elseif (preg_match('/CrOS/', $ua)) {
        $os = 'ChromeOS';
    } elseif (preg_match('/Linux/', $ua)) {
        $os = 'Linux';
    }

    return [
        'name'    => $name !== '' ? $name : t('report.unknown'),
        'version' => $version,
        'os'      => $os,
    ];
}

function report_v5_format_time(int $unix): string
{
    if ($unix <= 0) {
        return '-';
    }
    if (lang_current() === 'id') {
        $months = [
            'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
            'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
        ];
        return $months[(int) date('n', $unix) - 1] . ' ' . (int) date('j', $unix)
            . ', ' . (int) date('Y', $unix) . ', ' . date('H:i:s', $unix);
    }
    return date('M j, Y, g:i:s A', $unix);
}

function report_v5_relative_time(int $unix): string
{
    if ($unix <= 0) {
        return '';
    }
    $secs = max(0, time() - $unix);
    if (lang_current() === 'id') {
        if ($secs < 5) return 'baru saja';
        if ($secs < 60) return $secs . ' detik lalu';
        $mins = intdiv($secs, 60);
        if ($mins < 60) return $mins . ' menit lalu';
        $hrs = intdiv($mins, 60);
        if ($hrs < 24) return $hrs . ' jam lalu';
        $days = intdiv($hrs, 24);
        if ($days < 30) return $days . ' hari lalu';
        $months = intdiv($days, 30);
        if ($months < 12) return $months . ' bulan lalu';
        return intdiv($months, 12) . ' tahun lalu';
    }
    if ($secs < 5) return 'just now';
    if ($secs < 60) return $secs . 's ago';
    $mins = intdiv($secs, 60);
    if ($mins < 60) return $mins . 'm ago';
    $hrs = intdiv($mins, 60);
    if ($hrs < 24) return $hrs . 'h ago';
    $days = intdiv($hrs, 24);
    if ($days < 30) return $days . 'd ago';
    $months = intdiv($days, 30);
    if ($months < 12) return $months . 'mo ago';
    return intdiv($months, 12) . 'y ago';
}

function report_v5_copy_button(string $targetId, string $label = ''): string
{
    if ($label === '') {
        $label = t('report.copy');
    }
    $label = e($label);
    return '<button class="copyfield__btn" type="button" data-copy data-target="#' . e($targetId)
        . '" aria-label="' . e(t('report.copy') . ' ' . $label) . '">'
        . '<svg class="i-copy" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"></rect><path d="M5 15V5a2 2 0 0 1 2-2h8" stroke-linecap="round"></path></svg>'
        . '<svg class="i-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="m5 13 4 4 10-10" stroke-linecap="round" stroke-linejoin="round"></path></svg>'
        . '</button>';
}

function report_v5_info_row(string $label, string $value, string $id, string $suffix = '', bool $mono = true): string
{
    $value = e($value);
    $suffix = e($suffix);
    $valueClass = $mono ? 'frow__val mono' : 'frow__val';
    $suffixHtml = $suffix !== '' ? ' <span class="frow__sub">' . $suffix . '</span>' : '';

    return '<div class="frow">'
        . '<div class="frow__k">' . e($label) . '</div>'
        . '<div class="frow__v frow__v--inline">'
        . '<span class="frow__valwrap"><span class="' . $valueClass . '" id="' . e($id) . '">' . $value . '</span>' . $suffixHtml . '</span>'
        . report_v5_copy_button($id, $label)
        . '</div>'
        . '</div>';
}

function report_v5_block(string $label, string $text, string $id): string
{
    $text = e($text);
    $empty = ($text === '' || $text === 'null');
    $body = $empty
        ? '<div class="datablk__body datablk__body--empty" id="' . e($id) . '">' . e(t('report.nothing_captured')) . '</div>'
        : '<div class="datablk__body mono" id="' . e($id) . '" tabindex="0">' . $text . '</div>';

    return '<div class="frow frow--block">'
        . '<div class="field--copy">'
        . '<div class="field--copy__head"><span class="field-label">' . e($label) . '</span>'
        . '<span class="field--copy__actions">' . report_v5_copy_button($id, $label) . '</span>'
        . '</div>'
        . '<div class="datablk">' . $body . '</div>'
        . '</div>'
        . '</div>';
}

function report_v5_scalar_string($value): string
{
    if ($value === null) return 'null';
    if (is_bool($value)) return $value ? 'true' : 'false';
    if (is_scalar($value)) return (string) $value;
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function report_v5_kv_cell(string $key, string $value): string
{
    return '<div class="kv"><div class="kv__k">' . e($key) . '</div>'
        . '<div class="kv__v mono">' . e($value) . '</div></div>';
}

function report_v5_kv_cells(array $data, string $prefix = '', int $depth = 1): string
{
    $out = '';
    foreach ($data as $key => $value) {
        $key = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        if (is_array($value)) {
            if ($depth >= 3) {
                $out .= report_v5_kv_cell($key, (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $out .= report_v5_kv_cells($value, $key, $depth + 1);
            }
        } else {
            $out .= report_v5_kv_cell($key, report_v5_scalar_string($value));
        }
    }
    return $out;
}

function report_v5_extra_row(string $key, $value): string
{
    return '<div class="frow frow--custom">'
        . '<div class="frow__k">' . e($key) . '</div>'
        . '<div class="frow__v"><span class="mono">' . e(report_v5_scalar_string($value)) . '</span></div>'
        . '</div>';
}

function report_v5_extra_block(string $key, array $value, string $id): string
{
    $json = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $cells = report_v5_kv_cells($value);
    $label = match ($key) {
        'enhanced' => lang_current() === 'id' ? 'Metadata permintaan' : 'Request metadata',
        'platformInfo' => lang_current() === 'id' ? 'Informasi platform' : 'Platform information',
        'securityScan' => lang_current() === 'id' ? 'Pemindaian keamanan' : 'Security scan',
        'cspPolicies' => 'CSP policies',
        'cspViolations' => 'CSP violations',
        'webglFingerprint' => 'WebGL fingerprint',
        'canvasFingerprint' => 'Canvas fingerprint',
        'thirdPartyResources' => lang_current() === 'id' ? 'Sumber pihak ketiga' : 'Third-party resources',
        default => strtoupper($key),
    };

    return '<div class="frow frow--block">'
        . '<div class="field--copy">'
        . '<div class="field--copy__head"><span class="field-label">' . e($label) . '</span>'
        . '<span class="field--copy__actions">' . report_v5_copy_button($id, $key) . '</span>'
        . '</div>'
        . '<textarea id="' . e($id) . '" readonly hidden>' . e($json) . '</textarea>'
        . '<div class="kvgrid">' . $cells . '</div>'
        . '</div>'
        . '</div>';
}

function report_v5_extra(array $extra, string $prefix): string
{
    $out = '';
    $i = 0;
    foreach ($extra as $key => $value) {
        $i++;
        $key = (string) $key;
        $id = $prefix . '-' . $i;
        if (is_array($value)) {
            $out .= report_v5_extra_block($key, $value, $id);
        } else {
            $out .= report_v5_extra_row($key, $value);
        }
    }
    return $out;
}

function report_v5_screenshot(string $src, string $id): string
{
    $src = trim($src);
    $looksImage = preg_match('#^data:image/(png|jpe?g|gif|webp|bmp|svg\+xml);base64,[a-z0-9+/=\s]+$#i', $src)
        || preg_match('#^https?://#i', $src);

    if (!$looksImage) {
        return report_v5_block(t('report.screenshot'), $src, $id);
    }

    return '<div class="frow frow--block">'
        . '<div class="field--copy">'
        . '<div class="field--copy__head"><span class="field-label">' . e(t('report.screenshot')) . '</span>'
        . '<span class="field--copy__actions">' . report_v5_copy_button($id, t('report.screenshot')) . '</span>'
        . '</div>'
        . '<div class="data-image-wrap">'
        . '<figure class="data-image"><img src="' . e($src) . '" alt="' . e(t('report.screenshot_alt')) . '" loading="lazy"></figure>'
        . '<code class="mono data-image__raw" id="' . e($id) . '" hidden>' . e($src) . '</code>'
        . '</div>'
        . '</div>'
        . '</div>';
}

function report_v5_render_card(array $report, array $columns, string $title, string $chip): string
{
    static $seq = 0;
    $seq++;
    $idBase = 'v5' . $seq;
    $has = array_fill_keys($columns, true);
    $rows = '';

    if (isset($has['uri'])) {
        $rows .= report_v5_info_row(t('report.url'), (string) ($report['uri'] ?? '-'), $idBase . '-url', '', true);
    }
    if (isset($has['origin'])) {
        $rows .= report_v5_info_row(t('report.origin'), (string) ($report['origin'] ?? '-'), $idBase . '-origin', '', true);
    }
    if (isset($has['ip'])) {
        $rows .= report_v5_info_row(t('report.ip'), (string) ($report['ip'] ?? '-'), $idBase . '-ip', '', true);
    }
    if (isset($has['referer'])) {
        $rows .= report_v5_info_row(t('report.referer'), (string) ($report['referer'] ?? '-'), $idBase . '-referer', '', true);
    }
    if (isset($has['useragent'])) {
        $browser = report_v5_browser((string) ($report['useragent'] ?? ''));
        $label = $browser['name'] . ($browser['version'] !== '' ? ' ' . $browser['version'] : '');
        $rows .= report_v5_info_row(t('report.browser'), $label, $idBase . '-browser', $browser['os'], false);
        $rows .= report_v5_info_row(t('report.user_agent'), (string) ($report['useragent'] ?? '-'), $idBase . '-ua', '', true);
    }

    if (isset($has['cookies'])) {
        $rows .= report_v5_block(t('report.cookies'), (string) ($report['cookies'] ?? ''), $idBase . '-cookies');
    }
    if (isset($has['localstorage'])) {
        $rows .= report_v5_block(t('report.local_storage'), (string) ($report['localstorage'] ?? ''), $idBase . '-ls');
    }
    if (isset($has['sessionstorage'])) {
        $rows .= report_v5_block(t('report.session_storage'), (string) ($report['sessionstorage'] ?? ''), $idBase . '-ss');
    }
    if (isset($has['dom'])) {
        $rows .= report_v5_block(t('report.dom'), (string) ($report['dom'] ?? ''), $idBase . '-dom');
    }
    if (isset($has['csp'])) {
        $csp = trim((string) ($report['csp'] ?? ''));
        if ($csp !== '' && strtolower($csp) !== 'not collected') {
            $rows .= report_v5_block(t('report.csp'), $csp, $idBase . '-csp');
        }
    }
    if (isset($has['headers'])) {
        $headers = trim((string) ($report['headers'] ?? ''));
        if ($headers !== '') {
            $rows .= report_v5_block(t('report.headers'), $headers, $idBase . '-headers');
        }
    }
    if (isset($has['screenshot']) && !empty($report['screenshot'])) {
        $rows .= report_v5_screenshot((string) ($report['screenshot'] ?? ''), $idBase . '-screenshot');
    }
    if (isset($has['extra'])) {
        $extra = $report['extra'] ?? [];
        if (is_array($extra) && $extra !== []) {
            $rows .= report_v5_extra($extra, $idBase . '-extra');
        }
    }
    if (isset($has['created_at'])) {
        $created = (int) ($report['created_at'] ?? 0);
        $rows .= report_v5_info_row(
            t('report.captured'),
            report_v5_format_time($created),
            $idBase . '-at',
            report_v5_relative_time($created),
            false
        );
    }

    if ($rows === '') {
        $rows = '<p class="field-hint">' . e(t('report.empty_share')) . '</p>';
    }

    return '<div class="card">'
        . '<div class="card__head freport__head">'
        . '<h2 class="card__title">' . e($title) . '</h2>'
        . '<span class="chip-id" title="' . e($chip) . '">' . e($chip) . '</span>'
        . '</div>'
        . '<div class="freport">' . $rows . '</div>'
        . '</div>';
}

function report_v5_json(array $report, array $columns): array
{
    $out = ['columns' => array_values($columns), 'report' => []];
    foreach ($columns as $column) {
        if ($column === 'extra') {
            $out['report']['extra'] = $report['extra'] ?? [];
        } elseif ($column === 'screenshot') {
            $out['report']['screenshot'] = $report['screenshot'] ?? null;
        } else {
            $out['report'][$column] = $report[$column] ?? null;
        }
    }
    if (isset($out['report']['extra']) && is_string($out['report']['extra'])) {
        $decoded = json_decode($out['report']['extra'], true);
        if (is_array($decoded)) {
            $out['report']['extra'] = $decoded;
        }
    }
    return ['success' => true, 'data' => $out];
}