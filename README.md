# racoon clone (v1)

Implementasi ulang fitur inti blind XSS: payload unik, collector (beacon), dasbor, detail laporan (DOM & storage), catatan dengan dukungan ASCII art, serta halaman profil dengan foto dan pilihan bahasa ID/EN. Bukan ezXSS asli.

## Struktur Direktori

```
racoon/
  index.php        Dasbor (statistik & laporan terbaru)
  login.php        Halaman login
  logout.php       Keluar sesi
  payloads.php     CRUD payload
  report.php       Detail laporan (DOM, storage, cookie, IP, UA)
  notes.php        Daftar catatan user
  note.php         Buat/ubah/hapus catatan (ASCII art)
  profil.php       Profil user (statistik catatan, payload, laporan)
  pengaturan.php   Ganti nama & upload/hapus foto profil
  avatar.php       Serve foto profil user aktif
  beacon.php       Endpoint koleksi publik (POST JSON)
  p.php            JS payload yang di-inject ke target
  proxy.php        Panel status, tester, & riwayat proxy (Lab/Public)
  flows.php        UI lengkap skyProxy lab (daftar, detail, replay/mock/block)
  lib/proxy.php    Konfigurasi proxy, tester, allowlist, history
  lib/proxy-flow.php Klien API /__sky/flows untuk flows.php
  lib/alerts.php   Notifikasi email/Telegram/Slack/Discord/callback
  lib/settings.php Pengaturan global (killswitch)
  lib/api_keys.php Penyimpanan kunci API/hash
  lib/shares.php   Tautan bagikan laporan publik
  lib/i18n-extra.php Teks untuk alert/API/share/admin
  alerts.php       Tujuan notifikasi + uji
  apikeys.php      Pengelolaan kunci API
  admin.php        Pengaturan admin (killswitch)
  api.php          API JSON baca-saja (token Bearer)
  public_share.php Tautan bagikan laporan publik baca-saja
  replica/recon.md Peta recon ezXSS
  replica/features.csv Matriks fitur
  docs/clone-notes.md Catatan dasbor/laporan/login/deploy
  ops/             Ops kit (bukti, karantina, status)
  assets/proxy-flow.css Tema panel alur (dark/indigo)
  lib/             Modul auth, store, layout, i18n, totp, telegram
  bin/init.php     Skrip buat/reset user
  bin/user.php     List/create/reset/delete user (CLI)
  bin/normalize-reports.php  Normalisasi skema laporan lama (dry-run/--apply)
  assets/dashboard-reports.css  Gaya baris laporan dasbor gaya ezXSS
  deploy/apache/   Contoh virtual host Apache untuk /s/<slug>
  deploy/nginx/    Contoh server block Nginx untuk /s/<slug>
  deploy/README.md Langkah deploy & verifikasi /s/<slug>
racoon-data/     Penyimpanan JSON (users, payloads, laporan, catatan), avatars/, & telegram.json
skyProxy.py        Persistent WebSocket/HTTP proxy (mode `serve`)
skyproxy_lab.py    Lab proxy lokal: routing, middleware, cache SQLite, webhook async
skyProxy-lab.json  Contoh konfigurasi lab lokal
tests/test_skyProxy_lab.py
tests/test_filters.php   Pengujian validator filter domain/wildcard
```

## Instalasi cepat (publik)

Satu baris (installer Python, butuh Docker + git):

```bash
curl -fsSL https://<HOST-ANDA>/install | python3 -I -
```

Contoh lokal (dari checkout ini):

```bash
python3 -I install.py --local --domain racoon.domainkamu.com
```

Mode non-interaktif (CI/VPS):

```bash
RACOON_REPO=https://github.com/<OWNER>/racoon.git \
  python3 -I install.py --yes --domain racoon.domainkamu.com --dir /opt/racoon --admin admin
```

Wizard satu sesi (mode, domain, tunnel Cloudflare, admin):

```bash
python3 -I install.py --wizard
```

