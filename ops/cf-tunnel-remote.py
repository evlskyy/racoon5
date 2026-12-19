#!/usr/bin/env python3
"""Terapkan ingress tunnel racoon (remotely managed) lewat Cloudflare API.

Membaca CF_API_TOKEN dari ~/.config/cloudflare/racoon-api.env (tidak pernah
dicetak). Menemukan akun lalu tunnel <tunnel-id>, mengambil konfigurasi
berjalan dan menyimpannya sebagai cadangan JSON, lalu PUT konfigurasi baru
persis seperti tabel di docs/PRA-LAUNCH.md bagian 4.

Pakai:
  python3 ops/cf-tunnel-remote.py --tunnel-id <tunnel-id> --dry-run
  python3 ops/cf-tunnel-remote.py --tunnel-id <tunnel-id>
  CF_TUNNEL_ID=<tunnel-id> python3 ops/cf-tunnel-remote.py --dry-run
"""
import json
import os
import sys
import urllib.error
import urllib.request

ENV_FILE = os.path.expanduser("~/.config/cloudflare/racoon-api.env")
API = "https://api.cloudflare.com/client/v4"
BACKUP = "/tmp/opencode/cf-tunnel-config-backup.json"

INGRESS = [
    {"hostname": "racoon.domainkamu.com", "path": r"^/(p\.php|beacon\.php)", "service": "http://127.0.0.1:18081"},
    {"hostname": "racoon.domainkamu.com", "path": "^/$", "service": "http://127.0.0.1:18081"},
    {"hostname": "racoon.domainkamu.com", "path": r"^/assets/vendor/html2canvas\.min\.js$", "service": "http://127.0.0.1:18081"},
    {"hostname": "racoon.domainkamu.com", "path": r"^/\*[a-z]$", "service": "http://127.0.0.1:18081"},
    {"hostname": "racoon.domainkamu.com", "service": "http_status:404"},
    {"hostname": "waf.domainkamu.com", "service": "http_status:404"},
    {"service": "http_status:404"},
]


def read_token() -> str:
    token = os.environ.get("CF_API_TOKEN", "").strip()
    if token:
        return token
    found = ""
    if os.path.isfile(ENV_FILE):
        for line in open(ENV_FILE, encoding="utf-8"):
            line = line.strip()
            if line.startswith("CF_API_TOKEN="):
                value = line.split("=", 1)[1].strip().strip("\"'")
                if value:
                    found = value
    return found


def call(method: str, path: str, token: str, payload=None):
    req = urllib.request.Request(API + path, method=method)
    req.add_header("Authorization", f"Bearer {token}")
    req.add_header("Content-Type", "application/json")
    data = json.dumps(payload).encode() if payload is not None else None
    try:
        with urllib.request.urlopen(req, data=data, timeout=30) as resp:
            return resp.status, json.loads(resp.read().decode() or "{}")
    except urllib.error.HTTPError as exc:
        raw = exc.read().decode()
        try:
            return exc.code, json.loads(raw or "{}")
        except json.JSONDecodeError:
            return exc.code, {"success": False, "errors": [{"message": raw[:200]}]}


def find_account_id(token: str, tunnel_id: str) -> str:
    # 1) Dari zone domainkamu.com (token DNS Edit dapat membaca zone ini).
    status, body = call("GET", "/zones?name=domainkamu.com", token)
    if status == 200 and body.get("success"):
        zones = body.get("result") or []
        if zones:
            return str(zones[0]["account"]["id"])
    # 2) Dari daftar akun (token user penuh).
    status, body = call("GET", "/accounts?per_page=50", token)
    if status == 200 and body.get("success"):
        accounts = body.get("result") or []
        if len(accounts) == 1:
            return str(accounts[0]["id"])
    # 3) Dari file kredensial tunnel lokal (hanya AccountID yang dibaca).
    creds = os.path.expanduser(f"~/.cloudflared/{tunnel_id}.json")
    if os.path.isfile(creds):
        data = json.loads(open(creds, encoding="utf-8").read())
        if data.get("AccountID"):
            return str(data["AccountID"])
    raise SystemExit("account ID tidak ditemukan dari zone, daftar akun, maupun kredensial lokal")


def main() -> int:
    if "--tunnel-id" in sys.argv:
        idx = sys.argv.index("--tunnel-id")
        if idx + 1 >= len(sys.argv):
            print("--tunnel-id butuh nilai", file=sys.stderr)
            return 2
        tunnel_id = sys.argv[idx + 1].strip()
    else:
        tunnel_id = os.environ.get("CF_TUNNEL_ID", "").strip()
    if not tunnel_id:
        print("CF_TUNNEL_ID atau --tunnel-id wajib diisi.", file=sys.stderr)
        return 2

    payload = {"config": {"ingress": INGRESS, "warp-routing": {"enabled": False}}}
    if "--dry-run" in sys.argv:
        print(json.dumps(payload, indent=2))
        return 0

    token = read_token()
    if not token:
        print(f"CF_API_TOKEN kosong di {ENV_FILE} — isi dulu dari dashboard, lalu jalankan ulang.", file=sys.stderr)
        return 2

    status, verify = call("GET", "/user/tokens/verify", token)
    if status != 200 or not verify.get("success"):
        print(f"token tidak valid (HTTP {status})", file=sys.stderr)
        return 2
    print("token valid, status:", (verify.get("result") or {}).get("status"))

    account_id = find_account_id(token, tunnel_id)
    print("akun ditemukan:", account_id)

    base = f"/accounts/{account_id}/cfd_tunnel/{tunnel_id}/configurations"
    status, current = call("GET", base, token)
    if status == 200 and current.get("success"):
        with open(BACKUP, "w", encoding="utf-8") as fh:
            json.dump(current, fh, indent=2)
        rules = ((current.get("result") or {}).get("config") or {}).get("ingress") or []
        print(f"konfigurasi berjalan dicadangkan ke {BACKUP} ({len(rules)} rule)")
    else:
        print(f"konfigurasi berjalan tidak terbaca (HTTP {status}); lanjut PUT tanpa cadangan")

    status, result = call("PUT", base, token, payload)
    if status != 200 or not result.get("success"):
        print(f"PUT gagal (HTTP {status}):", json.dumps(result.get('errors') or result)[:400], file=sys.stderr)
        return 1
    rules = ((result.get("result") or {}).get("config") or {}).get("ingress") or []
    print(f"PUT berhasil: {len(rules)} rule aktif")
    for rule in rules:
        print(" -", rule.get("hostname", "*"), rule.get("path", ""), "->", rule.get("service"))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
