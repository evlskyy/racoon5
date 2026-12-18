"""Deteksi otomatis katalog SecCollection untuk skyX.

Memindai direktori data SecCollection (clone fork evlskyy/SecCollection)
dan mengelompokkan daftar yang tersedia menurut foldernya:

- Exploiting/<jenis>/        -> grup exploiting-<jenis> (payload injeksi)
- Discovery-and-Fuzzing/<sub> -> grup discovery-and-fuzzing-<sub>
- Subdomains/Small|Medium     -> grup subdomains-small / subdomains-medium
- Usernames/Common            -> grup usernames
- Passwords/Common-and-top    -> grup passwords

Catatan keamanan: kategori sensitif seperti Passwords/Dumps sengaja
tidak pernah ditawarkan. Pemilihan berkas selalu divalidasi containment
di dalam direktori SecCollection.
"""
from __future__ import annotations

import json
import os
import re
from pathlib import Path

_SLUG = re.compile(r"[^a-z0-9]+")


def _slug(text: str) -> str:
    return _SLUG.sub("-", text.lower()).strip("-")


def skyx_data_dir() -> Path:
    data_home = Path(__file__).resolve().parent.parent / "racoon-data"
    return Path(os.environ.get("SKYX_DATA") or data_home / "skyx")


def base_path() -> Path:
    override = os.environ.get("SKYX_SECCOLLECTION_PATH", "")
    if override.strip():
        return Path(override)
    try:
        settings = json.loads((skyx_data_dir() / "settings.json").read_text(encoding="utf-8"))
        if isinstance(settings, dict):
            configured = str(settings.get("seccollection_path") or "").strip()
            if configured:
                return Path(configured)
    except Exception:
        pass
    return skyx_data_dir().parent / "seccollection"


def _files_in(directory: Path, base: Path, cap: int = 250) -> list[dict]:
    out: list[dict] = []
    if not directory.is_dir():
        return out
    try:
        names = sorted(p.name for p in directory.iterdir() if p.is_file())
    except OSError:
        return out
    for name in names:
        path = directory / name
        try:
            size = path.stat().st_size
        except OSError:
            continue
        out.append({"name": name, "rel": str(path.relative_to(base)), "size": size})
    return out[:cap]


def discover(cap_per_group: int = 250) -> list[dict]:
    base = base_path()
    groups: list[dict] = []
    if not base.is_dir():
        return groups

    def add_group(key: str, label: str, rel_dir: str) -> None:
        files = _files_in(base / rel_dir, base, cap_per_group)
        if files:
            groups.append({"key": key, "label": label, "dir": rel_dir, "files": files, "total": len(files)})

    for top in ("Exploiting", "Discovery-and-Fuzzing"):
        top_path = base / top
        if not top_path.is_dir():
            continue
        add_group(_slug(top), top, top)
        try:
            subs = sorted(p for p in top_path.iterdir() if p.is_dir())
        except OSError:
            subs = []
        for sub in subs:
            add_group(f"{_slug(top)}-{_slug(sub.name)}", f"{top} / {sub.name}", f"{top}/{sub.name}")

    add_group("subdomains-small", "Subdomains / Small", "Subdomains/Small")
    add_group("subdomains-medium", "Subdomains / Medium", "Subdomains/Medium")
    add_group("usernames", "Usernames / Common", "Usernames/Common")
    add_group("passwords", "Passwords / Common-and-top", "Passwords/Common-and-top")
    return groups


def resolve(group_key: str, rel_path: str) -> Path | None:
    base = base_path().resolve()
    groups = {g["key"]: g for g in discover()}
    group = groups.get(group_key)
    if group is None:
        return None
    candidate = (base / rel_path).resolve()
    group_dir = (base / group["dir"]).resolve()
    if not candidate.is_file():
        return None
    try:
        candidate.relative_to(group_dir)
    except ValueError:
        return None
    return candidate


def resolve_key(value: str) -> Path | None:
    """Terima format picker 'groupkey|rel/path/file.txt'."""
    if "|" not in (value or ""):
        return None
    group_key, rel_path = value.split("|", 1)
    return resolve(group_key.strip(), rel_path.strip())
