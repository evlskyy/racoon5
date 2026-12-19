<?php
declare(strict_types=1);

// Antrian perintah sesi persisten per bid (rac_bid/rac_bid).
// Satu file JSON per sesi di DATA_DIR/session-queue/<bid>.json:
//   {pid, last_seen, commands:[{id,code,ts}], in_flight:{id:ts}, results:[{id,result,ts}]}
// Collector melakukan long-poll ke beacon.php dan mengeksekusi perintah
// yang dikirim operator dari halaman Sesi. Hanya operator pemilik/admin
// yang boleh mengisi antrian (pengecekan dilakukan pemanggil).

function session_queue_dir(): string
{
    $dir = DATA_DIR . '/session-queue';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function session_queue_path(string $bid): string
{
    return session_queue_dir() . '/' . preg_replace('/[^a-z0-9_-]/i', '', $bid) . '.json';
}

function session_queue_base(): array
{
    return ['commands' => [], 'in_flight' => [], 'results' => [], 'last_seen' => 0, 'pid' => ''];
}

function session_queue_read(string $bid): array
{
    $file = session_queue_path($bid);
    if (!is_file($file)) {
        return session_queue_base();
    }
    $fp = @fopen($file, 'r');
    if (!$fp) {
        return session_queue_base();
    }
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $q = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($q) ? array_merge(session_queue_base(), $q) : session_queue_base();
}

// Satu-satunya jalur tulis: read-modify-write di bawah lock yang sama.
function session_queue_update(string $bid, callable $mutate): array
{
    $file = session_queue_path($bid);
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return session_queue_base();
    }
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $q = is_string($raw) ? json_decode($raw, true) : null;
    $q = is_array($q) ? array_merge(session_queue_base(), $q) : session_queue_base();
    $q = (array) $mutate($q);
    $json = json_encode($q);
    if ($json !== false) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $json);
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $q;
}

function session_queue_write(string $bid, array $q): void
{
    session_queue_update($bid, static fn (array $current): array => $q);
}

function session_queue_push(string $bid, string $pid, string $code): string
{
    $id = bin2hex(random_bytes(8));
    session_queue_update($bid, static function (array $q) use ($id, $pid, $code): array {
        $q['commands'][] = ['id' => $id, 'code' => $code, 'ts' => time()];
        $q['pid'] = $pid;
        return $q;
    });
    return $id;
}

function session_queue_result(string $bid, string $pid, string $id, string $result): void
{
    session_queue_update($bid, static function (array $q) use ($pid, $id, $result): array {
        // Hanya terima hasil untuk perintah yang benar-benar sudah dikirim ke sesi ini.
        if (!isset($q['in_flight'][$id])) {
            return $q;
        }
        unset($q['in_flight'][$id]);
        $q['results'][] = ['id' => $id, 'result' => $result, 'ts' => time()];
        if (count($q['results']) > 100) {
            $q['results'] = array_slice($q['results'], -100);
        }
        $q['pid'] = $pid;
        $q['last_seen'] = time();
        return $q;
    });
}

// Batasi long-poll paralel supaya endpoint publik tidak menghabiskan worker.
// Kuota per sesi (bid) dipisah dari kuota total: satu klien tidak bisa memakai
// semua worker, dan kuota satu sesi tidak menutup sesi pengguna lain.
function session_poll_acquire(string $key, int $maxPerKey = 4, int $maxTotal = 32): ?array
{
    $file = session_queue_dir() . '/.poll-slots.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return null;
    }
    flock($fp, LOCK_EX);
    $now = time();
    $data = json_decode((string) stream_get_contents($fp), true);
    $slots = is_array($data['slots'] ?? null) ? $data['slots'] : [];
    $slots = array_filter(
        $slots,
        static fn ($s): bool => is_array($s) && is_int($s['ts'] ?? null) && $s['ts'] > $now - 45
    );
    $key = substr((string) preg_replace('/[^a-z0-9_-]/i', '', $key), 0, 32);
    if ($key === '') {
        $key = 'anon';
    }
    $forKey = 0;
    foreach ($slots as $s) {
        if (($s['key'] ?? '') === $key) {
            $forKey++;
        }
    }
    if ($forKey >= $maxPerKey || count($slots) >= $maxTotal) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return null;
    }
    $token = bin2hex(random_bytes(6));
    $slots[$token] = ['key' => $key, 'ts' => $now];
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string) json_encode(['slots' => $slots]));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return ['file' => $file, 'token' => $token];
}

function session_poll_release(array $slot): void
{
    $file = (string) ($slot['file'] ?? '');
    if ($file === '') {
        return;
    }
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return;
    }
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $data = json_decode((string) $raw, true);
    $slots = is_array($data['slots'] ?? null) ? $data['slots'] : [];
    unset($slots[(string) ($slot['token'] ?? '')]);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string) json_encode(['slots' => $slots]));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

// Bersihkan antrean lama agar disk tidak terus terisi.
function session_queue_gc(int $maxAge = 86400): void
{
    foreach (glob(session_queue_dir() . '/*.json') ?: [] as $file) {
        $mtime = @filemtime($file);
        if ($mtime !== false && $mtime < time() - $maxAge) {
            @unlink($file);
        }
    }
}
