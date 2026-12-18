#!/usr/bin/env bash
# Regression harness for the racoon collector (p.php / beacon.php / probe).
#
# Serves local test pages, loads them in headless Chromium against the real
# collector on racoon.domainkamu.com, then asserts the reports recorded
# server-side. Backs up reports/payloads first and always restores them.
# Usage: bash ops/collect-regression.sh
set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DATA_DIR="$(dirname "$ROOT")/racoon-data"
export DATA_DIR
WORK="$(mktemp -d "$HOME/racoon-collect-regression.XXXXXX")"
PAGES="$WORK/pages"
PORT="${COLLECT_TEST_PORT:-$(/usr/bin/python3 -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1]); s.close()')}"
CHROMIUM="${CHROMIUM:-$(command -v chromium || echo /snap/bin/chromium)}"
MARK="collreg$$"
PASS=0
FAIL=0
SERVER_PID=""

check() {
  # check <label> <0=pass else fail>
  if [ "$2" -eq 0 ]; then
    echo "PASS: $1"; PASS=$((PASS + 1))
  else
    echo "FAIL: $1"; FAIL=$((FAIL + 1))
  fi
}

cleanup() {
  trap - EXIT
  local pid=""
  pid="$(ss -ltnp 2>/dev/null | grep ":$PORT" | grep -o 'pid=[0-9]*' | head -1 | cut -d= -f2)"
  [ -n "$pid" ] && kill "$pid" 2>/dev/null
  [ -f "$WORK/reports.bak.json" ] && cp -p "$WORK/reports.bak.json" "$DATA_DIR/reports.json"
  [ -f "$WORK/payloads.bak.json" ] && cp -p "$WORK/payloads.bak.json" "$DATA_DIR/payloads.json"
  [ -n "${SID:-}" ] && rm -f "/var/lib/php/sessions/sess_$SID"
  rm -rf "$WORK"
  echo "SUMMARY: $PASS passed, $FAIL failed"
  if [ "$FAIL" -eq 0 ]; then exit 0; else exit 1; fi
}
trap cleanup EXIT

mkdir -p "$PAGES"
cp -p "$DATA_DIR/reports.json" "$WORK/reports.bak.json"
cp -p "$DATA_DIR/payloads.json" "$WORK/payloads.bak.json"

# --- temporary payloads: colreg1 = everything on (+spider, +after-send),
#     colreg2 = identity fields + dom/ls/ss/cookies/extra off, csp on ---
python3 - "$DATA_DIR/payloads.json" "$MARK" <<'PY'
import json, os, sys, time
path, mark = sys.argv[1], sys.argv[2]
d = json.load(open(path, encoding='utf-8'))
base = {'active': True, 'filters': {'allow': [], 'deny': []}, 'pages': [],
        'customjs': '', 'kind': 'script', 'payload': '', 'owner_id': 'test',
        'created_at': time.strftime('%Y-%m-%dT%H:%M:%S%z')}
d['colreg1'] = {**base, 'id': 'colreg1', 'name': 'tmp regression all-on', 'slug': 'colreg1',
                'customjs_after': "window.__afterSendRan = true;",
                'persistent': False, 'spider': True,
                'collect': {'dom': True, 'ls': True, 'ss': True, 'cookies': True, 'extra': True,
                            'url': True, 'ip': True, 'referer': True, 'ua': True, 'csp': True,
                            'screenshot': True}}
d['colreg2'] = {**base, 'id': 'colreg2', 'name': 'tmp regression gates', 'slug': 'colreg2',
                'customjs_after': '', 'persistent': False, 'spider': False,
                'collect': {'dom': False, 'ls': False, 'ss': False, 'cookies': False, 'extra': False,
                            'url': False, 'ip': False, 'referer': False, 'ua': False, 'csp': True,
                            'screenshot': False}}
tmp = path + '.tmp-colreg'
with open(tmp, 'w', encoding='utf-8') as f:
    json.dump(d, f, ensure_ascii=False)
os.chmod(tmp, 0o600)
os.replace(tmp, path)
print('temp payloads colreg1/colreg2 installed')
PY

