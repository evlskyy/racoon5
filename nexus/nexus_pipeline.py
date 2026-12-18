#!/usr/bin/env python3
"""Nexus pipeline: passive subdomain sources + optional PTF enrichment.

Writes a merged attack-surface JSON to:
  racoon-data/nexus/attack/<domain>.json
"""
import argparse
import asyncio
import json
import os
import shutil
import subprocess
import sys
import time
from pathlib import Path
from urllib.parse import urlparse

SKYX = Path(os.environ.get("SKYX_HOME", "/opt/skyX"))
if not (SKYX / "main.py").is_file():
    for _candidate in (Path.home() / "skyX⁵", Path.home() / "skyX"):
        if (_candidate / "main.py").is_file():
            SKYX = _candidate
            break
sys.path.insert(0, str(SKYX))
from modules.subdomain_enum import SubdomainEnumerator  # noqa: E402

_ROOT = Path(__file__).resolve().parents[1]
DATA = _ROOT.parent / "racoon-data" / "nexus"
ATTACK = DATA / "attack"
WORK = DATA / "work"
PTF_REPO = Path(os.environ.get("PTF_REPO") or Path.home() / "ptf")


def now():
    return time.strftime("%Y-%m-%dT%H:%M:%S%z")


def normalize_host(value: str) -> str:
    value = (value or "").strip()
    if not value:
        return ""
    if "://" not in value:
        value = "http://" + value
    host = urlparse(value).hostname or value
    return host.lower().strip(".")


def run_cmd(cmd, timeout=180):
    try:
        p = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
        return p.returncode, (p.stdout or "") + (p.stderr or "")
    except subprocess.TimeoutExpired:
        return 124, f"timeout: {' '.join(cmd)}"
    except Exception as exc:
        return 1, str(exc)


def read_names(path: Path, domain: str):
    names = set()
    try:
        for line in path.read_text(errors="replace").splitlines():
            value = line.strip()
            if not value or value.startswith("#"):
                continue
            # sublist3r/theHarvester can print banners; keep FQDN-like lines.
            if value.endswith("." + domain) and " " not in value:
                names.add(value.lower().rstrip("."))
    except Exception:
        pass
    return names


def ptf_enrich(domain: str, workdir: Path):
    """Run PTF-recommended tools when their launchers exist."""
    results = []
    repo = PTF_REPO
    results.append({
        "name": "ptf-repo",
        "status": "ok" if repo.is_dir() else "missing",
        "path": str(repo),
        "modules": len(list((repo / "modules").glob("*/*.py"))) if repo.is_dir() else 0,
    })

    sublist3r = (shutil.which("sublist3r") or "/opt/skyX/venv/bin/sublist3r"
                 or str(Path.home() / "nexus-venv/bin/sublist3r"))
    if os.path.exists(sublist3r):
        out = workdir / "sublist3r.txt"
        code, log = run_cmd([sublist3r, "-d", domain, "-o", str(out), "-t", "5"], 240)
        names = read_names(out, domain) if out.is_file() else set()
        results.append({
            "name": "sublist3r (PTF module)",
            "status": "ok" if code == 0 and names else "error",
            "exit": code,
            "count": len(names),
            "names": sorted(names),
            "log": log[-1200:],
        })
    else:
        results.append({
            "name": "sublist3r (PTF module)",
            "status": "missing",
            "count": 0,
            "names": [],
            "log": "Install/sublist3r launcher not found. Use PTF: ptf > modules/intelligence-gathering/sublist3r",
        })

    theharvester = (shutil.which("theHarvester") or "/opt/skyX/venv/bin/theHarvester"
                     or str(Path.home() / "nexus-venv/bin/theHarvester"))
    if os.path.exists(theharvester):
        out = workdir / "theharvester.json"
        code, log = run_cmd([theharvester, "-d", domain, "-b", "duckduckgo", "-f", str(out)], 240)
        names = read_names(out, domain) if out.is_file() else set()
        results.append({
            "name": "theHarvester (PTF module)",
            "status": "ok" if code == 0 and names else "error",
            "exit": code,
            "count": len(names),
            "names": sorted(names),
            "log": log[-1200:],
        })
    else:
        results.append({
            "name": "theHarvester (PTF module)",
            "status": "missing",
            "count": 0,
            "names": [],
            "log": "theHarvester launcher not found. Use PTF: ptf > modules/intelligence-gathering/theHarvester",
        })
    return results


def merge_rows(rows, extra_rows, domain):
    merged = {}
    order = []

    def add(row, source):
        host = (row.get("subdomain") or "").lower().rstrip(".")
        if not host or not host.endswith("." + domain):
            return
        if host not in merged:
            merged[host] = {
                "subdomain": host,
                "ip": row.get("ip") or "-",
                "status": row.get("status") or "No DNS",
                "sources": [],
                "first_seen": now(),
                "last_seen": now(),
                "new": True,
            }
            order.append(host)
        if source not in merged[host]["sources"]:
            merged[host]["sources"].append(source)
        if row.get("ip") and row.get("ip") != "-":
            merged[host]["ip"] = row["ip"]
        if row.get("status") and row.get("status") != "No DNS":
            merged[host]["status"] = row["status"]

    for row in rows:
        add(row, row.get("source") or "skyX")
    for row in extra_rows:
        add(row, "PTF")

    for host in order:
        merged[host]["new"] = False  # updated after old snapshot comparison
    return merged, order


