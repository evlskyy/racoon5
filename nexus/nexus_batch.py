#!/usr/bin/env python3
"""Run the Nexus pipeline for opted-in domains, with retries and logging.

Domains are listed one per line in data/nexus/autostart.txt (comments start
with #). If the file is missing/empty, this exits successfully without doing
anything. Intended for a systemd timer: after boot and daily.
"""
import fcntl
import json
import os
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path
import re

_ROOT = Path(__file__).resolve().parents[1]
_DATA_HOME = _ROOT.parent / "racoon-data"
REPO = _ROOT
DATA = _DATA_HOME / "nexus"
PIPELINE = Path(os.environ.get("NEXUS_PIPELINE", str(REPO / "nexus" / "nexus_pipeline.py")))
AUTOSTART = DATA / "autostart.txt"
LOGS = DATA / "logs"
STATUS = DATA / "last-batch.json"
LOCK = DATA / ".batch.lock"
MAX_ATTEMPTS = int(os.environ.get("NEXUS_MAX_ATTEMPTS", "2"))
RETRY_DELAY = int(os.environ.get("NEXUS_RETRY_DELAY", "30"))
DOMAIN_TIMEOUT = int(os.environ.get("NEXUS_DOMAIN_TIMEOUT", "1800"))
DOMAIN_RE = re.compile(r"^(?=.{1,253}$)(?!-)[A-Za-z0-9-]{1,63}(?<!-)(?:\.[A-Za-z0-9-]{1,63}(?<!-))*$")


def now():
    return datetime.now(timezone.utc).astimezone().isoformat(timespec="seconds")


def load_domains():
    if not AUTOSTART.is_file():
        return []
    domains = []
    for line in AUTOSTART.read_text(errors="replace").splitlines():
        value = line.split("#", 1)[0].strip().lower()
        if not value:
            continue
        if DOMAIN_RE.match(value) and value not in domains:
            domains.append(value)
    return domains


def write_status(payload):
    DATA.mkdir(parents=True, exist_ok=True)
    tmp = STATUS.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(payload, indent=2, ensure_ascii=False))
    tmp.replace(STATUS)


def run_domain(domain, log):
    log.write(f"\n=== {domain} attempt 1/{MAX_ATTEMPTS} {now()} ===\n")
    log.flush()
    started_domain = time.time()
    last = None
    for attempt in range(1, MAX_ATTEMPTS + 1):
        started = time.time()
        try:
            proc = subprocess.run(
                [sys.executable, str(PIPELINE), "--domain", domain],
                cwd=str(REPO), capture_output=True, text=True,
                timeout=DOMAIN_TIMEOUT,
            )
            last = proc
            log.write(proc.stdout or "")
            log.write(proc.stderr or "")
            log.flush()
            if proc.returncode == 0:
                return True, attempt, int(time.time() - started)
            log.write(f"exit={proc.returncode} attempt={attempt}/{MAX_ATTEMPTS}\n")
        except subprocess.TimeoutExpired:
            last = None
            log.write(f"timeout after {DOMAIN_TIMEOUT}s attempt={attempt}/{MAX_ATTEMPTS}\n")
        except Exception as exc:
            last = None
            log.write(f"error: {exc}\n")
        if attempt < MAX_ATTEMPTS:
            log.write(f"retry in {RETRY_DELAY}s\n")
            log.flush()
            time.sleep(RETRY_DELAY)
    if last is not None:
        log.write(f"failed: exit={last.returncode}\n")
    return False, MAX_ATTEMPTS, int(time.time() - started_domain)


def main():
    DATA.mkdir(parents=True, exist_ok=True)
    LOGS.mkdir(parents=True, exist_ok=True)
    lock = LOCK.open("w")
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        print("nexus batch already running")
        return 0

    domains = load_domains()
    stamp = time.strftime("%Y%m%d-%H%M%S")
    log_path = LOGS / f"batch-{stamp}.log"
    results = []
    started = now()
    print(f"nexus batch start: {len(domains)} domain(s), log={log_path}", flush=True)

    with log_path.open("w", encoding="utf-8") as log:
        log.write(f"nexus batch start {started}\n")
        log.write(f"domains: {', '.join(domains) or '(none)'}\n")
        log.flush()
        if not domains:
            print("no domains in autostart.txt; nothing to do", flush=True)
        for domain in domains:
            ok, attempts, seconds = run_domain(domain, log)
            results.append({"domain": domain, "ok": ok, "attempts": attempts, "seconds": seconds})
            print(f"{domain}: {'OK' if ok else 'FAILED'} attempts={attempts} {seconds}s", flush=True)

    finished = now()
    payload = {
        "ok": all(r["ok"] for r in results) if results else True,
        "started": started,
        "finished": finished,
        "domains": results,
        "log": str(log_path),
    }
    write_status(payload)
    print(f"nexus batch done: ok={payload['ok']} log={log_path}", flush=True)
    return 0 if payload["ok"] else 1


if __name__ == "__main__":
    raise SystemExit(main())