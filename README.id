# racoon⁵

<p align="center">
  <img src="app/assets/racoon-header.png" alt="Logo racoon⁵" width="1000">
</p>

<p align="center">
  <strong>Blind XSS, collector, WAF, Lab, dan skyX — semuanya self-hosted.</strong><br>
  Dashboard tidak dipublikasikan lewat tunnel; data tetap lokal.
</p>

racoon⁵ adalah ekosistem self-hosted untuk blind XSS dan rekon. Semua berjalan di mesin kamu: aplikasi, collector, proxy, dan dashboard. Laporan, sesi, dan screenshot disimpan di mesin itu. Kalau dipakai lewat Cloudflare Tunnel, tunnel hanya meneruskan request ke origin kamu; dashboard tidak ikut rute publik. Setiap instalasi milik penggunanya sendiri: lokalhost, tunnel Cloudflare, username, sandi, dan domain selalu milikmu, bukan milik racoon. Tunnel dan domain racoon bersifat privat dan tidak dipakai publik.

## Fitur utama

**Payload unik.** Setiap payload punya token sendiri lewat p.php. Saat halaman target memuat payload itu, callback masuk ke collector dan bisa dilacak sesuai payloadnya.

**Collector dan beacon.** beacon.php menerima data dari halaman yang terpapar, seperti URL, header, isi form, dan screenshot kalau diminta. Hasilnya disimpan sebagai laporan.

**Dasbor.** Halaman dasbor menampilkan aktivitas terbaru. Laporan berisi detail per temuan. Sesi menampung interaksi yang terekam. API key dibuat di panel dan dipakai lewat header Bearer untuk otomasi. Killswitch menahan koleksi: beacon masih jalan, tapi laporan baru tidak disimpan.

**Plugin racoonwan-waf.** Plugin ini memeriksa request di lane WAF. Ia memblokir pola umum seperti SQLi, XSS, path traversal, dan user-agent scanner, lalu membatasi laju per IP. Jalur /p.php dan /beacon.php dikecualikan supaya callback tidak terblokir.

**skyX dan Nettacker.** skyX menjalankan pekerjaan rekon dan uji: scan, celah umum, CVE, header, fingerprint, API, subdomain, terminal, dan Nettacker. Nettacker dijalankan lewat adapter, jadi laporan dan temuannya masuk ke panel yang sama.

**Nexus.** Nexus mengumpulkan data attack surface seperti subdomain, file JS, dan endpoint, lalu membangun laporan. Ada tab telemetry untuk flow dan snapshot, serta rencana aksi yang menunggu persetujuan sebelum dijalankan.

**Tiga jalur proxy.** Blind callback di :18081, lane inspeksi WAF di :18082, dan lab pengembangan di :18080. Ketiganya terpisah, supaya uji dan produksi tidak tercampur.

**Data.** Semua disimpan di folder racoon-data, di luar docroot web. Folder itu tidak ikut image Docker dan tidak di-commit ke repo.

## Struktur direktori

```
.
├── app/                   docroot web
│   ├── admin.php          panel admin (pengaturan, killswitch, pengguna)
│   ├── api.php            API JSON
│   ├── apikeys.php        manajemen API key (Bearer)
│   ├── beacon.php         endpoint callback
│   ├── index.php          dasbor
│   ├── login.php          login
│   ├── notes.php          catatan
│   ├── nexus.php          panel Nexus
│   ├── p.php              entry collector per payload
│   ├── proxy.php          proksi dan tes
│   ├── reports.php        daftar laporan
│   ├── sessions.php       daftar sesi
│   ├── skyx.php           panel skyX
│   ├── waf.php            konsol racoonwanWAF
│   ├── config.php         konfigurasi dasar
│   ├── lib/               fungsi PHP: auth, setting, i18n, API key, plugin
│   └── assets/            CSS, JS, ikon, vendor html2canvas
├── collector/             sumber JS collector
├── bin/                   CLI: user.php, init.php, status.sh, backup.sh
├── deploy/                setup_tunnel.py, docker-prep.py, apache/, nginx/
├── docs/                  dokumentasi (arsitektur, pra-launch, nettacker)
├── nexus/                 pipeline Nexus (Python)
├── ops/                   skrip operasional dan status
├── plugins-src/           sumber plugin (racoonwan-waf)
├── proxy/                 engine proxy (skyProxy, racProxy) + config
├── skyx-engine/           worker/queue skyX (Python)
├── skyx-tools/            alat bantu skyX
├── tests/                 test otomatis
├── Dockerfile
├── docker-compose.yml
└── install.py
```

