#!/usr/bin/env python3 -I
"""racoon5 installer — curl -fsSL https://<host>/install.py | python3 -I -"""
from __future__ import annotations

import argparse
import getpass
import importlib.util
import json
import os
import platform
import re
import secrets
import shlex
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path

RACOON_REPO = os.environ.get("RACOON_REPO", "").strip()
DEFAULT_INSTALL_DIR = os.environ.get("RACOON_INSTALL_DIR", "/opt/racoon")
DEFAULT_DATA_DIR = os.environ.get("RACOON_DATA_DIR", "")  # default: <install>/racoon-data
DEFAULT_CF_TOKEN_FILE = os.path.expanduser("~/.config/cloudflare/racoon-api.env")
DEFAULT_TUNNEL_NAME = "racoon"

BANNER = r"""
// racoon⁵
// github.com/evlskyy/racoon5

⠀⠀⠀⠀⠀⣰⡾⠿⢷⣦⡀⠀⠀⠀⠀⠀⠀⠀⠀⠀⢀⣴⡾⠻⢷⡄⠀⠀⠀⠀
⠀⠀⠀⠀⠀⢿⡇⠀⠀⠙⢷⡶⠿⠛⠛⠛⠛⠛⠿⢶⡿⠋⠀⠀⣸⡇⠀⠀⠀⠀
⠀⠀⠀⠀⠀⠘⣿⣴⡿⠃⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠘⢷⣦⡿⠁⠀⠀⠀⠀
⠀⠀⠀⠀⠀⣰⣿⣯⣴⡶⠾⠟⠛⣷⡀⠀⢠⣿⠛⠻⠷⢶⣦⣽⣿⡄⠀⠀⠀⠀
⠀⠀⠀⠀⣰⡿⠛⢉⣠⣤⣤⣶⡾⢿⡇⠀⣸⡿⢶⣶⣤⣤⣄⡉⠛⢿⡆⠀⠀⠀
⠀⠀⠀⢀⣿⣡⡾⠟⠉⠁⠀⣤⡄⠸⣷⠀⣿⠃⢠⣄⠀⠈⠙⠻⣷⣜⣿⠀⠀⠀
⠀⠀⠀⢸⣿⠋⠀⠀⠀⠀⠀⠈⣀⣼⡿⠶⢿⣦⣈⠁⠀⠀⠀⠀⠈⠻⣿⡇⠀⠀
⠀⠀⠀⠈⠻⠷⠶⠶⠶⠶⣶⣴⡟⠁⣠⣤⣀⠈⢻⣦⡶⠶⠶⠶⠶⠾⠟⠀⠀⠀
⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠀⠙⢷⣾⣏⠉⣹⣷⡿⠋⠀⠀
⠀⠀⢀⣠⣶⣾⡿⠿⠷⣦⣄⣀⠀⠉⠛⠛⠛⠉⠀⠀⠀

██████╗  █████╗  ██████╗ ██████╗  ██████╗ ███╗   ██╗
██╔══██╗██╔══██╗██╔════╝██╔═══██╗██╔═══██╗████╗  ██║
██████╔╝███████║██║     ██║   ██║██║   ██║██╔██╗ ██║
██╔══██╗██╔══██║██║     ██║   ██║██║   ██║██║╚██╗██║
██║  ██║██║  ██║╚██████╗╚██████╔╝╚██████╔╝██║ ╚████║
╚═╝  ╚═╝╚═╝  ╚═╝ ╚═════╝ ╚═════╝  ╚═════╝ ╚═╝  ╚═══╝

Racoon⁵ © 2026
<script src=//x🅍.s >_
Self-hosted - Made with 🖤️
---------------------------------"""


def c(code: str, text: str) -> str:
    if not sys.stdout.isatty() and not os.environ.get("FORCE_COLOR"):
        return text
    return f"\033[{code}m{text}\033[0m"


