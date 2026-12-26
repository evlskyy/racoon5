<?php
declare(strict_types=1);

/**
 * Helper for the SkyProxy panel (proxy.php).
 *
 * The panel never stores proxy credentials in HTML. Requests are executed with
 * curl through a temporary 0600 curl config, so the proxy password does not end
 * up in the process list or in browser history.
 */

if (!defined('DATA_DIR')) {
    define('DATA_DIR', __DIR__ . '/../../../racoon-data');
}

const PROXY_TEST_MAX_BODY = 262144;      // 256 KB
const PROXY_MAX_RESPONSE = 2097152;      // 2 MB kept in memory

function proxy_config_path(string $instance = 'lab'): string
{
    if ($instance === 'public') {
        return __DIR__ . '/../../proxy/skyProxy_racoon.json';
    }

    $env = getenv('SKYPROXY_CONFIG');
    if (is_string($env) && $env !== '') {
        return $env;
    }

    $candidates = [
        __DIR__ . '/../../proxy/skyProxy-lab.local.json',
        __DIR__ . '/../../proxy/skyProxy-lab.json',
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) {
            return $path;
        }
    }

    return '';
}

function proxy_config(string $instance = 'lab'): ?array
{
    static $cache = [];
    if (array_key_exists($instance, $cache)) {
        return $cache[$instance];
    }

    $path = proxy_config_path($instance);
    if ($path === '' || !is_readable($path)) {
        $cache[$instance] = null;
        return null;
    }

    $raw = file_get_contents($path);
    if ($raw === false) {
        $cache[$instance] = null;
        return null;
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        $cache[$instance] = null;
        return null;
    }

    $cache[$instance] = $data;
    return $data;
}

function proxy_listen_port(array $config): int
{
    $listen = $config['listen'] ?? [];
    if (!is_array($listen)) {
        return 0;
    }
    return (int) ($listen['port'] ?? 0);
}

function proxy_listen_host(array $config): string
{
    $listen = $config['listen'] ?? [];
    if (!is_array($listen)) {
        return '127.0.0.1';
    }
    $host = (string) ($listen['host'] ?? '127.0.0.1');
    return $host === '' ? '127.0.0.1' : $host;
}

function proxy_auth(array $config): array
{
    $auth = $config['auth'] ?? [];
    if (!is_array($auth)) {
        $auth = [];
    }

    return [
        'username' => (string) ($auth['username'] ?? ''),
        'password' => (string) ($auth['password'] ?? ''),
    ];
}

function curl_config_escape(string $value): string
{
    return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
}

/**
 * Execute one HTTP(S) request through the local SkyProxy.
 *
 * @return array{ok:bool,http_code:int,status_line:string,headers:array<string,string>,body:string,body_truncated:bool,time_total:float,size_download:int,content_type:string,cache:?string,error:string}
 */
