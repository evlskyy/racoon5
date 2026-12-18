# Arsitektur Ekosistem racoon

Snapshot audit read-only, 13 Desember 2026. Dokumen ini ditulis dari
README proyek, konfigurasi skyProxy, unit systemd user, tunnel Cloudflare,
dan hasil `bin/status.sh` + `ops/status.py` pada hari yang sama.
Angka data bersifat snapshot dan akan berubah seiring pemakaian lab.

## Bentuk ekosistemnya

```text
Browser target (blind XSS) ──► public.domainkamu.com ──► Cloudflare Tunnel
  └─► skyProxy public :18081 ──► /p.php, /beacon.php ──► Apache PHP :8099
                                                              │
Admin/operator ──► racoon.domainkamu.com ──► Cloudflare Tunnel ──► skyProxy lab :18080 (auth)
                                                              └─► Apache PHP :8099 (docroot folder ini)

Lab tools ──► skyProxy lab routes ──► api:8000 / admin:8081 / static:9000 / wildcard:3000
Spike lab ──► mitmdump inject_addon :18082 ──► Chromium spider (same-origin)
SkyX queue ──► Nettacker (wrapper Docker) ──► laporan panel
Nexus batch timer ──► otomasi Nexus berkala
```

Domain keluarga `domainkamu.com` yang **bukan** bagian folder ini:

- `domainkamu.com` — aplikasi MBG statis, Apache sistem `:80`, vhost terpisah
- `xss.domainkamu.com` — ezXSS, Apache sistem `:80` lewat tunnel — tidak disentuh oleh ekosistem ini

## Komponen dan fungsinya

| Komponen | Berkas kunci | Fungsi |
|---|---|---|
| Aplikasi PHP | `index.php`, `login.php`, `payloads.php`, `report.php`, `beacon.php`, `p.php` | Dasbor blind XSS: payload unik, collector beacon, detail laporan (DOM, storage, cookie, IP, UA, fingerprint) |
| Auth & sesi | `lib/auth.php`, `lib/totp.php`, `lib/i18n*.php` | Bcrypt `password_verify`, CSRF token per sesi, rate limit login (HTTP 429), 2FA TOTP opsional, sesi pending 2FA 5 menit |
| Payload & filter | `lib/payload-config.php`, `lib/filters.php` | CRUD payload, allow/deny origin per domain/wildcard, custom JS, mode persistent, spider same-origin maks 5 link |
| Laporan & berbagi | `report.php`, `public_share.php`, `lib/shares.php`, `lib/report-v5.php` | Detail laporan gaya v5, arsip status, tautan publik read-only berekedaluarsa dengan pilihan kolom |
| Audit | `lib/audit.php`, `audit.php` | Log append-only JSONL dengan hash chain; field sensitif disensor; verifikasi baris demi baris |
| Alert | `alerts.php`, `lib/alerts.php`, `lib/telegram.php` | Email/Telegram/Slack/Discord/callback JSON ke owner payload, termasuk event login dan 2FA |
| API | `api.php`, `apikeys.php`, `lib/api_keys.php` | Kunci read-only Bearer, hanya hash SHA-256 yang disimpan, token tampil sekali |
| Killswitch | `admin.php`, `lib/settings.php` | Admin-only: beacon mengembalikan 204 dan tidak menyimpan laporan baru |
| skyProxy lab | `skyProxy.py serve-local`, `skyProxy-lab.local.json` | Listener `127.0.0.1:18080` dengan autentikasi; route per Host ke target lokal, cache SQLite + replay, webhook async tersensor |
| skyProxy public | `skyProxy-racoon-public.json` | Listener `127.0.0.1:18081` tanpa auth khusus; hanya meneruskan `/p.php` dan `/beacon.php` ke Apache |
| Injector & spider | `tools/inject_addon.py`, `tools/spider.py`, `lib/csp.php` | mitmproxy menyuntikkan payload ke HTML, CSP asli tetap dikumpulkan dan dianalisis; crawler Chromium same-origin dengan batas halaman dan robots.txt |
| skyX / Nettacker | `skyx_queue.py`, `skyx_worker.py`, `docs/nettacker/` | Antrean supervisor + worker; adapter OWASP Nettacker via wrapper Docker, khusus admin, dengan killswitch global |
| Nexus | `nexus/`, `nexus.php`, timer batch | Otomasi/artefak Nexus yang terjadwal dan terpisah dari jalur beacon |
| Ops kit | `ops/status.py`, `ops/evidence.py`, `ops/quarantine.py`, `bin/` | Status data, bundle bukti beraudit tanpa data mentah sensitif, karantina `*.bak-*` dry-run, backup dan restore drill |

