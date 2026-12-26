# Sertifikat Let's Encrypt untuk racoon⁵

Skrip pembantu untuk menerbitkan dan memperpanjang sertifikat TLS pada instalasi
racoon⁵, selaras dengan `deploy/apache/vhost-80.conf.template` (ACME HTTP-01)
dan `deploy/apache/vhost-443.conf.template` (`/etc/letsencrypt/live/<DOMAIN>`).

## Prasyarat

- Domain milik sendiri yang sudah mengarah ke host ini (A/AAAA atau Cloudflare Tunnel).
- Port 80 reachable untuk tantangan ACME HTTP-01 (atau gunakan mode `standalone`
  saat Apache belum berjalan).
- `certbot` terpasang: sudah termasuk di image Docker (`Dockerfile`); untuk mode
  native pasang `certbot` dan `python3-certbot-apache`.

## Mode Docker

`docker-entrypoint.sh` otomatis meminta sertifikat saat kontainer pertama kali
berjalan bila `CERTBOT_EMAIL` diset dan `CERTBOT_ENABLED=1`. Untuk perpanjangan
berkala tanpa restart kontainer:

```bash
RACOON_DOMAIN=racoon.example.com \
./deploy/letsencrypt/racoon-letsencrypt.sh --mode docker issue

./deploy/letsencrypt/racoon-letsencrypt.sh --mode docker renew
./deploy/letsencrypt/racoon-letsencrypt.sh --mode docker status
```

Untuk pengujian tanpa kuota produksi, tambahkan `--staging`.

## Mode native (Apache di host)

```bash
sudo mkdir -p /var/www/letsencrypt/.well-known/acme-challenge
RACOON_DOMAIN=racoon.example.com CERTBOT_EMAIL=admin@example.com \
  ./deploy/letsencrypt/racoon-letsencrypt.sh --mode native issue
```

Pasang timer systemd agar perpanjangan berjalan harian:

```bash
mkdir -p ~/.config/systemd/user
cp deploy/letsencrypt/racoon-letsencrypt.{service,timer} ~/.config/systemd/user/
# Sesuaikan RACOON_DOMAIN dan path ExecStart di ~/.config/systemd/user/racoon-letsencrypt.service
systemctl --user daemon-reload
systemctl --user enable --now racoon-letsencrypt.timer
```

Atau dengan cron: `0 3 * * * /path/to/racoon/deploy/letsencrypt/racoon-letsencrypt.sh --mode native renew`

## Catatan keamanan

- Jangan pernah menyimpan email, token Cloudflare, atau kunci privat di repo.
- Sertifikat dan kunci privat berada di `/etc/letsencrypt` (atau volume
  `letsencrypt-certs`), bukan di docroot dan tidak ikut ke Git.
- Bila memakai Cloudflare Tunnel, TLS di ujung publik ditangani Cloudflare;
  sertifikat Let's Encrypt diperlukan hanya bila Apache melayani HTTPS langsung.
