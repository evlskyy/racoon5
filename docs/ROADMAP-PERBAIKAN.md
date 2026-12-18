# Roadmap perbaikan racoon⁵ — dari termudah ke tersulit

> Aturan proyek: setiap perubahan dari perbaikan bug yang ditemukan wajib ditambahkan sebagai entri baru di `lib/tools-changelog.php`, agar halaman Tools selalu mencerminkan kondisi ekosistem terkini.

Disusun 14 Desember 2026 dari audit menyeluruh dan uji browser nyata.
Aturan uji: hanya domain sendiri (`domainkamu.com`, `racoon.domainkamu.com`,
subdomain milik sendiri) dan halaman uji lokal `127.0.0.1`.
Tidak ada commit/push sebelum persetujuan eksplisit.

## Sudah selesai (fondasi, jangan diulang)

- Rebrand UI ke `racoon⁵`, slug default `racoon`
  (alias lama tetap diterima), tunnel `racoon.domainkamu.com` aktif.
- Snippet script protokol-relatif; jalur callback lewat skyProxy public
  (`/p.php`, `/beacon.php`), dashboard langsung ke aplikasi.
- Mode identifier ala ezXSS (path → payload by identifier, fallback default),
  termasuk root khusus script via `Sec-Fetch-Dest`.
- Nexus: ffuf baseline soft-200, Wayback terverifikasi live 404/410,
  subdomain membaca cache pipeline yang sama, plan approved bisa dieksekusi
  (pipeline + JS miner sinkron, scan/vuln spawn recon job skyX).
- Terminal: polling semua tab live, textarea + Shift+Enter, job running
  tidak tertukar potongan 12, warna CSS dari variabel tema.
- Tema: Dracula = tema penuh indigo, RaCoon = cyan brand, font body
  diselaraskan, tombol flat aksen + ghost, checkbox sebaris, scrollbar
  bertema, builder layout dikunci `#payload-builder`.
- **Tranche collector hari ini:** toggle URL/IP/Referer/UA/CSP lengkap
  (UI + config + collector + gating server di beacon & probe-log),
  CSP tertangkap walau Extra mati, hook Custom JS after-send.
  Terbukti di browser: report uji dengan field ter-gate benar-benar
  kosong di server, hook jalan bila CSP halaman mengizinkan `eval`.

## Fase 1 — Termudah, cukup uji localhost (1–2 jam per item)

1. ✅ **Path constants sisa `racoon-data` di luar Nexus** → `racoon-data`
   langsung (`config.php` DATA_DIR, `skyx.php`,
   `skyx_worker.py` BASE, `nexus_download.php`, `skyx_download.php`,
   `bin/*`). Symlink lama tetap dipasang selama transisi.
   Uji: restart unit terkait, health check `bin/status.sh` hijau.
2. ✅ **Toggle Screenshot di form create** — tampilkan checkbox nonaktif
   berlabel CSP/Screenshot ala ezXSS (jujur belum berfungsi) supaya
   daftar collect sejajar referensi. Uji: render form.
3. ✅ **Kejelasan label Halaman** — hint diubah menyebut allowlist eksekusi
   (bukan ekstraksi), sejajar dengan perilaku `pageMatches()`. Uji: render.
4. ✅ **Regression suite collector sebagai skrip permanen** (`ops/collect-regression.sh`, 20 assert hijau 14 Des 2026) — halaman uji
   lokal + skenario toggle/probe/identifier dari uji 14 Des 2026,
   dibungkus satu perintah di `ops/` yang membersihkan datanya sendiri.
   Uji: jalankan skrip dari bersih, semua assert lolos.

## Fase 2 — Sedang, uji browser lokal (halaman uji 127.0.0.1)

5. ✅ **Spider sungguhan** — `spiderSend` kini hanya mengirim URL tautan
   tanpa memuat halamannya (terbukti: title report = judul halaman asal).
   Ambil HTML tautan same-origin (batas ukuran & jumlah), ekstrak isi
   terbatas ke report spider. Uji: dua halaman lokal bertaut.
6. ✅ **CSP-bypass beacon fallback** — bila sendBeacon & fetch gagal,
   kirim ping gambar ke endpoint probe (`kind=probe`) dengan test-id
   yang sama. Uji: halaman dengan `connect-src 'none'` + `img-src`
   mengizinkan domain racoon; hit harus tercatat.
