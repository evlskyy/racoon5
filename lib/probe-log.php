<?php
declare(strict_types=1);

require_once __DIR__ . '/filters.php';
require_once __DIR__ . '/payload-config.php';
require_once __DIR__ . '/report_access.php';

// Simpan satu laporan ringan untuk probe GET/HEAD (image/svg/details/no-JS).
// Ini dipakai p.php saat diberi kind=image|svg|details|html|probe, dan bisa
// juga dipakai langsung oleh callback yang hanya melakukan request GET.
function probe_log(array $payload, array $params, array $server): ?array
{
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
        'ip'          => !empty($collectCfg['ip']) ? (string) ($server['HTTP_CF_CONNECTING_IP'] ?? ($server['REMOTE_ADDR'] ?? '')) : '',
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