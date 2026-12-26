#!/usr/bin/env bash
# racoon ecosystem health check (read-only).
# Menggabungkan bin/status.sh, ops/status.py, unit systemd, port,
# umur backup, restore drill terakhir, peta tunnel, dan status WAF.
# Tidak mengubah layanan, data, atau konfigurasi apa pun.
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 2
FAIL=0

echo "=== racoon ecosystem health ==="
echo "waktu : $(date '+%Y-%m-%d %H:%M:%S %Z')"
echo "root  : $ROOT"
echo

echo "--- bin/status.sh ---"
if [ -x bin/status.sh ]; then
  STATUS_OUT="$(bash bin/status.sh 2>&1)"
  printf '%s\n' "$STATUS_OUT"
  if printf '%s\n' "$STATUS_OUT" | grep -qE 'FAIL|[1-9][0-9]* problem'; then
    FAIL=1
  fi
else
  echo "bin/status.sh tidak ditemukan"
  FAIL=1
fi
echo

echo "--- ops/status.py ---"
if [ -f ops/status.py ]; then
  python3 ops/status.py 2>&1 || FAIL=1
else
  echo "ops/status.py tidak ditemukan"
fi
echo

echo "--- systemd user (app/dashboard/public/skyx/waf/racproxy) ---"
for u in racoon-app racoon-dashboard racoon_skyProxy racoon-skyx racoon-waf racoon-racproxy; do
  printf '%s: %s\n' "$u" "$(systemctl --user is-active "$u" 2>/dev/null || echo '?')"
done
echo "--- timer berikutnya ---"
systemctl --user list-timers 'racoon-*' --no-legend 2>/dev/null | head -8
echo
echo "--- failed systemd user units ---"
FAILED_UNITS="$(systemctl --user list-units --failed --no-legend 2>/dev/null)"
if [ -n "$FAILED_UNITS" ]; then
  printf '%s\n' "$FAILED_UNITS"
  echo "WARN: failed user unit terdeteksi"
  FAIL=1
else
  echo "(tidak ada failed user unit)"
fi
echo

echo "--- port lab ---"
ss -tln 2>/dev/null | grep -E ':(8099|18080|18081|9443) ' || echo "(tidak ada listener lab yang terdeteksi)"
echo "port 80 host (Apache sistem, tidak boleh terganggu):"
ss -tln 2>/dev/null | grep -E ':80 ' || echo "(tidak ada)"
echo

echo "--- backup & restore ---"
LATEST_BACKUP="$(ls -1dt "$HOME/.local/state/racoon-backups"/*/ 2>/dev/null | head -1)"
if [ -n "$LATEST_BACKUP" ]; then
  echo "backup terbaru: $LATEST_BACKUP"
  du -sh "$LATEST_BACKUP" 2>/dev/null | cut -f1 | sed 's/^/ukuran: /'
else
  echo "backup: TIDAK ADA"
  FAIL=1
fi
echo "restore drill terakhir:"
tail -1 "$HOME/.local/state/racoon/restore-drill.log" 2>/dev/null || echo "(log drill tidak ditemukan)"
echo

echo "--- data store (mode & ukuran saja) ---"
for f in ../racoon-data/users.json ../racoon-data/reports.json ../racoon-data/payloads.json ../racoon-data/audit.jsonl; do
  [ -f "$f" ] && stat -c '%a %s %n' "$f"
done
echo

echo "--- tunnel ingress (hostname -> service) ---"
SEEN_CFG=":"
for cfg in "$HOME/.cloudflared/clone.yml" /etc/cloudflared/config.yml "$HOME/.cloudflared/racoon/config.yml" "$HOME"/.cloudflared/*/config.yml; do
  [ -f "$cfg" ] || continue
  case "$SEEN_CFG" in *":$cfg:"*) continue ;; esac
  SEEN_CFG="$SEEN_CFG$cfg:"
  [ -r "$cfg" ] || continue
  echo "# $cfg"
  grep -E '^[[:space:]]*-?[[:space:]]*(hostname|service):' "$cfg" | head -40
done
echo

echo "--- racoonwan / SafeLine ---"
if [ -d racoonwan ]; then
  echo "clone: ada ($(du -sh racoonwan 2>/dev/null | cut -f1))"
  CNT="$(docker ps -a --format '{{.Names}}' 2>/dev/null | grep -ci racoonwan || true)"
  echo "container racoonwan berjalan/terdaftar: $CNT"
else
  echo "clone: tidak ada"
fi
echo

echo "--- proses agent (informasi saja) ---"
for n in hermes opencode pi; do
  PIDS="$(pgrep -x "$n" 2>/dev/null | tr '\n' ' ')"
  printf '%s: %s\n' "$n" "${PIDS:-tidak ditemukan dengan nama proses persis}"
done
echo

echo "--- disk ---"
df -h / | awk 'NR==1 || NR==2'
echo
echo "RESULT: $([ "$FAIL" = 0 ] && echo OK || echo FAIL)"
exit "$FAIL"
