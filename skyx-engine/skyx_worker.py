#!/usr/bin/env python3
"""
skyX worker for the racoon dashboard.

Runs one skyX command asynchronously and writes status/log/report paths back
to  data/skyx/jobs/<id>.json.  The dashboard only starts this file; it never
interprets user input as a shell command.
"""
import concurrent.futures
import fcntl
import hashlib
import ipaddress
import json
import os
import pty
import re
import secrets
import shlex
import shutil
import signal
import socket
import struct
import subprocess
import sys
import tempfile
from datetime import datetime, timezone
import termios
import threading
import time
import urllib.error
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import quote, urlsplit

from skyx_atomic import save_json_atomic
from skyx_report import finalize_job_report
from skyx_scope import ScopePolicy, ScopeViolation, evaluate_action

PROJECT_ROOT = Path(__file__).resolve().parent
# skyx-engine is one level below the repo root; racoon-data lives next to
# the repo root (bare-metal: <parent>/racoon-data; Docker: /var/www/racoon-data).
DATA_HOME = PROJECT_ROOT.parent.parent / "racoon-data"
BASE = Path(os.environ.get("SKYX_DATA") or DATA_HOME / "skyx")
JOBS = BASE / "jobs"
LOGS = BASE / "logs"
REPORTS = BASE / "reports"
SETTINGS_PATH = BASE / "settings.json"
NETTACKER_FORMATS = ("json", "html", "txt")
RESULT_KEYS = {
    "results",
    "findings",
    "vulnerabilities",
    "data",
    "scan_results",
    "output",
    "matches",
    "issues",
    "result",
}
MAX_FINDINGS = 500
try:
    SETTINGS = json.loads(SETTINGS_PATH.read_text()) if SETTINGS_PATH.is_file() else {}
    if not isinstance(SETTINGS, dict):
        SETTINGS = {}
except Exception:
    SETTINGS = {}
REPO = Path(os.environ.get("SKYX_HOME", "/opt/skyX"))
if not (REPO / "main.py").is_file():
    for _candidate in (
        Path.home() / "skyX⁵",
        Path.home() / "skyX",
    ):
        if (_candidate / "main.py").is_file():
            REPO = _candidate
            break
PYTHON = os.environ.get("SKYX_PYTHON", "")
if not PYTHON or not os.path.isfile(PYTHON):
    _venv_python = REPO / "venv/bin/python3"
    if _venv_python.is_file():
        PYTHON = str(_venv_python)
    else:
        PYTHON = sys.executable or "/usr/bin/python3"
PROXY_CFG = PROJECT_ROOT.parent / "proxy" / "skyProxy-lab.local.json"
MAX_RUN = 3600

SKILL_ROOTS = (
    Path.home() / ".hermes/skills",
    PROJECT_ROOT / ".agents/skills",
)
SKILL_MAX_TASK_CHARS = 8000
SKILL_MAX_ARGS_BYTES = 16384
SKILL_MAX_FILE_BYTES = 262144
SKILL_MAX_TOTAL_BYTES = 524288
SKILL_MIN_TIMEOUT = 10
SKILL_MAX_TIMEOUT = 900

SKIP_FLAGS = {
    "skip_subdomains": "--skip-subdomains",
    "skip_vuln": "--skip-vuln",
    "skip_auth": "--skip-auth",
    "skip_api": "--skip-api",
}


def now():
    return datetime.now(timezone.utc).astimezone().isoformat(timespec="seconds")


def job_path(job_id):
    return JOBS / f"{job_id}.json"


def load_job(job_id):
    return json.loads(job_path(job_id).read_text())


def save_job(job):
    save_json_atomic(job_path(job["id"]), job)


def proxy_url():
    """Build an authenticated URL for the local lab proxy (password stays in memory)."""
    cfg = json.loads(PROXY_CFG.read_text())
    auth = cfg.get("auth") or {}
    user = str(auth.get("username") or "")
    password = str(auth.get("password") or "")
    if not user or not password:
        raise RuntimeError("skyProxy auth tidak ditemukan di konfigurasi")
    return f"http://{quote(user, safe='')}:{quote(password, safe='')}@127.0.0.1:18080"


def _first_text(node, keys):
    if not isinstance(node, dict):
        return ""
    for key in keys:
        value = node.get(key)
        if isinstance(value, str) and value.strip():
            return value.strip()
        if isinstance(value, (int, float)) and not isinstance(value, bool):
            return str(value)
    return ""


def _severity(value):
    raw = str(value or "info").strip().lower()
    if "critical" in raw:
        return "critical"
    if "high" in raw:
        return "high"
    if "medium" in raw or "moderate" in raw:
        return "medium"
    if "low" in raw:
        return "low"
    return "info"


def _finding_target(node, fallback):
    for key in ("target", "url", "uri", "host", "ip", "domain", "path"):
        value = node.get(key)
        if isinstance(value, str) and value.strip():
            return value.strip()[:500]
        if isinstance(value, (int, float)) and not isinstance(value, bool):
            return str(value)
    port = node.get("port")
    if isinstance(port, (int, float)) and not isinstance(port, bool) and str(port).isdigit():
        return f"port {int(port)}"
    return fallback


def _net_attack_service(*texts):
    for value in texts:
        if isinstance(value, (dict, list)):
            try:
                value = json.dumps(value, ensure_ascii=False, default=str)
            except Exception:
                continue
        if not isinstance(value, str):
            continue
        match = re.search(r"running_service['\"]?\s*:\s*['\"]([^'\"]+)['\"]", value)
        if match:
            return match.group(1)[:100]
    return ""


def _nettacker_event_entry(node, target):
    """Normalize Nettacker's per-event JSON (module_name/json_event/event)."""
    module = _first_text(node, ("module_name", "module", "scan_method", "scan_type"))
    if not module:
        return None
    event = node.get("event")
    if not isinstance(event, str):
        event = ""
    json_event = node.get("json_event")
    if not isinstance(json_event, (dict, list)):
        json_event = None
    finding_target = _finding_target(json_event, target) if json_event is not None else _finding_target(node, target)
    port = node.get("port")
    if port is None and isinstance(json_event, dict):
        port = json_event.get("port")
    port_value = int(port) if isinstance(port, (int, float)) and not isinstance(port, bool) and str(port).isdigit() else None
    if module == "port_scan" and port_value is not None:
        service = _net_attack_service(event, json_event)
        title = f"Open port {port_value}/tcp" + (f" ({service})" if service else "")
    else:
        title = module
    detail = event.strip()
    if not detail and json_event is not None:
        try:
            detail = json.dumps(json_event, ensure_ascii=False, default=str)
        except Exception:
            detail = str(json_event)
    return {
        "module": module,
        "severity": _severity(node.get("severity") or "info"),
        "title": title[:500],
        "description": detail[:2000],
        "target": finding_target[:500],
        "port": port_value,
    }


def extract_nettacker_findings(payload, target):
    """Best-effort normalization of Nettacker JSON into a stable finding list."""
    findings = []
    seen = set()

    def walk(node, depth=0):
        if depth > 8 or len(findings) >= MAX_FINDINGS:
            return
        if isinstance(node, list):
            for item in node:
                walk(item, depth + 1)
            return
        if not isinstance(node, dict):
            return

        if "module_name" in node and ("json_event" in node or "event" in node):
            entry = _nettacker_event_entry(node, target)
            if entry is not None:
                signature = json.dumps(entry, sort_keys=True, ensure_ascii=False)
                if signature not in seen:
                    seen.add(signature)
                    findings.append(entry)
            return

        module = _first_text(node, ("module", "module_name", "scan_method", "method", "tool", "scan_type"))
        severity_raw = _first_text(node, ("severity", "risk", "level", "confidence", "impact"))
        title = _first_text(node, ("title", "name", "finding", "vulnerability", "summary", "type"))
        detail = _first_text(node, ("description", "message", "detail", "evidence", "output", "data"))
        finding_target = _finding_target(node, target)
        port = node.get("port")
        port_value = int(port) if isinstance(port, (int, float)) and not isinstance(port, bool) and str(port).isdigit() else None

        if (module or title) and (detail or severity_raw or finding_target or port_value is not None):
            entry = {
                "module": module or "nettacker",
                "severity": _severity(severity_raw),
                "title": title or (module or "Nettacker finding"),
                "description": detail[:2000],
                "target": finding_target[:500],
                "port": port_value,
            }
            signature = json.dumps(entry, sort_keys=True, ensure_ascii=False)
            if signature not in seen:
                seen.add(signature)
                findings.append(entry)

        for key, value in node.items():
            if key in RESULT_KEYS:
                walk(value, depth + 1)
            elif isinstance(value, list) and depth < 4:
                walk(value, depth + 1)
            elif isinstance(value, dict) and depth < 4 and key.lower() in ("result", "data", "output", "scan_results", "findings"):
                walk(value, depth + 1)

    walk(payload)
    return findings


def _valid_nettacker_target(target):
    if "://" in target:
        parts = urlsplit(target)
        if parts.scheme.lower() not in ("http", "https"):
            return False
        if not parts.hostname:
            return False
        if parts.username or parts.password:
            return False
        return True
    try:
        return bool(ipaddress.ip_network(target, strict=False))
    except ValueError:
        pass
    try:
        ipaddress.ip_address(target)
        return True
    except ValueError:
        pass
    if re.fullmatch(r"(?!-)[A-Za-z0-9-]{1,63}(?<!-)", target):
        return True
    return bool(re.fullmatch(r"(?=.{1,253}$)(?!-)[A-Za-z0-9-]{1,63}(?<!-)(\.(?!-)[A-Za-z0-9-]{1,63}(?<!-))+$", target))


def validate_nettacker_inputs(job):
    target = str(job.get("target") or "").strip()
    modules = str(job.get("modules") or "").strip()
    fmt = str(job.get("format") or "json").strip().lower()
    try:
        threads = int(job.get("threads", 10))
    except (TypeError, ValueError):
        threads = 0

    if not target:
        raise RuntimeError("target Nettacker wajib diisi")
    if len(target) > 2048 or any(ch.isspace() or ord(ch) < 32 for ch in target) or target.startswith("-"):
        raise RuntimeError("target Nettacker tidak valid")
    if not _valid_nettacker_target(target):
        raise RuntimeError("target Nettacker tidak valid (URL http/https, IP, CIDR, atau domain)")
    if not modules:
        raise RuntimeError("modul Nettacker wajib diisi")
    if len(modules) > 500 or any(ch.isspace() for ch in modules) or modules.startswith("-"):
        raise RuntimeError("modul Nettacker tidak valid")
    allowed = set("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.,:/-")
    if any(ch not in allowed for ch in modules):
        raise RuntimeError("modul Nettacker tidak valid")
    if fmt not in NETTACKER_FORMATS:
        raise RuntimeError("format Nettacker tidak valid (json/html/txt)")
    if threads < 1 or threads > 64:
        raise RuntimeError("threads Nettacker harus 1-64")
    return target, modules, fmt, threads


def build_nettacker_command(job, report_dir):
    target, modules, fmt, threads = validate_nettacker_inputs(job)
    if job.get("proxy"):
        raise RuntimeError("adapter Nettacker belum mendukung proxy lokal; gunakan proxy=false")
    bin_path = str(os.environ.get("NETTACKER_BIN") or SETTINGS.get("nettacker_bin") or "nettacker")
    resolved = bin_path if os.path.isabs(bin_path) else shutil.which(bin_path)
    if not resolved or not os.path.isfile(resolved) or not os.access(resolved, os.X_OK):
        raise RuntimeError("Nettacker tidak terpasang atau tidak bisa dieksekusi. Pasang Nettacker atau atur NETTACKER_BIN/settings.nettacker_bin.")
    output = report_dir / f"nettacker.{fmt}"
    cmd = [resolved, "-i", target, "-m", modules, "-t", str(threads), "-o", str(output)]
    return cmd, report_dir


