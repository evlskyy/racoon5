# Kekurangan dan Roadmap Ekosistem racoon

Audit 13 Desember 2026. Prioritas P0 sudah dikerjakan/ditemukan hari ini;
sisanya adalah pekerjaan bertahap yang sebaiknya tidak dilakukan sekaligus
ke lab yang sedang berjalan.

## Sudah diperbaiki pada audit ini (P0)

- **Path unit backup usang.** `racoon-backup.service` dan
  `racoon-restore-drill.service` masih menunjuk
  `~/racoon/...` padahal proyek sudah pindah ke
  `/opt/racoon`. Backup harian gagal sejak 12 Des
  dengan `203/EXEC`. Path kedua unit diperbarui, backup manual berhasil
  (`20261213-223401`), restore drill PASS, dan `bin/status.sh` kembali
  19 OK / 0 problem.
- **Health check terpadu.** `ops/ecosystem-health.sh` (baru) menjalankan
  status aplikasi, layanan, port, umur backup, drill terakhir, disk, dan
  peta tunnel dalam satu laporan read-only.

## P1 — berikutnya, berdampak langsung ke keamanan operasional

1. **Aktivasi WAF racoonwan khusus admin (`racoon.domainkamu.com`).**
   Clone sudah ada di `racoonwan/` tetapi stack belum jalan.
   Syarat aktivasi aman:
   - Tengine tidak mengikat port 80 host (port itu milik upstream).
   - Tunnel untuk hostname admin diarahkan ke port listen WAF alternatif,
     lalu upstream WAF ke skyProxy lab `:18080` dengan Host dipertahankan.
   - `public.domainkamu.com` (`/p.php`, `/beacon.php`) tetap langsung ke
     skyProxy `:18081` — bypass atau monitor-only, jangan block mode.
   - Console manajemen tetap loopback/internal, tidak diekspos publik.
   - Uji: login admin, buat payload, terima beacon uji, dan pastikan
     rute lab lain tidak berubah. Rollback = kembalikan ingress tunnel.
2. **Edge protection untuk `domainkamu.com` (MBG, di luar clone ini).**
   Domain itu sudah di belakang Cloudflare. Yang kurang adalah aturan
   eksplisit: WAF managed rules aktif, rate-limit path sensitif, dan
   asal-origin dikunci (hanya Cloudflare Tunnel/range Cloudflare yang
   boleh mencapai Apache :80). Contoh konfigurasi vhost yang dikeraskan
   ada di `hardening/domainkamu.com.hardened.conf.txt` — belum dipasang ke
   Apache sistem, perlu Anda pasang manual dengan sudo + uji + reload.
3. **Artefak backup di folder data.** `reports.json.before-*`,
   `users.json.before-*`, dan salinan sejenis menumpuk di
   `racoon-data/`. Isinya data operasional lama; perlakukan sama
   sensitifnya dengan data aktif: retensi pendek, backup terenkripsi di
   luar host, dan hapus manual setelah verifikasi restore terbaru.
4. **Secret lokal.** Config skyProxy lokal dan bundle backup berisi
   kredensial proxy/tunnel. Rotasikan bila pernah ter-commit atau
   terbagi, simpan di secret store lokal (bukan plaintext di banyak
   salinan), dan audit `git log` bila folder ini pernah masuk repo.

## P2 — ketahanan dan kualitas lab

- **Penyimpanan JSON vs SQLite.** Store aplikasi masih JSON dengan file
  lock. Itu cukup untuk skala lab sekarang (49 laporan), tetapi tidak
  ideal untuk concurrency tinggi. Jalur migrasi bertahap: pindahkan
  reports/flows ke SQLite transaksional per domain data, pertahankan
  format ekspor JSON untuk backup. Jangan migrasi sekaligus.
- **Visibilitas.** Audit log aplikasi sudah hash-chain, tetapi log HTTP
  Apache dan log skyProxy masih terpisah. Satu timeline operasional
  per jam (login gagal, beacon baru, attack signature WAF, job skyX)
  akan membuat triage bug bounty jauh lebih cepat.
