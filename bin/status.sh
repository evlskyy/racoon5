#!/usr/bin/env bash
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DATA="$(cd "$ROOT/.." && pwd)/racoon-data"
LAB_CFG="$ROOT/proxy/skyProxy-lab.local.json"
PUB_CFG="$ROOT/proxy/skyProxy_racoon.json"

ok=0
bad=0

say() {
    printf '%-32s %s\n' "$1" "$2"
}

check() {
    local name="$1"
    shift
    if "$@" >/dev/null 2>&1; then
        say "$name" "OK"
        ok=$((ok + 1))
    else
        say "$name" "FAIL"
        bad=$((bad + 1))
    fi
}

proxy_ping() {
    local cfg="$1" port="$2" user pass cred
    [ -f "$cfg" ] || return 1
    user="$(jq -r '.auth.username // ""' "$cfg" 2>/dev/null || true)"
    pass="$(jq -r '.auth.password // ""' "$cfg" 2>/dev/null || true)"
    if [ -n "$user" ] && [ -n "$pass" ]; then
        # Kredensial lewat stdin (curl -K -), bukan argv: password tidak
        # terlihat di ps atau /proc/<pid>/cmdline milik pengguna lokal lain.
        cred="$user:$pass"
        cred="${cred//\\/\\\\}"
        cred="${cred//\"/\\\"}"
        printf 'user = "%s"\n' "$cred" \
            | curl -fsS -K - "http://127.0.0.1:$port/__sky/ping" >/dev/null
    else
        curl -fsS "http://127.0.0.1:$port/__sky/ping" >/dev/null
    fi
}

sqlite_integrity() {
    python3 - "$1" <<'PY'
import sqlite3
import sys

con = sqlite3.connect(f"file:{sys.argv[1]}?mode=ro", uri=True)
try:
    result = con.execute("PRAGMA integrity_check").fetchone()[0]
finally:
    con.close()
raise SystemExit(0 if result == "ok" else 1)
PY
}

LOGIN_PATH="$(grep -E '^[[:space:]]*PANEL_PATH=' "$ROOT/.env" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d '"' | tr -d "'" | tr -d '[:space:]')"
check "Apache/PHP (8099)" curl -fsS "http://127.0.0.1:8099/${LOGIN_PATH:-manage}"
for u in racoon-app racoon-dashboard racoon_skyProxy; do
    check "unit $u" systemctl --user is-active "$u"
done
check "unit skyX queue" systemctl --user is-active racoon-skyx
last_run_ok() {
    [ "$(systemctl --user show -p Result --value "$1" 2>/dev/null)" = "success" ]
}
for u in racoon-nexus-batch racoon-backup racoon-logrotate racoon-restore-drill; do
    check "last run $u" last_run_ok "$u"
done
for t in racoon-nexus-batch racoon-backup racoon-logrotate racoon-restore-drill; do
    check "timer $t" systemctl --user is-active "$t.timer"
done
check "skyProxy lab (18080)" proxy_ping "$LAB_CFG" 18080
check "racoon_skyProxy (18081)" proxy_ping "$PUB_CFG" 18081
check "data dir writable" test -w "$DATA"
check "users.json" test -s "$DATA/users.json"
if [ -f "$DATA/skyproxy-flows-lab.sqlite3" ]; then
    check "flows sqlite integrity" sqlite_integrity "$DATA/skyproxy-flows-lab.sqlite3"
fi
if [ -f "$DATA/skyproxy-cache.sqlite3" ]; then
    check "cache sqlite integrity" sqlite_integrity "$DATA/skyproxy-cache.sqlite3"
fi

say "disk" "$(df -h "$DATA" | awk 'NR==2 {print $5 " used, " $4 " free"}')"
printf '\n%d OK, %d problem\n' "$ok" "$bad"
[ "$bad" -eq 0 ]