function proxy_curl(
    string $url,
    string $method,
    array $headers,
    ?string $body,
    array $auth,
    int $port,
    int $timeout = 15
): array {
    $empty = [
        'ok' => false,
        'http_code' => 0,
        'status_line' => '',
        'headers' => [],
        'body' => '',
        'body_truncated' => false,
        'time_total' => 0.0,
        'size_download' => 0,
        'content_type' => '',
        'cache' => null,
        'error' => '',
    ];

    if ($port <= 0) {
        $empty['error'] = 'proxy port invalid';
        return $empty;
    }

    $cfg = tempnam(sys_get_temp_dir(), 'skyproxy-curl-');
    $hdr = tempnam(sys_get_temp_dir(), 'skyproxy-hdr-');
    $out = tempnam(sys_get_temp_dir(), 'skyproxy-out-');
    $req = null;

    if ($cfg === false || $hdr === false || $out === false) {
        foreach ([$cfg, $hdr, $out] as $tmp) {
            if (is_string($tmp) && $tmp !== '') {
                @unlink($tmp);
            }
        }
        $empty['error'] = 'tidak bisa membuat file sementara';
        return $empty;
    }

    @chmod($cfg, 0600);

    $host = proxy_listen_host_from_port($port);
    $config = "proxy = \"http://{$host}:{$port}\"\n";
    if (($auth['username'] ?? '') !== '' || ($auth['password'] ?? '') !== '') {
        // Send the proxy secret as Proxy-Authorization (`proxy-user`); `user`
        // would forward it to the target as an origin Authorization header.
        $config .= 'proxy-user = "' . curl_config_escape((string) ($auth['username'] ?? '')) . ':'
            . curl_config_escape((string) ($auth['password'] ?? '')) . "\"\n";
    }
    if (file_put_contents($cfg, $config) === false) {
        @unlink($cfg);
        @unlink($hdr);
        @unlink($out);
        $empty['error'] = 'tidak bisa menulis config curl';
        return $empty;
    }

    if ($body !== null && $body !== '') {
        $req = tempnam(sys_get_temp_dir(), 'skyproxy-req-');
        if ($req === false || file_put_contents($req, $body) === false) {
            @unlink($cfg);
            @unlink($hdr);
            @unlink($out);
            if (is_string($req) && $req !== '') {
                @unlink($req);
            }
            $empty['error'] = 'tidak bisa menulis body request';
            return $empty;
        }
        @chmod($req, 0600);
    }

    $args = [
        'curl',
        '-sS',
        '-K', $cfg,
        '-X', $method,
        '-D', $hdr,
        '-o', $out,
        '--max-time', (string) $timeout,
        '--connect-timeout', '5',
        '--max-redirs', '0',
        '-w', '%{http_code}\t%{time_total}\t%{size_download}\t%{content_type}',
        $url,
    ];

    foreach ($headers as $name => $value) {
        $args[] = '-H';
        $args[] = $name . ': ' . $value;
    }

    if ($req !== null) {
        $args[] = '--data-binary';
        $args[] = '@' . $req;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($args, $descriptors, $pipes);
    if (!is_resource($process)) {
        @unlink($cfg);
        @unlink($hdr);
        @unlink($out);
        if (is_string($req) && $req !== '') {
            @unlink($req);
        }
        $empty['error'] = 'tidak bisa menjalankan curl';
        return $empty;
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $result = $empty;
    $result['error'] = trim((string) $stderr);

    $parts = preg_split("/\t/", trim((string) $stdout), 4);
    if (is_array($parts) && count($parts) >= 4) {
        $result['http_code'] = (int) $parts[0];
        $result['time_total'] = (float) $parts[1];
        $result['size_download'] = (int) $parts[2];
        $result['content_type'] = (string) $parts[3];
    }

    $headerText = is_file($hdr) ? (string) file_get_contents($hdr, false, null, 0, PROXY_MAX_RESPONSE + 1) : '';
    $lines = preg_split("/\r?\n/", $headerText) ?: [];
    $result['status_line'] = array_shift($lines) ?? '';
    $headers = [];
    foreach ($lines as $line) {
        if ($line === '') {
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $name = strtolower(trim(substr($line, 0, $pos)));
        $value = trim(substr($line, $pos + 1));
        if ($name !== '') {
            $headers[$name] = $value;
        }
    }
    $result['headers'] = $headers;
    $result['cache'] = $headers['x-skyproxy-cache'] ?? null;

    $body = is_file($out) ? (string) file_get_contents($out, false, null, 0, PROXY_MAX_RESPONSE + 1) : '';
    if (strlen($body) > PROXY_MAX_RESPONSE) {
        $body = substr($body, 0, PROXY_MAX_RESPONSE);
        $result['body_truncated'] = true;
    }
    $result['body'] = $body;
    $result['ok'] = $result['http_code'] > 0 && $exitCode === 0;

    if (!$result['ok']) {
        if ($result['error'] === '') {
            $result['error'] = $result['http_code'] === 0
                ? 'tidak ada respons dari proxy'
                : 'curl gagal (exit ' . $exitCode . ')';
        }
    }

    @unlink($cfg);
    @unlink($hdr);
    @unlink($out);
    if (is_string($req) && $req !== '') {
        @unlink($req);
    }

    return $result;
}

function proxy_listen_host_from_port(int $port): string
{
    // 0.0.0.0 is not a usable destination; loopback is enough for the local panel.
    return '127.0.0.1';
}

function proxy_health(array $config): array
{
    $port = proxy_listen_port($config);
    if ($port <= 0) {
        return [
            'ok' => false,
            'service' => null,
            'latency_ms' => null,
            'error' => 'proxy port invalid',
        ];
    }

    $res = proxy_curl(
        'http://127.0.0.1:' . $port . '/__sky/ping',
        'GET',
        [],
        null,
        proxy_auth($config),
        $port,
        3
    );

    $ok = $res['ok'] && $res['http_code'] === 200;
    $service = null;
    if ($ok) {
        $data = json_decode((string) $res['body'], true);
        if (is_array($data)) {
            $service = isset($data['service']) ? (string) $data['service'] : null;
        }
    }

    return [
        'ok' => $ok,
        'service' => $service,
        'latency_ms' => (int) round(($res['time_total'] ?? 0) * 1000),
        'error' => $ok ? '' : ($res['error'] !== '' ? $res['error'] : 'HTTP ' . $res['http_code']),
    ];
}

function proxy_json_get(string $path, array $config, int $timeout = 3): ?array
{
    $port = proxy_listen_port($config);
    if ($port <= 0) {
        return null;
    }

    $res = proxy_curl(
        'http://127.0.0.1:' . $port . $path,
        'GET',
        [],
        null,
        proxy_auth($config),
        $port,
        $timeout
    );

    if (!$res['ok'] || $res['http_code'] !== 200) {
        return null;
    }

    $data = json_decode((string) $res['body'], true);
    return is_array($data) ? $data : null;
}

function proxy_routes(array $config): array
{
    $data = proxy_json_get('/__sky/routes', $config);
    if ($data === null) {
        return [];
    }

    $routes = $data['routes'] ?? [];
    if (!is_array($routes)) {
        return [];
    }

    $out = [];
    foreach ($routes as $route) {
        if (is_array($route)) {
            $out[] = $route;
        }
    }
    return $out;
}

function proxy_cache_stats(array $config): array
{
    $data = proxy_json_get('/__sky/cache/stats', $config);
    if ($data === null) {
        return ['error' => 'cache_unavailable'];
    }
    return $data;
}

function proxy_mask_url(string $url): string
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        return '—';
    }

    $scheme = (string) ($parts['scheme'] ?? 'http');
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    return $scheme . '://' . $parts['host'] . $port;
}

function proxy_mask_secret(string $value): string
{
    if ($value === '') {
        return '—';
    }
    if (strlen($value) <= 4) {
        return str_repeat('•', strlen($value));
    }

    return substr($value, 0, 2) . str_repeat('•', min(16, strlen($value) - 4)) . substr($value, -2);
}

function proxy_webhooks(array $config): array
{
    $telemetry = $config['telemetry'] ?? [];
    if (!is_array($telemetry)) {
        $telemetry = [];
    }

    $items = [];
    $sources = [
        'webhook' => $telemetry['webhooks'] ?? [],
        'flow' => $telemetry['flow_webhooks'] ?? [],
    ];

    foreach ($sources as $kind => $list) {
        if (!is_array($list)) {
            continue;
        }
        foreach ($list as $hook) {
            if (!is_array($hook)) {
                continue;
            }

            $id = (string) ($hook['id'] ?? ($kind === 'flow' ? 'flow' : 'webhook'));
            $type = (string) ($hook['type'] ?? 'generic');
            $url = isset($hook['url']) ? (string) $hook['url'] : '';
            $hasSecret = isset($hook['bot_token'])
                || isset($hook['token'])
                || isset($hook['webhook_url'])
                || ($kind === 'flow' && $url !== '');

            $items[] = [
                'id' => $id,
                'kind' => $kind,
                'type' => $type,
                'enabled' => (bool) ($hook['enabled'] ?? true),
                'label' => (string) ($hook['label'] ?? ''),
                'status_codes' => isset($hook['status_codes'])
                    ? (string) implode(',', array_map('intval', (array) $hook['status_codes']))
                    : '',
                'path_regex' => (string) ($hook['path_regex'] ?? ''),
                'target' => $url !== '' ? proxy_mask_url($url) : '',
                'has_secret' => $hasSecret,
                'cookie_names' => isset($hook['cookie_names']) && is_array($hook['cookie_names'])
                    ? (string) implode(', ', $hook['cookie_names'])
                    : '',
            ];
        }
    }

    return $items;
}

function proxy_is_self_target(string $url, string $instance = 'lab'): bool
{
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    $port = parse_url($url, PHP_URL_PORT);
    $port = $port !== null ? (int) $port : null;
    $loopback_8099 = in_array($host, ['localhost', '127.0.0.1', '::1'], true) && $port === 8099;

    if ($instance === 'public') {
        return $host === 'racoon.domainkamu.com' || $loopback_8099;
    }

    return $host === 'app.lab.local'
        || $loopback_8099;
}

/**
 * Apakah IP masuk rentang yang harus diblokir untuk SSRF?
 * $allowPrivate = true untuk mode lab (target internal memang dimaksudkan),
 * false untuk instance publik (tidak boleh menembus jaringan internal).
 */
function proxy_ip_is_blocked(string $ip, bool $allowPrivate): bool
{
    if ($ip === '0.0.0.0' || $ip === '::') {
        return true;
    }
    // Link-local (termasuk cloud metadata 169.254.169.254) dan CGNAT/100.64/10.
    if (str_starts_with($ip, '169.254.')) {
        return true;
    }
    // CGNAT penuh 100.64.0.0/10 (PHP filter_var menganggapnya public).
    if (str_starts_with($ip, '100.')) {
        $second = (int) explode('.', $ip)[1];
        if ($second >= 64 && $second <= 127) {
            return true;
        }
    }
    // Public address? kalau lolos filter ini, aman dari SSRF internal.
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
        return false;
    }
    // Reserved/loopback/private: izinkan hanya di mode lab.
    return !$allowPrivate;
}

