#!/usr/bin/env python3
"""Atomic JSON writes for skyX jobs/settings.

Writes to a unique temp file, fsyncs it, takes a per-file lock, renames it into
place, and fsyncs the directory. Readers see either the old complete file or the
new complete file, never a partial one.
"""
from __future__ import annotations

import fcntl
import json
import os
import uuid
from pathlib import Path
from typing import Any


def _fsync_dir(path: Path) -> None:
    try:
        fd = os.open(path, os.O_RDONLY | getattr(os, "O_DIRECTORY", 0))
    except OSError:
        return
    try:
        os.fsync(fd)
    except OSError:
        pass
    finally:
        os.close(fd)


def save_json_atomic(path: str | Path, data: Any, *, indent: int | None = 2,
                     fsync: bool = True, lock: bool = True) -> None:
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(f".{path.name}.{os.getpid()}.{uuid.uuid4().hex}.tmp")
    try:
        with open(tmp, "w", encoding="utf-8") as fh:
            json.dump(data, fh, indent=indent, ensure_ascii=False)
            fh.flush()
            if fsync:
                os.fsync(fh.fileno())

        if lock:
            lock_path = path.with_name(path.name + ".lock")
            with open(lock_path, "a+", encoding="utf-8") as lock_fh:
                # The web process may run as another user; the lock file
                # carries no data, so both sides must be able to open it.
                try:
                    os.chmod(lock_path, 0o666)
                except OSError:
                    pass
                fcntl.flock(lock_fh, fcntl.LOCK_EX)
                try:
                    os.replace(tmp, path)
                    _fsync_dir(path.parent)
                finally:
                    fcntl.flock(lock_fh, fcntl.LOCK_UN)
        else:
            os.replace(tmp, path)
            if fsync:
                _fsync_dir(path.parent)
    finally:
        try:
            tmp.unlink()
        except FileNotFoundError:
            pass