def ok(label: str, value: str) -> None:
    print(f"  {c('1;32', '✓')} {c('2', label.ljust(10))} {value}")


def info(label: str, value: str) -> None:
    print(f"  {c('1;36', '·')} {c('2', label.ljust(10))} {value}")


def warn(msg: str) -> None:
    print(f"  {c('1;33', '!')} {msg}")


def die(msg: str) -> "None":
    print(f"  {c('1;31', '✗')} {msg}", file=sys.stderr)
    raise SystemExit(1)


def run(cmd: list[str], **kw) -> subprocess.CompletedProcess[str]:
    kw.setdefault("text", True)
    return subprocess.run(cmd, **kw)


def run_ok(cmd: list[str], **kw) -> subprocess.CompletedProcess[str]:
    p = run(cmd, **kw)
    if p.returncode != 0:
        die(f"perintah gagal ({p.returncode}): {' '.join(cmd)}")
    return p


def which(name: str) -> str | None:
    return shutil.which(name)


def detect_distro() -> str:
    p = Path("/etc/os-release")
    if p.exists():
        data = {}
        for line in p.read_text(encoding="utf-8", errors="ignore").splitlines():
            if "=" in line:
                k, v = line.split("=", 1)
                data[k] = v.strip().strip('"')
        name = data.get("PRETTY_NAME") or data.get("NAME") or "Linux"
        return name
    return platform.system()


def detect_arch() -> str:
    m = platform.machine().lower()
    return {"x86_64": "x64", "amd64": "x64", "aarch64": "arm64", "arm64": "arm64"}.get(m, m)


def sudo_prefix() -> list[str]:
    if os.geteuid() == 0:
        return []
    if which("sudo"):
        return ["sudo"]
    return []


def ensure_docker() -> tuple[str, list[str]]:
    docker = which("docker")
    if not docker:
        die("docker tidak ditemukan. Pasang Docker dulu: https://docs.docker.com/engine/install/")
    # compose v2 plugin or docker-compose
    p = run([docker, "compose", "version"], capture_output=True)
    if p.returncode == 0:
        return docker, [docker, "compose"]
    dc = which("docker-compose")
    if dc:
        return docker, [dc]
    die("docker compose tidak ditemukan. Pasang plugin Docker Compose v2.")
    return docker, [docker, "compose"]  # unreachable


def confirm(prompt: str, default_yes: bool = True) -> bool:
    suffix = " [Y/n] " if default_yes else " [y/N] "
    try:
        ans = input(prompt + suffix).strip().lower()
    except EOFError:
        return default_yes
    if not ans:
        return default_yes
    return ans in ("y", "ya", "yes")


def ask(prompt: str, default: str = "") -> str:
    suffix = f" [{default}] " if default else " "
    try:
        ans = input(prompt + suffix).strip()
    except EOFError:
        return default
    return ans or default


def hidden(prompt: str) -> str:
    try:
        return getpass.getpass(prompt)
    except (EOFError, KeyboardInterrupt):
        return ""


def ask_password() -> str:
    while True:
        first = hidden("  Admin password kamu          : ")
        if len(first) < 8:
            warn("sandi minimal 8 karakter")
            continue
        again = hidden("  Ulangi password kamu         : ")
        if first != again:
            warn("sandi tidak sama, coba lagi")
            continue
        return first


def clean_domain(value: str) -> str:
    d = (value or "").strip().lower()
    if "://" in d:
        d = d.split("://", 1)[1]
    return d.split("/", 1)[0].split("?", 1)[0].split("#", 1)[0].rstrip(".")


def cf_token_from_env(token_file: str) -> str:
    token = os.environ.get("CF_API_TOKEN", "").strip()
    if token:
        return token
    if token_file and os.path.isfile(token_file):
        try:
            for line in Path(token_file).read_text(encoding="utf-8").splitlines():
                line = line.strip()
                if line.startswith("CF_API_TOKEN="):
                    return line.split("=", 1)[1].strip().strip("\"'")
        except OSError:
            return ""
    return ""