# --- test pages served on loopback ---
cat > "$PAGES/page2.html" <<'HTML'
<!doctype html><html><head><title>PageTwoTitle</title></head><body><div>SPIDER-PAGE2-MARKER</div></body></html>
HTML
cat > "$PAGES/dump.js" <<'JS'
setTimeout(function(){ document.title = 'AFTER=' + (window.__afterSendRan ? 'YES' : 'NO'); }, 3000);
JS
cat > "$PAGES/main.html" <<HTML
<!doctype html>
<html><head><meta charset="utf-8"><title>MainTest</title>
<script>
try{localStorage.setItem('token','LSSECRET123');}catch(e){}
try{sessionStorage.setItem('sessxyz','SSVALUE');}catch(e){}
try{document.cookie='testcookie=COOKIEVAL; path=/';}catch(e){}
</script>
<meta http-equiv="Content-Security-Policy" content="default-src 'self' https://racoon.domainkamu.com; script-src 'self' https://racoon.domainkamu.com 'unsafe-eval'">
</head><body>
<div id="marker">COLLECT-TEST-DOM</div>
<a href="/page2.html">two</a>
<a href="https://example.com/ext">ext</a>
<script src="https://racoon.domainkamu.com/p.php?slug=colreg1&test=${MARK}main"></script>
<script src="/dump.js"></script>
</body></html>
HTML
cat > "$PAGES/gates.html" <<HTML
<!doctype html>
<html><head><meta charset="utf-8"><title>GateTest</title>
<script>
try{localStorage.setItem('token','LSSECRET123');}catch(e){}
try{sessionStorage.setItem('sessxyz','SSVALUE');}catch(e){}
try{document.cookie='testcookie=COOKIEVAL; path=/';}catch(e){}
</script>
<meta http-equiv="Content-Security-Policy" content="default-src 'self' https://racoon.domainkamu.com">
</head><body>
<div id="marker">COLLECT-TEST-DOM</div>
<script src="https://racoon.domainkamu.com/p.php?slug=colreg2&test=${MARK}gates"></script>
</body></html>
HTML
cat > "$PAGES/csp.html" <<HTML
<!doctype html>
<html><head><meta charset="utf-8"><title>CspTest</title>
<meta http-equiv="Content-Security-Policy" content="default-src 'self'; script-src https://racoon.domainkamu.com; connect-src 'none'; img-src https://racoon.domainkamu.com">
</head><body>
<div>csp fallback test</div>
<script src="https://racoon.domainkamu.com/p.php?slug=colreg1&test=${MARK}csp"></script>
</body></html>
HTML
cat > "$PAGES/probe.html" <<HTML
<!doctype html>
<html><head><meta charset="utf-8"><title>ProbeTest</title></head><body>
<img src="//racoon.domainkamu.com/p.php?slug=colreg1&kind=probe&probe=img-src&test=${MARK}probe" alt="">
</body></html>
HTML

setsid /usr/bin/python3 -m http.server "$PORT" --directory "$PAGES" >"$WORK/server.log" 2>&1 < /dev/null &
SERVER_PID=$!
for i in 1 2 3 4 5 6 7 8 9 10; do
  curl -sS -m 3 -o /dev/null "http://127.0.0.1:$PORT/main.html" 2>/dev/null && break
  sleep 1
done

for page in main gates csp probe; do
  timeout 90 "$CHROMIUM" --headless=new --no-sandbox --disable-gpu \
    --user-data-dir="$WORK/profile" --virtual-time-budget=15000 \
    --dump-dom "http://127.0.0.1:$PORT/$page.html" > "$WORK/dom-$page.html" 2>/dev/null
  echo "loaded $page"
done
sleep 2

grep -q "AFTER=YES" "$WORK/dom-main.html"
check "after-send hook runs (main dump title)" $?

python3 - "$DATA_DIR/reports.json" "$MARK" "$WORK/py-fails.txt" <<'PY'
import json, sys
path, mark = sys.argv[1], sys.argv[2]
rows = json.load(open(path, encoding='utf-8'))
rows = list(rows.values()) if isinstance(rows, dict) else rows
fails = []
passes = 0
def find(test, pid=None, kind=None, probe=None):
    out = []
    for r in rows:
        if str(r.get('test') or '') != test: continue
        if pid is not None and r.get('pid') != pid: continue
        if kind is not None and (r.get('kind') or '') != kind: continue
        if probe is not None and (r.get('probe') or '') != probe: continue
        out.append(r)
    return out
def check(label, cond):
    global passes
    print(('PASS' if cond else 'FAIL') + ': ' + label)
    if cond: passes += 1
    else: fails.append(label)

