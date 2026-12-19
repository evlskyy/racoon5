#!/usr/bin/env bash
# Restore drill: restore the latest backup into a temp dir, boot it on a loopback
# port, create a throwaway user, log in, and check SQLite integrity. Never
# touches production data. Usage: bin/restore-drill.sh [backup-dir]
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BACKUP_ROOT="${RACOON_BACKUP_DIR:-$HOME/.local/state/racoon-backups}"
LOG_DIR="$HOME/.local/state/racoon"
LOG="$LOG_DIR/restore-drill.log"
mkdir -p "$LOG_DIR"

log() { printf '%s %s\n' "$(date -Is)" "$*" | tee -a "$LOG"; }
fail() { log "FAIL: $*"; exit 1; }

SRC="${1:-}"
if [ -z "$SRC" ]; then
    SRC="$(find "$BACKUP_ROOT" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' \
        2>/dev/null | sort -nr | head -1 | cut -d' ' -f2- || true)"
fi
[ -n "${SRC:-}" ] || fail "tidak ada backup di $BACKUP_ROOT"
[ -d "$SRC" ] || fail "backup bukan direktori: $SRC"
[ -f "$SRC/data/users.json" ] || fail "backup tidak lengkap: data/users.json"

STAGE="$(mktemp -d "${TMPDIR:-/tmp}/racoon-restore.XXXXXX")"
SERVER_PID=""
cleanup() {
    if [ -n "${SERVER_PID:-}" ] && kill -0 "$SERVER_PID" 2>/dev/null; then
        kill "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
    fi
    rm -rf "$STAGE"
}
trap cleanup EXIT

log "RESTORE DRILL start: $SRC"
mkdir -p "$STAGE/racoon-data"

# Current app code + restored data/config. The restored config.php keeps its
# relative DATA_DIR, so it points at the temp data dir, not production.
# .env, the repo's own data dir and git metadata are not needed by the drill
# and would otherwise be served unauthenticated by the temporary web server.
tar -cf - -C "$ROOT" \
    --exclude='./.git' --exclude='./.env' --exclude='./.env.*' \
    --exclude='./racoon-data' --exclude='./_quarantine' \
    --exclude='*.local.json' --exclude='*.sqlite3' \
    --exclude='./.agents' --exclude='./.claude' --exclude='__pycache__' \
    . | tar -xf - -C "$STAGE"
cp -a "$SRC/data/." "$STAGE/racoon-data/"
if [ -f "$SRC/config/config.php" ]; then
    cp "$SRC/config/config.php" "$STAGE/app/config.php"
else
    cp "$ROOT/app/config.php" "$STAGE/app/config.php"
fi
chmod 700 "$STAGE/racoon-data"
find "$STAGE/racoon-data" -maxdepth 1 -name '*.json' -exec chmod 600 {} + 2>/dev/null || true

DRILL_USER="drill$(date +%s)"
# Sandi acak per run, tidak pernah masuk argv (hanya stdin init.php/env python).
DRILL_PASS="$(python3 -c 'import secrets; print(secrets.token_urlsafe(18))')"
printf '%s\n' "$DRILL_PASS" | php "$STAGE/bin/init.php" "$DRILL_USER" >/dev/null \
    || fail "tidak bisa membuat user uji"

PORT="${PORT:-}"
if [ -z "$PORT" ]; then
    PORT="$(python3 - <<'PY'
import socket
s = socket.socket()
s.bind(("127.0.0.1", 0))
print(s.getsockname()[1])
s.close()
PY
)"
fi

php -S "127.0.0.1:$PORT" -t "$STAGE/app" >"$STAGE/server.log" 2>&1 &
SERVER_PID=$!

READY=0
for _ in $(seq 1 50); do
    if curl -fsS "http://127.0.0.1:$PORT/login.php" -o "$STAGE/login.html" 2>/dev/null; then
        READY=1
        break
    fi
    if ! kill -0 "$SERVER_PID" 2>/dev/null; then
        break
    fi
    sleep 0.2
done
if [ "$READY" != 1 ]; then
    cat "$STAGE/server.log" >>"$LOG" 2>/dev/null || true
    fail "server uji tidak menyala"
fi

if ! DRILL_PASS="$DRILL_PASS" python3 - "$PORT" "$DRILL_USER" "$STAGE/after.html" <<'PY'
import http.cookiejar
import os
import re
import sys
import urllib.parse
import urllib.request

port, user, out = sys.argv[1], sys.argv[2], sys.argv[3]
password = os.environ["DRILL_PASS"]
base = f"http://127.0.0.1:{port}"
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
page = opener.open(base + "/login.php", timeout=5).read().decode("utf-8", "replace")
match = re.search(r'name="csrf" value="([^"]*)"', page)
if not match:
    print("CSRF token tidak ditemukan")
    sys.exit(2)
data = urllib.parse.urlencode({
    "username": user,
    "password": password,
    "csrf": match.group(1),
}).encode()
req = urllib.request.Request(base + "/login.php", data=data, method="POST")
body = opener.open(req, timeout=5).read().decode("utf-8", "replace")
open(out, "w", encoding="utf-8").write(body)
if 'name="password"' in body:
    print("login uji gagal: form password masih tampil")
    sys.exit(3)
print("login uji OK")
PY
then
    fail "login uji gagal"
fi

# Login check selesai: matikan server uji sebelum pemeriksaan berikutnya.
kill "$SERVER_PID" 2>/dev/null || true
wait "$SERVER_PID" 2>/dev/null || true
SERVER_PID=""

python3 - "$STAGE/racoon-data/users.json" "$DRILL_USER" <<'PY' || fail "user uji tidak ada di users.json"
import json
import sys

data = json.load(open(sys.argv[1], encoding="utf-8"))
users = list(data.values()) if isinstance(data, dict) else data
if not any(str(u.get("username")) == sys.argv[2] for u in users if isinstance(u, dict)):
    sys.exit(1)
PY

python3 - "$STAGE/racoon-data" "$SRC/cache" <<'PY' | tee -a "$LOG"
import os
import sqlite3
import sys

data_dir, cache_dir = sys.argv[1], sys.argv[2]

def check(path, label):
    if not os.path.exists(path):
        print(f"{label}: missing")
        return 0
    con = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
    try:
        result = con.execute("pragma integrity_check").fetchone()[0]
        if result != "ok":
            print(f"{label}: INTEGRITY FAIL ({result})")
            sys.exit(1)
        if label == "flows":
            count = con.execute("select count(*) from flows").fetchone()[0]
            print(f"flows: ok, rows={count}")
            return count
        print(f"cache: ok")
        return 0
    finally:
        con.close()

flows = os.path.join(data_dir, "skyproxy-flows-lab.sqlite3")
count = check(flows, "flows")
check(os.path.join(cache_dir, "skyproxy-cache.sqlite3"), "cache")
print(f"RESTORE DRILL PASS: users=1 temp, flows_rows={count}")
PY

log "RESTORE DRILL OK: $SRC (port $PORT, temp user $DRILL_USER)"