Wizard menanyakan mode (`[1]` lokal/lab atau `[2]` via Cloudflare Tunnel Kamu), domain, token Cloudflare API (input tersembunyi), username admin, dan sandi (tersembunyi + konfirmasi) di satu terminal. Pada mode publik, installer memakai tunnel milik akun Cloudflare kamu sendiri: tunnel bernama `racoon` dibuat atau dipakai ulang, ingress dibatasi ke collector (`blind:18081`) dengan catch-all 404, dan DNS CNAME proxied diarahkan ke `<tunnel-id>.cfargotunnel.com`. Dashboard tetap lokal di `127.0.0.1`. Token Cloudflare dibaca dari input tersembunyi, env `CF_API_TOKEN`, atau `~/.config/cloudflare/racoon-api.env`.

Non-interaktif: `python3 -I install.py --wizard --yes --mode public --domain racoon.domainkamu.com` (sandi admin digenerate dan ditampilkan sekali). `--dry-run` hanya menampilkan rencana.

Installer akan: cek Docker/Compose, clone/copy source, tulis `.env`, jalankan `docker compose up -d --build`, lalu membuat user admin (password diminta tersembunyi).

## Pengaturan pengguna & sandi

Jalankan perintah ini di terminal:

```bash
cd /opt/racoon
php bin/init.php admin
```

Skrip meminta password secara tersembunyi. Panjang password minimal 8 karakter. Ganti `admin` dengan username pilihanmu. Jangan mengirim password sebagai argumen (`php bin/init.php user pass`) agar tidak terekam di riwayat shell (`ps`).

Untuk mereset password user yang sudah ada:

```bash
php bin/init.php admin --update
```

Data user disimpan di `../racoon-data/users.json` dalam bentuk hash bcrypt. File ini berada di luar docroot sehingga aman dari akses web.

Kelola akun dari CLI (tanpa membuka password di repo):

```bash
php bin/user.php list
php bin/user.php create <username>
php bin/user.php reset  <username>
php bin/user.php delete <username> --yes
```

> Catatan kredensial: entri login tersimpan di browser/password manager bersifat spesifik per mesin. Jika entri lama untuk `127.0.0.1:8099` menampilkan "Username atau password salah", akun itu belum ada di instance ini atau sandinya sudah berbeda. Hapus entri lama, lalu buat/reset akun dengan `bin/user.php` atau `bin/init.php`; jangan mengirim password sebagai argumen agar tidak terekam di riwayat shell.

Untuk menjalankan aplikasi secara lokal (development):

```bash
php -S 127.0.0.1:8099 -t .
```

Buka `http://127.0.0.1:8099/login.php` di browser. Untuk production, gunakan folder ini sebagai docroot dengan Apache dan pastikan folder `racoon-data` memiliki izin tulis untuk PHP.

## 2FA & Telegram (Opsional)

### Google Authenticator (2FA)
1. Masuk ke aplikasi, klik avatar di kanan atas, lalu buka **Pengaturan**.
2. Pilih **Autentikasi dua faktor (2FA)** dan masukkan password saat ini untuk memulai.
3. Masukkan kunci base32 ke aplikasi Authenticator (mendukung TOTP).
4. Masukkan kode 6 digit dari aplikasi untuk mengaktifkan.
5. Simpan 8 kode pemulihan yang muncul di layar pada password manager Anda.
6. Login berikutnya memerlukan password dan kode 6 digit (atau kode pemulihan satu kali pakai).

Default 2FA dalam kondisi mati. Secret TOTP disimpan di `users.json`, sedangkan recovery code disimpan sebagai hash. Sesi pending berlaku 5 menit, dan 5 kali salah memasukkan kode akan menghapus sesi tersebut.

### Alert Telegram (halaman Alert, bukan Profil)
1. Buat bot melalui `@BotFather` di Telegram untuk mendapatkan token.
2. Kirim pesan `/start` ke bot Anda, lalu ambil chat ID melalui:
   `https://api.telegram.org/bot<TOKEN>/getUpdates` (lihat nilai `chat.id`).
3. Buka halaman **Alert**, isi token dan chat ID pada kolom **Telegram**, lalu simpan dan uji kirim. Kolom Telegram hanya ada di halaman Alert, bukan di Profil.
4. Sistem akan mengirim alert otomatis untuk event login berhasil/gagal, proses 2FA, serta perubahan status 2FA beserta informasi waktu, IP, dan User-Agent.

