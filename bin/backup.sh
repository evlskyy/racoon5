#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DATA="$(cd "$ROOT/.." && pwd)/racoon-data"
BACKUP_ROOT="${RACOON_BACKUP_DIR:-$HOME/.local/state/racoon-backups}"
STAMP="$(date +%Y%m%d-%H%M%S)"
DEST="${1:-$BACKUP_ROOT/$STAMP}"

# Stop the app/proxies for a consistent JSON snapshot. SQLite is backed up
# separately, but JSON is written in place, so a live copy can be truncated.
SERVICES=(racoon-app racoon-dashboard racoon_skyProxy)
ACTIVE=0
for u in "${SERVICES[@]}"; do
    systemctl --user is-active --quiet "$u" 2>/dev/null && ACTIVE=1
done

STOPPED=0
if [ "$ACTIVE" = 1 ]; then
    systemctl --user stop "${SERVICES[@]}"
    STOPPED=1
fi

cleanup() {
    if [ "$STOPPED" = 1 ]; then
        systemctl --user start "${SERVICES[@]}" || \
            echo "WARN: gagal start services, coba: systemctl --user start ${SERVICES[*]}" >&2
    fi
}
trap cleanup EXIT

if [ "$STOPPED" = 0 ]; then
    echo "Peringatan: services tidak aktif; JSON bisa tidak konsisten (SQLite tetap aman)." >&2
fi

mkdir -p "$DEST/data" "$DEST/config" "$DEST/cache"
chmod 700 "$DEST" "$DEST/data" "$DEST/config" "$DEST/cache"

# Whole data tree: JSON, avatars, nexus reports, skyx jobs/logs, SQLite.
cp -a "$DATA/." "$DEST/data/"

# Consistent SQLite snapshots while the proxy may be running.
python3 - "$DATA" "$DEST/data" <<'PY'
import os
import sqlite3
import sys

src_dir, dest_dir = sys.argv[1], sys.argv[2]
for name in sorted(os.listdir(src_dir)):
    if not (name.endswith(".sqlite3") or name.endswith(".sqlite")):
        continue
    src = os.path.join(src_dir, name)
    dst = os.path.join(dest_dir, name)
    con = sqlite3.connect(src)
    out = sqlite3.connect(dst)
    try:
        with out:
            con.backup(out)
    finally:
        out.close()
        con.close()
    os.chmod(dst, 0o600)
PY

# The SQLite cache lives in the repo root; snapshot it consistently too.
if [ -f "$ROOT/skyproxy-cache.sqlite3" ]; then
    python3 - "$ROOT/skyproxy-cache.sqlite3" "$DEST/cache/skyproxy-cache.sqlite3" <<'PY'
import sqlite3
import sys

src, dst = sys.argv[1], sys.argv[2]
con = sqlite3.connect(src)
out = sqlite3.connect(dst)
try:
    with out:
        con.backup(out)
finally:
    out.close()
    con.close()
PY
    chmod 600 "$DEST/cache/skyproxy-cache.sqlite3"
fi

# Plugin sources/configs (advisory plugin registry + logs); keep private.
if [ -d "$ROOT/plugins-src" ]; then
    cp -a "$ROOT/plugins-src" "$DEST/plugins"
fi
if [ -d "$ROOT/plugins" ]; then
    cp -a "$ROOT/plugins" "$DEST/plugins-local"
fi

# Configs may contain proxy credentials; keep them private.
for f in "$ROOT"/proxy/skyProxy-*.json "$ROOT"/app/config.php; do
    [ -f "$f" ] && cp -a "$f" "$DEST/config/"
done
chmod 600 "$DEST/config/"* 2>/dev/null || true
chmod 600 "$DEST/data/"*.json 2>/dev/null || true

# Optional full-stack bits: Cloudflare Tunnel config/credentials and its unit.
if [ -d "$HOME/.cloudflared" ]; then
    cp -a "$HOME/.cloudflared" "$DEST/cloudflared"
    chmod 700 "$DEST/cloudflared"
    find "$DEST/cloudflared" -type f -exec chmod 600 {} +
fi
for unit in /etc/systemd/system/cloudflared-*.service; do
    [ -r "$unit" ] || continue
    mkdir -p "$DEST/systemd"
    cp -a "$unit" "$DEST/systemd/"
    chmod 600 "$DEST/systemd/$(basename "$unit")"
done
# Backup is private: no group/other access anywhere in the tree.
chmod -R go-rwx "$DEST"

# Keep the last 10 backups.
if [ -d "$BACKUP_ROOT" ]; then
    ls -1dt "$BACKUP_ROOT"/*/ 2>/dev/null | tail -n +11 | xargs -r rm -rf || true
fi

printf 'Backup OK: %s (%s)\n' "$DEST" "$(du -sh "$DEST" | cut -f1)"