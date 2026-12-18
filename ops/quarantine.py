#!/usr/bin/env python3
"""Quarantine .bak-* files with expiry metadata. Dry-run by default."""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import shutil
import sys
from datetime import datetime, timedelta
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
QROOT = ROOT / "_quarantine"


def sha256(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def is_skipped(path: Path) -> bool:
    parts = set(path.parts)
    return any(p in {"_quarantine", ".git", "node_modules", ".venv", "__pycache__"} for p in parts)


def targets() -> list[Path]:
    out: list[Path] = []
    for p in ROOT.rglob("*"):
        if not p.is_file() or is_skipped(p):
            continue
        name = p.name.lower()
        if ".bak-" in name or name.endswith(".bak"):
            out.append(p)
    return sorted(out)


def cmd_list() -> int:
    if not QROOT.is_dir():
        print("No quarantine directory yet.")
        return 0
    bundles = sorted(QROOT.glob("*/manifest.json"), key=lambda p: p.stat().st_mtime, reverse=True)
    if not bundles:
        print("Quarantine empty.")
        return 0
    now = datetime.now().astimezone()
    for mp in bundles:
        try:
            m = json.loads(mp.read_text(encoding="utf-8"))
        except Exception:
            print(f"{mp.parent}: unreadable manifest")
            continue
        expires = m.get("expires_at", "?")
        try:
            exp = datetime.fromisoformat(str(expires))
            state = "EXPIRED" if exp < now else f"expires {expires}"
        except Exception:
            state = "expires ?"
        print(f"{mp.parent}: {len(m.get('items', []))} items, {state}")
    return 0


def cmd_quarantine(days: int, apply: bool) -> int:
    ts = datetime.now().astimezone().strftime("%Y%m%dT%H%M%S")
    QROOT.mkdir(parents=True, exist_ok=True)
    os.chmod(QROOT, 0o700)
    bundle = QROOT / ts
    items: list[dict] = []
    found = targets()
    if not found:
        print("No .bak-* files to quarantine.")
        return 0

    for src in found:
        rel = src.relative_to(ROOT)
        item = {
            "original_path": str(rel),
            "sha256": sha256(src),
            "size": src.stat().st_size,
            "mtime": datetime.fromtimestamp(src.stat().st_mtime).astimezone().isoformat(timespec="seconds"),
            "reason": "backup file",
        }
        items.append(item)
        print(f"{'MOVE' if apply else 'DRY'}: {rel}")

    if not apply:
        print(f"\nDry run: {len(items)} file(s). Use --apply to move into {bundle}.")
        return 0

    bundle.mkdir(parents=True)
    os.chmod(bundle, 0o700)
    for src, item in zip(found, items):
        rel = Path(item["original_path"])
        dest = bundle / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.move(str(src), str(dest))
        os.chmod(dest, 0o600)
        item["quarantine_path"] = str(rel)
    manifest = {
        "schema": 1,
        "created_at": datetime.now().astimezone().isoformat(timespec="seconds"),
        "expires_at": (datetime.now().astimezone() + timedelta(days=days)).isoformat(timespec="seconds"),
        "items": items,
    }
    manifest_path = bundle / "manifest.json"
    manifest_path.write_text(
        json.dumps(manifest, indent=2, ensure_ascii=False) + "\n", encoding="utf-8"
    )
    os.chmod(manifest_path, 0o600)
    print(f"Quarantined {len(items)} file(s) into {bundle}")
    return 0


def main() -> int:
    ap = argparse.ArgumentParser(description="Quarantine .bak-* files (dry-run by default)")
    ap.add_argument("cmd", nargs="?", choices=["list", "quarantine"], default="quarantine")
    ap.add_argument("--days", type=int, default=30)
    ap.add_argument("--apply", action="store_true")
    args = ap.parse_args()
    if args.cmd == "list":
        return cmd_list()
    return cmd_quarantine(args.days, args.apply)


if __name__ == "__main__":
    raise SystemExit(main())