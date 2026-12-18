<?php
declare(strict_types=1);

// shortboost helpers (pemetaan data digenerate oleh ops/build-shortboost.php
// dari assets/shortboost/ — upstream https://github.com/ssl/shortboost).

function shortboost_data(): array
{
    static $map = null;
    if ($map === null) {
        $map = require __DIR__ . '/shortboost-data.php';
    }
    return $map;
}

function shortboost_sorted_keys(): array
{
    static $keys = null;
    if ($keys === null) {
        $keys = array_map('strval', array_keys(shortboost_data()));
        usort($keys, static fn ($a, $b): int => strlen((string) $b) <=> strlen((string) $a));
    }
    return $keys;
}

/** Ganti substring ASCII menjadi satu karakter Unicode homoglyph (seperti builder JS). */
function shortboost_host(string $host): string
{
    $map = shortboost_data();
    foreach (shortboost_sorted_keys() as $key) {
        $host = str_replace($key, $map[$key], $host);
    }
    return $host;
}

/** Balikkan shortboost: setiap karakter Unicode kembali ke representasinya. */
function shortboost_unboost(string $host): string
{
    $flip = [];
    foreach (shortboost_data() as $rep => $ch) {
        if (!isset($flip[$ch])) {
            $flip[$ch] = (string) $rep;
        }
    }
    $chars = array_keys($flip);
    usort($chars, static fn ($a, $b): int => strlen($b) <=> strlen($a));
    foreach ($chars as $ch) {
        $host = str_replace($ch, $flip[$ch], $host);
    }
    return $host;
}

function shortboost_puny_digit(string $ch): int
{
    $o = ord($ch);
    if ($o >= 97 && $o <= 122) {
        return $o - 97;
    }
    if ($o >= 65 && $o <= 90) {
        return $o - 65;
    }
    if ($o >= 48 && $o <= 57) {
        return $o - 48 + 26;
    }
    return -1;
}

function shortboost_puny_adapt(int $delta, int $numpoints, bool $first): int
{
    $delta = $first ? intdiv($delta, 700) : intdiv($delta, 2);
    $delta += intdiv($delta, $numpoints);
    $k = 0;
    while ($delta > 455) {
        $delta = intdiv($delta, 35);
        $k += 36;
    }
    return $k + intdiv(35 * $delta, $delta + 38);
}

/** Dekode satu label punycode (xn--...) menjadi Unicode murni (RFC 3492). */
function shortboost_punycode_decode_label(string $label): string
{
    if (stripos($label, 'xn--') !== 0) {
        return $label;
    }
    $input = strtolower(substr($label, 4));
    $len = strlen($input);
    $out = [];
    $delim = strrpos($input, '-');
    $b = $delim === false ? 0 : $delim;
    for ($j = 0; $j < $b; $j++) {
        $out[] = ord($input[$j]);
    }
    $idx = $b > 0 ? $b + 1 : 0;
    $n = 128;
    $i = 0;
    $bias = 72;
    while ($idx < $len) {
        $oldi = $i;
        $w = 1;
        for ($k = 36; ; $k += 36) {
            if ($idx >= $len) {
                return $label;
            }
            $digit = shortboost_puny_digit($input[$idx++]);
            if ($digit < 0) {
                return $label;
            }
            $i += $digit * $w;
            $t = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
            if ($digit < $t) {
                break;
            }
            $w *= 36 - $t;
        }
        $outlen = count($out) + 1;
        $bias = shortboost_puny_adapt($i - $oldi, $outlen, $oldi === 0);
        $n += intdiv($i, $outlen);
        $i %= $outlen;
        array_splice($out, $i, 0, [$n]);
        $i++;
    }
    $s = '';
    foreach ($out as $cp) {
        $s .= mb_chr($cp, 'UTF-8');
    }
    return $s;
}

/**
 * Normalisasikan host untuk pencocokan identifier: kecilkan huruf,
 * dekode punycode bila ada (idn_to_utf8 bila ekstensi intl tersedia,
 * selain itu dekoder murni di atas), lalu balikkan shortboost-nya.
 * Hasilnya hostname ASCII kanonis yang bisa dibandingkan dengan
 * identifier payload yang tersimpan.
 */
function shortboost_normalize_host(string $host): string
{
    $host = strtolower(trim(trim($host), '.'));
    if ($host === '') {
        return $host;
    }
    if (function_exists('idn_to_utf8')) {
        $variant = defined('INTL_IDNA_VARIANT_UTS46') ? INTL_IDNA_VARIANT_UTS46 : 0;
        $decoded = idn_to_utf8($host, 0, $variant);
        if (is_string($decoded) && $decoded !== '') {
            $host = strtolower($decoded);
        }
    } else {
        $labels = explode('.', $host);
        foreach ($labels as $i => $label) {
            $labels[$i] = shortboost_punycode_decode_label($label);
        }
        $host = strtolower(implode('.', $labels));
    }
    return shortboost_unboost($host);
}