/**
 * Resolve host dan gagal keras (fail closed) bila ada IP yang tertakluk pada
 * aturan di atas, mencegah DNS rebinding menembus allowlist hostname.
 */
function proxy_target_ips_allowed(string $host, string $instance): bool
{
    $allowPrivate = $instance === 'lab';
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $ips = [$host];
    } else {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $ips[] = (string) $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }
        if ($ips === []) {
            $ips = array_values(array_filter((array) @gethostbynamel($host)));
        }
        if ($ips === []) {
            // Host tidak bisa resolve. Untuk nama lab lokal (.lab.local) di
            // mode lab ini dianggap target loopback (memang local); di mode
            // publik ditolak agar tidak ada celah DNS tidak dikenal.
            if ($allowPrivate && str_ends_with($host, '.lab.local')) {
                return true;
            }
            return false;
        }
    }
    foreach ($ips as $ip) {
        if (proxy_ip_is_blocked($ip, $allowPrivate)) {
            return false;
        }
    }
    return true;
}

function proxy_allow_url(string $url, string $instance = 'lab'): bool
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }

    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }

    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === '') {
        return false;
    }

    $exact = [
        'localhost',
        '127.0.0.1',
        '::1',
        'api.lab.local',
        'admin.lab.local',
        'static.lab.local',
        'app.lab.local',
        'racoon.domainkamu.com',
        'domainkamu.com',
        'xss.domainkamu.com',
    ];
    $allowlisted = in_array($host, $exact, true);
    if (!$allowlisted) {
        foreach (['.lab.local', '.domainkamu.com'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                $allowlisted = true;
                break;
            }
        }
    }
    if (!$allowlisted) {
        return false;
    }

    // Loopback di instance publik adalah SSRF ke sendiri/server: tolak.
    $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    if ($loopback && $instance === 'public') {
        return false;
    }

    if (filter_var($host, FILTER_VALIDATE_IP) === false) {
        // Hostname on the allowlist: verify the resolved addresses too, so a
        // DNS answer cannot smuggle an internal target past the hostname gate.
        // Lab mode may follow private/loopback answers; public mode requires
        // a fully public address.
        return proxy_target_ips_allowed($host, $instance);
    }

    // IP literal: only loopback in lab mode. Internal ranges must be reached
    // through an allowlisted hostname, not a raw IP.
    return $host === '127.0.0.1' || $host === '::1';
}

