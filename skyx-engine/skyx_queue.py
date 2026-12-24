#!/usr/bin/env python3
"""skyX queue supervisor.

Keeps the dashboard job queue moving after reboot/crashes and retries jobs
that failed because the proxy/upstream was unreachable. It never reruns
finished jobs or permanent scan failures; those stay visible for a manual
retry. The dashboard may spawn a worker directly, so the supervisor checks
for a live worker before claiming a queued job.
"""
import fcntl
import json
import logging
import os
import signal
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

_PROJECT_ROOT = Path(__file__).resolve().parent
sys.path.insert(0, str(_PROJECT_ROOT))
import skyx_control as ctrl  # noqa: E402
from skyx_atomic import save_json_atomic  # noqa: E402

# racoon-data lives next to the repo root (not inside it).
_DATA_HOME = _PROJECT_ROOT.parent.parent / "racoon-data"
BASE = Path(os.environ.get("SKYX_DATA") or _DATA_HOME / "skyx")
JOBS = BASE / "jobs"
LOGS = BASE / "logs"
LOCK = BASE / ".queue.lock"
WORKER = str(_PROJECT_ROOT / "skyx_worker.py")
POLL = 5.0
QUEUED_GRACE = 20.0
MAX_ATTEMPTS = 3
TRANSIENT = (
    "connection refused",
    "connection reset",
    "timed out",
    "timeout",
    "unreachable",
    "temporarily unavailable",
    "proxy",
)


def now():
    return datetime.now(timezone.utc).astimezone().isoformat(timespec="seconds")


def load_settings():
    try:
        data = json.loads((BASE / "settings.json").read_text())
    except Exception:
        data = {}
    if not isinstance(data, dict):
        data = {}
    data.setdefault("enabled", True)
    data.setdefault("max_attempts", MAX_ATTEMPTS)
    return data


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


def worker_alive(job_id):
    """True if a skyx_worker.py process for this job is still alive."""
    for entry in os.listdir("/proc"):
        if not entry.isdigit():
            continue
        try:
            raw = Path(f"/proc/{entry}/cmdline").read_bytes()
        except OSError:
            continue
        parts = [p.decode("utf-8", "replace") for p in raw.split(b"\0") if p]
        if any(p.endswith("skyx_worker.py") for p in parts) and job_id in parts:
            return True
    return False


def pid_alive(pid):
    try:
        os.kill(int(pid), 0)
    except (ProcessLookupError, ValueError, TypeError):
        return False
    except PermissionError:
        return True
    # A zombie is not a running worker; its parent must reap it.
    try:
        stat = Path(f"/proc/{int(pid)}/stat").read_text()
        state = stat.rsplit(")", 1)[1].split()[0]
        return state != "Z"
    except Exception:
        return True


def parsed_age(job):
    stamp = job.get("created") or job.get("started") or job.get("finished")
    if not stamp:
        return 0.0
    try:
        when = datetime.fromisoformat(str(stamp))
        if when.tzinfo is None:
            when = when.replace(tzinfo=timezone.utc)
        return max(0.0, time.time() - when.timestamp())
    except ValueError:
        return 0.0


def transient(error):
    text = str(error or "").lower()
    return any(token in text for token in TRANSIENT)


def stop_requested(job_id):
    return (JOBS / f"{job_id}.stop").is_file()


def cancel_job(job, reason="dibatalkan", log=None):
    job["status"] = "cancelled"
    job["error"] = reason
    job["finished"] = now()
    job["pid"] = None
    save_job(job)
    log = log or logging.getLogger("skyx_queue")
    log.info("job %s dibatalkan: %s", job["id"], reason)


def terminate_process(pid):
    """SIGTERM a job process/group, then SIGKILL if it refuses to die."""
    try:
        pid = int(pid)
    except (TypeError, ValueError):
        return
    if pid <= 1 or pid == os.getpid():
        return
    try:
        pgid = os.getpgid(pid)
    except OSError:
        pgid = None
    try:
        if pgid == pid:
            os.killpg(pgid, signal.SIGTERM)
        else:
            os.kill(pid, signal.SIGTERM)
    except OSError:
        return
    for _ in range(20):
        if not pid_alive(pid):
            return
        time.sleep(0.1)
    try:
        if pgid == pid:
            os.killpg(pgid, signal.SIGKILL)
        else:
            os.kill(pid, signal.SIGKILL)
    except OSError:
        pass