7. ✅ **Tester sandbox klik-through penuh** (mekanisme srcdoc + harness builder direplikasi persis di Chromium headless: `__racoonTesterRan` ter-set, report `about:srcdoc` tercatat, `tester_status` menghitungnya; klik tombol di UI login tinggal verifikasi visual terakhir) — verifikasi tombol Test di
   browser login nyata (harness headless tidak punya sesi).

## Fase 3 — Sedang-berat, wajib domain uji publik milik sendiri

8. ✅ **Screenshot collector** (html2canvas lokal, toggle per payload, JPEG terverifikasi di harness 14 Des 2026) — sertakan library capture lokal
   (html2canvas), tangkap setelah collect, kecilkan ke JPEG terbatas,
   terima di beacon (field `screenshot` kini selalu null), tampilkan
   di halaman report. Uji: halaman uji lokal + domain uji.
9. ✅ **Jalur dashboard lewat racoonwanWAF mandiri (bukan SafeLine)** — dibedah dari plugin hook `skyproxy.request.before` skyproxy_lab yang sudah ada: plugin `racoonwan-waf` (SQLi/XSS/traversal/scanner/rate-limit, bypass path callback), launcher `skyProxy_WAF.py` + config `skyProxy-waf.json` di :18082, unit `racoon-waf`. Tunnel racoon: callback → skyProxy public :18081, dashboard → WAF :18082 → aplikasi. SafeLine containers tetap melayani jalur `racoon…` lama sampai kamu putuskan memindahkannya. Uji 14 Des 2026: login 200 berheader `X-Proxy: racoonwanWAF`, SQLi 403, beacon bypass lolos ke aplikasi.
   generate backend nginx kedua, putuskan suntikan auth lab
   (saat ini 401 tanpa kredensial). Uji: curl + browser ke
   `racoon.domainkamu.com` dengan rollback config siap.
10. **Live-run semua tab Nexus** — Report dari calibration domain uji,
    JS/API miner ke `https://domainkamu.com`, Lab calibrate, Telemetry.
    Uji: artefak masing-masing tab terbit dan terbaca.
11. **Regression recon di domain uji** — ffuf di subdomain SPA milik
    sendiri, kasus Wayback dengan kandidat arsip > 0 untuk label
    terhapus terverifikasi, nuclei pada subdomain uji.
12. **Token Cloudflare** (aksi pengguna di dashboard, bukan kode):
    buat token Zone Firewall Read + Zone Read → tulis ke
    `~/.config/cloudflare/racoon-api.env` → verifikasi statistik event
    di `racoonwan.php` tampil nyata.

## Fase 4 — Sulit / riset

13. **Persistent mode nyata** — saat ini hanya marker storage.
    Opsi: service worker, atau panduan reinjeksi. Riset dulu.
14. **Sistem Extensions collector** — registry modul per-payload
    (platform info lanjutan, security scanner) menggantikan
    gumpalan Extra bawaan saat ini.
15. **Shim kompatibilitas Custom JS ezXSS** — sediakan objek
    `ez_rD`/`ez_a`/`ez_hL` tiruan di collector agar snippet kustom
    lama (seperti contoh pengguna) berfungsi apa adanya.
16. **Fallback identifier bisa dipilih** — UI settings untuk memilih
    payload default pengganti record `racoon`, plus snippet probe
    berbasis identifier di builder.
17. **xterm sungguhan** — PTY websocket dengan resize dan ANSI
    truecolor, menggantikan renderer log saat ini.
18. **Audit responsif mobile** — screenshot semua tab per tema
    pada lebar ponsel, perbaiki kolom yang sempit/terpotong.

## Sisa ekosistem — urutan lanjutan (setelah SafeLine pensiun, 14 Des 2026)

Status WAF saat ini: **tertanam di ekosistem racoon, belum punya host
sendiri.** Permukaan pengelolaannya adalah halaman `racoonwan.php` di
aplikasi (seksi SafeLine-nya kini mati diam-diam: KPI container 0/7,
kueri detector kosong), log keputusan plugin di sqlite milik plugin,
dan API JSON skyProxy (`/__sky/*`, tanpa flow store di instance WAF
karena tidak ada basic-auth). Host khusus adalah item E6 di bawah,
opsional dan hanya sepadan bila WAF mendapat aksi admin sendiri.