function proxy_parse_headers(string $raw): ?array
{
    if (trim($raw) === '') {
        return [];
    }

    $headers = [];
    foreach (preg_split('/\r?\n/', trim($raw)) ?: [] as $line) {
        if ($line === '') {
            continue;
        }

        $pos = strpos($line, ':');
        if ($pos === false) {
            return null;
        }

        $name = trim(substr($line, 0, $pos));
        $value = trim(substr($line, $pos + 1));
        if ($name === '' || !preg_match("/^[A-Za-z0-9!#$%&'*+\-.^_`|~]+$/", $name)) {
            return null;
        }

        $lower = strtolower($name);
        if (in_array($lower, ['host', 'content-length', 'transfer-encoding', 'connection', 'proxy-authorization'], true)) {
            return null;
        }
        if (preg_match('/[\r\n]/', $value)) {
            return null;
        }

        $headers[$name] = $value;
    }

    return $headers;
}

/**
 * @return array{ok:bool,http_code:int,status_line:string,headers:array<string,string>,body:string,body_truncated:bool,time_total:float,size_download:int,content_type:string,cache:?string,error:string,method:string,url:string,duration_ms:int}
 */
function proxy_run_test(
    string $method,
    string $url,
    string $headersRaw,
    string $body,
    string $instance = 'lab'
): array {
    $method = strtoupper($method);
    if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $method = 'GET';
    }

    if (!proxy_allow_url($url, $instance)) {
        return [
            'ok' => false,
            'http_code' => 0,
            'status_line' => '',
            'headers' => [],
            'body' => '',
            'body_truncated' => false,
            'time_total' => 0.0,
            'size_download' => 0,
            'content_type' => '',
            'cache' => null,
            'error' => 'Target tidak diizinkan.',
            'method' => $method,
            'url' => $url,
            'duration_ms' => 0,
        ];
    }

    if (proxy_is_self_target($url, $instance)) {
        return [
            'ok' => false,
            'http_code' => 0,
            'status_line' => '',
            'headers' => [],
            'body' => '',
            'body_truncated' => false,
            'time_total' => 0.0,
            'size_download' => 0,
            'content_type' => '',
            'cache' => null,
            'error' => 'Target ini dashboard sendiri. Gunakan endpoint lain untuk menguji proxy.',
            'method' => $method,
            'url' => $url,
            'duration_ms' => 0,
        ];
    }

    if (($method === 'GET' || $method === 'HEAD') && $body !== '') {
        return [
            'ok' => false,
            'http_code' => 0,
            'status_line' => '',
            'headers' => [],
            'body' => '',
            'body_truncated' => false,
            'time_total' => 0.0,
            'size_download' => 0,
            'content_type' => '',
            'cache' => null,
            'error' => 'GET/HEAD tidak boleh memakai body.',
            'method' => $method,
            'url' => $url,
            'duration_ms' => 0,
        ];
    }

    if (strlen($body) > PROXY_TEST_MAX_BODY) {
        return [
            'ok' => false,
            'http_code' => 0,
            'status_line' => '',
            'headers' => [],
            'body' => '',
            'body_truncated' => false,
            'time_total' => 0.0,
            'size_download' => 0,
            'content_type' => '',
            'cache' => null,
            'error' => 'Body terlalu besar (maks 256 KB).',
            'method' => $method,
            'url' => $url,
            'duration_ms' => 0,
        ];
    }

    $headers = proxy_parse_headers($headersRaw);
    if ($headers === null) {
        return [
            'ok' => false,
            'http_code' => 0,
            'status_line' => '',
            'headers' => [],
            'body' => '',
            'body_truncated' => false,
            'time_total' => 0.0,
            'size_download' => 0,
            'content_type' => '',
            'cache' => null,
            'error' => 'Format header tidak valid.',
            'method' => $method,
            'url' => $url,
            'duration_ms' => 0,
        ];
    }

    $config = proxy_config($instance);
    if ($config === null) {
        return [
            'ok' => false,
            'http_code' => 0,
            'status_line' => '',
            'headers' => [],
            'body' => '',
            'body_truncated' => false,
            'time_total' => 0.0,
            'size_download' => 0,
            'content_type' => '',
            'cache' => null,
            'error' => 'Konfigurasi skyProxy tidak ditemukan.',
            'method' => $method,
            'url' => $url,
            'duration_ms' => 0,
        ];
    }

    $port = proxy_listen_port($config);
    if ($port <= 0) {
        return [
            'ok' => false,
            'http_code' => 0,
            'status_line' => '',
            'headers' => [],
            'body' => '',
            'body_truncated' => false,
            'time_total' => 0.0,
            'size_download' => 0,
            'content_type' => '',
            'cache' => null,
            'error' => 'Konfigurasi skyProxy tidak valid.',
            'method' => $method,
            'url' => $url,
            'duration_ms' => 0,
        ];
    }

    $res = proxy_curl(
        $url,
        $method,
        $headers,
        $body !== '' ? $body : null,
        proxy_auth($config),
        $port,
        15
    );

    $res['method'] = $method;
    $res['url'] = $url;
    $res['instance'] = $instance;
    $res['duration_ms'] = (int) round(($res['time_total'] ?? 0) * 1000);

    return $res;
}

