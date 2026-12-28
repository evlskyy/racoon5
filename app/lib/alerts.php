<?php
declare(strict_types=1);

// Alert destinations for the racoon⁵ clone.
// Channels: email, Telegram, Slack, Discord, generic JSON callback.
// Secrets live in DATA_DIR/alerts.json (outside the docroot); the UI only shows masked values.

function alerts_store(): Store
{
    return new Store('alerts');
}

function alerts_defaults(): array
{
    return [
        'email' => '',
        'email_enabled' => 0,
        'telegram_enabled' => 0,
        'telegram_bot_token' => '',
        'telegram_chat_id' => '',
        'slack_enabled' => 0,
        'slack_webhook' => '',
        'discord_enabled' => 0,
        'discord_webhook' => '',
        'callback_enabled' => 0,
        'callback_url' => '',
        'updated_at' => '',
    ];
}

function alerts_get(string $userId): array
{
    $row = alerts_store()->find($userId);
    return array_merge(alerts_defaults(), is_array($row) ? $row : []);
}

function alerts_public(array $config): array
{
    $out = $config;
    foreach (['telegram_bot_token', 'slack_webhook', 'discord_webhook', 'callback_url'] as $key) {
        if (is_string($out[$key] ?? null) && $out[$key] !== '') {
            $out[$key] = '******';
        }
    }
    return $out;
}

function alerts_bool($value): int
{
    return ($value === true || $value === 1 || $value === '1' || $value === 'on' || $value === 'true') ? 1 : 0;
}

function racoon_ip_is_public(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

// Resolve a host once (a literal IP is returned as-is). Callers validate every
// answer and then pin it for the connection, so the HTTP client never resolves
// the same name a second time.
function racoon_resolve_host(string $host): array
{
    $host = trim($host, '[]');
    $literal = filter_var($host, FILTER_VALIDATE_IP);
    if ($literal !== false) {
        return [(string) $literal];
    }

    $addresses = [];
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    foreach (is_array($records) ? $records : [] as $record) {
        $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        if ($address !== '') {
            $addresses[] = $address;
        }
    }
    if ($addresses === []) {
        $v4 = @gethostbynamel($host);
        $addresses = is_array($v4) ? $v4 : [];
    }

    return array_values(array_unique(array_filter($addresses, static fn (string $a): bool => $a !== '')));
}

// Tolak URL yang mengarah ke jaringan internal: literal IP privat/loopback/
// link-local, atau hostname yang resolve ke salah satunya. Host yang tidak
// bisa di-resolve juga ditolak.
function racoon_url_is_safe(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = trim((string) ($parts['host'] ?? ''), '[]');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        return false;
    }

    $addresses = racoon_resolve_host($host);
    if ($addresses === []) {
        return false;
    }
    foreach ($addresses as $address) {
        if (!racoon_ip_is_public($address)) {
            return false;
        }
    }
    return true;
}

// Rewrite a URL to connect to a pinned address while keeping path, query and
// userinfo; the caller keeps the original host in the Host header (and in
// peer_name for TLS).
function racoon_pin_url(string $url, string $ip): ?string
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        return null;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
    $userinfo = '';
    if (isset($parts['user'])) {
        $userinfo = (string) $parts['user']
            . (isset($parts['pass']) ? ':' . (string) $parts['pass'] : '') . '@';
    }
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = (string) ($parts['path'] ?? '');
    if ($path === '') {
        $path = '/';
    }
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';
    $hostPart = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;

    return $scheme . '://' . $userinfo . $hostPart . $port . $path . $query;
}

