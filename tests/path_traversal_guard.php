<?php
declare(strict_types=1);

/**
 * Path-traversal guard for download/file endpoints.
 *
 * Any endpoint that reads a user-supplied path (GET/POST file/path/name) must
 * canonicalize it with realpath() and verify it stays inside the intended
 * root before serving. This scans app/ for the pattern and fails when a
 * handler reads a path parameter without the canonicalization guard.
 *
 * Run: php tests/path_traversal_guard.php
 */

$root = dirname(__DIR__);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS));

$q = '[' . chr(39) . chr(34) . ']';
$paramPattern = '/\$_(?:GET|POST|REQUEST)\[\s*' . $q . '(?:file|path|dir|document)' . $q . '\s*\]/';

// Exempt: `path` here is an HTTP request path inside a proxy flow rule
// (stored/rendered, never used as a filesystem path).
$exempt = ['app/flows.php' => 'path = HTTP request path in proxy flow rule, not a filesystem path'];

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
    if (isset($exempt[$rel])) {
        continue;
    }
    $src = (string) file_get_contents($file->getPathname());
    if (!preg_match($paramPattern, $src)) {
        continue;
    }
    $checked++;
    $hasRealpath = str_contains($src, 'realpath(');
    $hasPrefix = str_contains($src, 'str_starts_with($real')
        || str_contains($src, 'strpos($real, $root')
        || str_contains($src, 'str_starts_with($realPath');
    if ($hasRealpath && $hasPrefix) {
        continue;
    }
    $failures++;
    echo "FAIL {$rel}: reads a path parameter but lacks realpath + root prefix check\n";
}

echo "\n";
echo $failures === 0
    ? "PATH TRAVERSAL GUARD OK ({$checked} path-taking endpoints checked)\n"
    : "{$failures} ENDPOINT(S) UNSAFE\n";
exit($failures === 0 ? 0 : 1);