Token alert destinasi disimpan di `racoon-data/alerts.json` (chmod 0600). Untuk alert keamanan (`security_alert`), token/chat ID masih dibaca dari environment `TELEGRAM_BOT_TOKEN`/`TELEGRAM_CHAT_ID` atau `racoon-data/telegram.json`; UI Profil tidak lagi menyimpan Telegram.

## Fitur Utama

- **Bahasa ID/EN:** Tombol pemilih bahasa tersedia di pojok kanan atas (disimpan di cookie `racoon_lang`, default `id`).
- **Profil & Pengaturan:** Kelola nama, foto profil (JPG/PNG/GIF/WEBP, maks 2 MB), dan lihat statistik.
- **Notes:** Catatan per user dengan dukungan teks biasa dan pratinjau ASCII art (monospace).
- **Payload & Laporan:** CRUD payload blind XSS dan laporan detail penangkapan data.
- **Filter Allow / Deny:** Batasi domain target pada payload menggunakan domain spesifik atau wildcard (`*.example.com`). Callback hanya disimpan jika origin target sesuai aturan.
- **Keamanan:** Proteksi brute-force login (maksimal 10 percobaan gagal per IP+username dalam 15 menit menghasilkan HTTP 429), header keamanan lengkap (CSP, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, COOP/CORP), dan cookie session `Secure`.

### Aturan Filter Allow / Deny

Filter mencocokkan origin halaman tempat payload dipasang:
- Allow `example.com`: Hanya origin `example.com` yang disimpan (subdomain tidak ikut).
- Allow `*.example.com`: Subdomain seperti `a.example.com` disimpan, apex domain tidak.
- Deny `*.internal.test`: Menolak subdomain internal meskipun aturan allow meloloskannya.

Tanpa filter, semua origin akan dikumpulkan.

## Fitur tambahan dari ezXSS (2026-12-12)

- **Alert destinasi** (`alerts.php`): email, Telegram, Slack, Discord, dan callback JSON.
  Simpan token/webhook di `racoon-data/alerts.json` (di luar docroot). Gunakan
  **Uji kirim** untuk menguji semua kanal yang aktif. Beacon otomatis mengirim
  alert ke owner payload saat ada laporan baru.
- **Kunci API** (`apikeys.php` + `api.php`): buat kunci read-only untuk
  `surface=me`, `surface=payloads`, dan `surface=reports` (opsional `full=1`).
  Token hanya ditampilkan sekali saat dibuat; yang disimpan hanya SHA-256 hash.
  Contoh:
  ```bash
  curl -H "Authorization: Bearer ***" "https://public.domainkamu.com/api.php?surface=reports&limit=50"
  ```
- **Penangkapan fingerprint** (`p.php` + `beacon.php`): payload kini
  mengirim platform, language, timezone, screen/viewport, capabilities,
  hardware, browser, WebGL fingerprint, canvas fingerprint, fonts, dan
  security scan (CSP, cookie analysis, forms, third-party resources, global
  variables). Data disimpan di kolom `extra` laporan.
- **Bagikan laporan** (`report.php` + `public_share.php`): tampilan laporan
  bergaya ezXSS v5 (baris field, tombol salin, block Cookies/Local Storage/
  Session Storage/DOM, dan blok fingerprint: timezone, security scan, layar,
  viewport, kapabilitas, hardware, browser, WebGL, canvas, fonts). Buat tautan
  publik read-only dengan pilihan kolom (`uri`, `origin`, `ip`, `referer`,
  `payload`, `useragent`, `cookies`, `dom`, `localstorage`, `sessionstorage`,
  `csp`, `screenshot`, `created_at`, `extra`) dan kedaluwarsa 1 jam/24 jam/7
  hari/tidak pernah. Cabut tautan kapan saja. Untuk URL gaya ezXSS,
  `/s/<slug>` dan `/s/<slug>.json` sudah di-rewrite di Apache lokal.
- **Arsip laporan** (`report.php`): ubah status arsip tanpa menghapus data.
- **Killswitch global** (`admin.php`, admin only): saat aktif, `beacon.php`
  mengembalikan 204 dan tidak menyimpan laporan baru.