def quote_env(value: str) -> str:
    return value if re.fullmatch(r"[A-Za-z0-9_.:/@+-]*", value) else json.dumps(value)


def upsert_env(path: Path, values: dict[str, str], sudo: list[str] | None = None) -> None:
    """Tulis/perbarui key di .env tanpa menimpa nilai lain; hasil 0600."""
    existing = ""
    if path.exists():
        try:
            existing = path.read_text(encoding="utf-8")
        except OSError:
            p = run((sudo or []) + ["cat", str(path)], capture_output=True)
            existing = p.stdout if p.returncode == 0 else ""
    lines = existing.splitlines() or ["# racoon5 install"]
    seen: set[str] = set()
    out: list[str] = []
    for line in lines:
        m = re.match(r"^([A-Za-z_][A-Za-z0-9_]*)=", line)
        if m and m.group(1) in values:
            key = m.group(1)
            out.append(f"{key}={values[key]}")
            seen.add(key)
        else:
            out.append(line)
    for key, value in values.items():
        if key not in seen:
            out.append(f"{key}={value}")
    content = "\n".join(out).rstrip("\n") + "\n"
    try:
        path.write_text(content, encoding="utf-8")
        os.chmod(path, 0o600)
    except OSError:
        run_ok((sudo or []) + ["tee", str(path)], input=content, stdout=subprocess.DEVNULL)
        run_ok((sudo or []) + ["chmod", "600", str(path)])


def load_setup_tunnel(install_dir: Path):
    path = install_dir / "deploy" / "setup_tunnel.py"
    if not path.exists():
        die(f"{path} tidak ditemukan; checkout racoon tidak lengkap.")
    spec = importlib.util.spec_from_file_location("racoon_setup_tunnel", path)
    mod = importlib.util.module_from_spec(spec)
    if spec.loader is None:
        die(f"tidak bisa memuat {path}")
    spec.loader.exec_module(mod)
    return mod


def http_status(url: str, timeout: int = 4) -> int | None:
    req = urllib.request.Request(url, headers={"User-Agent": "racoon-installer"}, method="GET")
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return resp.status
    except urllib.error.HTTPError as exc:
        return exc.code
    except Exception:
        return None


def wait_http(url: str, seconds: int, accept) -> int | None:
    deadline = time.time() + seconds
    code = None
    while time.time() < deadline:
        code = http_status(url)
        if code is not None and accept(code):
            return code
        time.sleep(2)
    return code


def write_backup(path: Path, payload, sudo: list[str]) -> None:
    text = json.dumps(payload, indent=2, ensure_ascii=False) + "\n"
    try:
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text, encoding="utf-8")
    except OSError:
        run_ok(sudo + ["mkdir", "-p", str(path.parent)])
        run_ok(sudo + ["tee", str(path)], input=text, stdout=subprocess.DEVNULL)


def random_port(base: int) -> int:
    return base


def is_racoon_dir(path: Path) -> bool:
    return (path / "docker-compose.yml").exists() and (path / "app" / "config.php").exists() and (path / "bin" / "init.php").exists()


def git_clone_or_update(repo: str, dest: Path, sudo: list[str]) -> None:
    if is_racoon_dir(dest):
        info("Source", f"sudah ada di {dest}")
        return
    if dest.exists() and any(dest.iterdir()):
        die(f"direktori {dest} sudah ada dan bukan instalasi racoon. Pilih direktori lain.")
    parent = dest.parent
    if not parent.exists():
        run_ok(sudo + ["mkdir", "-p", str(parent)])
    if not repo:
        die("RACOON_REPO belum diset. Contoh: RACOON_REPO=https://github.com/<org>/racoon.git curl -fsSL .../install.py | python3 -I -")
    info("Clone", repo)
    run_ok(sudo + ["git", "clone", "--depth", "1", repo, str(dest)])


