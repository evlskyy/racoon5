#!/usr/bin/env python3
"""Klien Cloudflare API untuk wizard racoon (stdlib saja).

Menyiapkan milik pengguna sendiri:
  - tunnel remotely-managed bernama "racoon" (dipakai ulang bila sudah ada)
  - ingress: jalur collector -> http://127.0.0.1:18081, host WAF opsional
    (--waf-domain) -> http://127.0.0.1:18082, sisanya 404
  - DNS CNAME proxied <domain> -> <tunnel-id>.cfargotunnel.com

Token tidak pernah dicetak. Dipakai install.py --wizard, bisa juga manual:

  python3 deploy/setup_tunnel.py --domain racoon.domainkamu.com --dry-run
  CF_API_TOKEN=... python3 deploy/setup_tunnel.py --domain racoon.domainkamu.com --write-env .env
"""
from __future__ import annotations

import argparse
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request

API = "https://api.cloudflare.com/client/v4"
DEFAULT_TOKEN_FILE = os.path.expanduser("~/.config/cloudflare/racoon-api.env")
DEFAULT_TUNNEL_NAME = "racoon"
COLLECTOR_SERVICE = "http://127.0.0.1:18081"
WAF_SERVICE = "http://127.0.0.1:18082"


class CloudflareError(RuntimeError):
    """Kegagalan Cloudflare API atau input yang tidak valid."""


# --------------------------------------------------------------------------
# HTTP
# --------------------------------------------------------------------------

def api_call(token: str, method: str, path: str, payload=None):
    """Satu panggilan API; mengembalikan `result`. Raises CloudflareError."""
    req = urllib.request.Request(API + path, method=method)
    req.add_header("Authorization", f"Bearer {token}")
    req.add_header("Content-Type", "application/json")
    req.add_header("User-Agent", "racoon-installer")
    data = json.dumps(payload).encode("utf-8") if payload is not None else None
    try:
        with urllib.request.urlopen(req, data=data, timeout=30) as resp:
            body = json.loads(resp.read().decode("utf-8") or "{}")
    except urllib.error.HTTPError as exc:
        raw = exc.read().decode("utf-8", "replace")
        try:
            body = json.loads(raw or "{}")
        except json.JSONDecodeError:
            body = {"success": False, "errors": [{"message": raw[:200]}]}
        raise CloudflareError(
            f"Cloudflare API {exc.code} {method} {path.split('?')[0]}: {_errors_text(body) or 'gagal'}"
        ) from exc
    except urllib.error.URLError as exc:
        raise CloudflareError(f"tidak bisa menghubungi Cloudflare: {exc.reason}") from exc
    if not body.get("success", False):
        raise CloudflareError(_errors_text(body) or f"Cloudflare menolak {method} {path.split('?')[0]}")
    return body.get("result")


def _errors_text(body) -> str:
    parts = []
    for err in body.get("errors") or []:
        if isinstance(err, dict):
            parts.append(str(err.get("message") or err))
        else:
            parts.append(str(err))
    return "; ".join(parts)


# --------------------------------------------------------------------------
# Input
# --------------------------------------------------------------------------

def normalize_domain(value: str) -> str:
    """Bersihkan input domain: buang skema, path, dan spasi."""
    d = (value or "").strip().lower()
    if "://" in d:
        d = d.split("://", 1)[1]
    d = d.split("/", 1)[0].split("?", 1)[0].split("#", 1)[0]
    d = d.rstrip(".")
    if not d or "." not in d or " " in d:
        raise CloudflareError(f"domain tidak valid: {value!r} (contoh: racoon.domainkamu.com)")
    return d


def zone_candidates(domain: str) -> list[str]:
    """Suffix zone yang mungkin, dari paling spesifik ke paling umum.

    racoon.app.domainkamu.com -> ['app.domainkamu.com', 'domainkamu.com']
    """
    parts = normalize_domain(domain).split(".")
    return [".".join(parts[i:]) for i in range(1, len(parts) - 1)]


def read_token(token_file: str = DEFAULT_TOKEN_FILE) -> str:
    """CF_API_TOKEN dari env, atau CF_API_TOKEN=... di file env (0600)."""
    token = os.environ.get("CF_API_TOKEN", "").strip()
    if token:
        return token
    if token_file and os.path.isfile(token_file):
        try:
            with open(token_file, encoding="utf-8") as fh:
                for line in fh:
                    line = line.strip()
                    if line.startswith("CF_API_TOKEN="):
                        value = line.split("=", 1)[1].strip().strip("\"'")
                        if value:
                            return value
        except OSError:
            pass
    return ""


# --------------------------------------------------------------------------
# Cloudflare
# --------------------------------------------------------------------------

def verify_token(token: str) -> str:
    """Validasi token; mengembalikan status ('active')."""
    result = api_call(token, "GET", "/user/tokens/verify")
    status = str((result or {}).get("status") or "unknown")
    if status != "active":
        raise CloudflareError(f"token Cloudflare berstatus {status!r}, bukan 'active'")
    return status


