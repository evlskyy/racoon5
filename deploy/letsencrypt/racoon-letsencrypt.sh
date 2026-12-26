#!/usr/bin/env bash
# racoon⁵ — helper sertifikat Let's Encrypt (issue / renew / status).
#
# Mendukung dua mode:
#   --mode docker  : menjalankan certbot di dalam service `racoon` (docker compose)
#   --mode native  : menjalankan certbot langsung di host dengan Apache
#
# Contoh:
#   RACOON_DOMAIN=racoon.example.com CERTBOT_EMAIL=admin@example.com \
#     ./deploy/letsencrypt/racoon-letsencrypt.sh --mode docker issue
#   ./deploy/letsencrypt/racoon-letsencrypt.sh --mode native renew
#   ./deploy/letsencrypt/racoon-letsencrypt.sh --mode docker status
#
# Variabel lingkungan:
#   RACOON_DOMAIN     domain collector (wajib untuk issue/status)
#   CERTBOT_EMAIL     email registrasi ACME (wajib untuk issue)
#   CERTBOT_STAGING   1 = gunakan staging CA Let's Encrypt
#   CERTBOT_WEBROOT   webroot ACME (default: /data/letsencrypt pada Docker,
#                     /var/www/letsencrypt pada native)
#   COMPOSE_FILE      opsional, diteruskan ke `docker compose -f`
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"

MODE="${RACOON_MODE:-native}"
DOMAIN="${RACOON_DOMAIN:-${DOMAIN:-}}"
EMAIL="${CERTBOT_EMAIL:-}"
STAGING="${CERTBOT_STAGING:-0}"
ACTION=""

usage() {
    cat <<'EOF'
Usage: racoon-letsencrypt.sh [--mode docker|native] [--domain DOMAIN] [--email EMAIL]
                             [--staging] <issue|renew|status>

  issue   Meminta sertifikat baru bila belum ada / akan kedaluwarsa < 30 hari
  renew   Perpanjang sertifikat lalu muat ulang Apache (untuk cron/timer)
  status  Tampilkan tanggal kedaluwarsa sertifikat aktif
EOF
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --mode)    MODE="${2:-}"; shift 2 ;;
        --domain)  DOMAIN="${2:-}"; shift 2 ;;
        --email)   EMAIL="${2:-}"; shift 2 ;;
        --staging) STAGING=1; shift ;;
        -h|--help) usage; exit 0 ;;
        issue|renew|status)
            if [ -n "$ACTION" ]; then echo "ERROR: hanya satu aksi per pemanggilan" >&2; exit 2; fi
            ACTION="$1"; shift ;;
        *) echo "ERROR: argumen tidak dikenal: $1" >&2; usage >&2; exit 2 ;;
    esac
done

case "$MODE" in
    docker|native) ;;
    *) echo "ERROR: --mode harus docker atau native" >&2; exit 2 ;;
esac
if [ -z "$ACTION" ]; then usage >&2; exit 2; fi

compose_cmd() {
    local -a args=(docker compose)
    if [ -n "${COMPOSE_FILE:-}" ]; then args+=(-f "$COMPOSE_FILE"); fi
    "${args[@]}" "$@"
}

run_in_target() {
    if [ "$MODE" = docker ]; then
        compose_cmd exec -T racoon "$@"
    else
        if [ "$(id -u)" -ne 0 ]; then
            sudo "$@"
        else
            "$@"
        fi
    fi
}

reload_apache() {
    if [ "$MODE" = docker ]; then
        compose_cmd exec -T racoon apache2ctl graceful
    else
        if [ "$(id -u)" -ne 0 ]; then
            sudo systemctl reload apache2
        else
            systemctl reload apache2
        fi
    fi
}

cert_dir() {
    if [ "$MODE" = docker ]; then
        printf '/etc/letsencrypt/live/%s\n' "$DOMAIN"
    else
        printf '%s\n' "${CERT_DIR:-/etc/letsencrypt/live/${DOMAIN}}"
    fi
}