- **Audit log** (`audit.php`, admin only): append-only JSONL di
  `racoon-data/audit.jsonl` dengan hash chain (`prev` + `sha256`). Mencatat
  login/2FA, input/tangkap laporan dan bagikan, kunci API, killswitch, alert, dan
  pengaturan. Token/webhook, URL berquery, dan field berlabel `password`,
  `token`, `cookie`, `api_key`, `secret`, `authorization` disensor;
  `audit_verify()` membaca ulang file baris demi baris dan menunjuk baris yang
  rusak; tombol unduh mengekspor CSV lengkap dengan hash. Login/testuser tidak
  boleh membuka `audit.php` (403).
- **Recon map** untuk ezXSS ada di `replica/recon.md` dan `replica/features.csv`.

Catatan: fitur `users/roles`, `extensions`, `install/update`, dan log request penuh masih belum ditiru. Builder payload kini mendukung `pages`, `custom JS`, mode persistent (marker localStorage/sessionStorage), spider link same-origin (maks 5), dan pilihan koleksi DOM/localStorage/sessionStorage/cookies/fingerprint. `/sessions.php` mengelompokkan laporan per klien+payload dengan jendela 30 menit; `p.php` juga menangkap pelanggaran CSP lewat `securitypolicyviolation`. Screenshot belum ditarik karena butuh html2canvas/ekstensi browser. Audit log baru mencatat aksi aplikasi yang jelas (login/logout, CRUD payload, bagikan laporan, kunci API, killswitch, alert), bukan seluruh HTTP request.
Console sengaja tidak dibuat karena itu eksekusi kode server dari browser.

## Persistent proxy, spider, dan header CSP (2026-12-13)

- `tools/inject_addon.py` (mitmproxy addon) menginjeksi `p.php` ke setiap HTML dan
  mengirim snapshot seluruh header respons (termasuk `Content-Security-Policy`,
  `Report-To`, `Report-Uri`, dan header keamanan lain) ke collector. CSP header/meta
  di-strip default agar payload jalan; salinan CSP asli tetap dikumpulkan dan
  dianalisis di laporan. Set `RACOON_STRIP_CSP=0` untuk mode "uji apakah CSP memblokir".
- `tools/spider.py` crawler same-origin di headless Chromium lewat proxy tersebut. Default
  hanya host yang sama (opsi `--allow-subdomains`), memakai `robots.txt`, dan membatasi
  jumlah halaman/link. Tidak menyusuri cross-origin dan tidak menjalar lama.
  Payload built-in di `p.php` tetap hanya mengirim maks 5 link same-origin sebagai
  laporan ringan (tanpa DOM/localStorage/sessionStorage); crawler eksternal yang
  menjelajahi banyak halaman adalah `tools/spider.py`.
- Laporan yang lewat proxy punya kolom **Header respons** (`lib/csp.php`, `lib/report-v5.php`):
  semua header + analisis CSP (kebijakan, `unsafe-inline`/`unsafe-eval`/`data:`,
  wildcard scheme, `frame-ancestors`, dan status reporting). Uji lokal: 6 halaman
  menghasilkan 6 laporan baru, dan laporan CSP menampilkan header plus analisis.
- Akses cepat: menu **Tools** (`tools.php`) menampilkan status proxy dan perintah.
  Prasyarat: mitmproxy (`mitmdump`) dan Chromium. Untuk HTTPS browser perlu CA mitmproxy;
  spider memakai `--ignore-certs-errors`. Injector hanya menyiapkan HTML; proteksi target
  lain (Trusted Types, redirect, JS yang memblokir skrip) tetap bisa mencegah eksekusi.

## Dasbor, laporan lama & deploy (2026-12-12)

Catatan lengkap: `docs/clone-notes.md`.

- Dasbor laporan terbaru kini restyle seperti ezXSS: baris dengan domain chip, halaman mono, payload pill, IP, tombol salin URL, detail, dan hapus. CSS `assets/dashboard-reports.css` memakai tema aplikasi (Dracula/Cobra/Ares).
- Laporan lama yang tidak punya data fingerprint (`extra` kosong/{} — capture sebelum fitur fingerprint) tetap terbaca. Di `report.php` muncul banner "Capture lama"; di `/s/<slug>` ada catatan singkat. Blok fingerprint tidak ditampilkan dan data tambahan tidak bisa dipulihkan.
- Normalisasi schema: `php bin/normalize-reports.php` (dry-run default) atau `php bin/normalize-reports.php --apply` untuk menulis. Script menambahkan `origin`, `csp`, `extra` (`{}`), `screenshot` (`null`), dan `created_at`/`at` bila kurang, dengan backup `reports.json.before-normalize-<timestamp>`. Isi `extra` lama tetap kosong karena tidak dapat direkonstruksi.
- Badge `LAMA` di dasbor menandai laporan yang tidak punya data fingerprint.