## Data store

Semua data persisten berada **di luar docroot** di `../racoon-data/`:

- `users.json` — hash bcrypt, mode `0600` (3 akun pada snapshot)
- `payloads.json`, `reports.json` (49 laporan pada snapshot), `notes.json` — mode `0600`
- `audit.jsonl` — hash chain, mode `0600`
- `skyproxy-flows-lab.sqlite3` — SQLite untuk alur skyProxy (integrity OK)
- `avatars/`, `plugins/`, `nexus/`, `skyx/` — direktori mode `0700`
- Ada juga salinan backup historis `reports.json.before-*` dan
  `users.json.before-*` di folder yang sama — lihat GAP-AND-ROADMAP.

Batas koleksi beacon: body maks 600 KB, DOM dipotong 400 KB. Tanpa filter
allow/deny, semua origin yang memanggil beacon akan tersimpan.

## Service dan timer (systemd user)

| Unit | Peran | Status snapshot |
|---|---|---|
| `racoon-app` | Apache PHP di `127.0.0.1:8099` | active |
| `racoon-dashboard` | skyProxy lab `:18080` | active |
| `racoon-public` | skyProxy public `:18081` | active |
| `racoon-skyx` | Supervisor antrean skyX | active |
| `racoon-backup.timer` | Backup harian | **diperbaiki 13 Des** (path unit lama) |
| `racoon-restore-drill.timer` | Uji restore ke staging temp | **diperbaiki 13 Des** (path unit lama) |
| `racoon-logrotate.timer` | Rotasi log | active |
| `racoon-nexus-batch.timer` | Otomasi Nexus | active |
| `cloudflared-racoon` | Tunnel `racoon.` + `public.` | active |

Backup harian menghentikan app/dashboard/public sebentar untuk snapshot
JSON yang konsisten (SQLite memakai API backup SQLite), menyimpan salinan
config + kredensial tunnel secara privat, dan mempertahankan 10 backup
terakhir. Restore drill mem-boot backup terbaru di port loopback acak,
membuat user uji sekali pakai, login, dan memeriksa integritas SQLite —
tidak pernah menyentuh data produksi.

## Jaringan dan batas kepercayaan

- Semua listener aplikasi dan proxy terikat loopback (`127.0.0.1`). Paparan
  publik hanya lewat Cloudflare Tunnel per hostname.
- Port `80` host dimiliki Apache sistem untuk ezXSS (`xss.`) dan aplikasi
  MBG (`domainkamu.com`) — ekosistem ini tidak mengikat port itu.
- Folder `racoonwan/` adalah clone SafeLine (WAF) yang ditanam sebagai
  rencana lapis depan khusus admin/app. Pada snapshot ini stack-nya
  **belum dijalankan**: tengine upstream secara default mengikat 80/443 host-mode,
  jadi aktivasi harus lewat port alternatif dan hanya untuk hostname
  admin. Callback publik `p.php`/`beacon.php` harus tetap bypass/monitor.
- Console eksekusi server dari browser sengaja tidak dibuat — permukaan
  terminal web di dalam aplikasi adalah risiko yang ditolak secara desain.

## Yang sudah terbukti bekerja (snapshot)

- `bin/status.sh`: 19 OK, 0 problem setelah perbaikan path unit backup.
- `ops/status.py`: users/payloads/reports/notes terbaca, permission data
  `0600`, direktori sensitif `0700`, app `8099` HTTP 200.
- Backup manual 13 Des (`20261213-223401`, 25 MB) berhasil, dan restore
  drill dari backup tersebut PASS (login uji OK, flows/cache integrity OK).

## Batas dokumen ini

Peta ini adalah snapshot konfigurasi dan struktur pada 13 Desember 2026.
Isi config skyProxy dapat berubah; angka jumlah data adalah hitungan
`ops/status.py` saat audit, bukan jaminan kondisi sesudahnya. Secret,
token, dan isi data pengguna tidak dicantumkan di dokumen ini.