## Mulai dari nol

### Prasyarat

- git dan Docker Engine dengan plugin Docker Compose v2.
- Python 3 untuk installer; tidak ada dependensi tambahan.
- Kalau mau publik lewat tunnel: cloudflared, domain milikmu sendiri yang nameservernya sudah ke Cloudflare, dan token API Cloudflare milikmu sendiri dengan izin DNS zona (Edit) plus Tunnel (Edit) di akunmu.
- Akses sudo atau root di mesin tujuan.

### Pasang dengan installer

Jalankan dari direktori repo:

```
python3 -I install.py --wizard
```

Wizard menanyakan mode: lokal atau lewat Cloudflare Tunnel. Untuk mode publik, perlu domain dan token API Cloudflare. Wizard juga membuat akun admin dan menjalankan `docker compose up -d --build`.

Versi non-interaktif:

```
python3 -I install.py --local --yes --mode public --domain racoon.domainkamu.com
```

`--local` memakai direktori ini sebagai sumber, tanpa git clone. Mode publik butuh token Cloudflare; taruh di `CF_API_TOKEN` atau di `~/.config/cloudflare/racoon-api.env`. Kalau token belum ada, installer berhenti dan minta token itu diisi dulu.

Untuk instalasi lain, clone repo dulu, lalu jalankan `python3 -I install.py --wizard` dari direktori itu.

### Pasang manual

Salin contoh environment, lalu isi domain:

```
cp .env.example .env
```

Edit `domain` di `.env`, lalu jalankan:

```
docker compose up -d --build
```

Buat akun admin pertama dengan username dan sandi milikmu sendiri; racoon tidak membagikan akun. Password dibaca lewat stdin, bukan sebagai argumen:

```
docker compose exec -u www-data racoon php bin/init.php admin
```

Setelah itu buka `http://127.0.0.1:8080/manage` (port host Docker, bisa diubah lewat `dockerHttpPort` di `.env`). Kalau berjalan dengan Apache dan PHP di mesin sendiri, dashboard ada di `http://127.0.0.1:8099/manage`.

### Tunnel Cloudflare

Tunnel dipakai supaya payload bisa sampai ke server kamu, sementara dashboard tetap privat. Ada dua mode. Pilih satu saja, dan jangan jalankan keduanya untuk tunnel yang sama.

> **Tunnel, domain, dan kredensial selalu milikmu sendiri.** racoon tidak membagikan tunnel, domain, token, username, sandi, atau dashboard miliknya. Jangan pernah mengarahkan instalasimu ke tunnel atau domain orang lain, dan jangan memakai token tunnel milik orang lain. Buat tunnel dan domain sendiri di akun Cloudflare-mu. Singkatnya, untuk pengguna publik: lokalhost-mu, tunnel Cloudflare-mu, username-mu, sandi-mu, domain-mu.

#### Mode 1: locally managed

Konfigurasi disimpan di `~/.cloudflared/racoon/config.yml` dan dijalankan oleh unit `cloudflared-racoon.service`.

1. Buat tunnel di dashboard Cloudflare akunmu sendiri (Zero Trust → Networks → Tunnels → Create) dengan tipe locally managed. Simpan credentials JSON di `~/.cloudflared/<tunnel-id>.json`.
2. Tulis `~/.cloudflared/racoon/config.yml`:

```yaml
tunnel: <tunnel-id>
credentials-file: /home/USER/.cloudflared/<tunnel-id>.json
protocol: http2

ingress:
  - hostname: racoon.domainkamu.com
    path: ^/(p\.php|beacon\.php)$
    service: http://127.0.0.1:18081
  - hostname: racoon.domainkamu.com
    path: ^/$
    service: http://127.0.0.1:18081
  - hostname: racoon.domainkamu.com
    path: ^/assets/vendor/html2canvas\.min\.js$
    service: http://127.0.0.1:18081
  - hostname: racoon.domainkamu.com
    service: http_status:404
  - service: http_status:404
```

Kalau kamu memakai Docker, arahkan `service` ke `http://blind:18081`, karena container tunnel berjalan di jaringan compose.

3. Arahkan DNS: buat CNAME `racoon.domainkamu.com` → `<tunnel-id>.cfargotunnel.com` dengan status proxied. Bisa juga lewat `cloudflared tunnel route dns racoon racoon.domainkamu.com`.
4. Aktifkan dan jalankan unit:

