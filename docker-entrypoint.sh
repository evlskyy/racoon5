#!/usr/bin/env bash
# racoon⁵ — entrypoint Image: terbitkan sertifikat Let's Encrypt sekali
# (certbot standalone sebelum Apache naik), fallback self-signed, lalu exec CMD.
# Perpanjangan sertifikat berkala, lalu muat ulang Apache agar
# sertifikat baru langsung dipakai tanpa restart kontainer:
#   docker compose exec racoon certbot renew --webroot -w /data/letsencrypt
#   docker compose exec racoon apache2ctl graceful
set -u

DOMAIN="${DOMAIN:-racoon.domainkamu.com}"
CERT_DIR="/etc/letsencrypt/live/${DOMAIN}"
mkdir -p "${CERT_DIR}" /data/letsencrypt/.well-known/acme-challenge /var/www/racoon-data
chown -R www-data:www-data /var/www/racoon-data 2>/dev/null || true

# Seed plugin racoonwan-waf ke volume data pada pemasangan pertama.
PLUGIN_SRC="/var/www/html/plugins-src/racoonwan-waf"
PLUGIN_DST="/var/www/racoon-data/plugins/skyproxy/racoonwan-waf"
if [ -d "${PLUGIN_SRC}" ] && [ ! -f "${PLUGIN_DST}/plugin.py" ]; then
    mkdir -p "${PLUGIN_DST}/data"
    cp "${PLUGIN_SRC}/plugin.py" "${PLUGIN_DST}/plugin.py"
    cp "${PLUGIN_SRC}/plugin.manifest.json" "${PLUGIN_DST}/plugin.manifest.json"
    if [ -f "${PLUGIN_SRC}/../runtime.py" ]; then
        cp "${PLUGIN_SRC}/../runtime.py" /var/www/racoon-data/plugins/runtime.py
    fi
    if [ ! -f /var/www/racoon-data/plugins/registry.json ]; then
        printf '{\n  "version": 1,\n  "enabled": ["racoonwan-skyproxy-waf"],\n  "plugins": {"racoonwan-skyproxy-waf": {"enabled": true}}\n}\n' > /var/www/racoon-data/plugins/registry.json
    fi
    chown -R www-data:www-data /var/www/racoon-data 2>/dev/null || true
    echo "[racoon] Plugin racoonwan-waf di-seed ke direktori data."
fi

# Seed payload default 'racoon' untuk instalasi bersih (root collector).
# Dijalankan sebagai www-data: bila root, file payloads.json(.lock) akan
# dimiliki root dan proses web tidak bisa membuka lock (HTTP 500).
if [ -f /var/www/html/deploy/seed-default-payload.php ]; then
    if [ "$(id -u)" = "0" ] && command -v runuser >/dev/null 2>&1; then
        runuser -u www-data -- php /var/www/html/deploy/seed-default-payload.php || true
    else
        php /var/www/html/deploy/seed-default-payload.php || true
    fi
fi

if [ ! -f "${CERT_DIR}/fullchain.pem" ]; then
    if [ "${CERTBOT_ENABLED:-1}" != "0" ] && [ -n "${CERTBOT_EMAIL:-}" ]; then
        STAGING_FLAG=()
        if [ "${CERTBOT_STAGING:-0}" = "1" ]; then
            STAGING_FLAG+=(--staging)
        fi
        echo "[racoon] Meminta sertifikat Let's Encrypt untuk ${DOMAIN} ..."
        # Standalone: certbot membuka :80 sendiri sesaat; Apache belum naik.
        certbot certonly --standalone --non-interactive --agree-tos \
            --email "${CERTBOT_EMAIL}" -d "${DOMAIN}" "${STAGING_FLAG[@]}" \
            || echo "[racoon] Certbot gagal (domain belum terarah ke host ini?). Fallback self-signed."
    fi
    if [ ! -f "${CERT_DIR}/fullchain.pem" ] && [ -f /etc/ssl/certs/ssl-cert-snakeoil.pem ]; then
        cp /etc/ssl/certs/ssl-cert-snakeoil.pem "${CERT_DIR}/fullchain.pem"
        cp /etc/ssl/private/ssl-cert-snakeoil.key "${CERT_DIR}/privkey.pem"
        echo "[racoon] Memakai sertifikat self-signed cadangan untuk ${DOMAIN}."
    fi
fi

exec "$@"
