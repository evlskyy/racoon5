#!/usr/bin/env python3
"""Siapkan config instance skyProxy untuk berjalan di kontainer Docker.

- plugins.dir diarahkan ke volume data bersama (/var/www/racoon-data/plugins)
- listen.host dibuka ke 0.0.0.0 (guard bind diizinkan khusus jaringan
  kontainer lewat SKYPROXY_ALLOW_INSECURE_BIND=1 dari compose)
- target route http://127.0.0.1:8099 dan http://127.0.0.1:8080 ditulis ulang ke http://racoon:80
  (nama service origin di jaringan compose)
- plugin racoonwan-waf di-seed dari plugins-src/ ke volume data bila belum ada
- bila argumen kedua diberikan, config efektif ditulis ke path runtime
  tersebut (dipakai GUI konsol WAF untuk route situs dinamis) dengan route
  site-* dibangun ulang dari registry situs di volume data

Pakai: docker-prep.py <config.json> [runtime_config.json]
Baris terakhir stdout: path config efektif yang siap dipakai.
"""
import json
import os
import re
import shutil
import sys
from pathlib import Path

DATA_PLUGINS = Path("/var/www/racoon-data/plugins")
SRC_PLUGIN = Path("/var/www/html/plugins-src/racoonwan-waf")
DST_PLUGIN = Path("/var/www/racoon-data/plugins/skyproxy/racoonwan-waf")
SITES_JSON = Path("/var/www/racoon-data/waf/sites.json")
ORIGIN_TARGET = "racoon:80"


def rewrite_target(target: str) -> str:
    # Ganti host:port lokal hanya saat itu adalah authority URL,
    # supaya string di path tidak ikut berubah.
    m = re.match(r"^(https?://)([^/:]+):(\d+)(.*)$", target)
    if m and m.group(2) == "127.0.0.1" and m.group(3) in ("8099", "8080"):
        return f"{m.group(1)}{ORIGIN_TARGET}{m.group(4)}"
    return target


def rewrite_host(host: str) -> str:
    domain = os.environ.get("DOMAIN", "").strip().lower()
    if not domain:
        return host
    parts = domain.split(".")
    apex = ".".join(parts[1:]) if len(parts) > 2 else domain
    mapping = {
        "racoon.domainkamu.com": domain,
        "waf.domainkamu.com": f"waf.{apex}",
    }
    return mapping.get(host.strip().lower(), host)


def seed_plugin() -> None:
    if SRC_PLUGIN.is_dir() and not (DST_PLUGIN / "plugin.py").exists():
        DST_PLUGIN.mkdir(parents=True, exist_ok=True)
        shutil.copy(SRC_PLUGIN / "plugin.py", DST_PLUGIN / "plugin.py")
        shutil.copy(SRC_PLUGIN / "plugin.manifest.json", DST_PLUGIN / "plugin.manifest.json")
        print("[racoon] plugin racoonwan-waf seeded ke volume data", file=sys.stderr)
    runtime_src = SRC_PLUGIN.parent / "runtime.py"
    runtime_dst = DATA_PLUGINS / "runtime.py"
    if runtime_src.is_file() and not runtime_dst.exists():
        runtime_dst.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy(runtime_src, runtime_dst)
        print("[racoon] runtime plugin di-seed", file=sys.stderr)
    registry_dst = DATA_PLUGINS / "registry.json"
    if not registry_dst.exists():
        registry_dst.parent.mkdir(parents=True, exist_ok=True)
        registry_dst.write_text(json.dumps({
            "version": 1,
            "enabled": ["racoonwan-skyproxy-waf"],
            "plugins": {"racoonwan-skyproxy-waf": {"enabled": True}},
        }, indent=2) + "\n", encoding="utf-8")
        print("[racoon] registry plugin di-seed", file=sys.stderr)


def main() -> None:
    base = Path(sys.argv[1])
    runtime = Path(sys.argv[2]) if len(sys.argv) > 2 else None
    cfg = json.loads(base.read_text(encoding="utf-8"))
    cfg.setdefault("listen", {})["host"] = "0.0.0.0"
    cfg.setdefault("plugins", {})["dir"] = str(DATA_PLUGINS)
    seed_plugin()

    routes = []
    for route in cfg.get("routes") or []:
        if not isinstance(route, dict):
            continue
        if str(route.get("id", "")).startswith("site-"):
            continue
        route = dict(route)
        if isinstance(route.get("target"), str):
            route["target"] = rewrite_target(route["target"])
        if isinstance(route.get("host_exact"), str):
            route["host_exact"] = rewrite_host(route["host_exact"])
        routes.append(route)

    # Host panel tambahan (mis. konsol WAF di domain terpisah): route penuh ke
    # origin. Daftar dipisah koma lewat PANEL_DOMAINS; tanpa nilai tidak ada
    # route tambahan, jadi instalasi publik tetap bersih.
    extra_hosts = [h.strip().lower() for h in (os.environ.get("PANEL_DOMAINS") or "").split(",") if h.strip()]
    known_hosts = {str(r.get("host_exact") or "").lower() for r in routes}
    for host in extra_hosts:
        if host in known_hosts:
            continue
        slug = re.sub(r"[^a-z0-9]+", "-", host).strip("-")
        routes.append({
            "id": f"panel-{slug}",
            "host_exact": host,
            "path_prefix": "/",
            "target": f"http://{ORIGIN_TARGET}",
            "cache": False,
        })
        known_hosts.add(host)

    if runtime is not None:
        try:
            sites = json.loads(SITES_JSON.read_text(encoding="utf-8"))
        except Exception:
            sites = []
        if isinstance(sites, list):
            for site in sites:
                if not isinstance(site, dict) or not site.get("enabled"):
                    continue
                host = str(site.get("host") or "").strip().lower()
                if not host:
                    continue
                slug = re.sub(r"[^a-z0-9]+", "-", host)
                routes.append({
                    "id": f"site-{slug}",
                    "host_exact": host,
                    "path_prefix": "/",
                    "target": rewrite_target(str(site.get("upstream") or "http://127.0.0.1:8099")),
                    "cache": bool(site.get("cache")),
                })

    cfg["routes"] = routes
    target = runtime or base
    if runtime is not None:
        target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(json.dumps(cfg, indent=2) + "\n", encoding="utf-8")
    print(str(target))


if __name__ == "__main__":
    main()