def find_zone(token: str, domain: str) -> dict:
    """Cari zone Cloudflare yang menaungi domain."""
    for candidate in zone_candidates(domain):
        zones = api_call(token, "GET", f"/zones?name={urllib.parse.quote(candidate)}")
        if zones:
            z = zones[0]
            account = z.get("account") or {}
            return {
                "id": z["id"],
                "name": z["name"],
                "account_id": account.get("id", ""),
                "account_name": account.get("name", ""),
            }
    raise CloudflareError(
        f"zone Cloudflare untuk {domain} tidak ditemukan "
        "(token butuh izin Zone:Read pada zone tsb)"
    )


def ensure_tunnel(token: str, account_id: str, name: str = DEFAULT_TUNNEL_NAME) -> dict:
    """Pakai ulang tunnel bernama `name`, atau buat baru (remotely managed)."""
    query = urllib.parse.urlencode({"name": name, "is_deleted": "false"})
    tunnels = api_call(token, "GET", f"/accounts/{account_id}/cfd_tunnel?{query}") or []
    for t in tunnels:
        if t.get("name") == name and not t.get("deleted_at"):
            return {
                "id": t["id"],
                "name": t["name"],
                "reused": True,
                "config_src": t.get("config_src", ""),
            }
    created = api_call(
        token,
        "POST",
        f"/accounts/{account_id}/cfd_tunnel",
        {"name": name, "config_src": "cloudflare"},
    )
    return {"id": created["id"], "name": created["name"], "reused": False, "config_src": "cloudflare"}


def get_tunnel_token(token: str, account_id: str, tunnel_id: str) -> str:
    result = api_call(token, "GET", f"/accounts/{account_id}/cfd_tunnel/{tunnel_id}/token")
    tunnel_token = result if isinstance(result, str) else str((result or {}).get("token") or "")
    if not tunnel_token:
        raise CloudflareError("token tunnel kosong dari Cloudflare API")
    return tunnel_token


def get_tunnel_config(token: str, account_id: str, tunnel_id: str) -> dict:
    """Konfigurasi ingress berjalan (dict kosong bila belum ada)."""
    result = api_call(token, "GET", f"/accounts/{account_id}/cfd_tunnel/{tunnel_id}/configurations")
    if not isinstance(result, dict):
        return {}
    config = result.get("config")
    return config if isinstance(config, dict) else {}


def put_tunnel_config(token: str, account_id: str, tunnel_id: str, ingress: list[dict]) -> None:
    api_call(
        token,
        "PUT",
        f"/accounts/{account_id}/cfd_tunnel/{tunnel_id}/configurations",
        {"config": {"ingress": ingress, "warp-routing": {"enabled": False}}},
    )


def build_ingress(domain: str, waf_domain: str | None = None) -> list[dict]:
    """Ingress collector-only: dashboard dan path lain tetap 404.

    Bila waf_domain diisi, host itu diarahkan penuh ke layanan WAF
    (racoonwanWAF) supaya instalasi publik punya pintu WAF sendiri.
    """
    host = normalize_domain(domain)
    rules = [
        {"hostname": host, "path": r"^/(p\.php|beacon\.php)", "service": COLLECTOR_SERVICE},
        {"hostname": host, "path": "^/$", "service": COLLECTOR_SERVICE},
        {"hostname": host, "path": r"^/assets/vendor/html2canvas\.min\.js$", "service": COLLECTOR_SERVICE},
        {"hostname": host, "path": r"^/\*[a-z]$", "service": COLLECTOR_SERVICE},
    ]
    if waf_domain:
        rules.append({"hostname": normalize_domain(waf_domain), "service": WAF_SERVICE})
    rules.append({"hostname": host, "service": "http_status:404"})
    rules.append({"service": "http_status:404"})
    return rules


def upsert_dns(token: str, zone_id: str, name: str, tunnel_id: str) -> dict:
    """CNAME proxied <name> -> <tunnel-id>.cfargotunnel.com (buat/update)."""
    content = f"{tunnel_id}.cfargotunnel.com"
    query = urllib.parse.urlencode({"type": "CNAME", "name": name})
    records = api_call(token, "GET", f"/zones/{zone_id}/dns_records?{query}") or []
    payload = {"type": "CNAME", "name": name, "content": content, "proxied": True, "ttl": 1}
    if records:
        rec = api_call(token, "PUT", f"/zones/{zone_id}/dns_records/{records[0]['id']}", payload)
        return {"id": rec["id"], "action": "diperbarui", "content": content}
    rec = api_call(token, "POST", f"/zones/{zone_id}/dns_records", payload)
    return {"id": rec["id"], "action": "dibuat", "content": content}


