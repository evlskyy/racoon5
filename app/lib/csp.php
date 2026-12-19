<?php
declare(strict_types=1);

// Parse and format response headers for the report card.
// The proxy/injector captures the full response header set (including every
// Content-Security-Policy / Report-To header) and p.php forwards it as JSON.

function csp_header_names(): array
{
    return [
        'content-security-policy',
        'content-security-policy-report-only',
        'report-uri',
        'report-to',
        'expect-ct',
        'x-frame-options',
        'x-content-type-options',
        'referrer-policy',
        'permissions-policy',
        'cross-origin-opener-policy',
        'cross-origin-embedder-policy',
        'cross-origin-resource-policy',
        'timing-allowed-origin',
    ];
}

function csp_parse_headers(array $headers): array
{
    $policies = [];
    $weaknesses = [];
    $hasReporting = false;
    $hasCsp = false;

    foreach ($headers as $name => $value) {
        $lower = strtolower((string) $name);
        if (!str_contains($lower, 'content-security-policy')) {
            continue;
        }
        if (is_array($value)) {
            $value = implode(' ', $value);
        }
        $value = trim((string) $value);
        if ($value === '') {
            continue;
        }
        $hasCsp = true;
        if (str_contains($lower, 'report-only')) {
            $hasReporting = true;
        }
        $policies[] = $value;

        $directives = [];
        foreach (explode(';', $value) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $tokens = preg_split('/\s+/', $part);
            if (!is_array($tokens) || $tokens === []) {
                continue;
            }
            $directive = strtolower((string) array_shift($tokens));
            $directives[$directive] = array_map('trim', $tokens);
        }

        $script = $directives['script-src'] ?? $directives['default-src'] ?? [];
        $script = array_map('strtolower', $script);
        if (in_array('unsafe-inline', $script, true)) {
            $weaknesses[] = 'script-src mengizinkan unsafe-inline (inline script/callback bisa jalan)';
        }
        if (in_array('unsafe-eval', $script, true)) {
            $weaknesses[] = 'script-src mengizinkan unsafe-eval (eval/Function bisa jalan)';
        }
        if (in_array('data:', $script, true)) {
            $weaknesses[] = 'script-src mengizinkan data: (payload berbasis data bisa jalan)';
        }
        foreach ($script as $source) {
            if ($source === '*' || $source === 'http:' || $source === 'https:') {
                $weaknesses[] = 'script-src memakai wildcard scheme (' . $source . ')';
                break;
            }
        }
        if (!isset($directives['object-src']) && !isset($directives['default-src'])) {
            $weaknesses[] = 'tidak ada object-src/default-src untuk membatasi plugin';
        }
        if (!isset($directives['frame-ancestors'])) {
            $weaknesses[] = 'frame-ancestors tidak didefinisikan (clickjacking perlu header terpisah)';
        }
        if (!isset($directives['report-uri']) && !isset($directives['report-to'])) {
            // Reporting is optional; only note it when the whole response has none.
        } else {
            $hasReporting = true;
        }
    }

    if (!$hasReporting) {
        $weaknesses[] = 'tidak ada report-uri/report-to untuk monitoring pelanggaran CSP';
    }

    return [
        'policies'     => array_values(array_unique($policies)),
        'weaknesses'   => array_values(array_unique($weaknesses)),
        'has_report'   => $hasReporting,
        'has_csp'      => $hasCsp,
    ];
}

function csp_analysis_text(array $analysis): string
{
    if (empty($analysis['policies']) && empty($analysis['weaknesses'])) {
        return '';
    }
    $lines = ['Analisis CSP:'];
    foreach ($analysis['policies'] as $index => $policy) {
        $lines[] = '  Kebijakan ' . ($index + 1) . ': ' . $policy;
    }
    if (!empty($analysis['weaknesses'])) {
        $lines[] = '  Temuan:';
        foreach ($analysis['weaknesses'] as $weakness) {
            $lines[] = '   - ' . $weakness;
        }
    } else {
        $lines[] = '  Temuan: tidak ada pola berisiko yang terdeteksi.';
    }
    return implode("\n", $lines);
}

function csp_format_headers($raw): string
{
    if (is_string($raw) && trim($raw) === 'Array') {
        // Legacy captures from before headers were JSON-encoded.
        return '';
    }
    if (is_array($raw)) {
        $headers = $raw;
    } elseif (is_string($raw)) {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $headers = $decoded;
        } else {
            // Older captures may have stored a raw header block.
            return $raw;
        }
    } else {
        return '';
    }

    if ($headers === []) {
        return '';
    }

    $lines = [];
    foreach ($headers as $name => $value) {
        if (is_array($value)) {
            $value = implode(', ', $value);
        }
        $lines[] = $name . ': ' . $value;
    }
    $text = implode("\n", $lines);

    $analysis = csp_parse_headers($headers);
    $extra = csp_analysis_text($analysis);
    if ($extra !== '') {
        $text .= "\n\n" . $extra;
    }
    return $text;
}