```
systemctl --user daemon-reload
systemctl --user enable --now cloudflared-racoon
```

Kalau unit ini harus hidup saat kamu tidak login, aktifkan linger:

```
loginctl enable-linger $USER
```

#### Mode 2: remotely managed

Konfigurasi ingress disimpan di Cloudflare, bukan di file lokal. Daemon berjalan dengan token.

1. Buat tunnel dengan tipe remotely managed di dashboard Cloudflare akunmu sendiri, lalu salin `TUNNEL_TOKEN`. Token ini rahasia milikmu; jangan pernah membagikannya atau memakai token milik instalasi lain.
2. Simpan token di `.env` untuk profil Docker, dan di `~/.config/cloudflare/racoon-tunnel.env` untuk unit systemd (permission 600):

```
install -m 600 /dev/null ~/.config/cloudflare/racoon-tunnel.env
printf 'TUNNEL_TOKEN=%s\n' '<token>' > ~/.config/cloudflare/racoon-tunnel.env
```

3. Siapkan ingress dan DNS lewat API. `deploy/setup_tunnel.py` membuat atau memakai tunnel `racoon`, menulis ingress collector-only (plus host WAF bila diminta), lalu membuat CNAME `racoon.domainkamu.com` → `<tunnel-id>.cfargotunnel.com`:

```
python3 deploy/setup_tunnel.py --domain racoon.domainkamu.com --waf-domain racoonwaf.domainkamu.com --write-env .env
```

Token API Cloudflare dibaca dari `CF_API_TOKEN` atau `~/.config/cloudflare/racoon-api.env`. Jalankan `--dry-run` dulu kalau ingin melihat rencana tanpa memanggil API. `--domain` dan `--waf-domain` harus domain milikmu sendiri; `--waf-domain` opsional dan dipakai untuk pintu racoonwanWAF (contoh `racoonwaf.domainkamu.com`). Jangan memakai host milik orang lain atau host privat installer.

4. Aktifkan dan jalankan unit:

```
systemctl --user daemon-reload
systemctl --user enable --now cloudflared-racoon-remote.service
```

Ingress yang ditulis hanya memakai path collector: `/`, `/p.php`, `/beacon.php`, dan `/assets/vendor/html2canvas.min.js`. Bila `--waf-domain` dipakai, host itu diarahkan penuh ke layanan racoonwanWAF. Semua path lain, termasuk `/racoon`, `/login.php`, dan `/waf.php` pada host collector, membalas 404 di edge. Dashboard collector tidak pernah masuk ke rute publik.

### Cek hasil

Dari mesin lain, cek jalur collector memakai domain milikmu (ganti `racoon.domainkamu.com` dengan domainmu):

```
for p in / /p.php /beacon.php /assets/vendor/html2canvas.min.js; do
  printf '%s ' "$p"
  curl -s -o /dev/null -w '%{http_code}\n' "https://racoon.domainkamu.com$p"
done
```

Jalur itu seharusnya membalas 200 atau 204. Lalu cek bahwa dashboard tertahan:

```
curl -s -o /dev/null -w '%{http_code}\n' https://racoon.domainkamu.com/manage
```

Hasilnya harus 404. Dashboard tidak dipublikasikan lewat tunnel; buka dari mesin yang menjalankan instalasinya:

```
curl -I http://127.0.0.1:8099/manage
```

Kalau pakai Docker, ganti port host sesuai `dockerHttpPort` di `.env` (default 8080).

### Catatan

Dashboard hanya hidup di lokal. Jangan tambah rute dashboard ke ingress tunnel, termasuk di mode remotely managed.

Folder `racoon-data/` dan file `.env` tidak di-commit. Sudah di luar daftar track di `.gitignore` dan tidak dibawa ke image lewat `.dockerignore`. Backup data di luar direktori repo.

Token tunnel, token API Cloudflare, password admin, dan API key tidak ditulis di repo. Kalau ada yang bocor, rotasi dari dashboard Cloudflare atau panel aplikasi.

Lihat juga [peta interaktif Ekosistem racoon](docs/ekosistem-racoon.html) untuk diagram bubble dan penjelasan fungsi dashboard, payload, laporan, sesi, WAF, Lab, API, alert, dan tunnel.

Pakai racoon hanya pada domain milik sendiri atau yang punya izin tertulis. Blind XSS memicu eksekusi JavaScript di browser orang lain, jadi butuh pertimbangan etis dan legal.