webroot() {
    if [ -n "${CERTBOT_WEBROOT:-}" ]; then
        printf '%s\n' "$CERTBOT_WEBROOT"
    elif [ "$MODE" = docker ]; then
        printf '/data/letsencrypt\n'
    else
        printf '/var/www/letsencrypt\n'
    fi
}

staging_flag() {
    if [ "$STAGING" = 1 ]; then printf '%s\n' '--staging'; fi
}

need_domain() {
    if [ -z "$DOMAIN" ]; then
        echo "ERROR: tentukan RACOON_DOMAIN / --domain" >&2
        exit 2
    fi
}

days_left() {
    local cert="$1"
    local enddate epoch now
    enddate="$(openssl x509 -enddate -noout -in "$cert" 2>/dev/null | cut -d= -f2-)" || return 1
    [ -n "$enddate" ] || return 1
    epoch="$(date -d "$enddate" +%s 2>/dev/null)" || return 1
    now="$(date +%s)"
    printf '%s\n' $(( (epoch - now) / 86400 ))
}

case "$ACTION" in
    status)
        need_domain
        dir="$(cert_dir)"
        if [ "$MODE" = docker ]; then
            compose_cmd exec -T racoon sh -c "openssl x509 -enddate -noout -in '${dir}/fullchain.pem'" || {
                echo "Sertifikat belum ada untuk ${DOMAIN} (${dir})" >&2; exit 1;
            }
        else
            if [ ! -f "${dir}/fullchain.pem" ]; then
                echo "Sertifikat belum ada untuk ${DOMAIN} (${dir})" >&2; exit 1
            fi
            openssl x509 -enddate -noout -in "${dir}/fullchain.pem"
        fi
        ;;

    issue)
        need_domain
        if [ -z "$EMAIL" ]; then
            echo "ERROR: tentukan CERTBOT_EMAIL / --email" >&2
            exit 2
        fi
        dir="$(cert_dir)"
        cert_path="${dir}/fullchain.pem"
        if [ "$MODE" = docker ]; then
            exists="$(compose_cmd exec -T racoon sh -c "[ -f '${cert_path}' ] && echo yes || echo no")"
        else
            exists="no"; [ -f "$cert_path" ] && exists="yes"
        fi
        if [ "$exists" = yes ]; then
            if [ "$MODE" = native ]; then
                remaining="$(days_left "$cert_path" || echo 0)"
            else
                remaining="$(compose_cmd exec -T racoon sh -c "openssl x509 -enddate -noout -in '${cert_path}'" | sed 's/^notAfter=//')"
                remaining=$(( ($(date -d "$remaining" +%s) - $(date +%s)) / 86400 ))
            fi
            if [ "$remaining" -ge 30 ]; then
                echo "[racoon] Sertifikat ${DOMAIN} masih valid (${remaining} hari); tidak ada yang dibuat."
                exit 0
            fi
        fi
        flags=()
        sf="$(staging_flag)"
        [ -n "$sf" ] && flags+=("$sf")
        wr="$(webroot)"
        # Webroot HTTP-01 dipakai bila port 80 dilayani vhost ACME racoon;
        # Apache vhost-80.conf.template sudah menyediakan alias acme-challenge.
        echo "[racoon] Meminta sertifikat Let's Encrypt untuk ${DOMAIN} (webroot ${wr}) ..."
        run_in_target certbot certonly --webroot -w "$wr" --non-interactive --agree-tos \
            --email "$EMAIL" -d "$DOMAIN" "${flags[@]}"
        reload_apache
        echo "[racoon] Sertifikat aktif: ${cert_path}"
        ;;

    renew)
        wr="$(webroot)"
        sf="$(staging_flag)"
        flags=(--webroot -w "$wr" --non-interactive --quiet)
        [ -n "$sf" ] && flags+=("$sf")
        echo "[racoon] Memperpanjang sertifikat Let's Encrypt (${MODE}, webroot ${wr}) ..."
        run_in_target certbot renew "${flags[@]}"
        reload_apache
        ;;
esac