def build_command(job):
    report_dir = REPORTS / job["id"]
    report_dir.mkdir(parents=True, exist_ok=True)
    command = job["command"]
    if command == "list-scans":
        return [PYTHON, str(REPO / "main.py"), "list-scans"], report_dir
    if command == "nettacker":
        return build_nettacker_command(job, report_dir)
    if command not in {
        "list-scans",
        "nettacker",
        "scan",
        "vuln",
        "headers",
        "fingerprint",
        "api",
        "subdomains",
        "recon",
        "cve-2026-32746",
        "terminal",
    }:
        raise RuntimeError(f"Perintah skyX tidak dikenali: {command}")

    cmd = [PYTHON, str(REPO / "main.py"), command, job["target"]]
    if command in ("scan", "vuln", "subdomains"):
        cmd += ["-t", str(max(1, min(64, int(job.get("threads", 10)))))]
    if job.get("wordlist") and command in ("scan", "subdomains"):
        allowed_wordlist = wordlist_allowed_path(str(job["wordlist"]))
        if allowed_wordlist is None:
            raise RuntimeError("wordlist di luar folder yang diizinkan")
        cmd += ["-w", allowed_wordlist]
    if command == "scan":
        cmd += ["-f", str(job.get("format", "json")),
                "-o", str(report_dir)]
        for key in job.get("skip") or []:
            flag = SKIP_FLAGS.get(str(key))
            if flag:
                cmd.append(flag)
    elif command == "subdomains":
        report_dir.mkdir(parents=True, exist_ok=True)
        cmd += ["-o", str(report_dir / "subdomains.txt")]
    if command == "api" and job.get("spec"):
        cmd += ["-s", str(job["spec"])]
    if job.get("verbose"):
        cmd.append("-v")
    return cmd, report_dir

def wordlist_allowed_path(path):
    """Realpath wordlist bila diizinkan (H-9), selain itu None.

    Hanya menerima berkas di bawah folder wordlist skyX, basis data
    SecCollection, atau direktori tambahan dari env SKYX_WORDLIST_DIRS.
    """
    try:
        real = Path(path).resolve(strict=True)
    except OSError:
        return None
    if not real.is_file():
        return None
    roots = [BASE / "wordlists"]
    try:
        import seccollection
        roots.append(seccollection.base_path())
    except Exception:
        pass
    for extra in (os.environ.get("SKYX_WORDLIST_DIRS") or "").split(os.pathsep):
        if extra.strip():
            roots.append(Path(extra.strip()))
    for root in roots:
        try:
            root_real = Path(root).resolve()
        except OSError:
            continue
        if real == root_real or root_real in real.parents:
            return str(real)
    return None


def _terminal_control_server(sock_path, master, proc, stop_event, job_id=None):
    server = None
    history_file = JOBS / f".terminal_history_{job_id}"
    history_file.parent.mkdir(parents=True, exist_ok=True)
    history = []
    # Load existing history if file exists
    if history_file.is_file():
        try:
            history = json.loads(history_file.read_text(encoding="utf-8"))
        except Exception:
            history = []
    try:
        server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        server.bind(sock_path)
        os.chmod(sock_path, 0o600)
        server.listen(16)
        while not stop_event.is_set():
            try:
                conn, _ = server.accept()
            except OSError:
                break
            with conn:
                chunks = []
                while True:
                    data = conn.recv(65536)
                    if not data:
                        break
                    chunks.append(data)
                    if b"\n" in data:
                        break
                try:
                    request = json.loads(b"".join(chunks).strip())
                except Exception:
                    request = {}
                action = str(request.get("type") or "input")
                if action == "input":
                    data = str(request.get("data") or "")
                    os.write(master, data.encode())
                    # Save to history (dedup)
                    if data and data not in history:
                        history.append(data)
                        history = history[-100:]  # keep last 100 entries
                        history_file.write_text(json.dumps(history, ensure_ascii=False), encoding="utf-8")
                elif action == "resize":
                    cols = max(2, min(1000, int(request.get("cols") or 120)))
                    rows = max(1, min(1000, int(request.get("rows") or 32)))
                    fcntl.ioctl(master, termios.TIOCSWINSZ, struct.pack("HHHH", rows, cols, 0, 0))
                    try:
                        os.killpg(os.getpgid(proc.pid), signal.SIGWINCH)
                    except Exception:
                        pass
                elif action == "kill":
                    try:
                        os.killpg(os.getpgid(proc.pid), signal.SIGTERM)
                    except Exception:
                        pass
                elif action == "history":
                    # Return history entries
                    conn.sendall(json.dumps({"ok": true, "history": history}).encode())
                elif action == "macro":
                    # Execute macro: array of {type: "input", data: "command"}
                    macro = request.get("data", [])
                    for step in macro:
                        typ = step.get("type", "input")
                        d = step.get("data", "")
                        if typ == "input":
                            os.write(master, d.encode())
                        elif typ == "wait":
                            time.sleep(float(d.get("seconds", 0) or 0))
                    conn.sendall(b'{"ok":true}')
                conn.sendall(b'{"ok":true}')
    except Exception:
        pass
    finally:
        if server is not None:
            try:
                server.close()
            except Exception:
                pass


def _terminal_reader(master, log_path, stop_event):
    try:
        with open(log_path, "ab", buffering=0) as log:
            while not stop_event.is_set():
                try:
                    chunk = os.read(master, 65536)
                except OSError:
                    break
                if not chunk:
                    break
                log.write(chunk)
    except Exception:
        pass


def _terminate_terminal_process(proc, grace=2.0):
    """Terminate a terminal job process group, escalating if needed."""
    try:
        os.killpg(os.getpgid(proc.pid), signal.SIGTERM)
    except Exception:
        try:
            proc.terminate()
        except Exception:
            pass
    try:
        return proc.wait(timeout=grace)
    except subprocess.TimeoutExpired:
        try:
            os.killpg(os.getpgid(proc.pid), signal.SIGKILL)
        except Exception:
            try:
                proc.kill()
            except Exception:
                pass
        return proc.wait()


def run_terminal_job(job, report_dir):
    """Run a real interactive shell in a PTY, with a Unix-socket input bridge."""
    job_id = str(job.get("id") or "")
    directory = str(job.get("target") or "").strip()
    opts = job.get("terminal") if isinstance(job.get("terminal"), dict) else {}

    def fail(message):
        job["status"] = "failed"
        job["finished"] = now()
        job["exit"] = None
        job["error"] = str(message)[:500]
        job["report"] = None
        finalize_job_report(job, report_dir, status="failed")
        save_job(job)
        return 1

    if not directory:
        return fail("Direktur proyek terminal belum diisi.")
    if not os.path.isdir(directory):
        return fail(f"Direktur proyek tidak ditemukan: {directory}")

    shell = str(
        SETTINGS.get("terminal_shell")
        or os.environ.get("SHELL")
        or "/bin/bash"
    ).strip()
    if not os.path.isfile(shell) or not os.access(shell, os.X_OK):
        return fail(f"Shell terminal tidak ditemukan atau tidak dapat dieksekusi: {shell}")

    log_path = Path(str(job.get("log") or (LOGS / f"{job_id}.log")))
    control_path = LOGS / f"{job_id}.ctrl.sock"
    try:
        control_path.unlink()
    except FileNotFoundError:
        pass
    LOGS.mkdir(parents=True, exist_ok=True)

    with log_path.open("ab") as log:
        log.write(
            f"\n=== terminal shell {directory} {now()} ===\n".encode()
        )

    master, slave = pty.openpty()
    fcntl.ioctl(slave, termios.TIOCSWINSZ, struct.pack("HHHH", 32, 120, 0, 0))

    env = os.environ.copy()
    env["TERM"] = "xterm-256color"
    env["COLORTERM"] = "truecolor"
    env["SHELL"] = shell
    env["PATH"] = str(Path(shell).parent) + os.pathsep + env.get("PATH", "")

    cmd = [shell]
    if os.path.basename(shell) in ("bash", "sh", "zsh"):
        cmd.append("-i")

    proc = subprocess.Popen(
        cmd,
        cwd=directory,
        stdin=slave,
        stdout=slave,
        stderr=slave,
        env=env,
        start_new_session=True,
        close_fds=True,
    )
    os.close(slave)

    job["pid"] = proc.pid
    job["terminal_control"] = str(control_path)
    job["status"] = "running"
    job["exit"] = None
    job["finished"] = None
    job["error"] = None
    job["report"] = None
    save_job(job)

    stop = threading.Event()
    reader = threading.Thread(target=_terminal_reader, args=(master, str(log_path), stop), daemon=True)
    reader.start()
    controller = threading.Thread(
        target=_terminal_control_server,
        args=(str(control_path), master, proc, stop, job_id),
        daemon=True,
    )
    controller.start()

    timeout = max(300, min(28800, int(opts.get("timeout") or 3600)))
    timed_out = False
    cancelled = False
    rc = None
    deadline = time.monotonic() + timeout
    while True:
        rc = proc.poll()
        if rc is not None:
            break
        if _stop_requested(job_id):
            cancelled = True
            rc = _terminate_terminal_process(proc)
            break
        if time.monotonic() >= deadline:
            timed_out = True
            rc = _terminate_terminal_process(proc)
            break
        time.sleep(0.5)

    stop.set()
    reader.join(timeout=2)
    try:
        os.close(master)
    except OSError:
        pass
    try:
        control_path.unlink()
    except FileNotFoundError:
        pass

    if cancelled:
        job["exit"] = rc
        job["finished"] = now()
        job["status"] = "cancelled"
        job["error"] = "terminal dibatalkan oleh pengguna"
        job["report"] = None
        finalize_job_report(job, report_dir, status="cancelled")
        save_job(job)
        return 1
    if timed_out:
        job["exit"] = rc
        job["finished"] = now()
        job["status"] = "failed"
        job["error"] = f"timeout after {timeout}s"
        job["report"] = None
        finalize_job_report(job, report_dir, status="failed")
        save_job(job)
        return 1

    job["exit"] = rc
    job["finished"] = now()
    job["status"] = "done" if rc == 0 else "failed"
    if rc != 0 and not job.get("error"):
        job["error"] = f"terminal exit code {rc}"
    job["report"] = None
    finalize_job_report(job, report_dir, status=job["status"])
    save_job(job)
    return 0 if rc == 0 else 1


RECON_STEPS = [
    ("subfinder", "subdomains"),
    ("httpx", "live sites"),
    ("gowitness", "screenshots"),
    ("waymore", "deleted pages"),
    ("katana", "every link"),
    ("jsluice", "keys in code"),
    ("ffuf", "hidden pages"),
    ("nuclei", "known bugs"),
    ("skyxss_patch", "payload reflection"),
]
RECON_WORDS = [
    "admin", "test", "private", "backup", "old", "dev", "staging", "api",
    "login", "panel", "dashboard", "debug", "tmp", "old-admin", "s3-admin",
    "internal", "console", "manage", "beta", "demo", "legacy", "archive",
    "uploads", "files", "data", "config", "secret", "hidden", "staff",
    "users", "export", "orders", "checkout", "cart", "sale-2019",
    "old-login", "blog-old", "wp-admin", "phpmyadmin", ".env",
]


def _tool_bin(name):
    """Cari biner alat recon: PATH dulu, lalu lokasi user-level umum.

    Worker sering lahir dari spawn PHP di bawah Apache yang PATH-nya
    tidak memuat ~/.local/bin (mis. nuclei terpasang di sana terlihat
    sebagai missing), jadi pencarian tidak boleh bergantung PATH saja.
    """
    found = shutil.which(name)
    if found:
        return found
    for cand in (Path.home() / ".local/bin" / name,
                 Path.home() / "go" / "bin" / name,
                 Path("/usr/local/bin") / name):
        if cand.is_file() and os.access(cand, os.X_OK):
            return str(cand)
    return None


def _recon_capture(cmd, timeout=120):
    try:
        proc = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
        return proc.returncode, (proc.stdout or "") + (proc.stderr or "")
    except subprocess.TimeoutExpired:
        return 124, "timeout"
    except Exception as exc:
        return 1, str(exc)


