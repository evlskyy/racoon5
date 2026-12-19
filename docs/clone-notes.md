# Catatan racoon (2026-12-12)

Catatan operasional agar tidak hilang antar sesi. Semua config di bawah sudah
diuji di lokal Apache `127.0.0.1:8099`.

## Dashboard

- Tabel report terbaru di `index.php` restyle gaya asal: domain chip, halaman
  mono, payload pill, IP, tombol salin URL, detail, dan hapus.
- CSS: `app/assets/dashboard-reports-v4.css` (memakai tema Dracula/Cobra/Ares).
- `app/assets/report-copy.js` mendukung `data-copy` dan `data-copy-value`.
- Report yang tidak punya data fingerprint dapat badge `LAMA` dan catatan di
  bawah tabel.

## Report lama / tanpa fingerprint

- `app/lib/report-v5.php` → `report_v5_is_legacy()` mendeteksi `extra` kosong atau
  `{}`. Report seperti ini tetap ditampilkan dengan field dasar.
- `report.php`: banner "Capture lama".
- `public_share.php` (`/s/<slug>`): catatan "Capture lama".
- Blok fingerprint (TIMEZONE, SECURITYSCAN, FONTS, dll) tidak ditampilkan untuk
  report lama; data tambahan tidak bisa dipulihkan.
- Normalisasi schema:

  ```bash
  cd /opt/racoon
  php bin/normalize-reports.php          # dry-run
  php bin/normalize-reports.php --apply  # tulis + backup
  ```

  Script menambahkan `origin`, `csp`, `extra` (`{}`), `screenshot` (`null`), dan
  `created_at`/`at` bila kurang. Isi `extra` lama tetap `{}`.
- `reports.json.before-normalize-<timestamp>` dibuat otomatis saat `--apply`.

## Login / vault

- Entri browser/password manager bersifat spesifik per mesin. Jika login
  `127.0.0.1:8099` gagal "Username atau password salah", akun itu belum ada
  di instance ini atau sandinya sudah berbeda.
- Kelola akun:

  ```bash
  php bin/user.php list
  php bin/user.php create <username>
  php bin/user.php reset  <username>
  php bin/user.php delete <username> --yes
  ```

- Jangan kirim password sebagai argumen; `bin/user.php` meminta password via
  prompt/stdin. Hapus entri login lama di browser/password manager setelah
  membuat/reset akun.

## Services (systemd user units)

- `racoon-skyx.service`: ExecStart menunjuk
  `/opt/racoon/skyx_queue.py`.
- `racoon-nexus-batch.service`: ExecStart menunjuk
  `/opt/racoon/nexus/nexus_batch.py`.
- Kedua unit sebelumnya menunjuk `~/racoon` (path lama
  yang tidak ada), sehingga skyX crash loop dan nexus batch gagal. Path sudah
  dikoreksi, `daemon-reload`, lalu service di-restart/dijalankan.
- Jika proyek dipindah/rename, update kedua ExecStart, lalu
  `systemctl --user daemon-reload` dan restart/start.
- Cek: `bash bin/status.sh` → 19 OK, 0 problem.

## Deploy `/s/<slug>`

- Contoh: `deploy/apache/racoon.conf`, `deploy/nginx/racoon.conf`,
  dan `deploy/README.md`.
- Aturan inti Apache:
  ```apache
  RewriteRule ^s/([a-f0-9]{24,25})\.json$ /public_share.php?slug=$1&json=1 [L,QSA]
  RewriteRule ^s/([a-f0-9]{24,25})$ /public_share.php?slug=$1 [L,QSA]
  ```
- Nginx: satu location untuk `.json` dan satu untuk HTML, keduanya memanggil
  `public_share.php` dengan `QUERY_STRING slug=...` lalu `fastcgi_pass` ke
  PHP-FPM.
- Local Apache (`~/.config/racoon/apache/httpd.conf`) sudah memuat
  `mod_rewrite` dan memakai aturan ini.
- Simpan `reports.json`/`shares.json` di luar docroot.
- Uji deploy: `curl -I http://HOST/s/<slug>` dan
  `curl -I http://HOST/s/<slug>.json` (200 `text/html` / `application/json`).