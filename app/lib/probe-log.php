<?php
declare(strict_types=1);

require_once __DIR__ . '/filters.php';
require_once __DIR__ . '/payload-config.php';
require_once __DIR__ . '/report_access.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/request.php';

// Batasi laju probe per sumber supaya endpoint publik tidak bisa
// menumbuhkan reports.json tanpa batas. true = kena batas.
// Satu file per bucket supaya window yang berbeda tidak saling memangkas.
function probe_rate_limited(string $bucket, string $key, int $max, int $window): bool
{
    $file = DATA_DIR . '/.' . preg_replace('/[^a-z0-9_-]/i', '', $bucket) . '_rate.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }
    $now = time();
    $data = json_decode((string) stream_get_contents($fp), true);
    $data = is_array($data) ? $data : [];
    foreach ($data as $k => $times) {
        $times = array_values(array_filter(
            is_array($times) ? $times : [],
            static fn ($t): bool => is_int($t) && $t > $now - $window
        ));
        if ($times === []) {
            unset($data[$k]);
        } else {
            $data[$k] = $times;
        }
    }
    if (count($data) > 2000) {
        $data = array_slice($data, -2000, null, true);
    }
    $limited = count($data[$key] ?? []) >= $max;
    if (!$limited) {
        $data[$key][] = $now;
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string) json_encode($data));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $limited;
}

// Simpan satu laporan ringan untuk probe GET/HEAD (image/svg/details/no-JS).
// Ini dipakai p.php saat diberi kind=image|svg|details|html|probe, dan bisa
// juga dipakai langsung oleh callback yang hanya melakukan request GET.
function probe_log(array $payload, array $params, array $server): ?array
{
    if (racoon_killswitch_enabled()) {
        return null;
    }

    $pid = (string) ($payload['slug'] ?? '');
    if ($pid === '') {
        return null;
    }

    $referer = (string) ($server['HTTP_REFERER'] ?? '');
    $url = trim((string) ($params['url'] ?? ''));
    if ($url === '') {
        $url = $referer !== '' ? $referer : (string) ($server['REQUEST_URI'] ?? '');
    }
    if (mb_strlen($url) > 2000) {
        $url = mb_substr($url, 0, 2000);
    }

    $origin = (string) (parse_url($url, PHP_URL_HOST) ?: parse_url($referer, PHP_URL_HOST) ?: '');
    $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : ['allow' => [], 'deny' => []];
    if (!racoon_origin_allowed($filters, $origin)) {
        return null;
    }

    $kind = substr((string) ($params['kind'] ?? ($payload['kind'] ?? 'probe')), 0, 40);
    $probe = substr((string) ($params['probe'] ?? ''), 0, 80);
    $test = preg_replace('/[^a-z0-9_-]/i', '', substr((string) ($params['test'] ?? ''), 0, 80)) ?: '';
    $title = substr((string) ($params['title'] ?? ''), 0, 300);
    $csp = substr((string) ($params['csp'] ?? ''), 0, 2000);

    // Probe identik dalam window singkat cukup dicatat sekali, dan tiap
    // sumber dibatasi supaya reports.json tidak bisa ditumbuhkan tanpa batas.
    $clientIp = client_ip($server);
    $fingerprint = hash('sha256', (string) json_encode([
        $pid, $clientIp, $kind, $probe, $test, $url, $title, $csp,
        (string) ($params['d'] ?? ''), (string) ($params['bid'] ?? ''),
    ]));
    if (probe_rate_limited('probe_dedupe', $fingerprint, 1, 60)
        || probe_rate_limited('probe', $pid . '|' . $clientIp, 60, 300)) {
        return null;
    }

    $headers = [
        'referer' => !empty($collectCfg['referer']) && $referer !== '' ? mb_substr($referer, 0, 2000) : '',
        'host' => (string) ($server['HTTP_HOST'] ?? ''),
        'user_agent' => !empty($collectCfg['ua']) ? (string) ($server['HTTP_USER_AGENT'] ?? '') : '',
        'accept' => (string) ($server['HTTP_ACCEPT'] ?? ''),
        'x_forwarded_for' => (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''),
        'x_racoon_original_host' => (string) ($server['HTTP_X_RACOON_ORIGINAL_HOST'] ?? ''),
    ];

    $collectCfg = payload_config($payload)['collect'];

    $extra = [
        'kind' => $kind,
        'probe' => $probe,
        'bid' => preg_replace('/[^a-z0-9_-]/i', '', substr((string) ($params['bid'] ?? ''), 0, 32)),
        'd' => substr((string) ($params['d'] ?? ''), 0, 2000),
        'test' => $test,
        'url' => !empty($collectCfg['url']) ? $url : '',
        'source' => 'probe',
    ];

    $ownerInfo = report_owner_for_payload($payload);

    $report = [
        'id'          => bin2hex(random_bytes(8)),
        'pid'         => $pid,
        'owner_id'    => $ownerInfo['owner_id'],
        'url'         => !empty($collectCfg['url']) ? $url : '',
        'origin'      => !empty($collectCfg['url']) ? $origin : '',
        'referer'     => !empty($collectCfg['referer']) ? mb_substr($referer, 0, 2000) : '',
        'ua'          => !empty($collectCfg['ua']) ? mb_substr((string) ($server['HTTP_USER_AGENT'] ?? ''), 0, 1000) : '',
        'ip'          => !empty($collectCfg['ip']) ? client_ip($server) : '',
        'at'          => date('c'),
        'created_at'  => time(),
        'title'       => $title,
        'dom'         => '',
        'ls'          => '{}',
        'ss'          => '{}',
        'cookies'     => '',
        'screen'      => '',
        'csp'         => !empty($collectCfg['csp']) ? $csp : '',
        'headers'     => json_encode($headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'extra'       => json_encode($extra, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'screenshot'  => null,
        'spider'      => false,
        'persistent'  => false,
        'kind'        => $kind,
        'probe'       => $probe,
        'test'        => $test,
    ];

    reports_store()->add($report);
    return $report;
}