- **Architecture-as-map.** Ide yang sudah direncanakan di
  `docs/ideas-wild.md` belum jadi generator. Langkah kecil: hasilkan
  `docs/architecture/map.mmd` dari manifest + struktur folder, bedakan
  edge declared vs inferred, dan jalankan sebagai pemeriksaan `--check`.
- **Karantina.** `ops/quarantine.py` sudah ada dan dry-run default.
  Terapkan bertahap untuk `*.bak-*`, `spike/`, dan artefak kedaluwarsa
  setelah backup terbaru terverifikasi; jangan hapus otomatis.
- **CI lokal.** Suite yang ada (`tests/` PHP/Python) sebaiknya dipasang
  sebagai satu perintah smoke harian: unit test + `ops/status.py` +
  restore drill. Gagal di satu tahap menghentikan tahap berikutnya.

## P2 — ide liar untuk ekosistem pertahanan + pentest legal

Semua ide di bawah hanya untuk lab/domain milik sendiri atau target dengan
izin tertulis dari program bug bounty yang bersangkutan.

1. **Threat Board satu halaman.** Halaman admin lokal yang membaca
   `ecosystem-health.sh --json`, audit log, flows skyProxy, dan status
   WAF: satu layar untuk menjawab “sistem sehat?” tanpa membuka lima tab.
2. **Detektor anomali beacon.** Grafik per jam untuk beacon baru per
   payload/origin/UA; lonjakan dari ASN/UA baru memicu alert yang sama
   seperti alert login. Blind lab yang bising harus bisa dibedakan dari
   blind lab yang diserang.
3. **Mode pagar betis untuk callback.** Route publik tetap menerima
   beacon, tetapi field yang disimpan berada di allowlist eksplisit
   dengan TTL retensi; cookie mentah tidak disimpan kecuali benar-benar
   perlu untuk bukti. Ini menjaga nilai bukti tanpa menumpuk data sensitif.
4. **Bug bounty evidence vault.** Per program: scope, rules of engagement,
   asset inventory, timeline, screenshot/log terredaksi, dan hash bukti.
   Jalur `ops/evidence.py` yang sudah ada diperluas dengan templat
   laporan per program — bukan satu folder bukti generik untuk semua target.
5. **Canary untuk rantai publish.** Payload canary milik sendiri yang
   dipasang hanya di halaman lab internal, menguji seluruh rantai
   browser → tunnel → skyProxy public → Apache → DB → alert secara
   berkala. Kalau rantai putus, health check gagal sebelum pengguna lab menyadarinya.
6. **WAF sebagai sensor, bukan tembok.** Untuk permukaan lab yang memang
   dirancang menerima payload uji, SafeLine/racoonwan lebih berharga
   dalam mode monitor + scoring daripada block keras: skor anomali per
   sumber, korelasi dengan beacon masuk, dan keputusan block hanya di
   permukaan admin.
7. **Domain watch keluarga domainkamu.com.** Pemantauan DNS/cert/HTTP untuk
   `domainkamu.com`, `xss.`, `racoon.`, dan `public.` dalam satu laporan
   berkala: sertifikat mendekati kedaluwarsa, tunnel berubah, atau origin
   tidak menjawab — semua terlihat sebelum menjadi insiden.
8. **Snapshot ekosistem sekali perintah.** Backup aplikasi sudah ada;
   tambahkan manifest versi (commit clone, versi PHP/Python, daftar unit,
   hash config tanpa secret) agar restore di mesin lain bisa diverifikasi
   sama seperti drill hari ini.

## Tidak dikerjakan dalam audit ini

- Aktivasi stack racoonwan/SafeLine dan perubahan DNS/tunnel.
- Pemasangan config Apache sistem untuk `domainkamu.com`.
- Perubahan kode aplikasi, skema data, atau perilaku skyProxy/skyX/Nexus.
- Pengujian exploit terhadap sistem pihak ketiga mana pun.

Perubahan di atas harus masuk sebagai pekerjaan terpisah dengan
persetujuan per tahap, terutama yang menyentuh port publik dan routing.