def ensure_data_dir(data_dir: Path, sudo: list[str]) -> None:
    run_ok(sudo + ["mkdir", "-p", str(data_dir)])
    # container runs as www-data; make writable
    run_ok(sudo + ["chmod", "775", str(data_dir)])


def compose_up(compose: list[str], dest: Path, sudo: list[str], profiles: tuple[str, ...] = ()) -> None:
    info("Build", "docker compose up -d --build (bisa beberapa menit)")
    cmd = sudo + compose
    for profile in profiles:
        cmd += ["--profile", profile]
    cmd += ["up", "-d", "--build"]
    p = run(cmd, cwd=str(dest))
    if p.returncode != 0:
        die("docker compose gagal. Jalankan manual: cd " + str(dest) + " && docker compose up -d --build")


def create_admin(compose: list[str], dest: Path, sudo: list[str], username: str, password: str = "") -> None:
    # check if user exists
    check = run(sudo + compose + ["exec", "-T", "racoon", "php", "bin/user.php", "list"], cwd=str(dest), capture_output=True)
    exists = check.returncode == 0 and re.search(rf"(^|\s){re.escape(username)}(\s|$)", check.stdout, re.MULTILINE)
    if exists and not password:
        info("Admin", f"user '{username}' sudah ada (lewati)")
        return
    if not password:
        if not sys.stdin.isatty():
            warn(f"stdin bukan TTY; lewati pembuatan user. Jalankan manual: cd {dest} && docker compose exec -u www-data racoon php bin/init.php {username}")
            return
        print()
        info("Admin", f"membuat user '{username}' (password diminta tersembunyi)")
        p = run(sudo + compose + ["exec", "-u", "www-data", "racoon", "php", "bin/init.php", username], cwd=str(dest))
        if p.returncode != 0:
            warn("gagal membuat user. Jalankan manual: docker compose exec -u www-data racoon php bin/init.php " + username)
        return
    # password sudah dikumpulkan installer: kirim lewat stdin, bukan argv
    info("Admin", f"{'mereset sandi' if exists else 'membuat'} user '{username}' (role=admin)")
    cmd = sudo + compose + ["exec", "-T", "-u", "www-data", "racoon", "php", "bin/init.php", username]
    if exists:
        cmd.append("--update")
    p = run(cmd, cwd=str(dest), input=password + "\n")
    if p.returncode != 0:
        warn("gagal membuat user. Jalankan manual: docker compose exec -u www-data racoon php bin/init.php " + username)


MONITOR_CRON_MARKER = "# racoon5 page monitor (managed by install.py --enable-monitor)"


def monitor_cron_line(install_dir: Path, data_dir: Path) -> str:
    """Build a cron line that runs the page monitor every 5 minutes."""
    script = install_dir / "ops" / "page_monitor.py"
    python = Path("/usr/bin/python3")
    if not python.is_file():
        python = Path(shutil.which("python3") or "/usr/bin/python3")
    log = data_dir / "page_monitor.cron.log"
    return (
        "*/5 * * * * cd "
        + shlex.quote(str(install_dir))
        + " && RACOON_DATA_DIR="
        + shlex.quote(str(data_dir))
        + " "
        + shlex.quote(str(python))
        + " "
        + shlex.quote(str(script))
        + " run >> "
        + shlex.quote(str(log))
        + " 2>&1"
    )


