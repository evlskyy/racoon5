<?php
declare(strict_types=1);

// Filter allow/deny domain, gaya ezXSS:
// - exact: example.com
// - wildcard: *.example.com (cocok subdomain, bukan apex)
// Origin diterima sebagai host (lowercase, tanpa port).
function racoon_domain_matches(string $origin, array $patterns): bool
{
    $origin = strtolower(trim($origin));
    if ($origin === '') {
        return false;
    }

    if (preg_match('/^(\[[^\]]*\]|[^:]*):\d+$/', $origin, $m)) {
        $origin = $m[1];
    }

    foreach ($patterns as $pattern) {
        $pattern = strtolower(trim((string)$pattern));
        if ($pattern === '') {
            continue;
        }
        if ($origin === $pattern) {
            return true;
        }
        if (str_contains($pattern, '*')) {
            $regex = str_replace('\*', '.*', preg_quote($pattern, '/'));
            if (@preg_match('/^' . $regex . '$/', $origin) === 1) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Apakah origin halaman target boleh dikoleksi untuk payload ini?
 *
 * $filters bentuk: ['allow' => ['example.com'], 'deny' => ['*.test.com']]
 * - deny non-kosong + cocok  -> tolak
 * - allow non-kosong + tidak cocok -> tolak
 * - keduanya kosong         -> terima
 */
function racoon_origin_allowed(array $filters, string $origin): bool
{
    $deny = is_array($filters['deny'] ?? null) ? $filters['deny'] : [];
    $allow = is_array($filters['allow'] ?? null) ? $filters['allow'] : [];

    if ($deny !== [] && racoon_domain_matches($origin, $deny)) {
        return false;
    }
    if ($allow !== [] && !racoon_domain_matches($origin, $allow)) {
        return false;
    }

    return true;
}

function racoon_valid_filter_domain(string $domain): bool
{
    $domain = strtolower(trim($domain));
    if ($domain === '' || mb_strlen($domain) > 253) {
        return false;
    }

    // Optional leading wildcard only (*.example.com); no embedded wildcards.
    $regex = '/^(\*\.)?(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?$/';
    return preg_match($regex, $domain) === 1;
}