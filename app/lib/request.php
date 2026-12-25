<?php
declare(strict_types=1);

// Helper request: alamat IP klien dan gerbang host panel.
// Berdiri sendiri (tanpa config.php) supaya aman dipakai lib mana pun.

// Percayai header proxy (CF-Connecting-IP / X-Forwarded-For) HANYA bila
// instalasi ini memang di belakang proxy yang kamu kendalikan. Default: mati.
function trust_proxy(): bool
{
    return filter_var(getenv('TRUST_PROXY') ?: 'false', FILTER_VALIDATE_BOOLEAN);
}

function client_ip(?array $server = null): string
{
    $server ??= $_SERVER;
    $remote = (string) ($server['REMOTE_ADDR'] ?? '');
    $loopback = in_array($remote, ['127.0.0.1', '::1', 'localhost'], true);

    // The public collector path is cloudflared -> skyProxy (127.0.0.1) -> this
    // Apache, so REMOTE_ADDR is the loopback proxy and the real visitor is in
    // CF-Connecting-IP. Trust those headers only from the loopback proxy (or
    // when explicitly enabled); never from a direct public peer.
    if ($loopback || trust_proxy()) {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR'] as $key) {
            $raw = trim((string) ($server[$key] ?? ''));
            if ($raw === '') {
                continue;
            }
            // X-Forwarded-For can be a list; take the first hop that is a
            // valid IP. CF-Connecting-IP is a single address.
            foreach (explode(',', $raw) as $candidate) {
                $candidate = trim($candidate);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
        }
    }
    return $remote;
}

function panel_host(): string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = (string) preg_replace('/:\d+$/', '', $host);
    return trim($host, '[]');
}

// Host panel yang diizinkan: localhost selalu boleh, ditambah PANEL_DOMAINS,
// DOMAIN, dan host APP_URL. Bila belum ada host nyata yang dikonfigurasi,
// gerbang dimatikan (tanpa daftar host, semua host diterima).
function panel_host_allowed(): bool
{
    $host = panel_host();
    if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        return true;
    }

    $sources = [
        getenv('PANEL_DOMAINS') ?: '',
        getenv('DOMAIN') ?: '',
        getenv('APP_URL') ?: '',
    ];
    $allowed = [];
    foreach ($sources as $source) {
        foreach (preg_split('/[,\s]+/', trim((string) $source)) ?: [] as $item) {
            $item = strtolower(trim($item));
            if ($item === '') {
                continue;
            }
            $item = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $item);
            $item = (string) preg_replace('#/.*$#', '', $item);
            $item = (string) preg_replace('/:\d+$/', '', $item);
            $item = trim($item, '[]');
            if ($item !== '') {
                $allowed[] = $item;
            }
        }
    }
    $allowed = array_values(array_unique($allowed));
    if ($allowed === []) {
        return true;
    }
    foreach ($allowed as $domain) {
        if ($host === $domain || str_ends_with($host, '.' . $domain)) {
            return true;
        }
    }
    return false;
}

// Halaman panel tidak boleh dilayani dari host asing (mis. bila tunnel salah
// rute). Balas 404 generik agar keberadaan panel tidak terbongkar.
function panel_guard(): void
{
    if (panel_host_allowed()) {
        return;
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Panel unavailable';
    exit;
}