def install_monitor_cron(install_dir: Path, data_dir: Path, dry_run: bool = False) -> bool:
    """Install the page-monitor cron entry for the current (or root) user."""
    script = install_dir / "ops" / "page_monitor.py"
    config = install_dir / "ops" / "page_monitor.json"
    if not script.is_file() or not config.is_file():
        warn("Monitor Halaman: ops/page_monitor.py atau ops/page_monitor.json tidak ditemukan; cron tidak dipasang.")
        return False
    if not os.access(data_dir, os.W_OK):
        warn(f"Monitor Halaman: {data_dir} tidak bisa ditulis oleh user ini; cron tidak dipasang. Jalankan installer dengan sudo atau perbaiki permission data dir.")
        return False

    line = monitor_cron_line(install_dir, data_dir)
    if dry_run:
        info("Cron", line)
        print("  (tidak dipasang karena --dry-run)")
        return True
    if not which("crontab"):
        warn("crontab tidak ditemukan. Pasang paket cron/cronie, atau pasang manual dengan ops/page_monitor.cron.")
        return False

    current = ""
    p = run(["crontab", "-l"], capture_output=True, text=True)
    if p.returncode == 0:
        current = p.stdout or ""
    elif "no crontab" not in (p.stderr or "").lower():
        warn("Gagal membaca crontab: " + (p.stderr or "").strip())
        return False

    kept = []
    for entry in current.splitlines():
        if entry.startswith(MONITOR_CRON_MARKER):
            continue
        # Replace any older managed entry pointing at this script, even if the
        # marker was lost by a manual crontab edit.
        if "page_monitor.py" in entry and " run " in entry:
            continue
        kept.append(entry)

    if current.strip():
        backup = data_dir / f"crontab.backup-{time.strftime('%Y%m%d-%H%M%S')}"
        try:
            backup.write_text(current, encoding="utf-8")
            info("Backup", str(backup))
        except OSError as exc:
            warn(f"Gagal membuat backup crontab: {exc}")

    content = "\n".join(kept + [MONITOR_CRON_MARKER, line]) + "\n"
    p = run(["crontab", "-"], input=content)
    if p.returncode != 0:
        warn("Gagal memasang crontab: " + (p.stderr or "").strip())
        return False

    check = run(["crontab", "-l"], capture_output=True, text=True)
    if script.as_posix() not in (check.stdout or ""):
        warn("Crontab terpasang tapi entri monitor tidak terdeteksi; cek dengan: crontab -l")
        return False

    ok("Monitor", "cron aktif tiap 5 menit")
    info("Log", str(data_dir / "page_monitor.cron.log"))
    try:
        cfg = json.loads(config.read_text(encoding="utf-8"))
        targets = [str(t) for t in (cfg.get("targets") or [])]
    except Exception:
        targets = []
    if targets:
        preview = ", ".join(targets[:3]) + (f" (+{len(targets) - 3})" if len(targets) > 3 else "")
        info("Targets", preview)
    else:
        warn("Config belum punya target; tambah lewat /waf?tab=monitor setelah login admin.")
    return True