def build_graph(domain, merged, old_nodes):
    old = {n.get("subdomain") for n in old_nodes if isinstance(n, dict)}
    nodes = []
    edges = []
    for host, item in merged.items():
        node = dict(item)
        node["new"] = host not in old
        nodes.append(node)
        for source in item.get("sources", []):
            edges.append({"from": source, "to": host, "kind": "discovery"})
        ip = item.get("ip")
        if ip and ip not in ("-", "", "No DNS"):
            edges.append({"from": host, "to": ip, "kind": "resolves"})
    nodes.sort(key=lambda n: n["subdomain"])
    return nodes, edges


def summarize(domain, nodes, edges, ptf):
    by_source = {}
    for node in nodes:
        for source in node.get("sources", []):
            by_source[source] = by_source.get(source, 0) + 1
    return {
        "domain": domain,
        "total": len(nodes),
        "resolved": sum(1 for n in nodes if n.get("ip") not in ("-", "", "No DNS")),
        "http_2xx": sum(1 for n in nodes if str(n.get("status", "")).startswith("2")),
        "new": sum(1 for n in nodes if n.get("new")),
        "by_source": by_source,
        "edges": len(edges),
        "ptf_tools": len(ptf),
    }


def resolve_hosts(names, workers=16):
    """Resolve hostnames to IPs locally (no dependency on skyX internals)."""
    import socket
    from concurrent.futures import ThreadPoolExecutor

    def one(name):
        try:
            ip = socket.gethostbyname(name)
        except OSError:
            ip = ""
        return {
            "subdomain": name,
            "ip": ip or "-",
            "status": "resolved" if ip else "No DNS",
        }

    names = sorted(set(names))
    if not names:
        return []
    with ThreadPoolExecutor(max_workers=min(workers, len(names))) as pool:
        return list(pool.map(one, names))


async def async_collect(domain, threads, use_ptf, workdir):
    enumerator = SubdomainEnumerator(domain, threads=threads)
    rows = await enumerator.enumerate()
    extra_rows = []
    ptf = []
    if use_ptf:
        ptf = ptf_enrich(domain, workdir)
        ptf_names = set()
        for tool in ptf:
            if tool.get("status") == "ok":
                ptf_names.update(tool.get("names", []))
        if ptf_names:
            extra_rows = await asyncio.to_thread(resolve_hosts, ptf_names)
    merged, order = merge_rows(rows, extra_rows, domain)
    previous = {}
    out = ATTACK / f"{domain}.json"
    if out.is_file():
        try:
            previous = json.loads(out.read_text())
        except Exception:
            previous = {}
    previous_nodes = previous.get("nodes", []) if isinstance(previous, dict) else []
    fresh_hosts = set(merged)
    # Preserve historical hosts when a source temporarily returns nothing.
    # Without this, a failed crt.sh run would wipe the previous attack surface.
    for node in previous_nodes:
        if not isinstance(node, dict):
            continue
        host = str(node.get("subdomain") or "").lower().rstrip(".")
        if not host or host in merged:
            continue
        merged[host] = {
            "subdomain": host,
            "ip": node.get("ip") or "-",
            "status": node.get("status") or "No DNS",
            "sources": sorted(set(node.get("sources") or ["previous"])),
            "first_seen": node.get("first_seen") or now(),
            "last_seen": node.get("last_seen") or now(),
            "new": False,
        }
        order.append(host)
    nodes, edges = build_graph(domain, merged, previous.get("nodes", []))
    stats = summarize(domain, nodes, edges, ptf)
    stats["new"] = sum(1 for n in nodes if n.get("new"))
    stats["fresh"] = len(fresh_hosts)
    stats["previous_only"] = len(nodes) - len(fresh_hosts)
    if not fresh_hosts and previous_nodes:
        stats["note"] = "fresh=0; previous data preserved"
    payload = {
        "schema": "racoon-nexus-attack/1",
        "domain": domain,
        "generated_at": now(),
        "nodes": nodes,
        "edges": edges,
        "stats": stats,
        "ptf": ptf,
        "sources": sorted({s for n in nodes for s in n.get("sources", [])}),
    }
    ATTACK.mkdir(parents=True, exist_ok=True)
    tmp = out.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(payload, indent=2, ensure_ascii=False))
    tmp.replace(out)
    return payload


def main():
    parser = argparse.ArgumentParser(description="Nexus attack-surface pipeline")
    parser.add_argument("--domain", required=True)
    parser.add_argument("--threads", type=int, default=20)
    parser.add_argument("--out", default="")
    parser.add_argument("--ptf", action="store_true", help="run optional PTF/recommended tools")
    args = parser.parse_args()

    domain = normalize_host(args.domain)
    if not domain:
        print(json.dumps({"ok": False, "error": "invalid domain"}))
        return 2
    WORK.mkdir(parents=True, exist_ok=True)
    ATTACK.mkdir(parents=True, exist_ok=True)
    payload = asyncio.run(async_collect(domain, max(1, min(64, args.threads)), args.ptf, WORK))
    out = Path(args.out) if args.out else ATTACK / f"{domain}.json"
    if out != ATTACK / f"{domain}.json":
        out.write_text(json.dumps(payload, indent=2, ensure_ascii=False))
    print(json.dumps({"ok": True, "domain": domain, "path": str(out), **payload["stats"]}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())