def _ip_is_public(value):
    """True hanya untuk alamat IP publik (bukan loopback/private/link-local)."""
    try:
        ip = ipaddress.ip_address(str(value).split("%", 1)[0])
    except ValueError:
        return False
    mapped = getattr(ip, "ipv4_mapped", None)
    if mapped is not None:
        ip = mapped
    return not (ip.is_private or ip.is_loopback or ip.is_link_local
                or ip.is_multicast or ip.is_reserved or ip.is_unspecified)


def _resolve_host(host):
    try:
        infos = socket.getaddrinfo(host, None)
    except OSError:
        return []
    return sorted({str(info[4][0]) for info in infos})


def _host_is_public(host):
    """Host literal atau nama yang SEMUA hasil resolvernya alamat publik."""
    host = str(host or "").strip().strip("[]").lower()
    if not host:
        return False
    try:
        ipaddress.ip_address(host.split("%", 1)[0])
    except ValueError:
        addresses = _resolve_host(host)
        return bool(addresses) and all(_ip_is_public(addr) for addr in addresses)
    return _ip_is_public(host)


class _ReconRedirectHandler(urllib.request.HTTPRedirectHandler):
    """Tolak redirect ke host di luar batas recon atau ke alamat non-publik.

    urllib mengikuti redirect lintas host secara default, sehingga situs yang
    dipindai bisa mengarahkan worker ke layanan internal. Handler ini menjaga
    redirect tetap di domain target (bila host_guard diberikan) dan menolak
    tujuan loopback/private/link-local kecuali job memang berjalan di target
    privat yang diizinkan operator.
    """

    def __init__(self, host_guard=None, allow_private=False):
        self.host_guard = host_guard
        self.allow_private = allow_private

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        parsed = urlsplit(newurl)
        host = (parsed.hostname or "").lower()
        if parsed.scheme not in ("http", "https") or not host:
            return None
        if not self.allow_private and not _host_is_public(host):
            return None
        if self.host_guard is not None and not self.host_guard(host):
            return None
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def _recon_http(url, timeout=8, limit=512000, host_guard=None, allow_private=False):
    parsed = urlsplit(url)
    host = (parsed.hostname or "").lower()
    if parsed.scheme not in ("http", "https") or not host:
        return 0, b"", url
    if not allow_private and not _host_is_public(host):
        return 0, b"", url
    if host_guard is not None and not host_guard(host):
        return 0, b"", url
    opener = urllib.request.build_opener(_ReconRedirectHandler(host_guard, allow_private))
    req = urllib.request.Request(url, headers={"User-Agent": "skyX-recon/1.0"})
    try:
        with opener.open(req, timeout=timeout) as resp:
            return resp.status, resp.read(limit), resp.geturl()
    except urllib.error.HTTPError as exc:
        try:
            return exc.code, exc.read(limit), url
        except Exception:
            return exc.code, b"", url
    except Exception:
        return 0, b"", url


def _recon_title(data):
    text = data.decode(errors="replace") if isinstance(data, (bytes, bytearray)) else str(data or "")
    m = re.search(r"<title[^>]*>(.*?)</title>", text, re.I | re.S)
    return re.sub(r"\s+", " ", m.group(1)).strip().lower() if m else ""


def _recon_baseline(root, host_guard=None, allow_private=False):
    """Respons path acak yang pasti tidak ada, untuk menyaring soft-200 SPA."""
    token = secrets.token_hex(6)
    status, data, _final = _recon_http(root + "missing-" + token, timeout=8, limit=512000,
                                      host_guard=host_guard, allow_private=allow_private)
    return {"status": status, "length": len(data), "title": _recon_title(data)}


def _recon_is_baseline(row, baseline):
    if not baseline or not baseline.get("status"):
        return False
    try:
        return int(row.get("status") or 0) == baseline["status"] and int(row.get("length") or -1) == baseline["length"]
    except Exception:
        return False


def _recon_host_of(target):
    text = str(target or "").strip()
    if "://" not in text:
        text = "https://" + text
    return (urlsplit(text).hostname or "").lower().strip(".")


def _recon_origin_of(target):
    """Origin target lengkap dengan port (skema default https)."""
    text = str(target or "").strip()
    if "://" not in text:
        text = "https://" + text
    parsed = urlsplit(text)
    if not parsed.netloc:
        return ""
    return f"{parsed.scheme or 'https'}://{parsed.netloc}"


def _chromium_screenshot(chromium, dest, url, timeout=30):
    """Screenshot ke dest. Snap chromium punya /tmp privat, jadi tulis ke HOME dulu."""
    staging = None
    out = dest
    cmd = [chromium, "--headless=new", "--disable-gpu",
           "--disable-dev-shm-usage", "--hide-scrollbars", "--window-size=640,400"]
    # Halaman yang di-render tidak dipercaya, jadi sandbox Chromium tetap
    # aktif. Hanya lingkungan yang memang tidak bisa menyediakan sandbox
    # (mis. container tanpa user namespace) yang boleh mematikannya, dan
    # itu harus dipilih eksplisit oleh operator.
    if os.environ.get("SKYX_CHROMIUM_NO_SANDBOX") == "1":
        cmd.append("--no-sandbox")
    if str(chromium).startswith("/snap/"):
        staging = Path(tempfile.mkdtemp(prefix="racoon-shot-", dir=str(Path.home())))
        out = staging / dest.name
        cmd += [f"--user-data-dir={staging / 'profile'}"]
    cmd += [f"--screenshot={out}", url]
    try:
        _recon_capture(cmd, timeout=timeout)
        if staging is not None and out.is_file() and out.stat().st_size > 0:
            shutil.move(str(out), dest)
    finally:
        if staging is not None:
            shutil.rmtree(staging, ignore_errors=True)
    return dest.is_file() and dest.stat().st_size > 0


def analyze_js_files(js_files, report_dir, host_guard=None, allow_private=False):
    """Ambil maks 8 file JS lalu ekstrak route dan secret. Tanpa file = hasil kosong."""
    bin_js = _tool_bin("jsluice")
    tool = "jsluice" if bin_js else "regex extractor (jsluice padanan)"
    analysis = []
    js_dir = report_dir / "js"
    js_dir.mkdir(parents=True, exist_ok=True)
    route_re = re.compile(r"""["'`](/(?:[A-Za-z0-9_\-./{}:]+))["'`]""")
    secret_patterns = [
        ("api_key", re.compile(r"(?i)(?:api[_-]?key|apikey)\s*[:=]\s*[\"']([^\"']{4,})[\"']")),
        ("secret", re.compile(r"(?i)(?:secret|token|password|passwd|pwd)\s*[:=]\s*[\"']([^\"']{4,})[\"']")),
        ("sk_key", re.compile(r"(sk-[A-Za-z0-9_\-]{8,})")),
        ("aws_key", re.compile(r"(AKIA[0-9A-Z]{16})")),
    ]
    skip_ext = (".png", ".jpg", ".jpeg", ".gif", ".svg", ".css", ".woff", ".woff2", ".ico", ".webp", ".map")
    for idx, url in enumerate(js_files[:8] if js_files else []):
        status, data, _ = _recon_http(url, timeout=12, limit=512000,
                                     host_guard=host_guard, allow_private=allow_private)
        if status == 0 or not data:
            continue
        text = data.decode(errors="replace")
        safe = f"{idx:02d}-" + re.sub(r"[^A-Za-z0-9._-]", "_", urlsplit(url).path.rsplit("/", 1)[-1] or "script.js")
        (js_dir / safe).write_text(text, encoding="utf-8")
        routes = {}
        for match in route_re.finditer(text):
            path = match.group(1)
            if path.lower().endswith(skip_ext) or len(path) < 3:
                continue
            if path not in routes:
                routes[path] = text[:match.start()].count("\n") + 1
        secrets = []
        for kind, pattern in secret_patterns:
            for match in pattern.finditer(text):
                value = match.group(1) if match.groups() else match.group(0)
                secrets.append({"kind": kind, "value": value,
                                "line": text[:match.start()].count("\n") + 1})
        analysis.append({
            "file": safe, "url": url,
            "routes": [{"path": p, "line": ln} for p, ln in sorted(routes.items())],
            "secrets": secrets[:20],
        })
    return analysis, tool