### Deploy & URL `/s/<slug>`

Contoh konfigurasi siap pakai ada di `deploy/apache/racoon.conf` dan `deploy/nginx/racoon.conf`. Aturan inti:

- Apache: `RewriteRule ^s/([a-f0-9]{24,25})\.json$ /public_share.php?slug=$1&json=1 [L,QSA]` dan `RewriteRule ^s/([a-f0-9]{24,25})$ /public_share.php?slug=$1 [L,QSA]`, dengan `mod_rewrite` aktif.
- Nginx: satu `location ~ ^/s/([a-f0-9]{24,25})\.json$` untuk JSON dan satu untuk HTML, keduanya memanggil `public_share.php` dengan `QUERY_STRING slug=...` (dan `json=1` untuk file `.json`), lalu `fastcgi_pass` ke socket PHP-FPM.
- Local Apache (`~/.config/racoon/apache/httpd.conf`) sudah memuat `mod_rewrite` dan memakai aturan ini.
- Simpan `reports.json`/`shares.json` di luar docroot. Setelah deploy, uji: `curl -I http://HOST/s/<slug>` dan `curl -I http://HOST/s/<slug>.json` (harus 200 dengan `text/html` dan `application/json`).

## Alur Pengujian

1. Login ke aplikasi.
2. Buat payload baru melalui menu `payloads.php`, lalu salin cuplikan skrip `<script src=".../p.php?slug=XXXX"></script>`.
3. Buat catatan di `notes.php` untuk menguji editor ASCII art.
4. Periksa laporan masuk di dasbor (`index.php`) atau detail laporan (`report.php`).

## Operasional Harian

Gunakan skrip pembantu di folder `bin/`:

```bash
cd /opt/racoon
./bin/status.sh     # Cek status unit app, dashboard, public, cloudflared, proxy, dan disk
./bin/backup.sh     # Ambil snapshot data (JSON, avatar, SQLite) dan simpan 10 cadangan terakhir
```

Skrip backup menghentikan layanan aplikasi sebentar saat menyalin data agar konsisten, lalu menyalakannya kembali.

Untuk rotasi log, pastikan konfigurasi di `~/.config/racoon/logrotate.conf` aktif dengan menjalankan cron harian:

```
15 6 * * * /usr/sbin/logrotate -s ~/.local/state/logrotate.status ~/.config/racoon/logrotate.conf
```

## Catatan Teknis & Produksi

- `php -S` hanya untuk pengembangan lokal. Di production, gunakan unit systemd `racoon-app` (Apache di `127.0.0.1:8099`) agar mampu menangani banyak request secara serentak.
- Apache berjalan sebagai user pemilik data (mis. `www-data`) (pemilik data) agar PHP dapat menulis ke folder penyimpanan JSON dan avatar.
- Penyimpanan menggunakan file JSON dengan file lock, bukan database relasional. Data catatan dan avatar dibuat otomatis saat pertama kali digunakan.
- Beacon membatasi ukuran data maksimum 600 KB dan DOM dipotong pada 400 KB.
- Akses `beacon.php` menggunakan metode GET akan merespons dengan HTTP 405.

## skyProxy Lab Lokal (`serve-local`)

`skyProxy.py serve-local` menyediakan layanan proxy lokal untuk routing Host/path, manipulasi header, CORS, cache SQLite dengan replay, dan webhook async (Telegram/Discord/generic).

Salin contoh konfigurasi lalu sesuaikan:

```bash
cd /opt/racoon
cp skyProxy-lab.json skyProxy-lab.local.json
python3 skyProxy.py serve-local --config skyProxy-lab.local.json
```

Default bind pada `127.0.0.1:18080`. Akses luar wajib menggunakan autentikasi yang didefinisikan di file konfigurasi.