E1. ✅ **Rewire `racoonwan.php` ke log WAF** (selesai 14 Des 2026; host khusus waf.domainkamu.com + waf.php + tray ditarik maju atas ide pengguna) (sedang, uji localhost):
    gantikueri docker/psql SafeLine dengan sqlite keputusan plugin
    racoonwan-waf + flows lab yang masih hidup; perbaiki denominator
    KPI container hardcoded `/7` menjadi hitungan dinamis.
E2. **Bersihkan placeholder telemetry config lab** (mudah, localhost):
    tiga entri `REPLACE_…` (Telegram/Discord webhook) dihapus atau
    diisi dari pengaturan Alerts; restart instance lab.
E3. **Nonaktifkan scope-guard di jalur lab** (mudah, localhost):
    plugin itu kini dormant karena dashboard sudah lewat WAF;
    nonaktifkan di registry, restart lab, verifikasi route lokal.
E4. **Enrichment PTF batch Nexus benar-benar jalan** (sedang, domain uji):
    launcher sublist3r/theHarvester belum terpasang di venv mana pun
    dan batch berjalan tanpa `--ptf` (`ptf_tools: 0`); pasang
    launcher, aktifkan untuk domain opt-in, jalankan batch untuk
    `domainkamu.com` dan verifikasi status ptf di attack json.
E5. **Keandalan sumber pasif Nexus** (sedang, domain uji): run terakhir
    `fresh=0, previous_only=2` — pasang binary subfinder sebagai sumber
    tambahan dan bandingkan hitungan fresh vs preserved.
E6. ✅ **Host dashboard WAF khusus** (selesai 14 Des 2026: waf.domainkamu.com, halaman waf.php, tray bin/racoonwan_tray.py) (sedang-berat, domain uji, keputusan
    pengguna): DNS `waf.domainkamu.com` → tunnel racoon → WAF :18082 →
    halaman `waf.php` baru yang membaca sqlite keputusan plugin.
    Tanpa ini, dashboard WAF tetap di dalam `racoonwan.php` (E1).
E7. **Arsipkan folder SafeLine** (mudah secara teknis, keputusan
    pengguna): setelah E1–E6 terbukti, tarball `racoonwan/` ke
    quarantine lalu hapus dari clone (rollback = ekstrak + compose up).
E8. Fase 4 di atas (persistent nyata, extensions, shim kompatibilitas
    ezXSS, fallback identifier UI, xterm, audit mobile) — dikerjakan
    sesudah E1–E7, dengan harness regresi collector sebagai jaringnya.

## Kriteria selesai per item

- Kode lolos lint (`php -l`, `node --check`, `py_compile`).
- Ada bukti uji: report tercatat / screenshot headless / status job —
  bukan hanya perubahan CSS.
- Data uji dibersihkan (report & payload sementara di-restore),
  layanan aktif, tidak ada regresi jalur lama (slug & public).

## Fase 5 — Launch publik: cloning bersih untuk komunitas (setelah perbaikan selesai)

Rencana besar proyek: racoon dirilis sebagai self-host publik untuk komunitas
GitHub. Setiap orang menjalankan instalasinya sendiri di localhost dan tunnel
Cloudflare mereka sendiri, persis sama perannya dengan ezXSS 5.0, hanya semua
tools di dalamnya berasal dari ekosistem racoon.

- [ ] Scrub identitas instalasi pribadi dari semua teks yang ikut terdistribusi
  (Tools sudah netral memakai `racoon.domainkamu.com` / `waf.domainkamu.com`;
  menyusul ARSITEKTUR, README, config contoh, dan komentar kode).
- [ ] Paket cloning bersih: satu perintah instalasi lokal, config contoh dengan
  placeholder domainkamu, unit systemd bernama racoon-*, tanpa data pribadi.
- [ ] Syarat launch: antrean perbaikan bug yang ditemukan satu per satu sudah
  selesai diperbaiki, tercatat di `lib/tools-changelog.php`, dan terverifikasi.
