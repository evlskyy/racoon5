# Adapter Nettacker untuk racoon / skyX

Adapter ini menambahkan modul `nettacker` ke antrean skyX yang sudah ada di
racoon. Tidak ada fork Nettacker di dalam clone: adapter memanggil
executable Nettacker, menyimpan laporan/log, lalu menormalkan laporan JSON menjadi
panel temuan yang bisa dilihat dan diunduh.

Yang dibawa ke dalam clone:

- `skyx_worker.py`: command `nettacker`, validasi input, pemanggilan argv,
  pemisahan laporan dan file temuan.
- `skyx.php`: opsi form, panel hasil Nettacker, tabel temuan, tombol unduh.
- `skyx_download.php`: endpoint unduh `type=findings` dengan cek path.
- `tests/test_nettacker_adapter.py`: 12 test dengan fake binary dan skema
  per-event (tidak scan nyata).

## Alur

1. Login, buka **skyX**, pilih modul **nettacker — OWASP Nettacker**.
2. Isi target, modul/metode, threads, dan format.
3. Job disimpan sebagai JSON di `data/skyx/jobs/<id>.json` dengan
   `command=nettacker`.
4. `skyx_worker.py` membangun argv, memeriksa executable Nettacker, dan menjalankan:
   `nettacker -i <target> -m <modules> -t <threads> -o <report_dir>/nettacker.<format>`.
5. Laporan/log disimpan di `data/skyx/reports/<id>/` dan
   `data/skyx/logs/<id>.log`.
6. Jika laporan JSON, worker membuat `nettacker.findings.json` dan mengisi
   `findings_count` pada job.
7. Panel modal menampilkan tabel temuan; panel **Hasil Nettacker** menampilkan
   job terakhir dengan jumlah temuan. Semua unduhan butuh login.

## Prasyarat

- Nettacker versi yang mendukung CLI `-i`, `-m`, `-t`, dan `-o` (OWASP Nettacker,
  Apache-2.0). Lihat dokumentasi resmi: <https://nettacker.readthedocs.io>.
- Executable yang bisa dieksekusi oleh user web (di setup ini, Apache berjalan
  sebagai `www-data`/owner data; pastikan permission sesuai).
- Target hanya milik sendiri / punya izin tertulis. Nettacker bisa intrusif
  (port scan, brute force, brute directory, dan modul lain).

Cara cepat Docker wrapper (dipakai di mesin ini): Nettacker dijalankan lewat
image resmi `owasp/nettacker:latest` dan wrapper `deploy/nettacker-docker-wrapper`.
Wrapper meneruskan argumen, mount direktori laporan, lalu memindahkan
`nettacker.json` kembali ke host dengan owner user skyX. Source/venv tidak
perlu untuk runtime.

```bash
cd /opt/racoon
mkdir -p ~/bin
cp deploy/nettacker-docker-wrapper ~/bin/nettacker
chmod 755 ~/bin/nettacker
docker pull owasp/nettacker:latest
docker run --rm owasp/nettacker:latest --version
```

Pastikan pengguna web skyX (di setup ini `www-data`) bisa mengakses Docker
(grup `docker`) dan path wrapper. Template wrapper ada di
`deploy/nettacker-docker-wrapper`; jangan taruh active binary di dalam web root.

Konfigurasi di `data/skyx/settings.json` (path absolut; jangan diisi dari form):

```json
{
  "enabled": true,
  "updated": "2026-12-12T17:45:00+07:00",
  "nettacker_bin": "~/bin/nettacker"
}
```

Alternatif sumber/venv (jika tidak memakai Docker; gunakan Python 3.11/3.12
seperti docs resmi):

```bash
sudo apt update
sudo apt install -y git python3-venv
sudo git clone https://github.com/OWASP/Nettacker.git /opt/nettacker
sudo python3 -m venv /opt/nettacker/.venv
sudo /opt/nettacker/.venv/bin/pip install -e /opt/nettacker
```

Jika entrypoint/permission berbeda, arahkan `nettacker_bin` ke wrapper/entrypoint
yang sesuai. Jangan jalankan scan tanpa izin.