def dispatch(job, reason, retry=False, max_attempts=MAX_ATTEMPTS, log=None):
    log = log or logging.getLogger("skyx_queue")
    if stop_requested(job["id"]):
        cancel_job(job, "dibatalkan", log=log)
        return
    attempts = int(job.get("attempts") or 0)
    if retry:
        if attempts >= max_attempts:
            job["status"] = "failed"
            job["error"] = job.get("last_error") or f"attempts {attempts} habis"
            job["finished"] = now()
            save_job(job)
            log.warning("job %s diblokir: attempts %d/%d (%s)", job["id"], attempts, max_attempts, reason)
            return
        attempts += 1
    else:
        attempts = max(attempts, 1)

    job["attempts"] = attempts
    job["last_error"] = job.get("error")
    job["last_dispatched"] = now()
    job["last_dispatcher"] = "queue"
    save_job(job)
    ctrl.spawn(job)
    log.info("dispatch %s attempts=%d reason=%s", job["id"], attempts, reason)


def mark_failed(job, reason, max_attempts=MAX_ATTEMPTS):
    job["status"] = "failed"
    job["error"] = reason
    job["finished"] = now()
    save_job(job)
    log.warning("job %s gagal/final: %s", job["id"], reason)


_last_state = {}


def state_log(key, message, log):
    if _last_state.get(key) != message:
        log.info(message)
        _last_state[key] = message


def run_once(log, max_attempts):
    settings = load_settings()
    if not settings.get("enabled", True):
        state_log("enabled", "master switch OFF; queue ditahan", log)
        return
    _last_state.pop("enabled", None)
    if not ctrl.proxy_up():
        state_log("proxy", "proxy 18080 down; queue ditahan", log)
        return
    _last_state.pop("proxy", None)

    jobs = load_jobs()
    for job in sorted(jobs, key=lambda j: str(j.get("created") or j.get("id"))):
        status = str(job.get("status") or "")
        job_id = str(job["id"])

        if status == "queued":
            if worker_alive(job_id):
                continue
            if parsed_age(job) < QUEUED_GRACE and int(job.get("attempts") or 0) == 0:
                # The dashboard may still be starting its worker.
                continue
            dispatch(job, "queued tanpa worker", retry=False, max_attempts=max_attempts, log=log)

        elif status == "running":
            pid = job.get("pid")
            if stop_requested(job_id):
                if pid_alive(pid):
                    terminate_process(pid)
                cancel_job(job, "dibatalkan", log=log)
                continue
            if worker_alive(job_id):
                continue
            if pid_alive(pid):
                # Orphaned skyX process after a worker crash. Terminate the
                # process group only when it is its own leader; otherwise signal
                # the single PID so we never touch the supervisor's group.
                terminate_process(pid)
                time.sleep(1)
            dispatch(job, "running but worker hilang (stale)", retry=True, max_attempts=max_attempts, log=log)

        elif status == "failed":
            if not transient(job.get("error")):
                continue
            if int(job.get("attempts") or 0) >= max_attempts:
                continue
            dispatch(job, f"failed transien: {job.get('error')}", retry=True, max_attempts=max_attempts, log=log)

        elif status == "cancelled" and job.get("stopped_by_proxy_off"):
            # Master was switched back on; resume work that the kill-switch stopped.
            dispatch(job, "resumed setelah master ON", retry=False, max_attempts=max_attempts, log=log)


def main():
    BASE.mkdir(parents=True, exist_ok=True)
    LOGS.mkdir(parents=True, exist_ok=True)
    log_path = LOGS / "queue.log"
    log_handler = logging.FileHandler(log_path)
    log_handler.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(message)s"))
    root = logging.getLogger()
    root.setLevel(logging.INFO)
    root.addHandler(log_handler)
    root.addHandler(logging.StreamHandler(sys.stdout))

    lock = LOCK.open("w")
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        print("skyX queue already running", file=sys.stderr)
        return 0

    stop = False

    def _stop(signum, frame):
        nonlocal stop
        stop = True

    signal.signal(signal.SIGTERM, _stop)
    signal.signal(signal.SIGINT, _stop)

    log = logging.getLogger("skyx_queue")
    log.info("skyX queue supervisor start (pid=%d)", os.getpid())
    max_attempts = int(load_settings().get("max_attempts", MAX_ATTEMPTS))
    while not stop:
        try:
            run_once(log, max_attempts)
        except Exception:
            log.exception("queue loop error")
        stop_wait = 0.0
        while not stop and stop_wait < POLL:
            time.sleep(0.5)
            stop_wait += 0.5
    log.info("skyX queue supervisor stop")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())