main = [r for r in find(mark + 'main', pid='colreg1', kind='') if str(r.get('url') or '').endswith('/main.html')]
check('main report recorded', len(main) == 1)
if main:
    r = main[0]
    check('main dom collected', 'COLLECT-TEST-DOM' in (r.get('dom') or ''))
    check('main localStorage collected', 'LSSECRET123' in (r.get('ls') or ''))
    check('main sessionStorage collected', 'SSVALUE' in (r.get('ss') or ''))
    check('main cookies collected', 'testcookie=COOKIEVAL' == (r.get('cookies') or ''))
    check('main extra collected', len(r.get('extra') or '') > 100)
    check('main url/ua/ip present', bool(r.get('url')) and bool(r.get('ua')) and bool(r.get('ip')))
    check('main csp captured', 'default-src' in (r.get('csp') or ''))
    shot = r.get('screenshot') or ''
    shot_ok = False
    if shot.startswith('data:image/jpeg;base64,'):
        try:
            import base64, io
            from PIL import Image
            im = Image.open(io.BytesIO(base64.b64decode(shot.split(',', 1)[1])))
            shot_ok = im.format == 'JPEG' and im.width >= 100 and im.height >= 50
        except Exception:
            shot_ok = False
    check('main screenshot is a valid jpeg', shot_ok)

spider = [r for r in find(mark + 'main', pid='colreg1') if str(r.get('url') or '').endswith('/page2.html')]
check('spider fetched page2 (title+marker from target)', len(spider) == 1 and spider[0].get('title') == 'PageTwoTitle' and 'SPIDER-PAGE2-MARKER' in (spider[0].get('dom') or ''))
check('spider skips external links', not any('example.com/ext' in str(r.get('url') or '') for r in rows))

gates = find(mark + 'gates', pid='colreg2', kind='')
check('gates report recorded', len(gates) == 1)
if gates:
    r = gates[0]
    check('gates url/ip/ua/referer/origin empty', r.get('url') == '' and r.get('ip') == '' and r.get('ua') == '' and r.get('referer') == '' and r.get('origin') == '')
    check('gates dom/ls/cookies empty', (r.get('dom') or '') == '' and (r.get('ls') or '') in ('', '[]', '{}') and (r.get('cookies') or '') == '')
    check('gates extra empty but csp captured', 'default-src' in (r.get('csp') or '') and len(r.get('extra') or '') < 10)

fb = find(mark + 'csp', pid='colreg1', kind='probe', probe='img-fallback')
check('csp fallback img ping recorded', len(fb) == 1)
check('csp main beacon blocked (no main report)', len(find(mark + 'csp', pid='colreg1', kind='')) == 0)

probe = find(mark + 'probe', pid='colreg1', kind='probe', probe='img-src')
check('nojs img probe recorded', len(probe) == 1)

print(f'PYASSERTS: {len(fails)} failed')
open(sys.argv[3], 'w').write(f"{passes} {len(fails)}\n")
sys.exit(1 if fails else 0)
PY
read -r PYPA PYFAIL < "$WORK/py-fails.txt" 2>/dev/null || { PYPA=0; PYFAIL=1; }
PASS=$((PASS + PYPA))
FAIL=$((FAIL + PYFAIL))

# --- tester_status correlation with a throwaway local session ---
SID="$(python3 -c 'import secrets; print(secrets.token_hex(16))')"
export TEST_SID="$SID"
php -r 'session_id(getenv("TEST_SID")); session_start(); $u = json_decode(file_get_contents(getenv("DATA_DIR") . "/users.json"), true) ?: []; foreach ($u as $x) { if (($x["username"] ?? "") === (getenv("TEST_USER") ?: "admin")) { $_SESSION["uid"] = (string) $x["id"]; break; } } session_write_close();' 2>/dev/null
COUNT="$(curl -sS -m 15 -H "Cookie: PHPSESSID=$SID" "http://127.0.0.1:8099/tester_status.php?test=${MARK}main&pid=colreg1" \
  | python3 -c 'import json,sys; print(json.load(sys.stdin).get("count", 0))' 2>/dev/null)"
[ "${COUNT:-0}" -ge 2 ]
check "tester_status counts main+spider reports (count=${COUNT:-0})" $?

echo "harness workdir was: $WORK (removed on exit after restore)"