Atau set env `NETTACKER_BIN` untuk unit systemd/worker. Worker membaca konfigurasi
setiap kali job dijalankan, jadi tidak perlu restart PHP/Apache hanya untuk mengubah
path binary. Pastikan user web bisa membaca/menjalankan file tersebut.

## Deployment container

Dashboard yang berjalan di container men-spawn worker di dalam container itu.
Konsekuensinya untuk Nettacker:

- **Worker di container**: Nettacker harus bisa dieksekusi dari dalam container
  (`nettacker_bin`/`NETTACKER_BIN` menunjuk path yang ada di container, atau
  `nettacker` ada di `PATH`). Wrapper Docker di atas hanya cocok bila container
  memang punya akses Docker - jangan mount socket Docker ke container web, itu
  setara akses root host.
- **Supervisor di host**: bila Nettacker hanya terpasang di host (mis. wrapper
  Docker `~/bin/nettacker`), jalankan `skyx_queue.py` sebagai supervisor di host.
  `skyx.php` mendeteksi bahwa biner tidak dapat dieksekusi dari container dan
  membiarkan job tetap `queued` tanpa men-spawn worker container, sehingga
  supervisor host yang mengeksekusinya.
- Tanpa keduanya, job Nettacker tetap `queued` (bukan gagal instan) sampai ada
  worker yang mampu menjalankannya.

## Penggunaan

- **Target:** URL `http`/`https` (tanpa username/password), IPv4/IPv6, CIDR, domain,
  atau `localhost`. Maks 2048 karakter, tanpa spasi/karakter kontrol, tidak boleh
  diawali `-`.
- **Modul:** nama modul Nettacker atau daftar comma-separated, mis.
  `port_scan` atau `port_scan,http_status_scan`. Maks 500 karakter, tanpa spasi.
  Daftar di datalist hanya contoh; gunakan nama modul yang tersedia di versi Nettacker
  Anda (`nettacker --help` / docs).
- **Threads:** 1-64.
- **Format:** `json` (parse panel temuan), `html`, atau `txt`. Panel temuan
  hanya untuk JSON; HTML/TXT tetap bisa diunduh sebagai laporan.
- **Proxy:** checkbox disembunyikan/disable untuk Nettacker. Adapter belum meneruskan
  proxy lokal; Nettacker dijalankan direct. Master kill-switch skyX tetap global:
  mematikannya akan menghentikan job Nettacker yang berjalan/antrean, karena itu juga
  safety switch untuk seluruh modul skyX.
- **Akses:** Nettacker hanya untuk pengguna admin (`is_admin`). Non-admin tidak
  melihat opsi di form, dan job Nettacker beserta detail/unduh/log/stream dibatasi
  (halaman menampilkan pesan admin-only; download/stream HTTP 403).

Setelah job selesai, modal menampilkan:

- status/exit/waktu, laporan dan log;
- tabel temuan: severity, module, finding, detail/target/port;
- tombol **Unduh temuan JSON** (jika ada) dan **Unduh laporan/log**;
- panel **Hasil Nettacker** di halaman utama untuk job terakhir (maks 20 job).

Jika Nettacker exit non-zero tapi menulis laporan, job ditandai failed, tetapi
laporan dan temuan tetap disimpan/ditampilkan. Jika tidak ada laporan `.json`/
`.html`/`.txt`, job failed dengan pesan jelas.

## Format temuan

Normalisasi best-effort mendukung struktur JSON bersarang dengan kunci umum
`results`, `findings`, `vulnerabilities`, `data`, `scan_results`, `output`,
`matches`, `issues`, `result`. Setiap entri diambil dari field module/tool,
severity/risk/level, title/name/finding/summary, description/message/detail/evidence,
target/url/host/ip/domain/path/port. Entri duplikat dibuang, maks 500 temuan.
Severity tidak dikenal dinormalkan ke `info`.

Nettacker 0.4.x sering menghasilkan list entri per-event dengan `module_name`,
`json_event`, dan `event`. Adapter menangani bentuk ini: title "Open port
N/tcp (service)" dan description dari `event`/`json_event`, sehingga hasil port
scan tidak berubah jadi label generik. Skema ini punya test sendiri.

Batasan:

