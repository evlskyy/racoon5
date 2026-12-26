<?php
declare(strict_types=1);

// Regression: Store menulis JSON secara atomic + flock, jadi writer bersamaan
// tidak pernah meninggalkan file parsial atau kehilangan baris.
// Run: php tests/test_store_atomic.php

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/racoon-store-atomic-' . getmypid() . '-' . bin2hex(random_bytes(4));

function reset_store_tmp(string $dir): void
{
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }
    @mkdir($dir, 0700, true);
}

reset_store_tmp($tmp);

$procs = [];
for ($i = 0; $i < 20; $i++) {
    $cmd = [PHP_BINARY, __DIR__ . '/store_worker.php', (string) $i];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
        'DATA_DIR' => $tmp,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ]);
    if (!is_resource($proc)) {
        fwrite(STDERR, "FAIL: tidak bisa spawn worker\n");
        exit(1);
    }
    $procs[] = [$proc, $pipes];
}

$failed = 0;
foreach ($procs as [$proc, $pipes]) {
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0 || trim((string) $out) !== 'ok') {
        fwrite(STDERR, "FAIL worker: code=$code out=$out err=$err\n");
        $failed++;
    }
}

$file = $tmp . '/concurrent.json';
$rows = json_decode((string) file_get_contents($file), true);
if (!is_array($rows)) {
    fwrite(STDERR, "FAIL: JSON tidak valid\n");
    exit(1);
}
if (count($rows) !== 100) {
    $expected = [];
    for ($i = 0; $i < 20; $i++) {
        for ($j = 0; $j < 5; $j++) {
            $expected[] = $i . '-' . $j;
        }
    }
    $missing = array_values(array_diff($expected, array_keys($rows)));
    fwrite(STDERR, 'FAIL: jumlah baris ' . count($rows) . ' != 100; missing=' . implode(',', array_slice($missing, 0, 20)) . "\n");
    $failed++;
}
$tmps = glob($tmp . '/concurrent.json.tmp.*') ?: [];
if ($tmps !== []) {
    fwrite(STDERR, 'FAIL: sisa temp file: ' . implode(', ', $tmps) . "\n");
    $failed++;
}
clearstatcache(true, $file);
$mode = fileperms($file) & 0777;
if ($mode !== 0600) {
    fwrite(STDERR, 'FAIL: concurrent.json permission ' . sprintf('%04o', $mode) . " bukan 0600\n");
    $failed++;
}

// Bersihkan seluruh temp uji, termasuk lock; lock bukan output pengguna.
reset_store_tmp($tmp);

echo $failed === 0 ? "ALL STORE ATOMIC TESTS PASSED\n" : "$failed STORE ATOMIC TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);