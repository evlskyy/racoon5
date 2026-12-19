#!/usr/bin/env python3
"""Collect a small, reproducible evidence bundle for racoon.

Default behavior:
- copies a few key code files into the bundle;
- writes data/smoke summaries only (no raw users/reports/payloads);
- records SHA-256 for every bundled file;
- does not include passwords, session data, cookies, DOM, or raw JSON stores.

Usage:
  python3 ops/evidence.py collect
  python3 ops/evidence.py verify /path/to/bundle
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import platform
import shutil
import sys
from collections import Counter
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any

TOOL = "racoon-ops/evidence"
SCHEMA = 1
ROOT = Path(__file__).resolve().parents[1]
DATA_DIR = ROOT.parent / "racoon-data"
EVIDENCE_ROOT = ROOT.parent / "racoon-evidence"
SMOKE_DIR = ROOT / "lab" / "smoke"

KEY_FILES = [
    "app/config.php",
    "app/beacon.php",
    "app/p.php",
    "app/index.php",
    "app/report.php",
    "app/login.php",
    "app/lib/auth.php",
    "app/lib/store.php",
    "app/lib/layout.php",
    "proxy/skyProxy.py",
    "skyx-engine/skyx_worker.py",
    "skyx-engine/skyx_queue.py",
    "nexus/nexus_pipeline.py",
    "spike/tui-web-parity/tui.py",
]


def now_local() -> datetime:
    return datetime.now().astimezone()


def iso(dt: datetime) -> str:
    return dt.isoformat(timespec="seconds")


def sha256(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def read_json(path: Path) -> Any:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except Exception:
        return None


def rows(data: Any) -> list[dict]:
    if isinstance(data, dict):
        return [v for v in data.values() if isinstance(v, dict)]
    if isinstance(data, list):
        return [v for v in data if isinstance(v, dict)]
    return []


def summarize_reports(data: Any) -> dict:
    rows_ = rows(data)
    cutoff = now_local() - timedelta(hours=24)
    recent = 0
    for r in rows_:
        at = r.get("at") or r.get("created_at") or ""
        try:
            if datetime.fromisoformat(str(at)) >= cutoff:
                recent += 1
        except Exception:
            pass
    by_payload = Counter(str(r.get("pid") or "?") for r in rows_)
    return {
        "total": len(rows_),
        "last_24h": recent,
        "by_payload": dict(by_payload.most_common()),
        "sample_ids": [str(r.get("id")) for r in rows_[:10]],
    }


def summarize_store(data: Any) -> dict:
    rows_ = rows(data)
    if isinstance(data, dict):
        active = sum(1 for v in data.values() if isinstance(v, dict) and v.get("active") is True)
    else:
        active = sum(1 for v in rows_ if v.get("active") is True)
    return {"total": len(rows_), "active": active}


def collect(out: Path | None = None) -> int:
    ts = now_local().strftime("%Y%m%dT%H%M%S")
    bundle = (out or (EVIDENCE_ROOT / f"evidence-{ts}")).resolve()
    if bundle.exists():
        print(f"Bundle already exists: {bundle}", file=sys.stderr)
        return 2
    bundle.mkdir(parents=True)
    os.chmod(bundle, 0o700)

    files_meta: list[dict] = []
    for rel in KEY_FILES:
        src = ROOT / rel
        if not src.is_file():
            files_meta.append({"path": rel, "copied": False, "reason": "missing"})
            continue
        dest = bundle / "files" / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(src, dest)
        os.chmod(dest, 0o600)
        files_meta.append(
            {
                "path": rel,
                "bundle_path": f"files/{rel}",
                "sha256": sha256(src),
                "size": src.stat().st_size,
                "copied": True,
            }
        )

    reports = read_json(DATA_DIR / "reports.json")
    payloads = read_json(DATA_DIR / "payloads.json")
    users = read_json(DATA_DIR / "users.json")
    notes = read_json(DATA_DIR / "notes.json")

    data_summary = {
        "reports": summarize_reports(reports),
        "payloads": summarize_store(payloads),
        "users": {"total": len(rows(users))},
        "notes": {"total": len(rows(notes))},
    }
    (bundle / "data-summary.json").write_text(
        json.dumps(data_summary, indent=2, ensure_ascii=False) + "\n", encoding="utf-8"
    )

    smoke_meta: list[dict] = []
    smoke_copy = bundle / "smoke"
    smoke_copy.mkdir(exist_ok=True)
    if SMOKE_DIR.is_dir():
        for src in sorted(SMOKE_DIR.iterdir()):
            if not src.is_file():
                continue
            if src.name.startswith("collector.log") or src.name.startswith("server.log"):
                smoke_meta.append({"path": str(src.relative_to(ROOT)), "copied": False, "reason": "log withheld"})
                continue
            if src.suffix == ".md":
                dest = smoke_copy / src.name
                shutil.copy2(src, dest)
                smoke_meta.append(
                    {"path": str(src.relative_to(ROOT)), "bundle_path": f"smoke/{src.name}", "sha256": sha256(src), "size": src.stat().st_size, "copied": True}
                )
            elif src.suffix == ".json":
                smoke_meta.append(
                    {"path": str(src.relative_to(ROOT)), "copied": False, "sha256": sha256(src), "size": src.stat().st_size, "reason": "raw JSON withheld"}
                )
            else:
                smoke_meta.append({"path": str(src.relative_to(ROOT)), "copied": False, "reason": "unsupported"})
    (bundle / "smoke-index.json").write_text(
        json.dumps({"files": smoke_meta}, indent=2, ensure_ascii=False) + "\n", encoding="utf-8"
    )

    manifest = {
        "schema": SCHEMA,
        "tool": TOOL,
        "created_at": iso(now_local()),
        "root": str(ROOT),
        "data_dir": str(DATA_DIR),
        "environment": {
            "python": platform.python_version(),
            "platform": platform.platform(),
            "hostname": os.uname().nodename if hasattr(os, "uname") else "unknown",
        },
        "files": files_meta,
        "data_summary": data_summary,
        "smoke": smoke_meta,
        "excluded": [
            "users.json",
            "payloads.json",
            "reports.json",
            "notes.json",
            "cookies",
            "DOM",
            "session/localStorage/sessionStorage values",
            "raw collector logs",
        ],
        "notes": "Default bundle contains code hashes/summaries, not raw sensitive stores.",
    }
    manifest_path = bundle / "manifest.json"
    manifest_path.write_text(
        json.dumps(manifest, indent=2, ensure_ascii=False) + "\n", encoding="utf-8"
    )
    os.chmod(manifest_path, 0o600)

    sums = []
    for entry in files_meta:
        if entry.get("copied"):
            p = bundle / entry["bundle_path"]
            sums.append(f"{sha256(p)}  {entry['bundle_path']}")
    for name in ("data-summary.json", "smoke-index.json"):
        p = bundle / name
        sums.append(f"{sha256(p)}  {name}")
    sums_path = bundle / "SHA256SUMS"
    sums_path.write_text("\n".join(sums) + "\n", encoding="utf-8")
    os.chmod(sums_path, 0o600)

    print(f"Evidence bundle: {bundle}")
    print(f"Reports total: {data_summary['reports']['total']}")
    print(f"Files bundled: {sum(1 for e in files_meta if e.get('copied'))}")
    print(f"Verify with: python3 ops/evidence.py verify {bundle}")
    return 0


def verify(bundle: Path) -> int:
    bundle = bundle.resolve()
    manifest_path = bundle / "manifest.json"
    if not manifest_path.is_file():
        print(f"Not an evidence bundle (missing manifest.json): {bundle}", file=sys.stderr)
        return 2
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    errors: list[str] = []
    checked = 0
    for entry in manifest.get("files", []):
        if not entry.get("copied"):
            continue
        p = (bundle / entry["bundle_path"]).resolve()
        if not p.is_relative_to(bundle):
            errors.append(f"outside bundle: {entry['bundle_path']}")
            continue
        if not p.is_file():
            errors.append(f"missing: {entry['bundle_path']}")
            continue
        actual = sha256(p)
        if actual != entry["sha256"]:
            errors.append(f"hash mismatch: {entry['bundle_path']}")
        checked += 1
    for name in ("data-summary.json", "smoke-index.json"):
        p = bundle / name
        if not p.is_file():
            errors.append(f"missing: {name}")
        checked += 1
    if errors:
        print("VERIFY: FAILED", file=sys.stderr)
        for e in errors:
            print(f"  - {e}", file=sys.stderr)
        return 1
    print(f"VERIFY: OK ({checked} files)")
    return 0


def main() -> int:
    ap = argparse.ArgumentParser(description="Collect/verify a small racoon evidence bundle")
    sub = ap.add_subparsers(dest="cmd", required=True)
    p_collect = sub.add_parser("collect")
    p_collect.add_argument("--out", type=Path, default=None)
    p_verify = sub.add_parser("verify")
    p_verify.add_argument("bundle", type=Path)
    args = ap.parse_args()
    if args.cmd == "collect":
        return collect(args.out)
    return verify(args.bundle)


if __name__ == "__main__":
    raise SystemExit(main())