- Laporan non-JSON (HTML/CSV/TXT) tidak diparse ke tabel; job tetap done dan
  `nettacker_parse_error` memberi tahu bahwa panel temuan tidak diisi.
- Struktur Nettacker berbeda antarversi/modul; normalisasi ini best-effort. Log dan
  laporan original tetap sumber kebenaran.
- Modul yang menghasilkan output biner/format lain tidak otomatis masuk tabel.

## Keamanan

- Hanya target yang punya izin. Nettacker/modul brute force bisa membebani dan
  melanggar aturan sistem target; gunakan di lab/audit yang sah.
- Tidak ada shell interpolation: target/modules/threads/format divalidasi dan
  dijalankan sebagai argv. Path binary dari konfigurasi/env, bukan dari form.
- URL dengan username/password ditolak (mencegah kredensial tercermin di log/job).
- Proxy lokal ditolak untuk Nettacker; adapter menjalankan direct.
- Runtime memakai Docker image `owasp/nettacker:latest` lewat wrapper
  `~/bin/nettacker`; batasi grup `docker` ke akun yang dipercaya.
  Template wrapper ada di `deploy/nettacker-docker-wrapper`.
- Laporan/log/temuan berada di bawah `data/skyx/` (owner data, mode 700/600).
  Unduh butuh login dan cek `realpath` di bawah direktori reports/logs.
- Master kill-switch skyX menghentikan job running/queued jika dimatikan.
- Nettacker dibatasi ke pengguna admin; jangan beri role admin luas.
- Jangan expose `data/skyx`, worker, atau path biner ke publik; skyX harus di behind
  auth/TLS. Untuk server bersama, batasi pengguna skyX/Nettacker ke admin yang
  berwenang.
- Serverless Cloudflare Workers tidak menjalankan scanner CPU-bound/net-scan seperti
  ini; gunakan clone PHP/Apache ini atau worker/queue eksternal. Adapter ini untuk
  deployment self-hosted PHP/Apache.

## Uji

```bash
python3 -m unittest -v tests/test_nettacker_adapter.py
```

Test memakai fake `nettacker` (bukan tool asli) dan memverifikasi: job JSON sukses,
laporan + temuan, binary hilang, target/modul/format/proxy invalid, laporan HTML
done tanpa parse, tanpa laporan, exit non-zero dengan laporan, target URL/CIDR/localhost,
dan URL ber-kredensial ditolak. Ada 12 test, termasuk parser skema per-event
Nettacker (`module_name`/`json_event`/`event`). Saat diuji dengan image Docker,
`port_scan` pada `127.0.0.1` menghasilkan 9 temuan terbuka dan panel/unduh
berjalan; job/akun uji kemudian dibersihkan.

## Batas waktu

Job dibatasi 3600 detik (`MAX_RUN` di `skyx_worker.py`, warisan skyX). Scan Nettacker
besar atau butuh waktu lebih lama perlu menaikkan batas itu secara sadar, lalu restart
worker/unit. Jangan hilangkan batas total tanpa monitoring/kill-switch.

## Masalah umum

- **"Nettacker tidak terpasang..."**: cek path absolut, executable bit, dan bahwa
  user web bisa menjalankannya. Coba dari shell user web yang sama (bukan root).
- **Wrapper Docker/gagal**: cek `docker images`, grup `docker` untuk user web,
  path `nettacker_bin`, dan direktori laporan yang bisa ditulis. Wrapper menaruh output root-owned
  di `/out` lalu memindahkannya ke host; kalau `cp/mv` gagal, lihat log job.
- **"target Nettacker tidak valid"**: gunakan URL/IP/CIDR/domain/localhost; hilangkan
  spasi, kredensial di URL, atau leading `-`.
- **Temuan kosong**: pastikan format `json` dan laporan benar-benar JSON; lihat
  `nettacker_parse_error` dan log. Bisa jadi struktur Nettacker tidak cocok dengan
  normalisasi.
- **Job tidak bisa start**: master skyX harus on (safety switch global). Untuk
  Nettacker, proxy tidak dipakai, tapi master tetap harus on.
- **Deployment serverless**: adapter ini tidak bisa jalan di Cloudflare Worker;
  deploy clone PHP/Apache atau jalankan worker terpisah.