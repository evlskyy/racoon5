<?php
declare(strict_types=1);

// Append-only audit log for racoon⁵.
// Stored outside the docroot (DATA_DIR/audit.jsonl), JSON Lines, hash-chained.
// It deliberately never logs request bodies, DOM, cookies, tokens, or passwords.

require_once __DIR__ . '/request.php';

function audit_path(): string
{
    return DATA_DIR . '/audit.jsonl';
}

function audit_redact_value(string $key, mixed $value): mixed
{
    $normalized = strtolower(str_replace(['-', ' '], '_', $key));
    $blocked = [
        'password', 'pass', 'passwd', 'token', 'secret', 'api_key', 'apikey',
        'authorization', 'cookie', 'cookies', 'dom', 'localstorage', 'sessionstorage',
        'ls', 'ss', 'body', 'csrf', 'csrf_token', 'recovery_codes', 'totp_secret',
        'private_key', 'card', 'cvc', 'client_secret',
    ];

    if (in_array($normalized, $blocked, true)) {
        return '[redacted]';
    }

    if (in_array($normalized, ['url', 'uri', 'referer'], true) && is_string($value)) {
        $parts = parse_url($value);
        if (is_array($parts)) {
            $host = $parts['host'] ?? '';
            $path = $parts['path'] ?? '';
            return ($parts['scheme'] ?? '') . '://' . $host . $path;
        }
    }

    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = audit_redact_value((string) $k, $v);
        }
        return $out;
    }

    if (is_object($value)) {
        return audit_redact_value(get_class($value), (array) $value);
    }

    return $value;
}

function audit_redact(array $detail): array
{
    $out = [];
    foreach ($detail as $k => $v) {
        $out[$k] = audit_redact_value((string) $k, $v);
    }
    return $out;
}

function audit_read_all(): array
{
    $path = audit_path();
    if (!is_file($path)) {
        return [];
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }
    $out = [];
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $out[] = $row;
        }
    }
    return $out;
}

function audit_recent(int $limit = 200): array
{
    $entries = audit_read_all();
    $limit = max(1, min(1000, $limit));
    if (count($entries) <= $limit) {
        return $entries;
    }
    return array_slice($entries, -$limit);
}

function audit_count(): int
{
    return count(audit_read_all());
}

// Netralkan sel yang diawali karakter formula spreadsheet (= + - @ tab CR)
// supaya nilai dari User-Agent/detail tidak dieksekusi saat CSV dibuka.
function audit_csv_cell(mixed $value): string
{
    $value = (string) $value;
    if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
        return "'" . $value;
    }
    return $value;
}

function audit_export_csv(): string
{
    $entries = audit_read_all();
    $columns = ['seq', 'ts', 'action', 'actor_id', 'actor_username', 'ip', 'ua', 'detail', 'prev', 'hash'];
    $tmp = fopen('php://temp', 'r+');
    fputcsv($tmp, $columns);
    foreach ($entries as $entry) {
        $row = [];
        foreach ($columns as $column) {
            $value = $entry[$column] ?? '';
            if ($column === 'detail') {
                $value = json_encode($entry['detail'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            $row[] = audit_csv_cell($value);
        }
        fputcsv($tmp, $row);
    }
    rewind($tmp);
    $csv = (string) stream_get_contents($tmp);
    fclose($tmp);
    return $csv;
}

/**
 * Append one event. Returns false if the log cannot be written; callers should
 * not fail the user action because audit logging is unavailable.
 */
function audit_log(string $action, array $detail = [], ?array $actor = null): bool
{
    $path = audit_path();
    $fp = @fopen($path, 'c+');
    if ($fp === false || !flock($fp, LOCK_EX)) {
        if ($fp !== false) {
            fclose($fp);
        }
        error_log('audit_log: cannot open lock ' . $path);
        return false;
    }

    $raw = (string) stream_get_contents($fp);
    $lines = $raw === '' ? [] : (preg_split('/\r?\n/', trim($raw)) ?: []);
    $lastHash = '0' . str_repeat('0', 63);
    $seq = 0;
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (is_array($row) && isset($row['hash'])) {
            $lastHash = (string) $row['hash'];
            $seq = (int) ($row['seq'] ?? 0);
        }
    }

    if ($actor === null && function_exists('current_user')) {
        $actor = current_user();
    }
    $actor = is_array($actor) ? $actor : [];

    $entry = [
        'seq' => $seq + 1,
        'ts' => date('c'),
        'action' => $action,
        'actor_id' => (string) ($actor['id'] ?? ''),
        'actor_username' => (string) ($actor['username'] ?? ''),
        'ip' => mb_substr(client_ip(), 0, 64),
        'ua' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300),
        'detail' => audit_redact($detail),
        'prev' => $lastHash,
    ];
    $entry['hash'] = hash('sha256', json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

    $ok = fwrite($fp, json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n") !== false;
    if ($ok) {
        fflush($fp);
        @chmod($path, 0600);
    }
    flock($fp, LOCK_UN);
    fclose($fp);

    if (!$ok) {
        error_log('audit_log: write failed ' . $path);
    }
    return $ok;
}

function audit_verify(): array
{
    $path = audit_path();
    if (!is_file($path)) {
        return ['ok' => true, 'checked' => 0, 'broken_at' => null];
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return ['ok' => false, 'checked' => 0, 'broken_at' => 1];
    }

    $prev = '0' . str_repeat('0', 63);
    foreach ($lines as $i => $line) {
        $entry = json_decode($line, true);
        if (!is_array($entry)) {
            return ['ok' => false, 'checked' => $i, 'broken_at' => $i + 1];
        }
        $hash = (string) ($entry['hash'] ?? '');
        $unsigned = $entry;
        unset($unsigned['hash']);
        $calc = hash('sha256', json_encode($unsigned, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        if (!hash_equals($calc, $hash)
            || (string) ($entry['prev'] ?? '') !== $prev
            || (int) ($entry['seq'] ?? 0) !== $i + 1) {
            return ['ok' => false, 'checked' => $i, 'broken_at' => $i + 1];
        }
        $prev = $hash;
    }
    return ['ok' => true, 'checked' => count($lines), 'broken_at' => null];
}