function alerts_save(string $userId, array $input): array
{
    $old = alerts_get($userId);
    $config = alerts_defaults();

    // Form settings mengirim settings_form=1 sehingga checkbox yang tidak
    // dicentang tetap dihormati (bisa mematikan channel tanpa menghapus
    // kredensial). Untuk pemanggilan non-form, channel otomatis aktif bila
    // kredensialnya terisi agar alert tidak diam-diam mati.
    $fromForm = !empty($input['settings_form']);

    $email = trim((string) ($input['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'invalid_email'];
    }
    $config['email'] = $email;
    $config['email_enabled'] = (!$fromForm && $email !== '') ? 1 : alerts_bool($input['email_enabled'] ?? 0);

    $config['telegram_bot_token'] = trim((string) ($input['telegram_bot_token'] ?? ''));
    if ($config['telegram_bot_token'] === '') {
        $config['telegram_bot_token'] = (string) ($old['telegram_bot_token'] ?? '');
    }
    $config['telegram_chat_id'] = trim((string) ($input['telegram_chat_id'] ?? ''));
    $telegramReady = $config['telegram_bot_token'] !== '' && $config['telegram_chat_id'] !== '';
    $config['telegram_enabled'] = (!$fromForm && $telegramReady) ? 1 : alerts_bool($input['telegram_enabled'] ?? 0);

    $config['slack_webhook'] = trim((string) ($input['slack_webhook'] ?? ''));
    if ($config['slack_webhook'] === '') {
        $config['slack_webhook'] = (string) ($old['slack_webhook'] ?? '');
    }
    $config['slack_enabled'] = (!$fromForm && $config['slack_webhook'] !== '') ? 1 : alerts_bool($input['slack_enabled'] ?? 0);

    $config['discord_webhook'] = trim((string) ($input['discord_webhook'] ?? ''));
    if ($config['discord_webhook'] === '') {
        $config['discord_webhook'] = (string) ($old['discord_webhook'] ?? '');
    }
    $config['discord_enabled'] = (!$fromForm && $config['discord_webhook'] !== '') ? 1 : alerts_bool($input['discord_enabled'] ?? 0);

    $config['callback_url'] = trim((string) ($input['callback_url'] ?? ''));
    if ($config['callback_url'] === '') {
        $config['callback_url'] = (string) ($old['callback_url'] ?? '');
    }
    $config['callback_enabled'] = (!$fromForm && $config['callback_url'] !== '') ? 1 : alerts_bool($input['callback_enabled'] ?? 0);

    foreach ([
        'slack_webhook' => '/^https:\/\/hooks\.slack\.com\//',
        'discord_webhook' => '#^https://(?:discord\.com|discordapp\.com)/api/webhooks/#',
        'callback_url' => '#^https?://#',
    ] as $key => $pattern) {
        $value = (string) ($config[$key] ?? '');
        if ($value !== '' && preg_match($pattern, $value) !== 1) {
            return ['ok' => false, 'error' => $key];
        }
    }

    if ((string) ($config['callback_url'] ?? '') !== '' && !racoon_url_is_safe((string) $config['callback_url'])) {
        return ['ok' => false, 'error' => 'callback_url'];
    }

    $config['id'] = $userId;
    $config['updated_at'] = date('c');
    $store = alerts_store();
    $existing = $store->find($userId);
    if ($existing !== null) {
        $store->update($userId, $config);
    } else {
        $store->add($config);
    }

    return ['ok' => true, 'config' => alerts_public($config)];
}

function racoon_http_request(string $url, array $payload, bool $json = true): array
{
    $parts = parse_url($url);
    $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
    $host = is_array($parts) ? trim((string) ($parts['host'] ?? ''), '[]') : '';
    if (!preg_match('#^https?://#i', $url) || !in_array($scheme, ['http', 'https'], true) || $host === '') {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'unsafe_url'];
    }

    // Resolve sekali, tolak alamat non-publik, lalu pin alamat itu ke koneksi
    // supaya client tidak melakukan resolusi DNS kedua (DNS rebinding).
    $addresses = racoon_resolve_host($host);
    if ($addresses === []) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'unsafe_url'];
    }
    foreach ($addresses as $address) {
        if (!racoon_ip_is_public($address)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'unsafe_url'];
        }
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    $pin = implode(',', array_map(
        static fn (string $address): string => str_contains($address, ':') ? '[' . $address . ']' : $address,
        $addresses
    ));

    $body = $json ? json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : http_build_query($payload);
    $headers = ['Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded')];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'curl_init_failed'];
        }
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
        ];
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $pin];
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => $error];
        }
        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => (string) $raw,
            'error' => '',
        ];
    }

    $pinnedUrl = racoon_pin_url($url, $addresses[0]);
    if ($pinnedUrl === null) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'unsafe_url'];
    }
    $hostHeader = $host;
    if ($port !== ($scheme === 'https' ? 443 : 80)) {
        $hostHeader .= ':' . $port;
    }
    $headers[] = 'Host: ' . $hostHeader;
    $options = [
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $body,
            'timeout' => 8,
            'follow_location' => 0,
            'max_redirects' => 0,
        ],
    ];
    if ($scheme === 'https') {
        $options['ssl'] = ['peer_name' => $host];
    }
    $context = stream_context_create($options);
    $raw = @file_get_contents($pinnedUrl, false, $context);
    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'request_failed'];
    }
    return ['ok' => true, 'status' => 200, 'body' => (string) $raw, 'error' => ''];
}

