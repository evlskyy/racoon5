<?php
declare(strict_types=1);

/**
 * CSRF coverage guard.
 *
 * Every PHP endpoint that reads $_POST and acts on it must call csrf_check()
 * (or be explicitly listed below with a justification). New state-changing
 * endpoints without CSRF protection fail this test.
 *
 * Run: php tests/csrf_coverage.php
 */

$root = dirname(__DIR__);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS));

$exempt = [
    // Bearer-token API: authenticates via Authorization header, no session
    // cookie, so a cross-site form cannot forge the token. CSRF N/A by design.
    'api.php' => 'Bearer token auth (no cookie session)',
    // Collector endpoint: unauthenticated by design (browser beacon from a
    // victim page). Rate limited (60/5min per report) and origin-filtered.
    'beacon.php' => 'unauthenticated collector, rate limited + origin allowlist',
    // Public collector payload endpoint: serves JS/HTML to scanned sites.
    'p.php' => 'public collector payload, no state change to accounts',
];

$failures = 0;
$checked = 0;

foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $rel = substr((string) $file->getPathname(), strlen($root) + 1);
    if (in_array($rel, ['lib/waf-db.php'], true)) {
        continue;
    }
    $src = (string) file_get_contents($file->getPathname());
    if (!str_contains($src, '$_POST')) {
        continue;
    }
    // Only files that require the auth bootstrap are session-protected.
    if (!str_contains($src, 'require_login') && !str_contains($src, 'require_admin')) {
        continue;
    }
    $checked++;
    if (str_contains($src, 'csrf_check')) {
        continue;
    }
    if (isset($exempt[$file->getFilename()])) {
        echo "skip {$rel} (exempt: {$exempt[$file->getFilename()]})\n";
        continue;
    }
    $failures++;
    echo "FAIL {$rel}: reads \$_POST but has no csrf_check()\n";
}

echo "\n";
echo $failures === 0
    ? "CSRF COVERAGE OK ({$checked} session-protected POST endpoints checked)\n"
    : "{$failures} ENDPOINT(S) MISSING CSRF\n";
exit($failures === 0 ? 0 : 1);