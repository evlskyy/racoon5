<?php
declare(strict_types=1);

/**
 * WAF dashboard helpers: SQLite access (no shell, no python helper) and
 * safe service control. Kept in its own include so it can be unit-tested
 * without booting the full session/admin stack.
 */

/**
 * Path of the WAF SQLite log. Override with RACOOON_WAF_DB for custom
 * deployments / tests.
 */
function wafc_db_path(?string $baseDir = null): string
{
    $override = getenv('RACOOON_WAF_DB');
    if (is_string($override) && $override !== '') {
        return $override;
    }
    $base = $baseDir ?? dirname(__DIR__, 2);
    // Dua layout yang beredar: deploy docker (/var/www/racoon-data/plugins/skyproxy/...)
    // dan instalasi native (plugin di racoon-data/plugins/<id>/data/<plugin id>).
    // Pakai yang ada; kalau tidak ada, default ke native supaya error jelas
    // di log dan dashboard kosong (bukan salah path).
    $candidates = [
        $base . '/racoon-data/plugins/skyproxy/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3',
        $base . '/racoon-data/plugins/racoonwan-waf/data/racoonwan-skyproxy-waf/waf-log.sqlite3',
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) {
            return $path;
        }
    }
    return $candidates[1];
}

/**
 * Jalankan proses dengan argv array (tanpa shell). Nilai user tidak pernah
 * lewat parser shell.
 *
 * @return array{0:string,1:int} [stdout, exit code]
 */
function wafc_run(array $argv, int $timeout = 10): array
{
    if ($argv === []) {
        return ['', -1];
    }
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($argv, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['', -1];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $start = time();
    $exit = -1;
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]);
        $out .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exit = $status['exitcode'];
            break;
        }
        if (time() - $start > $timeout) {
            proc_terminate($proc, 9);
            $exit = -1;
            break;
        }
        usleep(20000);
    }
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    proc_close($proc);
    return [$out, $exit];
}

/**
 * Status unit systemd tanpa shell (argv array).
 */
/**
 * Label status unit untuk tampilan, terbahasa (aktif/nonaktif/tidak ada).
 */
function wafc_status_label(string $status): string
{
    $map = [
        'active' => 'wafdash.status_active',
        'inactive' => 'wafdash.status_inactive',
        'failed' => 'wafdash.status_inactive',
        'activating' => 'wafdash.status_unknown',
        'deactivating' => 'wafdash.status_unknown',
        'unknown' => 'wafdash.status_unknown',
        'tidak ada' => 'wafdash.status_missing',
    ];
    return t($map[$status] ?? 'wafdash.status_unknown');
}

function wafc_service_status(string $unit, bool $userScope = false): string
{
    if (!preg_match('/^[a-zA-Z0-9@._:-]{1,128}$/', $unit)) {
        return 'tidak ada';
    }
    $base = $userScope ? ['systemctl', '--user'] : ['systemctl'];
    [$out, $exit] = wafc_run([...$base, 'is-active', $unit], 5);
    // systemctl exit non-zero sah untuk unit mati/ tidak ada; stdout tetap
    // informasi yang berguna, jadi pakai stdout bila ada.
    $out = trim($out);
    if ($out !== '') {
        // Unit yang tidak ada di scope ini bisa melaporkan "inactive" (bukan
        // "tidak ada"). Cek LoadState supaya fallback ke scope lain tidak
        // salah dikatakan hidup/matikan.
        if (in_array($out, ['inactive', 'failed', 'unknown'], true)) {
            [$ls] = wafc_run([...$base, 'show', '-p', 'LoadState', $unit], 5);
            if (trim($ls) === 'LoadState=not-found') {
                return 'tidak ada';
            }
        }
        return $out;
    }
    return $exit === 0 ? 'active' : 'tidak ada';
}

/**
 * Baca baris keputusan WAF dari SQLite tanpa shell dan tanpa python.
 * Parameter selalu terikat (prepared statement) sehingga SQL tidak bisa
 * dimodifikasi dari input user.
 */
function wafc_sqlite_json(string $sql, array $params = []): array
{
    return wafc_sqlite_query(wafc_db_path(), $sql, $params);
}

/**
 * Sama seperti wafc_sqlite_json tapi jalan pada file DB spesifik (dipakai
 * untuk DB pelengkap seperti skyproxy-flows-lab.sqlite3 yang path-nya berbeda).
 */
function wafc_sqlite_query(string $db, string $sql, array $params = []): array
{
    if (!is_file($db)) {
        return [];
    }
    try {
        $pdo = new PDO('sqlite:' . $db, null, null, [
            PDO::ATTR_TIMEOUT => 5,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->query('PRAGMA query_only = ON');
        $stmt = $pdo->prepare($sql);
        foreach ($params as $i => $value) {
            $stmt->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('wafc_sqlite_query: ' . $e->getMessage());
        return [];
    }
}