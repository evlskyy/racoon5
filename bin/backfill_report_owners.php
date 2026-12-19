<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

// Backfill owner_id untuk laporan lama dari pemilik payload.
// Run: php bin/backfill_report_owners.php [--dry-run]

$root = dirname(__DIR__);
require_once $root . '/app/config.php';
require_once $root . '/app/lib/store.php';
require_once $root . '/app/lib/auth.php';

$dryRun = in_array('--dry-run', $argv, true);
$reports = reports_store()->all();
$payloads = payloads_store()->all();
$bySlug = [];
foreach ($payloads as $payload) {
    $bySlug[(string) ($payload['slug'] ?? '')] = $payload;
}

$changed = 0;
$skipped = 0;
foreach ($reports as $id => $report) {
    if (!empty($report['owner_id'])) {
        continue;
    }
    $payload = $bySlug[(string) ($report['pid'] ?? '')] ?? null;
    $owner = $payload !== null ? (string) ($payload['owner_id'] ?? '') : '';
    if ($owner === '') {
        $skipped++;
        continue;
    }
    if (!$dryRun) {
        reports_store()->update((string) $id, ['owner_id' => $owner]);
    }
    $changed++;
}

printf("%s: updated=%d skipped_no_owner=%d\n", $dryRun ? 'DRY-RUN' : 'DONE', $changed, $skipped);
exit(0);