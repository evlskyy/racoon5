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


def stop_path(job_id):
    return JOBS / f"{job_id}.stop"


def request_stop(job_id):
    """Minta worker berhenti secara kooperatif (diperiksa di titik aman)."""
    JOBS.mkdir(parents=True, exist_ok=True)
    stop_path(job_id).touch()


def clear_stop(job_id):
    try:
        stop_path(job_id).unlink()
    except FileNotFoundError:
        pass


def pid_alive(pid):
    """True hanya untuk proses yang benar-benar berjalan (zombie bukan)."""
    try:
        pid = int(pid)
    except (TypeError, ValueError):
        return False
    if pid <= 1:
        return False
    try:
        os.kill(pid, 0)
    except ProcessLookupError:
        return False
    except PermissionError:
        return True
    except OSError:
        return False
    try:
        stat = Path(f"/proc/{pid}/stat").read_text()
        return stat.rsplit(")", 1)[1].split()[0] != "Z"
    except Exception:
        return True


def worker_pids(job_id):
    """PID proses skyx_worker.py yang sedang mengerjakan job ini."""
    pids = []
    try:
        entries = os.listdir("/proc")
    except OSError:
        return pids
    for entry in entries:
        if not entry.isdigit():
            continue
        try:
            raw = Path(f"/proc/{entry}/cmdline").read_bytes()
        except OSError:
            continue
        parts = [p.decode("utf-8", "replace") for p in raw.split(b"\0") if p]
        if any(p.endswith("skyx_worker.py") for p in parts) and job_id in parts:
            pids.append(int(entry))
    return pids


def worker_alive(job_id):
    return bool(worker_pids(job_id))


def _signal(pid, sig):
    """Sinyal grup proses hanya bila PID adalah pemimpin grupnya sendiri."""
    try:
        pid = int(pid)
    except (TypeError, ValueError):
        return
    if pid <= 1 or pid == os.getpid():
        return
    try:
        pgid = os.getpgid(pid)
    except OSError:
        return
    try:
        if pgid == pid:
            os.killpg(pgid, sig)
        else:
            os.kill(pid, sig)
    except OSError:
        pass


def load_job(job_id):
    try:
        data = json.loads((JOBS / f"{job_id}.json").read_text())
    except Exception:
        return None
    return data if isinstance(data, dict) else None


def kill_job(job):
    """Hentikan job: minta worker berhenti, lalu sinyal proses yang tersisa.

    Mengembalikan True bila job benar-benar berhenti. Flag
    stopped_by_proxy_off baru ditulis setelah tidak ada worker/proses yang
    hidup, supaya job yang masih berjalan tidak dijalankan ganda saat
    master switch dinyalakan lagi.
    """
    job_id = str(job["id"])
    request_stop(job_id)
    # Beri worker kesempatan berhenti rapi dulu (finalisasi laporan/status).
    deadline = time.time() + 3.0
    while time.time() < deadline and worker_alive(job_id):
        time.sleep(0.1)

    pids = set(worker_pids(job_id))
    try:
        tool_pid = int(job.get("pid"))
    except (TypeError, ValueError):
        tool_pid = 0
    if pid_alive(tool_pid):
        pids.add(tool_pid)
    for pid in pids:
        _signal(pid, signal.SIGTERM)
    deadline = time.time() + 5.0
    while time.time() < deadline and (worker_alive(job_id) or any(pid_alive(p) for p in pids)):
        time.sleep(0.1)
    if worker_alive(job_id) or any(pid_alive(p) for p in pids):
        for pid in pids:
            _signal(pid, signal.SIGKILL)
        deadline = time.time() + 2.0
        while time.time() < deadline and (worker_alive(job_id) or any(pid_alive(p) for p in pids)):
            time.sleep(0.1)

    if worker_alive(job_id) or any(pid_alive(p) for p in pids):
        # Belum benar-benar berhenti: jangan tandai berhenti, agar 'on'
        # tidak menjalankannya dua kali.
        job["error"] = "Proxy dimatikan; worker belum berhenti."
        save_job(job)
        return False

    current = load_job(job_id) or job
    if str(current.get("status") or "") not in ("running", "queued", "cancelled"):
        return False  # job selesai sendiri saat dihentikan; jangan ditimpa
    current["status"] = "cancelled"
    current["finished"] = now()
    current["error"] = "Proxy dimatikan; job dihentikan."
    current["stopped_by_proxy_off"] = True
    current["pid"] = None
    save_job(current)
    return True


def spawn(job):
    if worker_alive(job["id"]):
        # Worker masih hidup: jangan spawn kedua untuk job yang sama.
        return False
    clear_stop(job["id"])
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
    return True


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
                if kill_job(job):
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
            # spawn() melewati job yang worker-nya masih hidup, jadi hitungan
            # hanya bertambah untuk worker yang benar-benar dijalankan.
            if spawn(job):
                resumed += 1

    print(json.dumps({"ok": True, "enabled": True, "resumed": resumed, "proxy_up": True}))
    return 0


if __name__ == "__main__":
    sys.exit(main())