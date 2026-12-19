<?php
declare(strict_types=1);

// Konfigurasi dasar. Untuk produksi ganti ke MySQL di lib/db.php nanti.
define('APP_NAME', 'racoon⁵');
// URL publik instalasi (opsional). Isi lewat environment APP_URL, mis.
// APP_URL=https://racoon.example.com; bila kosong, halaman memakai host
// dari request yang sedang berjalan. Di Docker nilainya dari docker-compose/.env.
define('APP_URL', rtrim(trim((string) getenv('APP_URL')), '/'));
// Gerbang login tersamarkan. Pindahkan lewat env PANEL_PATH bila perlu;
// rule RewriteRule di httpd.conf/racoon-rewrites.conf harus ikut disesuaikan.
define('PANEL_PATH', trim((string) (getenv('PANEL_PATH') ?: 'manage'), '/'));
define('RAC_LOGIN_PATH', PANEL_PATH);
define('DATA_DIR', dirname(dirname(__DIR__)) . '/racoon-data');
const MAX_DOM    = 400000;   // byte maks DOM yang disimpan
const MAX_BODY   = 600000;   // byte maks request beacon

date_default_timezone_set('Asia/Jakarta');

if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0700, true);
}

function e($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_response($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}