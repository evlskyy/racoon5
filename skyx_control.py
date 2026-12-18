#!/usr/bin/env python3
"""
Master proxy/kill-switch for skyX jobs.

off: disable the master switch and stop every running/queued skyX job.
on : enable the master switch and restart jobs that were stopped by the switch
     (plus jobs still queued). Finished jobs are not rerun.
"""
import json
import os
import signal
import socket
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

from skyx_atomic import save_json_atomic

_PROJECT_ROOT = Path(__file__).resolve().parent
_DATA_HOME = _PROJECT_ROOT.parent / "racoon-data"
BASE = Path(os.environ.get("SKYX_DATA") or _DATA_HOME / "skyx")
SETTINGS = BASE / "settings.json"
JOBS = BASE / "jobs"
WORKER = _PROJECT_ROOT / "skyx_worker.py"
PYTHON = sys.executable
PROXY_HOST, PROXY_PORT = "127.0.0.1", 18080


def now():
    return datetime.now(timezone.utc).astimezone().isoformat(timespec="seconds")


def load_settings():
    try:
        data = json.loads(SETTINGS.read_text())
    except Exception:
        data = {}
    if not isinstance(data, dict):
        data = {}
    data.setdefault("enabled", True)
    data.setdefault("updated", None)
    return data


def save_settings(settings):
    BASE.mkdir(parents=True, exist_ok=True)
    save_json_atomic(SETTINGS, settings)


def load_jobs():
    jobs = []
    if not JOBS.is_dir():
        return jobs
    for path in sorted(JOBS.glob("*.json")):
        try:
            job = json.loads(path.read_text())
        except Exception:
            continue
        if isinstance(job, dict) and job.get("id"):
            jobs.append(job)
    return jobs


def save_job(job):
    save_json_atomic(JOBS / f"{job['id']}.json", job)


def proxy_up():
    sock = socket.socket()
    sock.settimeout(0.5)
    try:
        sock.connect((PROXY_HOST, PROXY_PORT))
        return True
    except OSError:
        return False
    finally:
        sock.close()


def kill_job(job):
    pid = job.get("pid")
    if pid:
        try:
            os.killpg(os.getpgid(pid), signal.SIGTERM)
        except Exception:
            try:
                os.kill(pid, signal.SIGTERM)
            except Exception:
                pass
        for _ in range(30):
            try:
                os.kill(pid, 0)
            except OSError:
                break
            time.sleep(0.1)
        else:
            try:
                os.killpg(os.getpgid(pid), signal.SIGKILL)
            except Exception:
                try:
                    os.kill(pid, signal.SIGKILL)
                except Exception:
                    pass
    job["status"] = "cancelled"
    job["finished"] = now()
    job["error"] = "Proxy dimatikan; job dihentikan."
    job["stopped_by_proxy_off"] = True
    job["pid"] = None
    save_job(job)


def spawn(job):
    job["status"] = "queued"
    job["error"] = None
    job["pid"] = None
    job["stopped_by_proxy_off"] = False
    save_job(job)
    subprocess.Popen(
        [PYTHON, str(WORKER), job["id"]],
        stdin=subprocess.DEVNULL,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
        start_new_session=True,
        close_fds=True,
    )


def main():
    if len(sys.argv) != 2 or sys.argv[1] not in ("on", "off"):
        print(json.dumps({"ok": False, "error": "usage"}))
        return 2

    if sys.argv[1] == "off":
        settings = load_settings()
        settings["enabled"] = False
        settings["updated"] = now()
        save_settings(settings)
        killed = 0
        for job in load_jobs():
            if job.get("status") in ("running", "queued"):
                kill_job(job)
                killed += 1
        print(json.dumps({"ok": True, "enabled": False, "killed": killed, "proxy_up": proxy_up()}))
        return 0

    if not proxy_up():
        print(json.dumps({"ok": False, "error": "proxy_down", "proxy_up": False}))
        return 1

    settings = load_settings()
    settings["enabled"] = True
    settings["updated"] = now()
    save_settings(settings)

    resumed = 0
    for job in load_jobs():
        if job.get("status") == "queued" or (
            job.get("status") == "cancelled" and job.get("stopped_by_proxy_off")
        ):
            spawn(job)
            resumed += 1

    print(json.dumps({"ok": True, "enabled": True, "resumed": resumed, "proxy_up": True}))
    return 0


if __name__ == "__main__":
    sys.exit(main())