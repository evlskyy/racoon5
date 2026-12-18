<?php
declare(strict_types=1);

// TOTP (RFC 6238) dengan SHA1, 6 digit, window 30 detik.
// Kompatibel dengan Google Authenticator / aplikasi TOTP lain.

function base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = 0;
    $value = 0;
    $out = '';
    $len = strlen($data);

    for ($i = 0; $i < $len; $i++) {
        $value = ($value << 8) | ord($data[$i]);
        $bits += 8;
        while ($bits >= 5) {
            $bits -= 5;
            $out .= $alphabet[($value >> $bits) & 31];
        }
    }

    if ($bits > 0) {
        $out .= $alphabet[($value << (5 - $bits)) & 31];
    }

    return $out;
}

function base32_decode(string $encoded): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $encoded = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $encoded));
    $bits = 0;
    $value = 0;
    $out = '';
    $len = strlen($encoded);

    for ($i = 0; $i < $len; $i++) {
        $pos = strpos($alphabet, $encoded[$i]);
        if ($pos === false) {
            continue;
        }
        $value = ($value << 5) | $pos;
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $out .= chr(($value >> $bits) & 0xFF);
        }
    }

    return $out;
}

function totp_secret(int $bytes = 20): string
{
    return base32_encode(random_bytes(max(10, $bytes)));
}

function totp_code(string $secret, ?int $time = null, int $digits = 6, int $period = 30): string
{
    $key = base32_decode($secret);
    if ($key === '') {
        return '';
    }

    $time = $time ?? time();
    $counter = intdiv($time, $period);
    $hash = hash_hmac('sha1', pack('N*', 0) . pack('N*', $counter), $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $value = ((ord($hash[$offset]) & 0x7F) << 24)
        | (ord($hash[$offset + 1]) << 16)
        | (ord($hash[$offset + 2]) << 8)
        | ord($hash[$offset + 3]);
    $code = $value % (10 ** $digits);

    return str_pad((string) $code, $digits, '0', STR_PAD_LEFT);
}

function totp_verify(string $secret, string $code, int $window = 1, ?int &$step = null): bool
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== 6) {
        return false;
    }

    $now = intdiv(time(), 30);
    for ($i = -$window; $i <= $window; $i++) {
        $candidate = $now + $i;
        if ($candidate < 0) {
            continue;
        }
        if (hash_equals(totp_code($secret, $candidate * 30), $code)) {
            $step = $candidate;
            return true;
        }
    }

    return false;
}

function totp_uri(string $secret, string $account, string $issuer = 'racoon⁵'): string
{
    $label = rawurlencode($issuer) . ':' . rawurlencode($account);
    return 'otpauth://totp/' . $label . '?' . http_build_query([
        'secret' => strtoupper($secret),
        'issuer' => $issuer,
        'digits' => 6,
        'period' => 30,
    ], '', '&', PHP_QUERY_RFC3986);
}

function recovery_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $raw = '';
    $max = strlen($alphabet) - 1;
    for ($i = 0; $i < 10; $i++) {
        $raw .= $alphabet[random_int(0, $max)];
    }
    return substr($raw, 0, 5) . '-' . substr($raw, 5, 5);
}

function recovery_codes(int $count = 8): array
{
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $codes[] = recovery_code();
    }
    return $codes;
}

function recovery_code_hash(string $code): string
{
    return password_hash(strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code)), PASSWORD_DEFAULT);
}