**Cache & Replay:**
Cache SQLite aktif jika dikonfigurasi. Anda dapat melihat dan mengekstrak cache menggunakan CLI:
```bash
python3 skyProxy.py replay --db skyproxy-cache.sqlite3 --list --json
python3 skyProxy.py replay --db skyproxy-cache.sqlite3 --key <KEY>
```

**Webhook Async:**
Mendukung pengiriman webhook ke Telegram, Discord, atau URL generik di latar belakang dengan cooldown terpasang untuk menghindari spam. Data sensitif seperti token dan cookie otomatis disensor (`[REDACTED]`).

Endpoint admin lokal (wajib auth):
- `GET /__sky/ping`
- `GET /__sky/routes`
- `GET /__sky/cache/stats`

## Panel Proxy & Alur di Dasbor

- **`proxy.php`:** Memantau instance Lab (`18080`) dan Public (`18081`), menguji request, serta melihat riwayat uji tersimpan di `racoon-data/proxy-tests.jsonl`.
- **`flows.php`:** Antarmuka lengkap untuk melihat daftar alur request, detail header/body, melakukan replay, membuat mock, atau memblokir aturan proxy secara real-time via API `__sky/flows`.

Tersedia pilihan tema **Dracula** (gelap standar), **RaCoon** (warna near-black dengan
aksen indigo), **Ares**, dan **ezXSS.ui** (gaya UI ezXSS; memuat
`assets/ezxss/app.css` saat tema aktif). Tema disimpan di cookie
`racoon_theme` sebagai sumber utama; `localStorage` dipakai sebagai fallback.

## Adapter Nettacker (skyX)

Modul `nettacker` menjalankan OWASP Nettacker lewat `skyx_worker.py`, menyimpan
laporan/log, dan menormalkan laporan JSON menjadi panel temuan di modal serta
**Hasil Nettacker** di halaman skyX. Target harus berizin; Nettacker bisa intrusif
(port scan, brute force, dan modul lain). Formulir menerima URL/IP/CIDR/domain/
localhost, modul Nettacker, threads 1-64, dan format `json`/`html`/`txt`.
Panel temuan hanya untuk laporan JSON; HTML/TXT tetap bisa diunduh. Adapter
menjalankan Nettacker direct (proxy lokal tidak dipakai), tetapi master kill-switch
skyX tetap global. Nettacker hanya untuk pengguna admin; non-admin tidak melihat
opsi, dan job/detail/unduh/log/stream Nettacker dibatasi.

Di mesin ini, adapter memakai wrapper Docker `~/bin/nettacker`
(image `owasp/nettacker:latest`); template-nya ada di
[`deploy/nettacker-docker-wrapper`](deploy/nettacker-docker-wrapper). Wrapper
meneruskan argumen ke Docker, mount direktori laporan, lalu memindahkan
`nettacker.json` kembali ke host. Parser menangani JSON per-event Nettacker
(`module_name`/`json_event`/`event`) menjadi temuan seperti "Open port 22/tcp
(ssh)". Test adapter: 12 (termasuk skema per-event).

Instalasi, konfigurasi `nettacker_bin`, keamanan, batasan, dan test:
lihat [`docs/nettacker/README.md`](docs/nettacker/README.md) dan artefak replica di
[`docs/nettacker/replica/`](docs/nettacker/replica/).

## Otomatisasi Systemd (unit user)

Layanan latar belakang berjalan melalui systemd user units:
- `racoon-skyx.service`: Supervisor antrean tugas skyX.
- `racoon-nexus-batch.timer`: Penjadwal otomatisasi Nexus.
- `racoon-backup.timer`: Penjadwal backup harian.
- `racoon-logrotate.timer`: Penjadwal rotasi log.
- `racoon-restore-drill.timer`: Pengujian pemulihan cadangan bulanan.

Unit `racoon-skyx.service` dan `racoon-nexus-batch.service` menunjuk path
`/opt/racoon/...`. Jika proyek dipindah/
rename, update kedua `ExecStart`, lalu `systemctl --user daemon-reload` dan
restart/start. Cek: `bash bin/status.sh` (19 OK, 0 problem setelah koreksi path).

Periksa status layanan kapan saja dengan:
```bash
bash bin/status.sh
systemctl --user list-timers 'racoon-*'
```
