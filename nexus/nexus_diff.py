#!/usr/bin/env python3
"""Snapshot skyProxy flows and diff host/path/endpoint/parameter changes."""
import argparse
import json
import sqlite3
import sys
import time
from pathlib import Path
from urllib.parse import urlparse, parse_qsl


def now():
    return time.strftime("%Y-%m-%dT%H:%M:%S%z")


def snapshot(db_path: str, out: str, since: str = "", until: str = "", limit: int = 200000):
    conn = sqlite3.connect(db_path)
    conn.row_factory = sqlite3.Row
    sql = "SELECT * FROM flows"
    conditions = []
    values = []
    if since:
        conditions.append("started_at >= ?")
        values.append(since)
    if until:
        conditions.append("started_at <= ?")
        values.append(until)
    if conditions:
        sql += " WHERE " + " AND ".join(conditions)
    sql += " ORDER BY started_at DESC LIMIT ?"
    values.append(limit)
    rows = conn.execute(sql, values).fetchall()
    conn.close()

    hosts = set()
    paths = set()
    endpoints = []
    params = {}
    for row in rows:
        host = row["host"] or ""
        path = row["path"] or "/"
        url = row["url"] or ""
        hosts.add(host)
        paths.add(path)
        endpoints.append({
            "id": row["id"],
            "method": row["method"],
            "host": host,
            "path": path,
            "url": url,
            "status": row["status"],
            "started_at": row["started_at"],
        })
        key = f"{host}{path}"
        params.setdefault(key, set())
        for name, _ in parse_qsl(urlparse(url).query, keep_blank_values=True):
            params[key].add(name)

    data = {
        "schema": "racoon-nexus-flows/1",
        "generated_at": now(),
        "source": db_path,
        "since": since,
        "until": until,
        "count": len(rows),
        "hosts": sorted(hosts),
        "paths": sorted(paths),
        "endpoints": endpoints,
        "params": {key: sorted(values) for key, values in params.items()},
    }
    Path(out).parent.mkdir(parents=True, exist_ok=True)
    tmp = Path(out).with_suffix(".json.tmp")
    tmp.write_text(json.dumps(data, indent=2, ensure_ascii=False))
    tmp.replace(out)
    print(json.dumps({"ok": True, "count": len(rows), "path": out}, ensure_ascii=False))
    return 0


def diff(old_path: str, new_path: str, out: str):
    old = json.loads(Path(old_path).read_text())
    new = json.loads(Path(new_path).read_text())

    def index(data):
        endpoints = {item.get("id"): item for item in data.get("endpoints", [])}
        return set(endpoints), set(data.get("hosts", [])), set(data.get("paths", [])), data.get("params", {})

    old_ids, old_hosts, old_paths, old_params = index(old)
    new_ids, new_hosts, new_paths, new_params = index(new)

    added_endpoints = [new_ids - old_ids]
    removed_endpoints = [old_ids - new_ids]
    added_hosts = sorted(new_hosts - old_hosts)
    removed_hosts = sorted(old_hosts - new_hosts)
    added_paths = sorted(new_paths - old_paths)
    removed_paths = sorted(old_paths - new_paths)

    added_params = {}
    removed_params = {}
    for key in sorted(set(old_params) | set(new_params)):
        old_values = set(old_params.get(key, []))
        new_values = set(new_params.get(key, []))
        if new_values - old_values:
            added_params[key] = sorted(new_values - old_values)
        if old_values - new_values:
            removed_params[key] = sorted(old_values - new_values)

    result = {
        "ok": True,
        "generated_at": now(),
        "old": {"path": old_path, "count": old.get("count", 0), "generated_at": old.get("generated_at")},
        "new": {"path": new_path, "count": new.get("count", 0), "generated_at": new.get("generated_at")},
        "added_hosts": added_hosts,
        "removed_hosts": removed_hosts,
        "added_paths": added_paths,
        "removed_paths": removed_paths,
        "added_endpoints": len(added_endpoints[0]),
        "removed_endpoints": len(removed_endpoints[0]),
        "added_params": added_params,
        "removed_params": removed_params,
    }
    Path(out).parent.mkdir(parents=True, exist_ok=True)
    Path(out).write_text(json.dumps(result, indent=2, ensure_ascii=False))
    print(json.dumps({
        "ok": True,
        "added_hosts": len(added_hosts),
        "removed_hosts": len(removed_hosts),
        "added_paths": len(added_paths),
        "removed_paths": len(removed_paths),
        "added_endpoints": result["added_endpoints"],
        "removed_endpoints": result["removed_endpoints"],
        "path": out,
    }, ensure_ascii=False))
    return 0


def main():
    parser = argparse.ArgumentParser(description="Nexus proxy flow snapshot/diff")
    sub = parser.add_subparsers(dest="command", required=True)

    snap = sub.add_parser("snapshot")
    snap.add_argument("--db", required=True)
    snap.add_argument("--out", required=True)
    snap.add_argument("--since", default="")
    snap.add_argument("--until", default="")
    snap.add_argument("--limit", type=int, default=200000)

    diff_parser = sub.add_parser("diff")
    diff_parser.add_argument("--old", required=True)
    diff_parser.add_argument("--new", required=True)
    diff_parser.add_argument("--out", required=True)

    flows_parser = sub.add_parser("flows")
    flows_parser.add_argument("--db", required=True)
    flows_parser.add_argument("--limit", type=int, default=50)

    args = parser.parse_args()
    try:
        if args.command == "snapshot":
            return snapshot(args.db, args.out, args.since, args.until, args.limit)
        if args.command == "flows":
            conn = sqlite3.connect(args.db)
            conn.row_factory = sqlite3.Row
            total = conn.execute("SELECT COUNT(*) FROM flows").fetchone()[0]
            rows = conn.execute(
                "SELECT id, method, host, path, url, status, started_at, bytes, latency_ms, error "
                "FROM flows ORDER BY started_at DESC LIMIT ?",
                (args.limit,),
            ).fetchall()
            conn.close()
            print(json.dumps({"ok": True, "count": total, "returned": len(rows), "flows": [dict(row) for row in rows]}, ensure_ascii=False))
            return 0
        return diff(args.old, args.new, args.out)
    except Exception as exc:
        print(json.dumps({"ok": False, "error": str(exc)}))
        return 1


if __name__ == "__main__":
    sys.exit(main())