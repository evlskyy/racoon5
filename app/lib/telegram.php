<?php
declare(strict_types=1);

// Alert Telegram opsional. Token/chat id bisa dari env atau
// DATA_DIR/telegram.json (file di luar docroot, jangan web-publik).

require_once __DIR__ . '/request.php';

function telegram_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $token = trim((string) getenv('TELEGRAM_BOT_TOKEN'));
    $chat = trim((string) getenv('TELEGRAM_CHAT_ID'));

    $file = DATA_DIR . '/telegram.json';
    $fileData = [];
    if (is_file($file)) {
        $data = json_decode((string) @file_get_contents($file), true);
        if (is_array($data)) {
            $fileData = $data;
            $token = $token !== '' ? $token : trim((string) ($data['bot_token'] ?? ''));
            $chat = $chat !== '' ? $chat : trim((string) ($data['chat_id'] ?? ''));
        }
    }

    return $config = [
        'bot_token' => $token,
        'chat_id' => $chat,
        'bot_username' => trim((string) ($fileData['bot_username'] ?? '')),
        'updated_at' => (string) ($fileData['updated_at'] ?? ''),
    ];
}

function telegram_masked_token(): string
{
    $token = telegram_config()['bot_token'];
    if ($token === '') {
        return '';
    }
    $parts = explode(':', $token, 2);
    if (count($parts) !== 2) {
        return '****';
    }
    return $parts[0] . ':***';
}

function telegram_send(string $message): bool
{
    $config = telegram_config();
    if ($config['bot_token'] === '' || $config['chat_id'] === '') {
        return false;
    }

    $url = 'https://api.telegram.org/bot' . rawurlencode($config['bot_token']) . '/sendMessage';
    $body = http_build_query([
        'chat_id' => $config['chat_id'],
        'text' => $message,
        'disable_web_page_preview' => true,
    ]);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            error_log('telegram_send: ' . $error);
            return false;
        }
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $body,
                'timeout' => 6,
            ],
        ]);
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            return false;
        }
    }

    $json = json_decode((string) $raw, true);
    return is_array($json) && ($json['ok'] ?? false) === true;
}

function security_alert(string $event, array $data = []): void
{
    telegram_send(security_alert_text($event, $data));
}

function security_alert_text(string $event, array $data = []): string
{
    $clean = static function (string $value): string {
        return (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($value, 'UTF-8'));
    };

    $lines = [
        'racoon⁵ alert',
        'Event: ' . $clean($event),
        'Time: ' . date('c'),
        'IP: ' . (client_ip() ?: '-'),
        'UA: ' . mb_substr($clean((string) ($_SERVER['HTTP_USER_AGENT'] ?? '-')), 0, 300),
    ];

    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        // Pesan Telegram dikirim sebagai teks polos: cukup buang karakter
        // kontrol agar nilai tidak bisa memalsukan baris baru, tanpa HTML escape.
        $label = $clean((string) $key);
        $text = $clean((string) $value);
        $lines[] = $label . ': ' . mb_substr($text, 0, 500);
    }

    return implode("\n", $lines);
}