function racoon_alert_text(array $report): string
{
    $host = parse_url((string) ($report['url'] ?? ''), PHP_URL_HOST) ?: '-';
    $lines = [
        'racoon⁵ new report',
        'Time: ' . (string) ($report['at'] ?? '-'),
        'URL: ' . (string) ($report['url'] ?? '-'),
        'Host: ' . $host,
        'IP: ' . (string) ($report['ip'] ?? '-'),
        'Title: ' . (string) ($report['title'] ?? '-'),
        'Referer: ' . (string) ($report['referer'] ?? '-'),
        'UA: ' . mb_substr((string) ($report['ua'] ?? '-'), 0, 300),
    ];

    return implode("\n", $lines);
}

function racoon_alert_data(array $report): array
{
    $ls = json_decode((string) ($report['ls'] ?? ''), true);
    $ss = json_decode((string) ($report['ss'] ?? ''), true);
    return [
        'id' => (string) ($report['id'] ?? ''),
        'url' => (string) ($report['url'] ?? ''),
        'title' => (string) ($report['title'] ?? ''),
        'ip' => (string) ($report['ip'] ?? ''),
        'ua' => (string) ($report['ua'] ?? ''),
        'referer' => (string) ($report['referer'] ?? ''),
        'at' => (string) ($report['at'] ?? ''),
        'cookies' => (string) ($report['cookies'] ?? ''),
        'localstorage' => is_array($ls) ? $ls : [],
        'sessionstorage' => is_array($ss) ? $ss : [],
    ];
}

