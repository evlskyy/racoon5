<?php
declare(strict_types=1);

require_once __DIR__ . '/api_scope.php';
require_once __DIR__ . '/session-queue.php';

/**
 * Validasi ipport proxy (host atau IP + port). Mengembalikan null bila tidak valid.
 */
function api_console_ipport(?string $ipport): ?string
{
    $ipport = trim((string) $ipport);
    if (!preg_match('/^(\[[0-9a-fA-F:]+\]|[\w.\-]+):\d{1,5}$/', $ipport)) {
        return null;
    }
    return $ipport;
}

/**
 * Perintah console yang diantrikan saat proxy diminta.
 * Namespace rac_*: rac_soc(host:port, passorigin[, secret]) dan kunci
 * auto-reconnect racProxy. Secret diambil dari RACOON_PR_WS_SECRET (env yang
 * sama dengan racProxy) supaya operator tidak mengetiknya manual.
 *
 * @return list<string>
 */
function api_console_proxy_commands(string $ipport, bool $passorigin, bool $autoreconnect): array
{
    $secret = (string) (getenv('RACOON_PR_WS_SECRET') ?: '');
    $args = json_encode($ipport) . ", '" . ($passorigin ? '1' : '0') . "'";
    if ($secret !== '') {
        $args .= ', ' . json_encode($secret);
    }
    $commands = ['rac_soc(' . $args . ')'];
    if ($autoreconnect) {
        $commands[] = "localStorage.setItem('racProxy', " . json_encode($ipport) . ');';
        if ($secret !== '') {
            $commands[] = "localStorage.setItem('racProxySecret', " . json_encode($secret) . ');';
        }
    }
    return $commands;
}

/**
 * Perintah console untuk menghentikan mode persisten.
 *
 * @return list<string>
 */
function api_console_kill_commands(): array
{
    return ['rac_stop()'];
}

/**
 * Laporan milik user (atau semua untuk admin) yang cocok dengan client id,
 * opsional disaring origin dan slug payload. Terbaru lebih dulu.
 */
function api_sessions_for_client(array $user, string $clientId, array $reports, ?string $origin = null, ?string $payload = null): array
{
    $out = [];
    foreach (api_reports_for_user($user, $reports) as $report) {
        if ((string) ($report['bid'] ?? '') !== $clientId) {
            continue;
        }
        if ($origin !== null && $origin !== '' && strcasecmp((string) ($report['origin'] ?? ''), $origin) !== 0) {
            continue;
        }
        if ($payload !== null && $payload !== '' && (string) ($report['pid'] ?? '') !== $payload) {
            continue;
        }
        $out[] = $report;
    }
    usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
    return $out;
}

/**
 * Ringkas laporan menjadi satu baris per (origin, payload) untuk client id.
 * id = client id (bid), karena antrian console racoon berkunci bid.
 */
function api_session_rows(array $reports, string $clientId, array $queue): array
{
    $rows = [];
    foreach ($reports as $report) {
        $origin = (string) ($report['origin'] ?? '');
        $payload = (string) ($report['pid'] ?? '');
        $key = $origin . '|' . $payload;
        if (isset($rows[$key])) {
            continue;
        }
        $rows[$key] = [
            'id' => $clientId,
            'client_id' => $clientId,
            'origin' => $origin,
            'payload' => $payload,
            'url' => (string) ($report['url'] ?? ''),
            'at' => (string) ($report['at'] ?? ''),
            'live' => !empty($queue['last_seen']) && time() - (int) $queue['last_seen'] < 35,
        ];
    }
    usort($rows, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));
    return array_values($rows);
}
