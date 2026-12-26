<?php
declare(strict_types=1);

// Penyimpanan sederhana: satu file JSON per koleksi, terikat flock.
// Cukup untuk self-host tunggal. Kalau nanti butuh banyak user/besar,
// ganti kelas ini ke mysqli tanpa mengubah caller.
final class Store
{
    private string $file;
    private bool $numbered;

    public function __construct(string $name, bool $numbered = false)
    {
        $this->numbered = $numbered;
        $this->file = DATA_DIR . '/' . preg_replace('/[^a-z0-9_]/i', '', $name) . '.json';
        $this->ensureFile();
    }

    private function ensureFile(): void
    {
        if (is_file($this->file)) {
            return;
        }
        // Check-then-write di luar lock bisa menghapus data yang baru ditulis
        // proses lain. Di dalam lock, cek ulang sebelum menulis [].
        $this->withLock(function (): void {
            if (!is_file($this->file)) {
                $this->writeRaw([]);
            }
        }, true);
    }

    private function readRaw(): array
    {
        $raw = @file_get_contents($this->file);
        if ($raw === false || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private function writeRaw(array $rows): void
    {
        $tmp = $this->file . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(6));
        try {
            $json = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false || @file_put_contents($tmp, $json) === false) {
                throw new RuntimeException('Gagal menulis ' . $this->file);
            }
            @chmod($tmp, 0600);
            $fp = fopen($tmp, 'r+');
            if ($fp === false) {
                throw new RuntimeException('Gagal membuka temp ' . $tmp);
            }
            fflush($fp);
            if (function_exists('fsync')) {
                @fsync($fp);
            }
            fclose($fp);
            if (!@rename($tmp, $this->file)) {
                throw new RuntimeException('Gagal menulis ' . $this->file);
            }
            @chmod($this->file, 0600);
            $dir = @fopen(dirname($this->file), 'r+');
            if ($dir !== false) {
                if (function_exists('fsync')) {
                    @fsync($dir);
                }
                fclose($dir);
            }
        } catch (Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
    }

    private function withLock(callable $fn, bool $exclusive)
    {
        $fp = fopen($this->file . '.lock', 'c+');
        if (!$fp) {
            throw new RuntimeException('Tidak bisa membuka lock ' . $this->file);
        }
        if (!flock($fp, $exclusive ? LOCK_EX : LOCK_SH)) {
            fclose($fp);
            throw new RuntimeException('Tidak bisa mengunci ' . $this->file);
        }
        try {
            return $fn();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** @return array<string,array> */
    public function all(): array
    {
        return $this->withLock(fn (): array => $this->readRaw(), false);
    }

    private function write(array $rows): void
    {
        $this->withLock(function () use ($rows): void {
            $this->writeRaw($rows);
        }, true);
    }

    public function find(string $id): ?array
    {
        foreach ($this->all() as $row) {
            if (($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        return null;
    }

    public function add(array $row): array
    {
        return $this->withLock(function () use ($row): array {
            $rows = $this->readRaw();
            if ($this->numbered) {
                $this->ensureSeq($rows);
                if (empty($row['seq'])) {
                    $row['seq'] = $this->nextSeq($rows);
                }
            }
            if (!isset($row['id'])) {
                $row['id'] = bin2hex(random_bytes(8));
            }
            $row['created_at'] = $row['created_at'] ?? date('c');
            $rows[$row['id']] = $row;
            $this->writeRaw($rows);
            return $row;
        }, true);
    }

    public function update(string $id, array $data): ?array
    {
        return $this->withLock(function () use ($id, $data): ?array {
            $rows = $this->readRaw();
            if (!isset($rows[$id])) {
                return null;
            }
            $rows[$id] = array_merge($rows[$id], $data, ['id' => $id]);
            $this->writeRaw($rows);
            return $rows[$id];
        }, true);
    }

    public function delete(string $id): bool
    {
        return $this->withLock(function () use ($id): bool {
            $rows = $this->readRaw();
            if (!isset($rows[$id])) {
                return false;
            }
            unset($rows[$id]);
            $this->writeRaw($rows);
            return true;
        }, true);
    }

    public function findBySeq(int $seq): ?array
    {
        if ($seq < 1) {
            return null;
        }
        foreach ($this->all() as $row) {
            if ((int) ($row['seq'] ?? 0) === $seq) {
                return $row;
            }
        }
        return null;
    }

    /** Beri nomor urut permanen pada baris lama yang belum punya seq. */
    public function migrateSeq(): bool
    {
        if (!$this->numbered) {
            return false;
        }
        return $this->withLock(function (): bool {
            $rows = $this->readRaw();
            $changed = $this->ensureSeq($rows);
            if ($changed) {
                $this->writeRaw($rows);
            }
            return $changed;
        }, true);
    }

    private function nextSeq(array $rows): int
    {
        $max = 0;
        foreach ($rows as $row) {
            $max = max($max, (int) ($row['seq'] ?? 0));
        }
        return $max + 1;
    }

    private function ensureSeq(array &$rows): bool
    {
        $max = 0;
        $missing = [];
        foreach ($rows as $key => $row) {
            if (!empty($row['seq'])) {
                $max = max($max, (int) $row['seq']);
            } else {
                $missing[$key] = $row;
            }
        }
        if ($missing === []) {
            return false;
        }
        uasort($missing, static fn (array $a, array $b): int => self::seqTime($a) <=> self::seqTime($b));
        $next = $max + 1;
        foreach (array_keys($missing) as $key) {
            $rows[$key]['seq'] = $next++;
        }
        return true;
    }

    private static function seqTime(array $row): int
    {
        foreach (['created_at', 'at'] as $field) {
            $value = $row[$field] ?? null;
            if (is_numeric($value)) {
                return (int) $value;
            }
            if (is_string($value) && $value !== '') {
                $time = strtotime($value);
                if ($time !== false) {
                    return $time;
                }
            }
        }
        return 0;
    }
}

/** URL kanonis report: nomor urut bila ada, fallback id lama. */
function report_url(array $report): string
{
    if (!empty($report['seq'])) {
        return '/reports/' . (int) $report['seq'];
    }
    return 'report.php?id=' . rawurlencode((string) ($report['id'] ?? ''));
}
