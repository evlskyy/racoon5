# racoon⁵ — Image Apache + PHP untuk origin dashboard/collector.
# Porting #156 dari proyek asal (generate ssl certificate + configure apache in Docker),
# diadaptasi: certbot jalan di entrypoint (bukan build), domain dari build
# arg/env, rewrite host-agnostic dari httpd.conf, data berkas (tanpa MySQL).
FROM php:8-apache

ARG DOMAIN=racoon.domainkamu.com
# Alamat proxy yang boleh mengisi X-Forwarded-For lewat mod_remoteip.
# Default hanya loopback. Jangan memakai rentang privat luas (mis.
# 172.16.0.0/12): sumber mana pun di rentang itu (gateway docker dari
# port publish, container lain) bisa memalsukan REMOTE_ADDR yang dipakai
# throttle login dan limit beacon. Deployment yang memang berada di balik
# proxy container dapat mengisi argumen ini dengan alamat/subnet proxy itu.
ARG TRUSTED_PROXY="127.0.0.1 ::1"

# PHP production + modul Apache: rewrite untuk clean URL, ssl untuk 443,
# headers/remoteip mengikuti pola asal untuk di balik proxy tunnel.
RUN mv /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini \
    && a2enmod rewrite headers ssl remoteip \
    && { \
      echo "RemoteIPHeader X-Forwarded-For"; \
      echo "RemoteIPInternalProxy ${TRUSTED_PROXY}"; \
    } >> /etc/apache2/conf-enabled/remoteip.conf

# Ekstensi yang dipakai aplikasi: curl (lib/telegram.php, lib/alerts.php)
# dan mbstring (beacon/flows/payloads). Certbot untuk sertifikat terpercaya.
RUN apt-get update \
    && apt-get install -y --no-install-recommends certbot python3-certbot-apache libonig-dev libcurl4-openssl-dev \
    && docker-php-ext-install curl mbstring \
    && rm -rf /var/lib/apt/lists/*

# Alat recon skyX di dalam container worker: ffuf (fuzzing) dan chromium
# (screenshot headless, dipakai gowitness atau fallback-nya). Tanpa ini
# langkah ffuf/gowitness selalu FAILED walau host punya biner-nya.
ARG TARGETARCH=amd64
RUN apt-get update \
    && apt-get install -y --no-install-recommends ffuf chromium unzip curl ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# nuclei + gowitness dari rilis resmi (arch mengikuti buildx TARGETARCH).
RUN set -eux; \
    arch="${TARGETARCH:-amd64}"; \
    case "$arch" in arm64) ;; *) arch=amd64 ;; esac; \
    curl -fsSL -o /tmp/nuclei.zip "https://github.com/projectdiscovery/nuclei/releases/download/v3.11.1/nuclei_3.11.1_linux_${arch}.zip"; \
    unzip -q /tmp/nuclei.zip -d /usr/local/bin nuclei; \
    curl -fsSL -o /usr/local/bin/gowitness "https://github.com/sensepost/gowitness/releases/download/3.2.2/gowitness-3.2.2-linux-${arch}"; \
    chmod +x /usr/local/bin/nuclei /usr/local/bin/gowitness; \
    rm -f /tmp/nuclei.zip

RUN { \
      echo "upload_max_filesize=64M"; \
      echo "post_max_size=64M"; \
      echo "memory_limit=256M"; \
      echo "expose_php=Off"; \
    } > /usr/local/etc/php/conf.d/racoon.ini

# Sertifikat self-signed cadangan: dipakai entrypoint bila certbot belum
# berhasil (mis. domain belum mengarah ke host ini), supaya 443 tetap naik.
RUN openssl req -x509 -nodes -days 3650 -newkey rsa:2048 \
    -keyout /etc/ssl/private/ssl-cert-snakeoil.key \
    -out /etc/ssl/certs/ssl-cert-snakeoil.pem \
    -subj "/C=US/ST=State/L=City/O=Organization/OU=Unit/CN=${DOMAIN}"

RUN echo "ServerName ${DOMAIN}" >> /etc/apache2/apache2.conf

# Rewrite clean URL host-agnostic (lihat deploy/apache/racoon-rewrites.conf).
COPY deploy/apache/racoon-rewrites.conf /etc/apache2/conf-available/racoon-rewrites.conf
RUN a2enconf racoon-rewrites

# VirtualHost 80 (ACME) + 443 (SSL); token __DOMAIN__ diganti build arg.
COPY deploy/apache/vhost-80.conf.template /etc/apache2/sites-available/000-default.conf
COPY deploy/apache/vhost-443.conf.template /etc/apache2/sites-available/default-ssl.conf
RUN sed -i "s/__DOMAIN__/${DOMAIN}/g" /etc/apache2/sites-available/000-default.conf \
    && sed -i "s/__DOMAIN__/${DOMAIN}/g" /etc/apache2/sites-available/default-ssl.conf \
    && a2ensite default-ssl

# Debian envvars meng-unset HOME sebelum Apache start; skyX butuh HOME yang
# bisa ditulis www-data (nuclei menyimpan template/konfigurasi di sana).
RUN sed -i '/^unset HOME$/d' /etc/apache2/envvars

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

COPY . /var/www/html
# tests/ adalah harness pengembangan dengan entry point PHP sendiri; Apache
# mengeksekusinya tanpa autentikasi bila ikut ke docroot. Jangan disajikan.
RUN rm -rf /var/www/html/tests \
    && mkdir -p /var/www/racoon-data /data/letsencrypt/.well-known/acme-challenge \
    && chown -R www-data:www-data /var/www/html /var/www/racoon-data /data/letsencrypt

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
