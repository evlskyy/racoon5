#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI only\n');
}

require_once __DIR__ . '/../app/config.php';
require_once __DIR__ . '/../app/lib/store.php';
require_once __DIR__ . '/../app/lib/auth.php';
require_once __DIR__ . '/../app/lib/report-v5.php';

$apply = in_array('--apply', $argv, true);
$reports = reports_store()->all();
$updates = [];
$legacy = 0;

foreach ($reports as $id => $report) {
    if (report_v5_is_legacy($report)) {
        $legacy++;
    }

    $original = $report;
    $report['origin'] ??= report_v5_origin((string) ($report['url'] ?? ''));
    $report['csp'] ??= '';
    $report['extra'] ??= '{}';
    $report['screenshot'] ??= null;

    if (!isset($report['created_at']) || $report['created_at'] === null) {
        $ts = strtotime((string) ($report['at'] ?? ''));
        $report['created_at'] = $ts === false ? time() : $ts;
    }
    if (empty($report['at'])) {
        $report['at'] = date('c', (int) $report['created_at']);
    }

    if ($report !== $original) {
        $updates[(string) $id] = $report;
    }
}

echo "Reports: " . count($reports) . "\n";
echo "Legacy (no fingerprint data): " . $legacy . "\n";
echo "Needs normalization: " . count($updates) . "\n";

if (!$apply) {
    echo "Dry-run. Jalankan dengan --apply untuk menulis (membuat backup otomatis).\n";
    exit(0);
}

if ($updates === []) {
    echo "Tidak ada perubahan.\n";
    exit(0);
}

$backup = DATA_DIR . '/reports.json.before-normalize-' . date('YmdHis');
if (!copy(DATA_DIR . '/reports.json', $backup)) {
    fwrite(STDERR, "Gagal membuat backup di $backup\n");
    exit(1);
}

foreach ($updates as $id => $report) {
    reports_store()->update((string) $id, $report);
}

echo "Normalized " . count($updates) . " report(s).\n";
echo "Backup: $backup\n";
echo "Catatan: kolom extra tidak bisa dipulihkan untuk report lama; isi tetap {} .\n";