function proxy_current_user_id(): string
{
    $id = $_SESSION['uid'] ?? '';
    return is_scalar($id) ? (string) $id : '';
}

// Same policy as skyProxy's _redact_flow_query: values of query parameters
// whose name looks like a credential are replaced before the URL is stored or
// rendered.
function proxy_history_redact_url(string $url): string
{
    $fragment = '';
    $hashPos = strpos($url, '#');
    if ($hashPos !== false) {
        $fragment = substr($url, $hashPos);
        $url = substr($url, 0, $hashPos);
    }

    $queryPos = strpos($url, '?');
    if ($queryPos === false) {
        return $url . $fragment;
    }

    $pairs = [];
    foreach (explode('&', substr($url, $queryPos + 1)) as $pair) {
        if ($pair === '') {
            continue;
        }
        $name = urldecode(explode('=', $pair, 2)[0]);
        $pairs[] = preg_match('/(token|key|secret|password|passwd|session|sid|auth|code|signature|sig|credential)/i', $name)
            ? explode('=', $pair, 2)[0] . '=[REDACTED]'
            : $pair;
    }

    return substr($url, 0, $queryPos) . ($pairs === [] ? '' : '?' . implode('&', $pairs)) . $fragment;
}

function proxy_log_test(array $result, ?string $userId = null): void
{
    $entry = [
        'at' => date('c'),
        'user' => $userId ?? proxy_current_user_id(),
        'instance' => (string) ($result['instance'] ?? 'lab'),
        'method' => (string) ($result['method'] ?? ''),
        'url' => proxy_history_redact_url((string) ($result['url'] ?? '')),
        'status' => (int) ($result['http_code'] ?? 0),
        'duration_ms' => (int) ($result['duration_ms'] ?? 0),
        'cache' => $result['cache'] ?? null,
        'bytes' => (int) ($result['size_download'] ?? 0),
        'ok' => (bool) ($result['ok'] ?? false),
        'error' => (string) ($result['error'] ?? ''),
    ];

    $file = DATA_DIR . '/proxy-tests.jsonl';
    $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    if (is_file($file) && @filesize($file) > 2097152) {
        @rename($file, $file . '.1');
    }

    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

function proxy_recent_tests(int $limit = 20, ?string $instance = null, ?string $userId = null): array
{
    $file = DATA_DIR . '/proxy-tests.jsonl';
    if (!is_file($file)) {
        return [];
    }

    $owner = $userId ?? proxy_current_user_id();
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    foreach ($lines as $line) {
        $data = json_decode($line, true);
        if (!is_array($data)) {
            continue;
        }
        if ((string) ($data['user'] ?? '') !== $owner) {
            continue;
        }
        $entryInstance = (string) ($data['instance'] ?? 'lab');
        if ($instance !== null && $entryInstance !== $instance) {
            continue;
        }
        $data['url'] = proxy_history_redact_url((string) ($data['url'] ?? ''));
        $out[] = $data;
    }

    return array_reverse(array_slice($out, -$limit));
}

function proxy_reason(int $status): string
{
    return match ($status) {
        200 => 'OK',
        201 => 'Created',
        204 => 'No Content',
        301 => 'Moved Permanently',
        302 => 'Found',
        304 => 'Not Modified',
        307 => 'Temporary Redirect',
        308 => 'Permanent Redirect',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        408 => 'Request Timeout',
        413 => 'Payload Too Large',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
        default => 'HTTP ' . $status,
    };
}

function proxy_mask_header_value(string $name, string $value): string
{
    if (!preg_match('/(cookie|authorization|proxy-authorization|x-api-key|x-auth-token)/i', $name)) {
        return $value;
    }
    if ($value === '') {
        return '';
    }
    if (strlen($value) <= 4) {
        return str_repeat('•', strlen($value));
    }

    return substr($value, 0, 2) . str_repeat('•', min(16, strlen($value) - 4)) . substr($value, -2);
}

function proxy_format_body(array $result): string
{
    $body = (string) ($result['body'] ?? '');
    if ($body === '') {
        return '(kosong)';
    }

    $contentType = strtolower((string) ($result['content_type'] ?? ''));
    $trimmed = ltrim($body);
    $isJson = str_contains($contentType, 'json')
        || ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '['));

    if ($isJson) {
        $decoded = json_decode($body, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return (string) json_encode(
                $decoded,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        }
    }

    $isText = str_starts_with($contentType, 'text/')
        || str_contains($contentType, 'xml')
        || str_contains($contentType, 'javascript')
        || str_contains($contentType, 'svg')
        || $trimmed !== '' && ($trimmed[0] === '<' || $trimmed[0] === '!');

    if (!$isText) {
        return '[binary response: ' . strlen($body) . ' bytes]';
    }

    if ($result['body_truncated'] ?? false) {
        return $body . "\n\n[body dipotong oleh panel]";
    }

    if (strlen($body) > 200000) {
        return substr($body, 0, 200000) . "\n\n[body dipotong: 200 KB pertama]";
    }

    return $body;
}