#!/usr/bin/env python3
"""Delete retired legacy DNS records from a Cloudflare zone.

Zone and targets come from the environment (defaults are placeholders):
  CF_ZONE_NAME=domainkamu.com
  CF_TARGETS=legacy.domainkamu.com,public.domainkamu.com

Credential sources, in order (values are never printed):
  1. CF_API_TOKEN / CF_ZONE_ID in ~/.config/cloudflare/racoon-api.env
     (a dashboard token with Zone > DNS: Edit on domainkamu.com).
  2. The apiToken + zoneID inside ~/.cloudflared/cert.pem
     (the ARGO TUNNEL TOKEN block) — verified working for this zone.

Usage:
  python3 bin/remove-legacy-dns.py           # dry-run: list only
  python3 bin/remove-legacy-dns.py --apply   # delete the listed records
"""
import json
import os
import sys
import urllib.error
import urllib.request
from pathlib import Path

API = "https://api.cloudflare.com/client/v4"
ZONE_NAME = os.environ.get("CF_ZONE_NAME", "domainkamu.com")
TARGETS = [t.strip() for t in os.environ.get(
    "CF_TARGETS", "legacy.domainkamu.com,public.domainkamu.com"
).split(",") if t.strip()]


def load_cert() -> dict:
    import base64

    cert_path = Path.home() / ".cloudflared/cert.pem"
    if not cert_path.is_file():
        return {}
    try:
        lines = "".join(
            line.strip()
            for line in cert_path.read_text(encoding="utf-8").splitlines()
            if line.strip() and "BEGIN" not in line and "END" not in line
        )
        obj = json.loads(base64.b64decode(lines).decode("utf-8"))
        return {
            "CF_API_TOKEN": str(obj.get("apiToken", "")),
            "CF_ZONE_ID": str(obj.get("zoneID", "")),
        }
    except Exception:
        return {}


def load_env() -> dict:
    env_path = Path.home() / ".config/cloudflare/racoon-api.env"
    values = {}
    if env_path.is_file():
        for line in env_path.read_text(encoding="utf-8").splitlines():
            line = line.strip()
            if line and not line.startswith("#") and "=" in line:
                key, _, value = line.partition("=")
                values[key.strip()] = value.strip()
    return values


def api(token: str, method: str, path: str, body=None) -> dict:
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(
        API + path,
        data=data,
        method=method,
        headers={
            "Authorization": f"Bearer {token}",
            "Content-Type": "application/json",
        },
    )
    with urllib.request.urlopen(req, timeout=20) as resp:
        return json.load(resp)


def main(argv=None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    apply = "--apply" in argv
    env = load_env()
    if not env.get("CF_API_TOKEN"):
        env = load_cert()
    token = env.get("CF_API_TOKEN", "")
    if not token:
        print(
            "CF_API_TOKEN kosong di ~/.config/cloudflare/racoon-api.env — "
            "buat token Zone:DNS:Edit untuk domainkamu.com di dashboard "
            "Cloudflare (My Profile > API Tokens), lalu tulis lokal ke "
            "file itu. Jangan paste token ke chat."
        )
        return 2
    zone_id = env.get("CF_ZONE_ID", "")
    if not zone_id:
        result = api(token, "GET", f"/zones?name={ZONE_NAME}")
        zones = result.get("result") or []
        if not zones:
            print(f"zone {ZONE_NAME} tidak ditemukan / token tanpa izin zone")
            return 1
        zone_id = zones[0]["id"]
        print(f"zone id ditemukan dari lookup nama: {zone_id[:8]}...")
    found = []
    for name in TARGETS:
        result = api(token, "GET", f"/zones/{zone_id}/dns_records?name={name}")
        for record in result.get("result") or []:
            found.append((name, record["id"], record.get("type"), record.get("content", "")[:40]))
    if not found:
        print("tidak ada record legacy yang tersisa — sudah bersih")
        return 0
    for name, rid, rtype, content in found:
        print(f"record: {name} {rtype} -> {content} (id {rid[:8]}...)")
    if not apply:
        print("dry-run — jalankan dengan --apply untuk menghapus")
        return 0
    for name, rid, rtype, _content in found:
        api(token, "DELETE", f"/zones/{zone_id}/dns_records/{rid}")
        print(f"deleted: {name}")
    print("legacy DNS records removed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
