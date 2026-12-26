#!/usr/bin/env python3
"""Quick health/permissions/evidence status for racoon."""
from __future__ import annotations

import json
import os
import subprocess
import sys
import urllib.error
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DATA_DIR = ROOT.parent / "racoon-data"
EVIDENCE_ROOT = ROOT.parent / "racoon-evidence"
EVIDENCE = ROOT / "ops" / "evidence.py"

DATA_FILES = ["reports.json", "payloads.json", "users.json", "notes.json"]
SENSITIVE_DIRS = ["plugins", "nexus", "skyx"]


def read_json(path: Path):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except Exception:
        return None


def rows(data) -> list[dict]:
    if isinstance(data, dict):
        return [v for v in data.values() if isinstance(v, dict)]
    if isinstance(data, list):
        return [v for v in data if isinstance(v, dict)]
    return []


def mode(path: Path) -> str:
    return oct(path.stat().st_mode & 0o777)


def env_value(key: str, default: str = "") -> str:
    env_file = ROOT / ".env"
    try:
        lines = env_file.read_text(encoding="utf-8").splitlines()
    except OSError:
        return default
    value = default
    for line in lines:
        stripped = line.strip()
        if not stripped or stripped.startswith("#") or "=" not in stripped:
            continue
        name, raw = stripped.split("=", 1)
        if name.strip() != key:
            continue
        raw = raw.strip()
        if len(raw) >= 2 and raw[0] == raw[-1] and raw[0] in "\"'":
            raw = raw[1:-1]
        value = raw
    return value


def check_http(url: str, timeout: float = 2.0) -> tuple[bool, int | str]:
    try:
        req = urllib.request.Request(url, method="GET")
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return True, r.status
    except urllib.error.HTTPError as e:
        # Any HTTP response (401/403/404 etc.) means the server is reachable.
        return True, e.code
    except Exception as e:
        return False, type(e).__name__


def main() -> int:
    errors: list[str] = []
    warnings: list[str] = []
    ok = True

    print("== racoon status ==")
    print(f"root: {ROOT}")
    print(f"data: {DATA_DIR}")

    for name in DATA_FILES:
        p = DATA_DIR / name
        if not p.is_file():
            errors.append(f"missing data file: {name}")
            continue
        data = read_json(p)
        if data is None:
            errors.append(f"invalid JSON: {name}")
            continue
        m = mode(p)
        if int(m[-3:], 8) & 0o077:
            warnings.append(f"{name} is readable by group/other: mode {m}")
        print(f"  {name}: rows={len(rows(data))} mode={m}")

    for d in SENSITIVE_DIRS:
        p = DATA_DIR / d
        if p.is_dir():
            m = mode(p)
            if int(m[-3:], 8) & 0o077:
                warnings.append(f"{d}/ is readable by group/other: mode {m}")
            print(f"  {d}/: mode={m}")
        else:
            print(f"  {d}/: not present (ok if unused)")

    # Latest evidence bundle
    bundles = sorted(EVIDENCE_ROOT.glob("evidence-*"), key=lambda p: p.stat().st_mtime, reverse=True) if EVIDENCE_ROOT.is_dir() else []
    if not bundles:
        warnings.append("no evidence bundle found (run: python3 ops/evidence.py collect)")
    else:
        bundle = bundles[0]
        p = subprocess.run(
            [sys.executable, str(EVIDENCE), "verify", str(bundle)],
            text=True,
            capture_output=True,
        )
        if p.returncode == 0:
            print(f"  evidence: OK ({bundle.name})")
        else:
            errors.append(f"evidence verify failed: {bundle.name}")
            print(f"  evidence: FAIL ({bundle.name})")

    # Quarantine count (if present)
    q = ROOT / "_quarantine"
    if q.is_dir():
        manifests = list(q.glob("*/manifest.json"))
        print(f"  quarantine bundles: {len(manifests)}")
    else:
        print("  quarantine: not initialized")

    # Local app smoke (optional warning, not fatal)
    panel_path = env_value("PANEL_PATH", "manage").strip("/") or "manage"
    good, info = check_http(f"http://127.0.0.1:8099/{panel_path}")
    if good:
        print(f"  app 8099: HTTP {info}")
    else:
        warnings.append(f"app 8099 not reachable: {info}")

    print()
    for w in warnings:
        print(f"WARN: {w}")
    for e in errors:
        print(f"FAIL: {e}")
    if errors:
        ok = False
    print("RESULT:", "OK" if ok else "CHECK ERRORS")
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())