function racoon_alert_mail(array $config, array $report): bool
{
    $to = trim((string) ($config['email'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $host = parse_url((string) APP_URL, PHP_URL_HOST) ?: 'localhost';
    $subject = 'racoon⁵ new report: ' . $host;
    $body = racoon_alert_text($report) . "\n\nDOM bytes: " . strlen((string) ($report['dom'] ?? ''));
    $headers = [
        'From: racoon⁵ <no-reply@' . $host . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
    ];

    return @mail($to, $subject, $body, implode("\r\n", $headers));
}

function racoon_alert_telegram(array $config, array $report): bool
{
    $token = trim((string) ($config['telegram_bot_token'] ?? ''));
    $chat = trim((string) ($config['telegram_chat_id'] ?? ''));
    if ($token === '' || $chat === '') {
        return false;
    }

    $url = 'https://api.telegram.org/bot' . rawurlencode($token) . '/sendMessage';
    $result = racoon_http_request($url, [
        'chat_id' => $chat,
        'text' => racoon_alert_text($report),
        'disable_web_page_preview' => true,
    ], false);

    if (($result['ok'] ?? false) !== true) {
        return false;
    }
    $json = json_decode((string) ($result['body'] ?? ''), true);
    return is_array($json) && ($json['ok'] ?? false) === true;
}

function racoon_alert_slack(array $config, array $report): bool
{
    $url = trim((string) ($config['slack_webhook'] ?? ''));
    if ($url === '') {
        return false;
    }
    $result = racoon_http_request($url, ['text' => racoon_alert_text($report)]);
    return ($result['ok'] ?? false) === true;
}

function racoon_alert_discord(array $config, array $report): bool
{
    $url = trim((string) ($config['discord_webhook'] ?? ''));
    if ($url === '') {
        return false;
    }
    $payload = [
        'content' => racoon_alert_text($report),
        'embeds' => [[
            'title' => 'New racoon⁵ report',
            'url' => (string) ($report['url'] ?? '#'),
            'description' => 'IP: ' . (string) ($report['ip'] ?? '-') . "\n" . mb_substr((string) ($report['ua'] ?? '-'), 0, 300),
        ]],
    ];
    $result = racoon_http_request($url, $payload);
    return ($result['ok'] ?? false) === true;
}

function racoon_alert_callback(array $config, array $report): bool
{
    $url = trim((string) ($config['callback_url'] ?? ''));
    if ($url === '') {
        return false;
    }
    $result = racoon_http_request($url, ['event' => 'report', 'report' => racoon_alert_data($report)]);
    return ($result['ok'] ?? false) === true;
}

function alerts_send_channel(array $config, string $channel, array $report): bool
{
    return match ($channel) {
        'email' => racoon_alert_mail($config, $report),
        'telegram' => racoon_alert_telegram($config, $report),
        'slack' => racoon_alert_slack($config, $report),
        'discord' => racoon_alert_discord($config, $report),
        'callback' => racoon_alert_callback($config, $report),
        default => false,
    };
}

function alerts_enabled_channels(array $config): array
{
    $channels = [];
    if (alerts_bool($config['email_enabled'] ?? 0) && filter_var((string) ($config['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
        $channels[] = 'email';
    }
    if (alerts_bool($config['telegram_enabled'] ?? 0)) {
        $channels[] = 'telegram';
    }
    if (alerts_bool($config['slack_enabled'] ?? 0)) {
        $channels[] = 'slack';
    }
    if (alerts_bool($config['discord_enabled'] ?? 0)) {
        $channels[] = 'discord';
    }
    if (alerts_bool($config['callback_enabled'] ?? 0)) {
        $channels[] = 'callback';
    }
    return $channels;
}

function alerts_test(array $config): array
{
    $channels = alerts_enabled_channels($config);
    if ($channels === []) {
        return ['ok' => false, 'sent' => [], 'failed' => [], 'message' => 'none'];
    }

    $sample = [
        'id' => 'test',
        'url' => 'https://example.com/',
        'title' => 'Test alert',
        'ip' => '127.0.0.1',
        'ua' => 'racoon⁵ test',
        'referer' => '',
        'at' => date('c'),
        'cookies' => '',
        'ls' => '{}',
        'ss' => '{}',
        'dom' => '',
    ];

    $sent = [];
    $failed = [];
    foreach ($channels as $channel) {
        if (alerts_send_channel($config, $channel, $sample)) {
            $sent[] = $channel;
        } else {
            $failed[] = $channel;
        }
    }

    return [
        'ok' => $failed === [],
        'sent' => $sent,
        'failed' => $failed,
        'message' => $failed === [] ? 'sent' : 'partial',
    ];
}

function alerts_dispatch(array $report, array $owner): array
{
    $config = alerts_get((string) ($owner['id'] ?? ''));
    $channels = alerts_enabled_channels($config);
    if ($channels === []) {
        return ['sent' => [], 'failed' => []];
    }

    $sent = [];
    $failed = [];
    foreach ($channels as $channel) {
        if (alerts_send_channel($config, $channel, $report)) {
            $sent[] = $channel;
        } else {
            $failed[] = $channel;
        }
    }

    return ['sent' => $sent, 'failed' => $failed];
}