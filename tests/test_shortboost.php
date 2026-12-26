<?php
declare(strict_types=1);

// Regression: lib/shortboost-data.php is generated as a pure map return.
// If a library copy is appended to it, requiring both files fatals with
// "Cannot redeclare shortboost_host()". This test catches that drift.
// Run: php tests/test_shortboost.php

$root = dirname(__DIR__);
$dataFile = $root . '/app/lib/shortboost-data.php';
$libFile = $root . '/app/lib/shortboost.php';

$failed = 0;
function check(bool $condition, string $message): void
{
    global $failed;
    if (!$condition) {
        echo "FAIL: $message\n";
        $failed++;
    } else {
        echo "ok: $message\n";
    }
}

$map = require $dataFile;
check(is_array($map) && count($map) > 100, 'shortboost data file returns a map with >100 entries');

// Both files in one process: the data file must not declare helpers.
$cmd = 'php -d display_errors=0 -r ' . escapeshellarg(
    'require ' . escapeshellarg($libFile) . ';'
    . ' require ' . escapeshellarg($dataFile) . ';'
    . ' echo count(shortboost_data());'
);
exec($cmd . ' 2>/dev/null', $out, $rc);
check($rc === 0 && (int) trim(implode('', $out)) > 100, 'shortboost.php + shortboost-data.php load together without redeclare');

$host = trim((string) shell_exec('php -d display_errors=0 -r ' . escapeshellarg(
    'require ' . escapeshellarg($libFile) . '; echo shortboost_host("drive.target.example.org");'
) . ' 2>/dev/null'));
check($host === 'drⅳe.target.example.org', 'shortboost_host still produces homoglyph output');

echo $failed === 0 ? "ALL SHORTFBOOST TESTS PASSED\n" : $failed . " SHORTFBOOST TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);