def run_recon_job(job, report_dir):
    """Video recon chain: subfinder -> httpx -> gowitness -> waymore ->
    katana -> jsluice -> ffuf -> nuclei. Real binary first when present,
    otherwise a built-in functional equivalent. Writes recon.json after
    every step so the dashboard shows live progress on refresh."""
    report_dir.mkdir(parents=True, exist_ok=True)
    domain = _recon_host_of(job.get("target") or "")
    target_origin = _recon_origin_of(job.get("target") or "")
    log_path = Path(job["log"])
    logfh = open(log_path, "ab")

    def log(message):
        logfh.write((str(message) + "\n").encode(errors="replace"))
        logfh.flush()

    def step_save(name, status, count, note="", tool=None):
        result["steps"][name] = {
            "tool": tool or name,
            "status": status,
            "count": int(count),
            "note": str(note)[:300],
        }
        result["generated_at"] = now()
        (report_dir / "recon.json").write_text(
            json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8"
        )
        job["recon_counts"] = {k: v["count"] for k, v in result["steps"].items()}
        save_job(job)
        log(f"[{name}] {status} count={count} {note}".strip())

    def host_allowed(host):
        """Batas domain target: host itu sendiri atau subdomainnya."""
        host = str(host or "").lower().strip(".")
        return bool(domain) and bool(host) and (host == domain or host.endswith("." + domain))

    # Kebijakan scope adalah opt-in operator untuk target privat; mode legacy
    # hanya boleh menyentuh alamat publik (dicek sebelum job berjalan).
    allow_private = job.get("scope_mode") == "policy"

    # Batas policy (max_requests/max_runtime_sec) ditegakkan selama job
    # berjalan, bukan hanya saat evaluate_action di awal. Request dari biner
    # eksternal tidak bisa dihitung di sini; padanan Python-nya dihitung.
    max_requests, max_runtime = _scope_limits()
    recon_started = time.time()
    recon_requests = 0

    def recon_fetch(url, **kwargs):
        nonlocal recon_requests
        if max_requests and recon_requests >= max_requests:
            return 0, b"", url
        if max_runtime and (time.time() - recon_started) >= max_runtime:
            return 0, b"", url
        recon_requests += 1
        return _recon_http(url, host_guard=host_allowed, allow_private=allow_private, **kwargs)

    def cancel_if_requested():
        reason = None
        if _stop_requested(job["id"]):
            reason = "pengguna"
        elif max_runtime and (time.time() - recon_started) >= max_runtime:
            reason = f"batas runtime scope ({max_runtime}s)"
        elif max_requests and recon_requests >= max_requests:
            reason = f"batas request scope ({max_requests})"
        if reason is None:
            return False
        log(f"=== recon dibatalkan: {reason} ===")
        logfh.close()
        job["exit"] = 1
        job["finished"] = now()
        job["status"] = "cancelled"
        job["report"] = str(report_dir / "recon.json")
        finalize_job_report(job, report_dir, status="cancelled")
        save_job(job)
        return True

    result = {
        "target": domain,
        "generated_at": now(),
        "steps": {},
        "subdomains": [],
        "hosts": [],
        "screenshots": [],
        "archived": [],
        "deleted": [],
        "crawled_urls": [],
        "js_files": [],
        "js_analysis": [],
        "hidden": [],
        "nuclei": {"status": "pending", "findings": []},
    }
    job["recon_report"] = str(report_dir / "recon.json")
    log(f"=== recon {domain} {now()} ===")
    log("chain: " + " -> ".join(name for name, _ in RECON_STEPS))

    hosts = []
    try:
        hosts_set = set()
        nexus_file = DATA_HOME / "nexus" / "attack" / (domain + ".json")
        if nexus_file.is_file():
            try:
                nexus_data = json.loads(nexus_file.read_text(errors="replace"))
                for node in nexus_data.get("nodes") or []:
                    if isinstance(node, dict):
                        value = str(node.get("subdomain") or "").strip().lower().rstrip(".")
                        if value == domain or value.endswith("." + domain):
                            hosts_set.add(value)
            except Exception:
                hosts_set = set()
        bin_sub = _tool_bin("subfinder")
        if hosts_set:
            tool = "nexus attack-surface"
            hosts = sorted(hosts_set)
        elif bin_sub:
            tool = "subfinder"
            _, out = _recon_capture([bin_sub, "-d", domain, "-silent"], timeout=240)
            hosts = sorted({ln.strip().lower().rstrip(".") for ln in out.splitlines()
                            if ln.strip().endswith(domain) and " " not in ln.strip()})
        else:
            tool = "skyX subdomains (subfinder padanan)"
            out_file = report_dir / "subdomains.txt"
            _recon_capture([PYTHON, str(REPO / "main.py"), "subdomains",
                            f"https://{domain}", "-o", str(out_file)], timeout=300)
            if out_file.is_file():
                for line in out_file.read_text(errors="replace").splitlines():
                    value = line.split("\t")[0].strip().lower().rstrip(".")
                    if value.endswith(domain) and " " not in value:
                        hosts.append(value)
            if not hosts:
                _, data, _ = _recon_http(
                    "https://api.hackertarget.com/hostsearch/?q=" + quote(domain, safe=""),
                    timeout=25, limit=1000000)
                for line in data.decode(errors="replace").splitlines():
                    value = line.split(",")[0].strip().lower().rstrip(".")
                    if value.endswith(domain) and " " not in value and "." in value:
                        hosts.append(value)
            if not hosts:
                _, data, _ = _recon_http(
                    "https://crt.sh/?q=" + quote("%25." + domain, safe="") + "&output=json",
                    timeout=25, limit=2000000)
                try:
                    for row in json.loads(data.decode(errors="replace") or "[]"):
                        for name in str(row.get("name_value", "")).splitlines():
                            name = name.strip().lower().rstrip(".")
                            if name.endswith(domain) and " " not in name:
                                hosts.append(name)
                except Exception:
                    pass
            hosts = sorted(set(hosts))
        if domain not in hosts:
            hosts = sorted(set(hosts + [domain]))
        result["subdomains"] = hosts
        sub_count = sum(1 for h in hosts if h != domain)
        step_save("subfinder", "done" if sub_count else "failed", sub_count,
                  f"tool={tool}", tool=tool)
    except Exception as exc:
        step_save("subfinder", "failed", 0, str(exc)[:200])
    if cancel_if_requested():
        return 1

    live = []
    try:
        bin_http = _tool_bin("httpx")
        by_host = {}
        if bin_http:
            tool = "httpx"
            hosts_file = report_dir / "hosts.txt"
            hosts_file.write_text("\n".join(hosts) + "\n", encoding="utf-8")
            _, out = _recon_capture(
                [bin_http, "-l", str(hosts_file), "-silent", "-json",
                 "-status-code", "-title", "-follow-redirects",
                 "-timeout", "5", "-threads", "20"], timeout=300)
            for line in out.splitlines():
                line = line.strip()
                if not line.startswith("{"):
                    continue
                try:
                    row = json.loads(line)
                except Exception:
                    continue
                url = str(row.get("url") or "")
                host = (urlsplit(url).hostname or "").lower()
                if host:
                    by_host[host] = {
                        "host": host, "url": url,
                        "status": int(row.get("status_code") or 0),
                        "title": str(row.get("title") or "")[:160],
                        "live": True,
                    }
            if not by_host:
                # Biner httpx di PATH bisa jadi versi Python yang menolak flag
                # ProjectDiscovery. Jatuh ke probe Python bawaan.
                tool = "python probe (httpx padanan)"
                for host in hosts[:80]:
                    status, data_bytes, final = recon_fetch(f"https://{host}/", timeout=6, limit=8192)
                    if status == 0:
                        status, data_bytes, final = recon_fetch(f"http://{host}/", timeout=6, limit=8192)
                    if status > 0:
                        title_match = re.search(r"<title[^>]*>(.*?)</title>", data_bytes.decode(errors="replace"), re.I | re.S)
                        page_title = re.sub(r"\s+", " ", title_match.group(1)).strip()[:160] if title_match else ""
                        by_host[host] = {"host": host, "url": final or f"https://{host}/",
                                         "status": status, "title": page_title, "live": True}
        else:
            tool = "python probe (httpx padanan)"
            for host in hosts[:80]:
                status, data_bytes, final = recon_fetch(f"https://{host}/", timeout=6, limit=8192)
                if status == 0:
                    status, data_bytes, final = recon_fetch(f"http://{host}/", timeout=6, limit=8192)
                if status > 0:
                    title_match = re.search(r"<title[^>]*>(.*?)</title>", data_bytes.decode(errors="replace"), re.I | re.S)
                    page_title = re.sub(r"\s+", " ", title_match.group(1)).strip()[:160] if title_match else ""
                    by_host[host] = {"host": host, "url": final or f"https://{host}/",
                                     "status": status, "title": page_title, "live": True}
        # Port non-standar pada target harus dipertahankan: probe host di atas
        # hanya memakai hostname, jadi origin target (skema+port) diuji langsung.
        if target_origin:
            status, data_bytes, final = recon_fetch(target_origin + "/", timeout=6, limit=8192)
            if status > 0:
                title_match = re.search(r"<title[^>]*>(.*?)</title>", data_bytes.decode(errors="replace"), re.I | re.S)
                page_title = re.sub(r"\s+", " ", title_match.group(1)).strip()[:160] if title_match else ""
                by_host[domain] = {"host": domain, "url": final or target_origin + "/",
                                   "status": status, "title": page_title, "live": True}
        for host in hosts:
            live.append(by_host.get(host, {"host": host, "url": f"https://{host}/",
                                           "status": 0, "title": "", "live": False}))
        result["hosts"] = live
        step_save("httpx", "done" if live else "failed",
                  sum(1 for h in live if h["live"]), f"tool={tool}", tool=tool)
    except Exception as exc:
        step_save("httpx", "failed", 0, str(exc)[:200])

    live_hosts = [h for h in live if h["live"]
                  and host_allowed((urlsplit(h.get("url") or "").hostname or "").lower())]
    try:
        bin_gw = _tool_bin("gowitness")
        shots = []
        shots_dir = report_dir / "shots"
        shots_dir.mkdir(parents=True, exist_ok=True)
        chromium = (shutil.which("chromium") or shutil.which("chromium-browser")
                    or shutil.which("google-chrome"))
        tool = "chromium headless (gowitness padanan)"
        # Chromium langsung lebih andal di container: gowitness v3 dengan
        # chromium 156 gagal mengambil screenshot (context deadline exceeded)
        # walau navigasinya sukses. Jadi gowitness dicoba setelahnya.
        if chromium:
            for entry in live_hosts[:12]:
                if not host_allowed((urlsplit(entry.get("url") or "").hostname or "").lower()):
                    continue
                safe = re.sub(r"[^A-Za-z0-9._-]", "_", entry["host"]) + ".png"
                dest = shots_dir / safe
                if _chromium_screenshot(chromium, dest, entry["url"]):
                    shots.append({"host": entry["host"], "file": safe})
        if not shots and bin_gw:
            tool = "gowitness"
            in_file = report_dir / "gowitness-input.txt"
            in_file.write_text("\n".join(h["url"] for h in live_hosts[:20]) + "\n", encoding="utf-8")
            # gowitness v3: subcommand scan file; tanpa --chrome-path ia
            # mengunduh Chrome sendiri, jadi pakai chromium yang terpasang.
            gw_cmd = [bin_gw, "scan", "file", "-f", str(in_file), "-t", "10",
                      "-s", str(shots_dir)]
            if chromium:
                gw_cmd += ["--chrome-path", chromium]
            _recon_capture(gw_cmd, timeout=120)
            for f in sorted(shots_dir.iterdir()):
                if not f.is_file() or f.suffix.lower() not in (".png", ".jpg", ".jpeg"):
                    continue
                host = f.stem
                for h in live_hosts:
                    if h["host"] in f.stem or h["host"].replace(".", "_") in f.stem:
                        host = h["host"]
                        break
                shots.append({"host": host, "file": f.name})
        if chromium and not shots and os.environ.get("SKYX_CHROMIUM_NO_SANDBOX") != "1":
            log("[gowitness] tidak ada screenshot: sandbox Chromium tidak tersedia di lingkungan ini? "
                "SKYX_CHROMIUM_NO_SANDBOX=1 hanya untuk container yang terisolasi")
        if not shots and not chromium and not bin_gw:
            raise RuntimeError("chromium dan gowitness tidak ditemukan")
        # Screenshot anomali: outlier visual dibanding median kelompok,
        # plus tag login-like dari judul halaman. Slice kedua dari recon video.
        try:
            import statistics
            titles = {h["host"]: str(h.get("title") or "") for h in live_hosts}
            feats = []
            try:
                from PIL import Image
            except Exception:
                Image = None
            for shot in shots:
                tags = []
                title = titles.get(shot["host"], "")
                if re.search(r"login|log in|sign in|admin|masuk", title, re.I):
                    tags.append("login-like")
                feat = {"shot": shot, "tags": tags, "score": 0.0}
                path = shots_dir / shot["file"]
                feat["size"] = path.stat().st_size if path.is_file() else 0
                if Image is not None and path.is_file():
                    try:
                        img = Image.open(path).convert("RGB").resize((32, 32))
                        pixels = list(img.getdata())
                        feat["mean"] = tuple(sum(c[i] for c in pixels) / len(pixels) for i in range(3))
                        gray = [0.299 * r + 0.587 * g + 0.114 * b for r, g, b in pixels]
                        feat["std"] = statistics.pstdev(gray) if len(gray) > 1 else 0.0
                    except Exception:
                        pass
                feats.append(feat)
            if len(feats) >= 3 and all("mean" in f for f in feats):
                med_mean = [statistics.median([f["mean"][i] for f in feats]) for i in range(3)]
                med_std = statistics.median([f["std"] for f in feats]) or 1.0
                med_size = statistics.median([f["size"] for f in feats]) or 1
                for feat in feats:
                    color_dist = sum(abs(feat["mean"][i] - med_mean[i]) for i in range(3)) / 255.0
                    size_dist = abs(feat["size"] - med_size) / med_size
                    std_dist = abs(feat["std"] - med_std) / med_std
                    feat["score"] = round(color_dist + size_dist + std_dist, 3)
                    if feat["score"] >= 1.6:
                        feat["tags"].append("outlier")
            for feat in feats:
                feat["shot"]["tags"] = feat["tags"]
                feat["shot"]["anomaly_score"] = feat["score"]
                feat["shot"]["anomalous"] = bool(feat["tags"])
        except Exception as exc:
            log(f"[gowitness] anomaly check failed: {exc}")
        result["screenshots"] = shots
        anomalies = sum(1 for s in shots if s.get("anomalous"))
        step_save("gowitness", "done" if shots else "failed", len(shots),
                  f"tool={tool} anomalies={anomalies}", tool=tool)
    except Exception as exc:
        step_save("gowitness", "failed", 0, str(exc)[:200])
    if cancel_if_requested():
        return 1

    archived = []
    try:
        cdx_url = ("https://web.archive.org/cdx/search/cdx?url="
                   + quote(domain + "/*", safe="") + "&output=json&fl=original,statuscode&collapse=urlkey&limit=600")
        _, data, _ = _recon_http(cdx_url, timeout=30, limit=2000000)
        rows = json.loads(data.decode(errors="replace") or "[]")
        seen = set()
        for row in rows[1:] if rows and rows[0] and rows[0][0] == "original" else rows:
            if isinstance(row, (list, tuple)) and row:
                original = str(row[0])
                if original not in seen:
                    seen.add(original)
                    archived.append(original)
        archived = [u for u in archived
                    if host_allowed((urlsplit(u).hostname or "").lower())]
        result["archived"] = archived[:300]
        step_save("waymore", "done", len(archived),
                  "tool=Wayback CDX (waymore padanan)", tool="waymore padanan")
    except Exception as exc:
        step_save("waymore", "failed", 0, str(exc)[:200])
    if cancel_if_requested():
        return 1

    crawled = []
    js_files = []
    try:
        bin_kat = _tool_bin("katana")
        seeds = [h["url"] for h in live_hosts[:3]] or [target_origin + "/" if target_origin else f"https://{domain}/"]
        if bin_kat:
            tool = "katana"
            found = set()
            for seed in seeds:
                _, out = _recon_capture([bin_kat, "-u", seed, "-d", "2",
                                         "-silent", "-timeout", "10"], timeout=180)
                found |= {ln.strip() for ln in out.splitlines() if ln.strip().startswith("http")}
            crawled = sorted(found)
        else:
            tool = "python crawler (katana padanan)"
            seen = set()
            queue = [(u, 0) for u in seeds]
            while queue and len(seen) < 60:
                url, depth = queue.pop(0)
                if url in seen:
                    continue
                seen.add(url)
                status, data, final = recon_fetch(url, timeout=6)
                if status == 0:
                    continue
                crawled.append(final or url)
                if depth >= 2:
                    continue
                text = data.decode(errors="replace")
                for match in re.findall(r'(?:href|src)\s*=\s*"([^"]+)"', text):
                    nxt = urllib.parse.urljoin(url, match).split("#")[0]
                    parsed = urlsplit(nxt)
                    host = (parsed.hostname or "").lower()
                    if parsed.scheme in ("http", "https") and (host == domain or host.endswith("." + domain)):
                        if nxt not in seen:
                            queue.append((nxt, depth + 1))
            crawled = sorted(set(crawled))
        crawled = [u for u in crawled if host_allowed((urlsplit(u).hostname or "").lower())]
        js_files = sorted(
            {u for u in crawled if urlsplit(u).path.lower().endswith(".js")}
            | {u for u in archived if urlsplit(u).path.lower().endswith(".js")}
        )
        result["crawled_urls"] = crawled[:300]
        result["js_files"] = js_files
        step_save("katana", "done" if crawled else "failed", len(crawled),
                  f"tool={tool}", tool=tool)
    except Exception as exc:
        step_save("katana", "failed", 0, str(exc)[:200])
    if cancel_if_requested():
        return 1

    crawled_paths = {urlsplit(u).path for u in crawled}
    candidates = [u for u in archived if urlsplit(u).path not in crawled_paths][:80]
    deleted = []
    if candidates:
        def _live_status(u):
            return recon_fetch(u, timeout=6, limit=65536)[0]
        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
            for url, status in zip(candidates, pool.map(_live_status, candidates)):
                if status in (404, 410):
                    deleted.append(url)
    result["deleted"] = deleted
    result["archived_not_crawled"] = [u for u in candidates if u not in deleted]
    if "waymore" in result["steps"]:
        result["steps"]["waymore"]["note"] = ("tool=Wayback CDX (waymore padanan) "
            f"archived={len(archived)} verified_deleted={len(deleted)}/{len(candidates)}")
        job["recon_counts"] = {k: v["count"] for k, v in result["steps"].items()}
        save_job(job)
        (report_dir / "recon.json").write_text(
            json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8")

    try:
        analysis, tool = analyze_js_files(js_files, report_dir,
                                         host_guard=host_allowed, allow_private=allow_private)
        result["js_analysis"] = analysis
        total_routes = sum(len(a["routes"]) for a in analysis)
        total_secrets = sum(len(a["secrets"]) for a in analysis)
        if not js_files:
            # tidak ada JS untuk dianalisis bukan kegagalan: langkah selesai kosong
            step_save("jsluice", "done", 0, f"tool={tool} files=0 (tidak ada file JS)", tool=tool)
        else:
            step_save("jsluice", "done" if analysis else "failed", total_routes,
                      f"tool={tool} files={len(analysis)}/{len(js_files[:8])} "
                      f"routes={total_routes} secrets={total_secrets}", tool=tool)
    except Exception as exc:
        step_save("jsluice", "failed", 0, str(exc)[:200])

    try:
        bin_ffuf = _tool_bin("ffuf")
        hidden = []
        if not bin_ffuf:
            raise RuntimeError("ffuf belum terinstal")
        words_file = report_dir / "words.txt"
        words_file.write_text("\n".join(RECON_WORDS) + "\n", encoding="utf-8")
        for entry in live_hosts[:3]:
            root = entry["url"].rstrip("/") + "/"
            baseline = _recon_baseline(root, host_guard=host_allowed, allow_private=allow_private)
            out_file = report_dir / ("ffuf-" + re.sub(r"[^A-Za-z0-9._-]", "_", entry["host"]) + ".json")
            _recon_capture([bin_ffuf, "-u", root + "FUZZ", "-w", str(words_file),
                            "-s", "-mc", "all", "-fc", "404", "-ac", "-t", "20",
                            "-timeout", "5", "-of", "json", "-o", str(out_file)], timeout=180)
            if out_file.is_file():
                try:
                    payload = json.loads(out_file.read_text(errors="replace"))
                    rows = [r for r in (payload.get("results") or [])
                            if not _recon_is_baseline(r, baseline)]
                    def _not_baseline_title(row):
                        url = str(row.get("url") or "")
                        if not url or not baseline.get("title"):
                            return bool(url)
                        st, data, _fin = recon_fetch(url, timeout=6, limit=65536)
                        return not (st == baseline["status"] and _recon_title(data) == baseline["title"])
                    rows = rows[:120]
                    if rows:
                        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
                            oks = list(pool.map(_not_baseline_title, rows))
                    else:
                        oks = []
                    for row, ok in zip(rows, oks):
                        if ok:
                            hidden.append({"url": str(row.get("url") or ""),
                                           "status": int(row.get("status") or 0),
                                           "host": entry["host"]})
                except Exception:
                    pass
        result["hidden"] = hidden
        if not live_hosts:
            step_save("ffuf", "failed", 0, "tool=ffuf no live hosts")
        else:
            step_save("ffuf", "done", len(hidden), "tool=ffuf")
    except Exception as exc:
        step_save("ffuf", "failed", 0, str(exc)[:200])
    if cancel_if_requested():
        return 1

    try:
        bin_nuc = _tool_bin("nuclei")
        if not bin_nuc:
            result["nuclei"] = {"status": "missing", "findings": []}
            step_save("nuclei", "missing", 0, "nuclei belum terinstal", tool="nuclei")
        else:
            out_file = report_dir / "nuclei.jsonl"
            root = (str(live_hosts[0].get("url") or "") if live_hosts else "")
            if not root:
                root = target_origin + "/" if target_origin else f"https://{domain}/"
            _recon_capture([bin_nuc, "-u", root, "-jsonl", "-silent", "-timeout", "5",
                            "-c", "10", "-o", str(out_file)], timeout=900)
            findings = []
            if out_file.is_file():
                for line in out_file.read_text(errors="replace").splitlines():
                    try:
                        row = json.loads(line)
                    except Exception:
                        continue
                    info = row.get("info") if isinstance(row.get("info"), dict) else {}
                    findings.append({
                        "template": str(row.get("template-id") or info.get("name") or "nuclei"),
                        "name": str(info.get("name") or row.get("template-id") or ""),
                        "severity": str(info.get("severity") or "info").lower(),
                        "host": str(row.get("host") or domain),
                        "matched": str(row.get("matched-at") or ""),
                    })
            result["nuclei"] = {"status": "done", "findings": findings[:100]}
            step_save("nuclei", "done", len(findings), "tool=nuclei")
    except Exception as exc:
        result["nuclei"] = {"status": "failed", "findings": []}
        step_save("nuclei", "failed", 0, str(exc)[:200])
    if cancel_if_requested():
        return 1

    # Fase patch skyXSS⁵: peran refleksi payload hidup di dalam recon.
    # Engine meng-approve daftar (SecCollection terpilih via resolve_key
    # dengan containment di modul seccollection, atau path manual yang
    # sudah divalidasi server), lalu execute_payload_reflection membaca
    # isinya dan menginject tiap baris sebagai parameter q ke host live
    # pertama hasil recon. Tanpa daftar, fase dilewati (skipped) dan
    # perilaku recon lama tidak berubah.
    if _stop_requested(job["id"]):
        result["skyxss_patch"] = {"status": "skipped", "tested": 0, "reflected": [],
                                  "errors": 0, "wordlist": "", "source": "",
                                  "target": "", "report": None}
        step_save("skyxss_patch", "skipped", 0, "pembatalan diminta sebelum fase patch",
                  tool="skyXSS patch (payload reflection)")
    elif job.get("wordlist") or job.get("seccollect"):
        patch_target = ""
        try:
            if live_hosts:
                patch_target = str(live_hosts[0].get("url") or "")
        except Exception:
            patch_target = ""
        if not patch_target.startswith(("http://", "https://")):
            raw_target = str(job.get("target") or "")
            patch_target = raw_target if raw_target.startswith(("http://", "https://")) else f"https://{domain}/"
        log(f"[skyxss-patch] mulai target={patch_target}")
        patch_result, patch_status = execute_payload_reflection(
            job, report_dir, log, target=patch_target, phase="skyXSS patch")
        patch_reflected = patch_result.get("reflected") or []
        job["payload_tested"] = int(patch_result.get("tested") or 0)
        job["payload_reflected"] = len(patch_reflected)
        job["skyxss_patch_report"] = str(report_dir / "skyxss-patch.json")
        result["skyxss_patch"] = {
            "status": patch_status,
            "tested": int(patch_result.get("tested") or 0),
            "reflected": patch_reflected,
            "errors": int(patch_result.get("errors") or 0),
            "wordlist": str(patch_result.get("wordlist") or ""),
            "source": str(patch_result.get("source") or ""),
            "target": patch_target,
            "endpoint_reflects_canary": bool(patch_result.get("endpoint_reflects_canary")),
            "baseline_status": patch_result.get("baseline_status"),
            "baseline_bytes": patch_result.get("baseline_bytes"),
            "report": "skyxss-patch.json",
        }
        kind_counts = {}
        for finding in patch_reflected:
            k = str(finding.get("kind") or "reflection")
            kind_counts[k] = kind_counts.get(k, 0) + 1
        kinds_str = ",".join(f"{k}={v}" for k, v in sorted(kind_counts.items())) or "-"
        step_save("skyxss_patch", patch_status, len(patch_reflected),
                  f"tested={patch_result.get('tested')} errors={patch_result.get('errors')} "
                  f"canary={'yes' if patch_result.get('endpoint_reflects_canary') else 'no'} "
                  f"kinds={kinds_str} source={patch_result.get('source')} "
                  f"file={Path(str(patch_result.get('wordlist') or '')).name}",
                  tool="skyXSS patch (payload reflection)")
        if patch_status == "cancelled":
            log("=== recon dibatalkan pada fase patch skyXSS⁵ ===")
            logfh.close()
            job["exit"] = 1
            job["finished"] = now()
            job["status"] = "cancelled"
            job["report"] = str(report_dir / "recon.json")
            finalize_job_report(job, report_dir, status="cancelled")
            save_job(job)
            return 1
    else:
        result["skyxss_patch"] = {"status": "skipped", "tested": 0, "reflected": [],
                                  "errors": 0, "wordlist": "", "source": "",
                                  "target": "", "report": None}
        step_save("skyxss_patch", "skipped", 0, "tidak ada daftar SecCollection/manual yang dipilih",
                  tool="skyXSS patch (payload reflection)")

    log("=== recon selesai ===")
    if cancel_if_requested():
        return 1
    logfh.close()
    job["exit"] = 0
    job["finished"] = now()
    job["status"] = "done"
    job["report"] = str(report_dir / "recon.json")
    job["error"] = None
    finalize_job_report(job, report_dir, status="done")
    save_job(job)
    return 0


def _stop_requested(job_id):
    try:
        return job_path(job_id).with_suffix(".stop").is_file()
    except Exception:
        return False


def run_cve_2026_32746_job(job, report_dir):
    """Deteksi CVE-2026-32746 (telnetd GNU inetutils <= 2.7) tanpa eksploitasi.

    Advisory resmi: handler LINEMODE SLC (Set Local Characters) di
    telnetd/slc.c menulis triplet suboption ke buffer statis 108 byte
    tanpa pemeriksaan penuh; triplet dengan nomor fungsi di atas NSLC
    (18) tetap ditulis (~3 byte per triplet) sehingga setelah ~36
    triplet buffer meluap. Detektor ini membandingkan dua koneksi baru:
    baseline berisi suboption SLC jinak (fungsi <= 18) harus tetap hidup,
    lalu probe berisi 60 triplet di luar rentang. Bila koneksi probe
    putus/reset sedangkan baseline tetap hidup, target diklasifikasikan
    likely-vulnerable; bila probe tetap hidup, not-confirmed. Tidak ada
    payload, worm, rootkit, atau persistensi apa pun yang dikirim.
    """
    report_dir.mkdir(parents=True, exist_ok=True)
    logfh = open(job["log"], "ab")

    def log(line):
        logfh.write((line + "\n").encode(errors="replace"))
        logfh.flush()

    def finish(status, result, error=None):
        job["status"] = status
        job["finished"] = now()
        job["exit"] = 0 if status == "done" else 1
        job["cve_2026_32746"] = result.get("verdict")
        if error:
            job["error"] = str(error)[:500]
        finalize_job_report(job, report_dir, status=status)
        save_job(job)
        logfh.close()
        return 0 if status == "done" else 1

    raw_target = str(job.get("target") or "").strip()
    host = (urlsplit(raw_target if "://" in raw_target else "https://" + raw_target).hostname or "").strip().lower()
    try:
        port = int(job.get("telnet_port") or 0)
    except Exception:
        port = 0
    if not (1 <= port <= 65535):
        port = 0
    if not port:
        # Job lama tanpa telnet_port: hormati host:port polos atau telnet://host:port;
        # untuk URL http(s) tetap pakai port telnet default 23.
        parsed = urlsplit(raw_target if "://" in raw_target else "//" + raw_target)
        if "://" not in raw_target or parsed.scheme in ("telnet", "tcp"):
            port = parsed.port or 23
        else:
            port = 23
    result = {
        "cve": "CVE-2026-32746",
        "product": "GNU inetutils telnetd <= 2.7 (LINEMODE SLC out-of-bounds write)",
        "target": raw_target,
        "host": host,
        "port": port,
        "verdict": "inconclusive",
        "baseline": None,
        "probe": None,
        "banner_hex": "",
    }
    report_path = report_dir / "cve-2026-32746.json"

    def write_report():
        report_path.write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8")

    if not host:
        log("[cve-2026-32746] ERROR target host tidak dapat ditentukan")
        write_report()
        return finish("failed", result, "target host tidak dapat ditentukan")

    IAC, SB, SE, LINEMODE, LM_SLC = 255, 250, 240, 34, 2

    def slc_suboption(triplets):
        body = bytes([IAC, SB, LINEMODE, LM_SLC])
        for func, flag, value in triplets:
            body += bytes([func & 0xFF, flag & 0xFF, value & 0xFF])
        return body + bytes([IAC, SE])

    def interact(payload):
        """Satu koneksi telnet baru; kembalikan (outcome, banner)."""
        try:
            sock = socket.create_connection((host, port), timeout=5)
        except ConnectionRefusedError:
            return "refused", b""
        except socket.timeout:
            return "timeout", b""
        except OSError as exc:
            return "error:" + str(exc)[:60], b""
        banner = b""
        try:
            sock.settimeout(2)
            try:
                banner = sock.recv(4096) or b""
            except socket.timeout:
                banner = b""
            except (ConnectionResetError, BrokenPipeError):
                return "reset", banner
            if payload is not None:
                sock.sendall(payload)
            sock.settimeout(3)
            try:
                data = sock.recv(4096)
                outcome = "alive-data" if data else "closed"
            except socket.timeout:
                outcome = "alive"
            except (ConnectionResetError, BrokenPipeError):
                outcome = "reset"
            except OSError as exc:
                outcome = "error:" + str(exc)[:60]
            return outcome, banner
        except (ConnectionResetError, BrokenPipeError):
            return "reset", banner
        except OSError as exc:
            return "error:" + str(exc)[:60], banner
        finally:
            try:
                sock.close()
            except Exception:
                pass

    log(f"[*] cve-2026-32746 check start target={host}:{port}")
    benign = slc_suboption([(1, 1, 0), (2, 1, 0), (3, 1, 0)])
    baseline, banner = interact(benign)
    result["baseline"] = baseline
    result["banner_hex"] = banner[:64].hex()
    log(f"[*] telnetd-check baseline={baseline} banner_bytes={len(banner)}")
    if baseline == "refused":
        result["verdict"] = "not-exposed"
        log(f"[*] cve-2026-32746 verdict=not-exposed (port {port} tertutup/ditolak)")
        write_report()
        job["report"] = str(report_path)
        return finish("done", result)
    if baseline == "timeout":
        result["verdict"] = "inconclusive"
        log("[*] cve-2026-32746 verdict=inconclusive (koneksi baseline timeout)")
        write_report()
        job["report"] = str(report_path)
        return finish("done", result)

    probe_payload = slc_suboption([(100 + i, 0, 0) for i in range(60)])
    probe, _ = interact(probe_payload)
    result["probe"] = probe
    log(f"[*] telnetd-check probe={probe}")
    if baseline in ("alive", "alive-data") and probe in ("reset", "closed"):
        result["verdict"] = "likely-vulnerable"
        log("[*] cve-2026-32746 verdict=likely-vulnerable (probe SLC memutus koneksi, baseline tetap hidup)")
    elif probe in ("alive", "alive-data"):
        result["verdict"] = "not-confirmed"
        log("[*] cve-2026-32746 verdict=not-confirmed (probe SLC tidak memutus koneksi)")
    else:
        result["verdict"] = "inconclusive"
        log(f"[*] cve-2026-32746 verdict=inconclusive (baseline={baseline} probe={probe})")
    log(f"[cve-2026-32746] Complete verdict={result['verdict']}")
    write_report()
    job["report"] = str(report_path)
    return finish("done", result)


def _read_lines_bounded(path, limit=500, max_line=4096):
    """Baca maks `limit` baris non-kosong, tiap baris maks `max_line` karakter.

    Baris yang lebih panjang dipotong dan sisanya dibuang, sehingga berkas
    raksasa (atau satu baris raksasa) tidak pernah dimuat utuh ke memori.
    """
    lines = []
    with open(path, encoding="utf-8", errors="replace") as fh:
        while len(lines) < limit:
            raw = fh.readline(max_line + 1)
            if not raw:
                break
            if len(raw) == max_line + 1 and not raw.endswith("\n"):
                # Buang sisa baris yang kepanjangan tanpa menyimpannya.
                while True:
                    chunk = fh.readline(65536)
                    if not chunk or chunk.endswith("\n"):
                        break
            text = raw.rstrip("\r\n")[:max_line]
            if text.strip():
                lines.append(text)
    return lines


def execute_payload_reflection(job, report_dir, log, target=None, phase="skyXSS patch"):
    """Inti injeksi refleksi fase patch skyXSS⁵ (recon).

    Daftar di-approve engine sebelum dipakai: dari job["wordlist"] bila
    berkasnya ada, atau dari job["seccollect"] (format grup|relpath)
    lewat modul seccollection yang memeriksa containment di dalam folder
    SecCollection. Tiap baris (maks 500) dikirim sebagai nilai parameter
    q ke target secara konkuren; baris log memakai kata kunci yang dibaca
    classifier UI (EXPLOIT/ERROR/Complete). Mengembalikan (result,
    status) dengan status done/cancelled/failed dan menulis
    skyxss-patch.json ke report_dir.
    """
    from concurrent.futures import ThreadPoolExecutor, as_completed
    from urllib.parse import quote as urlquote

    import seccollection

    target = str(target or job.get("target") or "")
    wordlist = str(job.get("wordlist") or "")
    source = "manual"
    if (not wordlist or not Path(wordlist).is_file()) and job.get("seccollect"):
        resolved = seccollection.resolve_key(str(job["seccollect"]))
        if resolved is not None:
            wordlist = str(resolved)
            source = "seccollection"
        else:
            source = "seccollection-invalid"
    report_dir.mkdir(parents=True, exist_ok=True)
    report = report_dir / "skyxss-patch.json"
    result = {"target": target, "wordlist": wordlist, "source": source, "phase": phase,
              "tested": 0, "reflected": [], "errors": 0}
    threads = max(1, min(20, int(job.get("threads") or 10)))

    def fail(message):
        result["ok"] = False
        result["cancelled"] = False
        result["error"] = str(message)[:300]
        report.write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8")
        log(f"[{phase}] ERROR {message}")
        return result, "failed"

    if wordlist:
        allowed_wordlist = wordlist_allowed_path(wordlist)
        if allowed_wordlist is None:
            return fail(f"{phase}: wordlist di luar folder yang diizinkan")
        wordlist = allowed_wordlist

    try:
        lines = _read_lines_bounded(wordlist)
    except Exception as exc:
        return fail(f"{phase}: {exc}")
    # Batas dari scope policy: jumlah payload dibatasi supaya request yang
    # dikirim tidak melebihi max_requests (baseline + canary ikut dihitung),
    # dan runtime dipantau di loop di bawah.
    max_requests, max_runtime = _scope_limits()
    runtime_started = time.time()
    if max_requests and len(lines) > max_requests:
        # Baseline + canary juga memakai jatah request.
        lines = lines[:max(0, max_requests - 2)]
    if not lines:
        return fail(f"{phase}: daftar kosong atau tidak disetujui (source={source})")
    log(f"[*] {phase} approve source={source} file={Path(wordlist).name} payloads={len(lines)} threads={threads} target={target}")

    def fetch(url):
        req = urllib.request.Request(url, headers={"User-Agent": "racoon-skyX/1.0"})
        started = time.time()
        try:
            with urllib.request.urlopen(req, timeout=8) as resp:
                return resp.status, resp.read(262144).decode("utf-8", "replace"), time.time() - started
        except urllib.error.HTTPError as exc:
            try:
                body = exc.read(262144).decode("utf-8", "replace")
            except Exception:
                body = ""
            return exc.code, body, time.time() - started

    try:
        base_status, base_body, _base_elapsed = fetch(target)
    except Exception:
        base_status, base_body = 0, ""
    sep = "&" if "?" in target else "?"

    # Kenali kelas deteksi per payload, bukan hanya refleksi: daftar
    # SecCollection berisi XSS (refleksi), SQLi (error DB / delay),
    # LFI-traversal (isi berkas), dll. Canary q unik menunjukkan apakah
    # endpoint sama sekali memantulkan parameter, agar hasil 0 temuan
    # bisa dibedakan antara "endpoint tidak reflektif" dan "payload
    # tidak mempan" di laporan.
    canary_token = f"skyxcanary{int(time.time() * 1000)}"
    try:
        _cs, canary_body, _ce = fetch(target + sep + "q=" + urlquote(canary_token, safe=""))
        canary_reflected = canary_token in canary_body
    except Exception:
        canary_reflected = False
    result["endpoint_reflects_canary"] = canary_reflected
    result["baseline_bytes"] = len(base_body)
    log(f"[*] baseline status={base_status} bytes={len(base_body)} canary_reflected={'yes' if canary_reflected else 'no'}")

    db_error_re = re.compile(
        r"(?i)(you have an error in your sql syntax|mysql_fetch|mysql_num_rows|mysql_num|"
        r"SQLSTATE|psycopg2|sqlite3\.OperationalError|ORA-\d{5}|Microsoft OLE DB|"
        r"ODBC[^\n]{0,40}Driver|unclosed quotation mark|syntax error near|"
        r"pg_query\(\)|supplied argument is not a valid MySQL|"
        r"Warning:[^\n]{0,60}mysql|Fatal error:[^\n]{0,80}(mysql|postgres|sqlite|sql))")
    delay_re = re.compile(r"(?i)(sleep\s*\(|benchmark\s*\(|waitfor\s+delay|pg_sleep\s*\()")
    passwd_re = re.compile(r"root:[^:\n]*:0:0:")

    def classify(payload, body, elapsed):
        text = body or ""
        if payload and payload in text:
            return "reflection"
        if passwd_re.search(text):
            return "file-disclosure"
        if delay_re.search(payload or "") and elapsed >= 4.0:
            return "time-based"
        if db_error_re.search(text) and not db_error_re.search(base_body or ""):
            return "error-based"
        return None

    def probe(payload):
        url = target + sep + "q=" + urlquote(payload, safe="")
        try:
            status, body, elapsed = fetch(url)
            return payload, url, status, classify(payload, body, elapsed), None, elapsed
        except Exception as exc:
            return payload, url, 0, None, str(exc)[:160], 0.0

    done_count = 0
    cancelled = False
    try:
        with ThreadPoolExecutor(max_workers=threads) as pool:
            futures = {pool.submit(probe, p): p for p in lines}
            for fut in as_completed(futures):
                if max_runtime and (time.time() - runtime_started) >= max_runtime:
                    cancelled = True
                    for f in futures:
                        f.cancel()
                    pool.shutdown(wait=False, cancel_futures=True)
                    log(f"[{phase}] berhenti: batas runtime scope ({max_runtime}s) tercapai")
                    break
                if _stop_requested(job["id"]):
                    cancelled = True
                    for f in futures:
                        f.cancel()
                    pool.shutdown(wait=False, cancel_futures=True)
                    log(f"[{phase}] berhenti: dibatalkan pengguna (cancelled)")
                    break
                payload, url, status, kind, err, elapsed = fut.result()
                done_count += 1
                if err:
                    result["errors"] += 1
                    log(f"[{phase}] ERROR {url[:140]}: {err}")
                else:
                    result["tested"] += 1
                    if kind:
                        result["reflected"].append({"payload": payload[:200], "url": url[:300],
                                                    "status": status, "kind": kind,
                                                    "elapsed": round(float(elapsed or 0), 2)})
                        log(f"[EXPLOIT] {kind} payload={payload[:120]}")
                if done_count % 10 == 0:
                    log(f"[*] {phase} progress {done_count}/{len(lines)} reflected={len(result['reflected'])} errors={result['errors']}")
    except Exception as exc:
        return fail(f"{phase}: {exc}")
    result["ok"] = not cancelled
    result["cancelled"] = cancelled
    result["baseline_status"] = base_status
    report.write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8")
    if cancelled:
        log(f"[{phase}] berhenti (cancelled) tested={result['tested']} reflected={len(result['reflected'])} errors={result['errors']}")
    else:
        log(f"[{phase}] Complete tested={result['tested']} reflected={len(result['reflected'])} errors={result['errors']}")
    return result, ("cancelled" if cancelled else "done")


def _skill_json_bytes(value):
    return (json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")) or "").encode("utf-8")


def _validate_skill_job(job):
    skill = job.get("skill")
    if not isinstance(skill, dict):
        raise RuntimeError("job skill tidak valid: field skill harus object")
    name = skill.get("name")
    if not isinstance(name, str) or not re.fullmatch(r"[a-z0-9][a-z0-9._-]{1,63}", name.strip()):
        raise RuntimeError("nama skill tidak valid")
    name = name.strip()

    task = skill.get("task")
    if not isinstance(task, str) or not task.strip() or len(task.strip()) > SKILL_MAX_TASK_CHARS:
        raise RuntimeError("tugas skill wajib diisi dan maksimal 8000 karakter")

    runtime = str(skill.get("runtime") or "dry-run").strip().lower()
    if runtime not in ("dry-run", "openai"):
        raise RuntimeError("runtime skill tidak valid")

    try:
        timeout = int(skill.get("timeout", 300))
    except (TypeError, ValueError):
        raise RuntimeError("timeout skill tidak valid")
    if not (SKILL_MIN_TIMEOUT <= timeout <= SKILL_MAX_TIMEOUT):
        raise RuntimeError("timeout skill harus 10-900 detik")

    args = skill.get("args") or {}
    if isinstance(args, str):
        args = json.loads(args) if args.strip() else {}
    if not isinstance(args, dict):
        raise RuntimeError("args skill harus JSON object")
    if len(_skill_json_bytes(args)) > SKILL_MAX_ARGS_BYTES:
        raise RuntimeError("args skill maksimal 16384 byte")

    tools = skill.get("tools") or []
    if isinstance(tools, str):
        tools = json.loads(tools) if tools.strip() else []
    if not isinstance(tools, list) or tools:
        raise RuntimeError("mode skill tanpa tool tidak menerima tools non-empty")

    return name, task.strip(), runtime, timeout, args


def _resolve_skill_dir(name):
    for root in SKILL_ROOTS:
        try:
            root_real = root.resolve()
        except OSError:
            continue
        if not root_real.is_dir():
            continue
        candidate = (root_real / name).resolve()
        if candidate == root_real or root_real not in candidate.parents:
            continue
        if (candidate / "SKILL.md").is_file():
            return candidate
    raise RuntimeError(f"skill '{name}' tidak ditemukan di SKILL_ROOTS")


def _collect_skill_files(skill_dir):
    files = []
    total = 0

    def add(relative, content):
        nonlocal total
        raw = content.encode("utf-8")
        files.append({
            "path": relative,
            "bytes": len(raw),
            "sha256": hashlib.sha256(raw).hexdigest(),
            "content": content,
        })
        total += len(raw)

    skill_md = skill_dir / "SKILL.md"
    if not skill_md.is_file():
        raise RuntimeError("SKILL.md tidak ditemukan")
    add("SKILL.md", skill_md.read_text(encoding="utf-8", errors="replace")[:SKILL_MAX_FILE_BYTES])

    references = skill_dir / "references"
    if references.is_dir():
        for path in sorted(references.rglob("*")):
            if not path.is_file():
                continue
            if path.suffix.lower() not in {".md", ".txt", ".json", ".yaml", ".yml"}:
                continue
            if path.stat().st_size > SKILL_MAX_FILE_BYTES:
                continue
            relative = path.relative_to(skill_dir).as_posix()
            content = path.read_text(encoding="utf-8", errors="replace")[:SKILL_MAX_FILE_BYTES]
            if total + len(content.encode("utf-8")) > SKILL_MAX_TOTAL_BYTES:
                break
            add(relative, content)
    return files


def _build_skill_prompt(name, task, args, files):
    lines = [
        "You are running a skyX skill job. TOOLS ARE DISABLED.",
        "Do not call tools, run commands, edit files, or access the network.",
        "Follow the skill below as the operating procedure. If a step requires a tool, mark it blocked and produce the best no-tool deliverable.",
        "",
        f"Skill: {name}",
        f"Task: {task}",
        "Input JSON: " + json.dumps(args, ensure_ascii=False, sort_keys=True, separators=(",", ":")),
        "",
        "BEGIN SKILL FILES",
    ]
    for item in files:
        lines.append(f"### FILE: {item['path']} (sha256 {item['sha256']})")
        lines.append(item["content"].rstrip())
        lines.append("--- END FILE ---")
    lines.extend([
        "END SKILL FILES",
        "",
        "Return a final report with sections: Status, Deliverables, Blocked/Required Tools, Notes.",
    ])
    return "\n".join(lines)


def _run_skill_openai(prompt, model, timeout, log):
    base = str(SETTINGS.get("skill_openai_base_url")
               or os.environ.get("SKYX_OPENAI_BASE_URL")
               or "http://127.0.0.1:20128/v1").rstrip("/")
    key = str(SETTINGS.get("skill_openai_key")
              or os.environ.get("SKYX_OPENAI_KEY")
              or "")
    if not key:
        raise RuntimeError("runtime openai butuh skill_openai_key (atau SKYX_OPENAI_KEY)")
    if not model:
        model = str(SETTINGS.get("skill_openai_model")
                    or os.environ.get("SKYX_OPENAI_MODEL")
                    or "9router/Assistent-Sky")
    url = base + "/chat/completions"
    payload = {
        "model": model,
        "messages": [
            {"role": "system", "content": "You are a skill runner with tools disabled. Follow the skill text and return a final report."},
            {"role": "user", "content": prompt},
        ],
        "temperature": 0.2,
        "max_tokens": 4000,
    }
    request = urllib.request.Request(
        url,
        data=json.dumps(payload, ensure_ascii=False).encode("utf-8"),
        headers={
            "Content-Type": "application/json",
            "Authorization": "Bearer " + key,
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            raw = response.read(2_000_000)
    except urllib.error.HTTPError as exc:
        body = exc.read(4096).decode("utf-8", "replace")
        raise RuntimeError(f"openai HTTP {exc.code}: {body[:500]}") from None
    data = json.loads(raw.decode("utf-8", "replace"))
    choices = data.get("choices") or []
    if not choices:
        raise RuntimeError("respons openai tanpa choices")
    content = (choices[0].get("message") or {}).get("content")
    if not isinstance(content, str) or not content.strip():
        raise RuntimeError("respons openai kosong")
    log(f"[skill] openai model={model} bytes={len(raw)}")
    return content


def _run_skill_dry_run(name, task, files):
    return (
        f"[dry-run] skill={name} runtime=dry-run tools=0\n"
        f"Task: {task}\n"
        f"Skill files: {len(files)} ({sum(item['bytes'] for item in files)} bytes)\n"
        "No model call was made. Set runtime=openai with skill_openai_key to execute the skill text."
    )


def run_skill_job(job, report_dir):
    """Jalankan satu skill tanpa tool. Mode ini membaca SKILL.md + references,
    membuat prompt, lalu memanggil runtime dry-run/openai. Tools selalu kosong.
    """
    report_dir.mkdir(parents=True, exist_ok=True)
    logfh = open(job["log"], "ab")

    def log(line):
        logfh.write((line + "\n").encode(errors="replace"))
        logfh.flush()

    started_perf = time.time()

    def finish(status, output="", error=None, files=None, prompt=None, model=None):
        files = files or []
        prompt = prompt or ""
        duration = round(time.time() - started_perf, 2)
        result = {
            "tool": "skyX-skill",
            "skill": (job.get("skill") or {}).get("name"),
            "runtime": (job.get("skill") or {}).get("runtime"),
            "timeout": (job.get("skill") or {}).get("timeout"),
            "tools": [],
            "status": status,
            "output": output,
            "error": error,
            "started": job.get("started"),
            "finished": now(),
            "duration_s": duration,
            "model": model,
            "skill_files": [{"path": item["path"], "bytes": item["bytes"], "sha256": item["sha256"]} for item in files],
            "prompt_sha256": hashlib.sha256(prompt.encode("utf-8")).hexdigest() if prompt else None,
            "prompt_path": str(report_dir / "prompt.md") if prompt else None,
            "note": "tools disabled; no tool calls were available",
        }
        report_path = report_dir / "skill-report.json"
        report_path.write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8")
        md_path = report_dir / "skill-report.md"
        md_path.write_text(
            f"# Skill job {job['id']}\n\n"
            f"- Skill: `{result['skill']}`\n"
            f"- Runtime: `{result['runtime']}`\n"
            f"- Tools: `[]`\n"
            f"- Status: `{status}`\n\n"
            f"## Output\n\n```\n{str(output)[:20000]}\n```\n",
            encoding="utf-8",
        )
        job["status"] = status
        job["finished"] = now()
        job["exit"] = 0 if status == "done" else 1
        job["report"] = str(report_path)
        job["report_json"] = str(report_path)
        job["report_markdown"] = str(md_path)
        job["error"] = str(error)[:500] if error else None
        save_job(job)
        logfh.close()
        return 0 if status == "done" else 1

    try:
        name, task, runtime, timeout, args = _validate_skill_job(job)
        skill_dir = _resolve_skill_dir(name)
        files = _collect_skill_files(skill_dir)
        prompt = _build_skill_prompt(name, task, args, files)
        (report_dir / "prompt.md").write_text(prompt, encoding="utf-8")
        log(f"[*] skill={name} runtime={runtime} files={len(files)} timeout={timeout}s")

        if _stop_requested(job["id"]):
            return finish("cancelled", error="dibatalkan oleh pengguna", files=files, prompt=prompt)

        if runtime == "dry-run":
            output = _run_skill_dry_run(name, task, files)
            return finish("done", output=output, files=files, prompt=prompt)

        model = str(job.get("model") or SETTINGS.get("skill_openai_model") or "")
        result = {}

        def call_openai():
            try:
                result["output"] = _run_skill_openai(prompt, model, timeout, log)
            except Exception as exc:
                result["error"] = str(exc)

        worker = threading.Thread(target=call_openai, daemon=True)
        worker.start()
        while worker.is_alive():
            if _stop_requested(job["id"]):
                worker.join(timeout=3)
                suffix = " (request masih berjalan)" if worker.is_alive() else ""
                return finish(
                    "cancelled",
                    error="dibatalkan oleh pengguna" + suffix,
                    files=files,
                    prompt=prompt,
                    model=model or None,
                )
            worker.join(timeout=0.5)

        if result.get("error"):
            return finish("failed", error=result["error"], files=files, prompt=prompt, model=model or None)
        return finish("done", output=result.get("output", ""), files=files, prompt=prompt, model=model or None)
    except Exception as exc:
        return finish("failed", error=str(exc))


def _scope_target_for(job):
    if job.get("command") == "skill":
        skill_tools = (job.get("skill") or {}).get("tools") or []
        return "" if not skill_tools else str(job.get("target") or "")
    return str(job.get("target") or "")


def _scope_tool_for(job):
    if job.get("command") == "skill":
        tools = (job.get("skill") or {}).get("tools") or []
        return str(tools[0]) if tools else "none"
    return str(job.get("tool") or job.get("command") or "")


def _scope_action_for(job):
    if job.get("command") == "skill":
        tools = (job.get("skill") or {}).get("tools") or []
        return "skill_no_tools" if not tools else "tool_use"
    return "command_run"


def enforce_job_scope(job):
    """Return an allow decision, or raise ScopeViolation before any side effect.

    Scope policy comes from settings only. A job payload must not be able to
    choose its own policy or approval, otherwise it could self-allow. Jobs
    without a policy are explicitly legacy (caller must mark them), not
    silently authorized.
    """
    policy_path = SETTINGS.get("scope_policy") or ""
    if job.get("scope_policy") and not policy_path:
        raise ScopeViolation("scope policy must come from settings, not job payload")
    if not policy_path:
        if job.get("scope_required"):
            raise ScopeViolation("scope policy required")
        # Legacy mode tanpa policy: tolak target jaringan yang mengarah ke
        # loopback/private/link-local. Policy eksplisit adalah opt-in operator
        # untuk target privat (mis. lab).
        if job.get("command") not in ("terminal", "skill", "list-scans"):
            target = str(job.get("target") or "").strip()
            if target:
                host = (urlsplit(target if "://" in target else "https://" + target).hostname or "")
                if host and not _host_is_public(host):
                    raise ScopeViolation("legacy mode: target resolves to a non-public address")
        return None
    try:
        policy = ScopePolicy.load(policy_path)
    except Exception as exc:
        raise ScopeViolation(f"scope policy error: {exc}") from exc

    decision = evaluate_action(
        policy,
        job_id=job["id"],
        target=_scope_target_for(job),
        tool=_scope_tool_for(job),
        action=_scope_action_for(job),
        params={},
        approved=False,
        request_count=0,
        runtime_sec=0,
    )
    if not decision["allowed"]:
        raise ScopeViolation(decision["reason"], decision)
    return decision


def _scope_limits():
    """(max_requests, max_runtime_sec) dari policy aktif; 0 berarti tanpa batas."""
    policy_path = SETTINGS.get("scope_policy") or ""
    if not policy_path:
        return 0, 0
    try:
        limits = ScopePolicy.load(policy_path).limits
        return int(limits.get("max_requests") or 0), int(limits.get("max_runtime_sec") or 0)
    except Exception:
        return 0, 0


def main():
    if len(sys.argv) != 2:
        print("usage: skyx_worker.py <job-id>", file=sys.stderr)
        return 2
    job_id = sys.argv[1]
    if not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", job_id):
        return 2
    if not job_path(job_id).is_file():
        return 2

    job = load_job(job_id)
    # Validasi input murni (tanpa efek samping) lebih dulu supaya target/modul/
    # format yang salah mendapat pesan validasi yang jelas, bukan error scope.
    if job.get("command") == "nettacker":
        try:
            validate_nettacker_inputs(job)
        except RuntimeError as exc:
            job["status"] = "failed"
            job["finished"] = now()
            job["error"] = str(exc)[:500]
            save_job(job)
            return 1
    try:
        scope_decision = enforce_job_scope(job)
    except ScopeViolation as exc:
        job["status"] = "failed"
        job["finished"] = now()
        job["error"] = f"scope: {exc.reason}"[:500]
        save_job(job)
        return 1
    job["status"] = "running"
    job["pid"] = None
    job["started"] = now()
    job["finished"] = None
    job["exit"] = None
    job["error"] = None
    if scope_decision:
        job["scope_enforced"] = True
        job["scope_mode"] = "policy"
        job["scope_policy"] = scope_decision["policy"]
        job["scope_action"] = scope_decision["action"]
    else:
        job["scope_enforced"] = False
        job["scope_mode"] = "legacy"
        job["scope_policy"] = None
        job["scope_action"] = None
    job["log"] = str(LOGS / f"{job_id}.log")
    save_job(job)

    if scope_decision:
        with open(job["log"], "ab") as fh:
            fh.write(
                f"[scope] allowed action={scope_decision['action']} "
                f"tool={scope_decision['tool']} target={scope_decision['target'] or '-'} "
                f"policy={scope_decision['policy']}\n".encode()
            )
            fh.flush()

    LOGS.mkdir(parents=True, exist_ok=True)
    REPORTS.mkdir(parents=True, exist_ok=True)

    if job["command"] == "terminal":
        report_dir = REPORTS / job["id"]
        report_dir.mkdir(parents=True, exist_ok=True)
        return run_terminal_job(job, report_dir)

    if job["command"] == "recon":
        report_dir = REPORTS / job["id"]
        report_dir.mkdir(parents=True, exist_ok=True)
        return run_recon_job(job, report_dir)

    if job["command"] == "cve-2026-32746":
        report_dir = REPORTS / job["id"]
        report_dir.mkdir(parents=True, exist_ok=True)
        return run_cve_2026_32746_job(job, report_dir)

    if job["command"] == "skill":
        report_dir = REPORTS / job["id"]
        report_dir.mkdir(parents=True, exist_ok=True)
        return run_skill_job(job, report_dir)

    try:
        cmd, report_dir = build_command(job)
    except Exception as exc:
        job["status"] = "failed"
        job["finished"] = now()
        job["error"] = str(exc)[:500]
        save_job(job)
        return 1

    env = os.environ.copy()
    if job.get("proxy"):
        try:
            env["SKYX_PROXY"] = proxy_url()
        except Exception as exc:
            job["status"] = "failed"
            job["finished"] = now()
            job["error"] = f"proxy: {exc}"[:500]
            save_job(job)
            return 1

    log_path = Path(job["log"])
    with log_path.open("ab") as log:
        log.write(
            f"\n=== {job['command']} {job['target']} "
            f"proxy={'yes' if job.get('proxy') else 'no'} {now()} ===\n"
            f"CMD: {shlex.join(cmd)}\n".encode()
        )
        log.flush()
        try:
            proc = subprocess.Popen(
                cmd,
                cwd=str(REPO if REPO.is_dir() else PROJECT_ROOT.parent),
                stdout=log,
                stderr=subprocess.STDOUT,
                env=env,
                start_new_session=True,
            )
        except OSError as exc:
            job["status"] = "failed"
            job["finished"] = now()
            job["error"] = f"gagal menjalankan perintah: {exc}"[:500]
            save_job(job)
            log.write(f"[skyx] gagal menjalankan perintah: {exc}\n".encode())
            log.flush()
            return 1
        job["pid"] = proc.pid
        save_job(job)
        cancelled = False
        _max_requests, max_runtime = _scope_limits()
        deadline = time.time() + (min(MAX_RUN, max_runtime) if max_runtime else MAX_RUN)
        while True:
            done_rc = proc.poll()
            if done_rc is not None:
                rc = done_rc
                break
            if _stop_requested(job["id"]):
                cancelled = True
                try:
                    os.killpg(os.getpgid(proc.pid), signal.SIGTERM)
                except Exception:
                    proc.terminate()
                try:
                    rc = proc.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    try:
                        os.killpg(os.getpgid(proc.pid), signal.SIGKILL)
                    except Exception:
                        proc.kill()
                    rc = proc.wait()
                break
            if time.time() >= deadline:
                if max_runtime:
                    log.write(b"[skyx] batas runtime scope tercapai; proses dihentikan\n")
                    log.flush()
                try:
                    os.killpg(os.getpgid(proc.pid), signal.SIGTERM)
                except Exception:
                    proc.terminate()
                try:
                    rc = proc.wait(timeout=10)
                except subprocess.TimeoutExpired:
                    try:
                        os.killpg(os.getpgid(proc.pid), signal.SIGKILL)
                    except Exception:
                        proc.kill()
                    rc = proc.wait()
                break
            time.sleep(0.5)
        if not cancelled and _stop_requested(job["id"]):
            # .stop bisa muncul tepat saat proses selesai; jangan menimpa
            # status cancelled dengan done/failed.
            cancelled = True
        if cancelled:
            log.write(b"[skyx] proses dibatalkan pengguna (cancelled)\n")
            log.flush()
            job["exit"] = rc
            job["finished"] = now()
            job["status"] = "cancelled"
            job["report"] = None
            save_job(job)
            return 1

    reports = [p for p in report_dir.iterdir() if p.is_file()] if report_dir.is_dir() else []
    reports.sort(key=lambda p: p.stat().st_mtime, reverse=True)
    report = None

    if job["command"] == "nettacker":
        fmt = str(job.get("format") or "json").lower()
        expected = report_dir / f"nettacker.{fmt}"
        if expected.is_file():
            report = expected
        else:
            report = next((p for p in reports if p.suffix.lower() in (".json", ".html", ".txt")), None)
        if report is None:
            job["exit"] = rc
            job["finished"] = now()
            job["status"] = "failed"
            job["report"] = None
            job["error"] = f"Nettacker exit code {rc}" if rc != 0 else "Nettacker tidak menghasilkan file report (.json/.html/.txt)"
            save_job(job)
            return 1
        if report.suffix.lower() == ".json":
            findings_path = report_dir / "nettacker.findings.json"
            try:
                payload = json.loads(report.read_text(errors="replace"))
                findings = extract_nettacker_findings(payload, job["target"])
                doc = {
                    "tool": "Nettacker",
                    "target": job["target"],
                    "source_report": report.name,
                    "generated_at": now(),
                    "count": len(findings),
                    "findings": findings,
                }
                findings_path.write_text(json.dumps(doc, indent=2, ensure_ascii=False))
                job["nettacker_findings"] = str(findings_path)
                job["findings_count"] = len(findings)
            except Exception as exc:
                job["nettacker_parse_error"] = f"parse findings: {exc}"[:500]
                job["findings_count"] = 0
        else:
            job["findings_count"] = 0
            job["nettacker_parse_error"] = "report bukan JSON; findings panel tidak diparse"
    elif job["command"] == "subdomains" and report is not None and report.suffix.lower() == ".txt":
        rows = []
        try:
            for line in report.read_text(errors="replace").splitlines():
                parts = line.split("\t")
                if len(parts) >= 2:
                    rows.append({"subdomain": parts[0], "ip": parts[1], "status": parts[2] if len(parts) > 2 else ""})
        except Exception:
            rows = []
        js = report_dir / "subdomains.json"
        js.write_text(json.dumps({"target": job["target"], "count": len(rows), "subdomains": rows}, indent=2, ensure_ascii=False))
        report = js

    job["exit"] = rc
    job["finished"] = now()
    job["status"] = "done" if rc == 0 else "failed"
    job["report"] = str(report) if report else None
    if rc != 0 and not job.get("error"):
        job["error"] = f"Nettacker exit code {rc}" if job["command"] == "nettacker" else f"skyX exit code {rc}"
    finalize_job_report(job, report_dir, status=job["status"])
    save_job(job)
    return 0 if rc == 0 else 1


if __name__ == "__main__":
    sys.exit(main())