def setup(token: str, domain: str, tunnel_name: str = DEFAULT_TUNNEL_NAME,
          waf_domain: str | None = None) -> dict:
    """Alur lengkap satu tunnel milik pengguna. Tidak mencetak token."""
    domain = normalize_domain(domain)
    if waf_domain:
        waf_domain = normalize_domain(waf_domain)
    verify_token(token)
    zone = find_zone(token, domain)
    tunnel = ensure_tunnel(token, zone["account_id"], tunnel_name)
    previous = get_tunnel_config(token, zone["account_id"], tunnel["id"])
    ingress = build_ingress(domain, waf_domain)
    put_tunnel_config(token, zone["account_id"], tunnel["id"], ingress)
    dns = upsert_dns(token, zone["id"], domain, tunnel["id"])
    waf_dns = None
    if waf_domain:
        waf_zone = find_zone(token, waf_domain)
        waf_dns = upsert_dns(token, waf_zone["id"], waf_domain, tunnel["id"])
    tunnel_token = get_tunnel_token(token, zone["account_id"], tunnel["id"])
    return {
        "domain": domain,
        "zone": zone,
        "tunnel": tunnel,
        "previous_config": previous,
        "ingress": ingress,
        "dns": dns,
        "waf_domain": waf_domain,
        "waf_dns": waf_dns,
        "tunnel_token": tunnel_token,
    }


# --------------------------------------------------------------------------
# CLI
# --------------------------------------------------------------------------

def _write_env(path: str, tunnel_token: str) -> None:
    value = tunnel_token if not any(ch in tunnel_token for ch in " #\"'") else json.dumps(tunnel_token)
    line = f"TUNNEL_TOKEN={value}"
    lines: list[str] = []
    if os.path.isfile(path):
        with open(path, encoding="utf-8") as fh:
            lines = [ln.rstrip("\n") for ln in fh]
    replaced = False
    for i, ln in enumerate(lines):
        if ln.strip().startswith("TUNNEL_TOKEN="):
            lines[i] = line
            replaced = True
            break
    if not replaced:
        lines.append(line)
    # Buat file dengan mode 0600 sejak open pertama (bukan mengandalkan umask
    # lalu chmod setelah token tertulis); file lama dikunci dulu sebelum ditulis.
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    try:
        os.fchmod(fd, 0o600)
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            fd = -1
            fh.write("\n".join(lines) + "\n")
    finally:
        if fd >= 0:
            os.close(fd)


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description="Siapkan Cloudflare Tunnel + ingress + DNS untuk racoon")
    ap.add_argument("--domain", required=True, help="domain collector, mis. racoon.domainkamu.com")
    ap.add_argument("--waf-domain", default="", help="opsional: host WAF, mis. waf.domainkamu.com")
    ap.add_argument("--tunnel-name", default=DEFAULT_TUNNEL_NAME, help="nama tunnel (default: racoon)")
    ap.add_argument("--token-file", default=DEFAULT_TOKEN_FILE, help="file berisi CF_API_TOKEN=...")
    ap.add_argument("--write-env", default="", help="tulis/perbarui TUNNEL_TOKEN di file .env ini")
    ap.add_argument("--dry-run", action="store_true", help="cetak rencana tanpa memanggil API")
    args = ap.parse_args(argv)

    try:
        domain = normalize_domain(args.domain)
    except CloudflareError as exc:
        print(f"gagal: {exc}", file=sys.stderr)
        return 2

    if args.dry_run:
        waf_domain = args.waf_domain or None
        plan = {
            "domain": domain,
            "waf_domain": waf_domain,
            "zone_candidates": zone_candidates(domain),
            "tunnel_name": args.tunnel_name,
            "ingress": build_ingress(domain, waf_domain),
            "dns": {"type": "CNAME", "name": domain, "content": "<tunnel-id>.cfargotunnel.com", "proxied": True},
        }
        if waf_domain:
            plan["waf_dns"] = {"type": "CNAME", "name": waf_domain, "content": "<tunnel-id>.cfargotunnel.com", "proxied": True}
        print(json.dumps(plan, indent=2, ensure_ascii=False))
        return 0

    token = read_token(args.token_file)
    if not token:
        print(
            f"CF_API_TOKEN kosong (env atau {args.token_file}). Isi token kamu dulu, lalu jalankan ulang.",
            file=sys.stderr,
        )
        return 2

    try:
        result = setup(token, domain, args.tunnel_name, args.waf_domain or None)
    except CloudflareError as exc:
        print(f"gagal: {exc}", file=sys.stderr)
        return 1

    tunnel = result["tunnel"]
    print(f"zone    : {result['zone']['name']} ({result['zone']['account_name'] or result['zone']['account_id']})")
    print(f"tunnel  : {tunnel['name']} {tunnel['id']} ({'dipakai ulang' if tunnel['reused'] else 'dibuat'})")
    print(f"ingress : {len(result['ingress'])} rule")
    print(f"dns     : {result['dns']['action']} {result['dns']['content']}")
    if result.get("waf_dns"):
        print(f"waf dns : {result['waf_dns']['action']} {result['waf_dns']['content']} ({result['waf_domain']})")
    if args.write_env:
        _write_env(args.write_env, result["tunnel_token"])
        print(f"env     : TUNNEL_TOKEN ditulis ke {args.write_env} (0600)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