def main() -> None:
    ap = argparse.ArgumentParser(prog="racoon-install", add_help=True)
    ap.add_argument("--repo", default=RACOON_REPO, help="URL git repo racoon (atau set RACOON_REPO)")
    ap.add_argument("--dir", default=DEFAULT_INSTALL_DIR, help="direktori instalasi")
    ap.add_argument("--data-dir", default=DEFAULT_DATA_DIR, help="direktori data (default: <dir>/racoon-data)")
    ap.add_argument("--domain", default=os.environ.get("RACOON_DOMAIN", "racoon.local"), help="domain publik")
    ap.add_argument("--http-port", type=int, default=int(os.environ.get("RACOON_HTTP_PORT", "8080")))
    ap.add_argument("--https-port", type=int, default=int(os.environ.get("RACOON_HTTPS_PORT", "8443")))
    ap.add_argument("--waf-port", type=int, default=int(os.environ.get("RACOON_WAF_PORT", "18082")))
    ap.add_argument("--admin", default=os.environ.get("RACOON_ADMIN", "admin"), help="username admin awal")
    ap.add_argument("--no-admin", action="store_true", help="lewati pembuatan user admin")
    ap.add_argument("--yes", "-y", action="store_true", help="non-interaktif, pakai default")
    ap.add_argument("--local", action="store_true", help="pasang dari direktori kerja saat ini (tanpa git clone)")
    ap.add_argument("--wizard", action="store_true", help="wizard satu sesi: mode, domain, tunnel Cloudflare, admin")
    ap.add_argument("--mode", choices=("local", "public"), default=None, help="mode wizard non-interaktif")
    ap.add_argument("--tunnel-name", default=os.environ.get("RACOON_TUNNEL_NAME", DEFAULT_TUNNEL_NAME), help="nama tunnel Cloudflare")
    ap.add_argument("--cf-token-file", default=DEFAULT_CF_TOKEN_FILE, help="file berisi CF_API_TOKEN=...")
    ap.add_argument("--enable-monitor", action="store_true", help="pasang cron 5 menit untuk Monitor Halaman setelah instal (opsional)")
    ap.add_argument("--dry-run", action="store_true", help="tampilkan rencana, tanpa mengubah apa pun")
    args = ap.parse_args()

    print(BANNER)
    info("Platform", f"{platform.system()} / {detect_arch()}")
    info("Distro", detect_distro())
    info("Python", platform.python_version())

    sudo = sudo_prefix()
    docker, compose = ensure_docker()
    ok("Docker", f"{docker} + {' '.join(compose[-2:])}")

    git = which("git")
    if not args.local:
        if not git:
            die("git tidak ditemukan. Pasang git dulu.")

    install_dir = Path(args.dir).expanduser().resolve()
    data_dir = Path(args.data_dir).expanduser().resolve() if args.data_dir else (install_dir / "racoon-data")

    # local mode: install from current dir
    cwd = Path.cwd().resolve()
    if args.local or (is_racoon_dir(cwd) and not is_racoon_dir(install_dir)):
        # if running inside a racoon checkout, use it
        if is_racoon_dir(cwd):
            install_dir = cwd
            data_dir = Path(args.data_dir).expanduser().resolve() if args.data_dir else (install_dir / "racoon-data")
            info("Source", f"mode lokal: {install_dir}")

    domain = args.domain
    http_port = args.http_port
    https_port = args.https_port
    waf_port = args.waf_port
    public = False
    cf_token = ""
    tunnel_name = args.tunnel_name
    admin_password = ""
    admin_username = args.admin

    if args.wizard:
        print()
        interactive = not args.yes and sys.stdin.isatty()
        if interactive:
            print(c("1;36", "  Mode pemasangan"))
            print("    [1] Lokal / lab kamu")
            print("    [2] via Cloudflare Tunnel Kamu")
            mode_answer = ask("  Pilih", "2" if args.mode == "public" else "1")
        else:
            mode_answer = "2" if args.mode == "public" else "1"
        public = mode_answer.strip() == "2"

        if public:
            domain_default = domain if domain not in ("", "racoon.local") else ""
            domain_in = ask("  Domain kamu (collector)", domain_default) if interactive else domain_default
            if not domain_in:
                die("mode publik butuh domain: jalankan dengan --domain racoon.domainkamu.com")
            domain = clean_domain(domain_in)
            if "." not in domain or " " in domain:
                die(f"domain tidak valid: {domain_in}")
            print(f"    Dashboard tetap lokal: http://127.0.0.1:{http_port}/racoon (tidak lewat tunnel)")
            cf_token = cf_token_from_env(args.cf_token_file)
            if not cf_token and interactive:
                cf_token = hidden("  Cloudflare API token kamu   : ")
            if not cf_token and not args.dry_run:
                die("token Cloudflare kosong. Mode publik butuh token (env CF_API_TOKEN atau file " + args.cf_token_file + ").")
        else:
            domain = clean_domain(domain) or "racoon.local"

        if not args.no_admin:
            if interactive:
                admin_username = ask("  Admin username kamu", admin_username) or "admin"
                admin_password = ask_password()
            else:
                admin_password = secrets.token_urlsafe(12)

        print()
        print(c("1;36", "  Ringkasan"))
        if public:
            print(f"    Collector : https://{domain} -> http://127.0.0.1:18081 (tunnel kamu)")
            print(f"    Tunnel    : {tunnel_name} (buat / pakai ulang di akun kamu)")
        else:
            print("    Collector : lokal saja (tanpa tunnel)")
        print(f"    Dashboard : lokal http://127.0.0.1:{http_port}/racoon")
        print(f"    Install   : {install_dir}")
        if not args.no_admin:
            print(f"    Admin     : {admin_username}")
        if interactive and not confirm("  Lanjut?", True):
            die("dibatalkan.")
    elif not args.yes and sys.stdin.isatty():
        print()
        domain = ask("Domain publik", domain)
        http_port = int(ask("Port HTTP (host)", str(http_port)))
        https_port = int(ask("Port HTTPS (host)", str(https_port)))
        install_dir_in = ask("Direktori instalasi", str(install_dir))
        install_dir = Path(install_dir_in).expanduser().resolve()
        data_dir = Path(args.data_dir).expanduser().resolve() if args.data_dir else (install_dir / "racoon-data")
        if not args.local and not is_racoon_dir(install_dir):
            repo = ask("URL repo git", args.repo)
            args.repo = repo
        if not confirm(f"Pasang racoon5 ke {install_dir} (domain={domain})?", True):
            die("dibatalkan.")

    print()
    ok("Install", str(install_dir))
    ok("Data", str(data_dir))
    ok("Domain", domain)
    ok("Ports", f"http={http_port} https={https_port} waf={waf_port}")

    if args.dry_run:
        if public:
            info("Tunnel", f"{tunnel_name} + ingress collector-only + CNAME {domain}")
            if cf_token:
                info("Token", "Cloudflare API tersedia (tidak dicetak)")
            else:
                warn("Token Cloudflare belum ada; diperlukan saat eksekusi")
        if args.enable_monitor:
            print()
            info("Monitor", "cron 5 menit akan dipasang setelah instal")
            print("  " + monitor_cron_line(install_dir, data_dir))
        info("Dry-run", "tidak ada perubahan yang dilakukan")
        return

    if not is_racoon_dir(install_dir):
        if args.local:
            die(f"{install_dir} bukan checkout racoon. Jalankan dari dalam repo atau set --repo.")
        git_clone_or_update(args.repo, install_dir, sudo)

    ensure_data_dir(data_dir, sudo)

    tunnel_token = ""
    if public:
        st = load_setup_tunnel(install_dir)
        try:
            st.verify_token(cf_token)
            ok("Token", "Cloudflare API valid")
            zone = st.find_zone(cf_token, domain)
            ok("Zone", f"{zone['name']} (akun {zone['account_name'] or zone['account_id']})")
            tunnel = st.ensure_tunnel(cf_token, zone["account_id"], tunnel_name)
            ok("Tunnel", f"{tunnel['name']} siap ({tunnel['id'][:8]}…)")
            if tunnel.get("config_src") == "local":
                warn("tunnel ini masih locally managed (config.yml/unit lama).")
                warn("Hentikan dulu: sudo systemctl disable --now cloudflared-racoon cloudflared-racoon-remote")
                warn("Kalau API tetap menolak, buat tunnel baru: --tunnel-name racoon2")
            previous = st.get_tunnel_config(cf_token, zone["account_id"], tunnel["id"])
            ingress = st.build_ingress(domain)
            backup = data_dir / f"tunnel-backup-{time.strftime('%Y%m%d-%H%M%S')}.json"
            write_backup(backup, previous, sudo)
            st.put_tunnel_config(cf_token, zone["account_id"], tunnel["id"], ingress)
            ok("Ingress", f"{len(ingress)} rule (backup: {backup.name})")
            dns = st.upsert_dns(cf_token, zone["id"], domain, tunnel["id"])
            ok("DNS", f"{domain} -> {tunnel['id'][:8]}….cfargotunnel.com ({dns['action']})")
            tunnel_token = st.get_tunnel_token(cf_token, zone["account_id"], tunnel["id"])
        except st.CloudflareError as exc:
            die(f"Cloudflare: {exc}")

    env_values = {
        "domain": domain,
        "dockerHttpPort": str(http_port),
        "dockerHttpsPort": str(https_port),
        "dockerWafPort": str(waf_port),
        "certbotEnabled": "0",
        "certbotStaging": "0",
    }
    if tunnel_token:
        env_values["TUNNEL_TOKEN"] = quote_env(tunnel_token)
    upsert_env(install_dir / ".env", env_values, sudo)
    ok("Env", str(install_dir / ".env"))

    compose_up(compose, install_dir, sudo, ("tunnel",) if public else ())

    if not args.no_admin:
        create_admin(compose, install_dir, sudo, admin_username, admin_password)

    monitor_enabled = False
    if args.enable_monitor:
        print()
        print(c("1;36", "  Monitor Halaman"))
        monitor_enabled = install_monitor_cron(install_dir, data_dir)

    # status
    print()
    ps = run(sudo + compose + ["ps"], cwd=str(install_dir), capture_output=True)
    if ps.returncode == 0 and ps.stdout.strip():
        print(ps.stdout.strip())
        print()

    dashboard_url = f"http://127.0.0.1:{http_port}/racoon"
    code = wait_http(dashboard_url, 30, lambda s: s < 500)
    if code is not None:
        ok("Dashboard", f"HTTP {code}")
    else:
        warn("dashboard belum merespons; cek: docker compose logs racoon")

    if public:
        for path, label, accept in (
            ("/", "Collector /", lambda s: s < 400),
            ("/p.php", "Collector /p.php", lambda s: s < 400),
            ("/racoon", "Publik /racoon (harus 404)", lambda s: s == 404),
        ):
            code = wait_http(f"https://{domain}{path}", 45, accept)
            if code is not None and accept(code):
                ok(label, f"HTTP {code}")
            else:
                warn(f"{label}: HTTP {code if code is not None else 'tidak ada respons'} (DNS/tunnel mungkin belum aktif)")

    print(c("1;32", "  racoon⁵ siap."))
    print()
    if public:
        print(f"  Collector : https://{domain}")
        print(f"  Tunnel    : {tunnel_name} (akun Cloudflare kamu)")
    print(f"  Dashboard : {dashboard_url}")
    if not args.no_admin:
        print(f"  Login     : {dashboard_url}  (user: {admin_username})")
        if args.wizard and args.yes and admin_password:
            print(f"  Password  : {admin_password}  (ditampilkan sekali, ganti setelah login)")
    print(f"  Data      : {data_dir}")
    print(f"  Config    : {install_dir / '.env'}")
    print()
    print("  Langkah berikutnya:")
    if not public:
        print(f"    - Set domain publik di {install_dir / '.env'} lalu: docker compose up -d")
        print("    - Arahkan DNS/tunnel ke host ini (lihat deploy/README.md)")
    print(f"    - Buat/reset user: cd {install_dir} && docker compose exec -u www-data racoon php bin/init.php <user>")
    print(f"    - Hentikan:        cd {install_dir} && docker compose down")
    if monitor_enabled:
        print("    - Monitor Halaman: cron aktif tiap 5 menit; kelola target/history di /waf?tab=monitor (admin).")
    else:
        print("    - Monitor Halaman (opsional): file backend/config/tes sudah ikut paket, tapi cron tidak aktif otomatis. Aktifkan lewat /waf?tab=monitor (admin) atau crontab ops/page_monitor.cron; hapus target permanen/clear riwayat dari tab itu. Lihat ops/README.md.")
    print()


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        print("\n  dibatalkan.")
        raise SystemExit(130)
