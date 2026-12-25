#!/usr/bin/env python3
"""racoon page monitor: fetch pages, normalize volatile noise, detect changes.

Inspired by ScopeSentry's page-monitoring feature (hash + Levenshtein-style
similarity between responses, kept as history), adapted to racoon's stack:
stdlib only, SQLite history under ../racoon-data, optional Telegram alerts.

Design notes
------------
- The monitored sites inject per-request noise: Cloudflare email-protection
  hashes, `ray=`/challenge tokens, `__CF$cv$params`, and a conditional
  cloudflareinsights beacon script. Those are normalized away before hashing
  and comparing, otherwise every run looks "changed".
- Similarity uses difflib.SequenceMatcher (line-based when the page has lines,
  character-based for minified pages). Similarity < threshold, or a status /
  final-URL / title change, counts as a change.
- Alerts go to Telegram when credentials exist (env or ../racoon-data/telegram.json,
  same as app/lib/telegram.php), otherwise to a log file. Alerts are rate-limited
  per target so a flapping page does not spam.
- Normalized page bodies are stored for diffing. They live in the existing
  0600 data directory; keep history_per_target modest if pages are sensitive.

Usage:
    python3 ops/page_monitor.py init          # seed baseline, no alerts
    python3 ops/page_monitor.py run           # one pass (cron friendly)
    python3 ops/page_monitor.py watch         # loop every interval_seconds
    python3 ops/page_monitor.py list
    python3 ops/page_monitor.py history <url> [--limit 20]
    python3 ops/page_monitor.py stats
    python3 ops/page_monitor.py test-alert
"""

from __future__ import annotations

import argparse
import difflib
import hashlib
import json
import os
import re
import sqlite3
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from dataclasses import dataclass
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[1]
# Support both layouts: DATA_DIR inside the install (packaged/Docker) and
# sibling racoon-data (development worktree), with an explicit env override.
def _default_data_dir() -> Path:
    env = os.environ.get("RACOON_DATA_DIR")
    if env:
        return Path(env).expanduser()
    inside = ROOT / "racoon-data"
    if inside.is_dir():
        return inside
    return ROOT.parent / "racoon-data"


DATA_DIR = _default_data_dir()
DEFAULT_CONFIG = Path(os.environ.get("RACOON_PM_CONFIG") or (ROOT / "ops" / "page_monitor.json"))
DEFAULT_DB = DATA_DIR / "page_monitor.sqlite3"

DEFAULT_UA = (
    "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 "
    "(KHTML, like Gecko) Chrome/120.0 Safari/537.36 racoon-page-monitor/1.0"
)

DEFAULT_TARGETS = [
    "https://spas1.my.id",
    "https://hybrid.spas1.my.id",
    "https://express.spas1.my.id",
]

DEFAULTS: dict[str, Any] = {
    "targets": DEFAULT_TARGETS,
    "interval_seconds": 300,
    "timeout_seconds": 30,
    "retries": 1,
    "similarity_threshold": 0.995,
    "history_per_target": 100,
    "alert_min_interval_seconds": 3600,
    "max_alerts_per_run": 3,
    "alert_on_challenge": False,
    "user_agent": DEFAULT_UA,
    "storage": None,  # default: DATA_DIR/page_monitor.sqlite3
}

# Volatile Cloudflare output that changes on every request and is not a real
# page change. Keep these in one place so tuning is obvious.
_RE_EMAIL_PROTECTION = re.compile(r"/cdn-cgi/l/email-protection#[0-9a-f]+", re.I)
_RE_RAY = re.compile(r"\?ray=[0-9a-f]+", re.I)
_RE_CF_SCRIPT_HASH = re.compile(r"/cdn-cgi/scripts/[0-9a-f]+/", re.I)
_RE_CF_PARAMS = re.compile(r"\{r:'[0-9a-f]+',t:'[A-Za-z0-9_=]+'\}", re.I)
_RE_BEACON = re.compile(
    r"<script[^>]*static\.cloudflareinsights\.com[^>]*>.*?</script>",
    re.S | re.I,
)
_RE_TITLE = re.compile(r"<title[^>]*>(.*?)</title>", re.S | re.I)
_RE_WS_RUN = re.compile(r"[ \t]+")
_RE_BLANK_LINES = re.compile(r"\n[ \t]*\n+")
_RE_HTML_COMMENTS = re.compile(r"<!--.*?-->", re.S)


def now_iso() -> str:
    return datetime.now(timezone.utc).astimezone().isoformat(timespec="seconds")


def normalize(html: str) -> str:
    """Remove request-scoped noise so comparisons reflect real page changes."""
    if not html:
        return ""
    html = _RE_EMAIL_PROTECTION.sub("/cdn-cgi/l/email-protection#EMAIL", html)
    html = _RE_RAY.sub("?ray=RAY", html)
    html = _RE_CF_SCRIPT_HASH.sub("/cdn-cgi/scripts/HASH/", html)
    html = _RE_CF_PARAMS.sub("{r:'RAY',t:'TS'}", html)
    html = _RE_BEACON.sub("", html)
    # HTML comments occasionally carry build timestamps; they are not content.
    html = _RE_HTML_COMMENTS.sub("", html)
    html = _RE_WS_RUN.sub(" ", html)
    html = _RE_BLANK_LINES.sub("\n", html)
    return html.strip()


def extract_title(html: str) -> str:
    match = _RE_TITLE.search(html or "")
    if not match:
        return ""
    title = re.sub(r"\s+", " ", match.group(1))
    return title.strip()[:300]


def is_challenge(status: int | None, html: str) -> bool:
    if status is not None and status in (403, 429, 503):
        markers = (
            "cf-challenge",
            "cf-browser-verification",
            "just a moment",
            "attention required",
            "are you re",
        )
        low = (html or "").lower()
        if any(marker in low for marker in markers):
            return True
    return False


@dataclass
class FetchResult:
    url: str
    status: int | None
    final_url: str | None
    title: str
    raw_bytes: int
    norm: str
    error: str | None
    challenge: bool
    elapsed_ms: int


def fetch(url: str, cfg: dict[str, Any]) -> FetchResult:
    timeout = float(cfg.get("timeout_seconds", 30))
    ua = str(cfg.get("user_agent") or DEFAULT_UA)
    retries = max(0, int(cfg.get("retries", 1)))
    last: FetchResult | None = None

    for attempt in range(retries + 1):
        started = time.monotonic()
        request = urllib.request.Request(
            url,
            headers={
                "User-Agent": ua,
                "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
                "Accept-Language": "id-ID,id;q=0.9,en;q=0.8",
                "Cache-Control": "no-cache",
                "Pragma": "no-cache",
            },
        )
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                status = int(response.getcode())
                final_url = response.geturl()
                raw = response.read()
            charset = None
            content_type = ""
            # response headers not captured above; re-read via a second lightweight path is
            # wasteful, so decode permissively and let normalize() handle it.
            text = raw.decode("utf-8", "replace")
            challenge = is_challenge(status, text)
            result = FetchResult(
                url=url,
                status=status,
                final_url=final_url,
                title=extract_title(text),
                raw_bytes=len(raw),
                norm=normalize(text),
                error=None,
                challenge=challenge,
                elapsed_ms=int((time.monotonic() - started) * 1000),
            )
            return result
        except urllib.error.HTTPError as exc:
            # 4xx/5xx are still responses: record them (useful for availability).
            raw = b""
            try:
                raw = exc.read() or b""
            except Exception:
                pass
            text = raw.decode("utf-8", "replace")
            last = FetchResult(
                url=url,
                status=int(exc.code),
                final_url=url,
                title=extract_title(text),
                raw_bytes=len(raw),
                norm=normalize(text),
                error=None,
                challenge=is_challenge(int(exc.code), text),
                elapsed_ms=int((time.monotonic() - started) * 1000),
            )
            if exc.code < 500 and exc.code != 429:
                return last
            last = None
        except Exception as exc:  # network/TLS/timeout
            last = FetchResult(
                url=url,
                status=None,
                final_url=None,
                title="",
                raw_bytes=0,
                norm="",
                error=f"{type(exc).__name__}: {exc}",
                challenge=False,
                elapsed_ms=int((time.monotonic() - started) * 1000),
            )
        if attempt < retries:
            time.sleep(2 * (attempt + 1))
    return last or FetchResult(url, None, None, "", 0, "", "unknown error", False, 0)


def similarity(old: str, new: str) -> float:
    if not old and not new:
        return 1.0
    if not old or not new:
        return 0.0
    return difflib.SequenceMatcher(None, old, new, autojunk=False).ratio()


def diff_summary(old: str, new: str, limit: int = 5, width: int = 200) -> dict[str, Any]:
    """Cheap add/remove counts plus a few sample lines (or context windows)."""

    def clip(text: str) -> str:
        text = text.strip()
        return text[:width] + ("…" if len(text) > width else "")

    old_lines = old.splitlines(keepends=True)
    new_lines = new.splitlines(keepends=True)
    if len(old_lines) < 2 or len(new_lines) < 2:
        # Minified page: fall back to character diffs shown as context windows.
        old_seq, new_seq = old, new
        matcher = difflib.SequenceMatcher(None, old_seq, new_seq, autojunk=False)
        context = 40
        added, removed = [], []

        def window(seq: str, i1: int, i2: int) -> str:
            start = max(0, i1 - context)
            end = min(len(seq), i2 + context)
            prefix = "…" if start > 0 else ""
            suffix = "…" if end < len(seq) else ""
            return clip(f"{prefix}{seq[start:end]}{suffix}")

        for tag, i1, i2, j1, j2 in matcher.get_opcodes():
            if tag == "insert":
                added.append(window(new_seq, j1, j2))
            elif tag == "delete":
                removed.append(window(old_seq, i1, i2))
            elif tag == "replace":
                removed.append(window(old_seq, i1, i2))
                added.append(window(new_seq, j1, j2))
        return {
            "mode": "char",
            "added": len(added),
            "removed": len(removed),
            "added_samples": added[:limit],
            "removed_samples": removed[:limit],
        }

    matcher = difflib.SequenceMatcher(None, old_lines, new_lines, autojunk=False)
    added, removed = [], []
    for tag, i1, i2, j1, j2 in matcher.get_opcodes():
        if tag == "insert":
            added.extend(clip("".join(new_lines[j1:j2])))
        elif tag == "delete":
            removed.extend(clip("".join(old_lines[i1:i2])))
        elif tag == "replace":
            removed.extend(clip("".join(old_lines[i1:i2])))
            added.extend(clip("".join(new_lines[j1:j2])))
    return {
        "mode": "line",
        "added": len(added),
        "removed": len(removed),
        "added_samples": added[:limit],
        "removed_samples": removed[:limit],
    }


SCHEMA = """
CREATE TABLE IF NOT EXISTS targets (
    url TEXT PRIMARY KEY,
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    url TEXT NOT NULL,
    ts TEXT NOT NULL,
    status INTEGER,
    final_url TEXT,
    title TEXT,
    raw_bytes INTEGER,
    norm_bytes INTEGER,
    norm_sha256 TEXT,
    similarity REAL,
    changed INTEGER NOT NULL DEFAULT 0,
    challenge INTEGER NOT NULL DEFAULT 0,
    error TEXT,
    diff_mode TEXT,
    diff_added INTEGER,
    diff_removed INTEGER,
    diff_samples TEXT,
    norm_text TEXT
);
CREATE INDEX IF NOT EXISTS idx_snapshots_url ON snapshots(url, id);
CREATE TABLE IF NOT EXISTS alert_state (
    url TEXT PRIMARY KEY,
    last_alert_ts INTEGER NOT NULL DEFAULT 0
);
"""


class Store:
    def __init__(self, path: Path):
        self.path = path
        self.path.parent.mkdir(parents=True, exist_ok=True)
        self.conn = sqlite3.connect(self.path)
        self.conn.row_factory = sqlite3.Row
        self.conn.execute("PRAGMA journal_mode=WAL")
        self.conn.executescript(SCHEMA)
        self.conn.commit()

    def close(self) -> None:
        self.conn.close()

    def ensure_targets(self, targets: list[str]) -> None:
        ts = now_iso()
        self.conn.executemany(
            "INSERT OR IGNORE INTO targets(url, created_at) VALUES(?, ?)",
            [(url, ts) for url in targets],
        )
        self.conn.commit()

    def previous(self, url: str) -> sqlite3.Row | None:
        return self.conn.execute(
            "SELECT * FROM snapshots WHERE url=? AND challenge=0 AND norm_text IS NOT NULL "
            "ORDER BY id DESC LIMIT 1",
            (url,),
        ).fetchone()

    def insert(self, row: dict[str, Any], norm_text: str) -> int:
        diff = row.get("diff") or {}
        cur = self.conn.execute(
            """
            INSERT INTO snapshots(
                url, ts, status, final_url, title, raw_bytes, norm_bytes, norm_sha256,
                similarity, changed, challenge, error, diff_mode, diff_added,
                diff_removed, diff_samples, norm_text
            ) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            """,
            (
                row["url"],
                row["ts"],
                row["status"],
                row["final_url"],
                row["title"],
                row["raw_bytes"],
                row["norm_bytes"],
                row["norm_sha256"],
                row.get("similarity"),
                1 if row.get("changed") else 0,
                1 if row.get("challenge") else 0,
                row.get("error"),
                diff.get("mode"),
                diff.get("added"),
                diff.get("removed"),
                json.dumps(
                    {
                        "added": diff.get("added_samples", []),
                        "removed": diff.get("removed_samples", []),
                    },
                    ensure_ascii=False,
                )
                if diff
                else None,
                norm_text,
            ),
        )
        self.conn.commit()
        return int(cur.lastrowid)

    def prune(self, url: str, keep: int) -> int:
        if keep <= 0:
            return 0
        cur = self.conn.execute(
            "DELETE FROM snapshots WHERE url=? AND id NOT IN ("
            " SELECT id FROM snapshots WHERE url=? ORDER BY id DESC LIMIT ?)",
            (url, url, keep),
        )
        self.conn.commit()
        return cur.rowcount

    def last_alert_ts(self, url: str) -> int:
        row = self.conn.execute(
            "SELECT last_alert_ts FROM alert_state WHERE url=?", (url,)
        ).fetchone()
        return int(row["last_alert_ts"]) if row else 0

    def set_last_alert(self, url: str, ts: int) -> None:
        self.conn.execute(
            "INSERT INTO alert_state(url, last_alert_ts) VALUES(?, ?) "
            "ON CONFLICT(url) DO UPDATE SET last_alert_ts=excluded.last_alert_ts",
            (url, ts),
        )
        self.conn.commit()

    def latest(self, url: str) -> sqlite3.Row | None:
        return self.conn.execute(
            "SELECT * FROM snapshots WHERE url=? ORDER BY id DESC LIMIT 1", (url,)
        ).fetchone()

    def history(self, url: str, limit: int = 20) -> list[sqlite3.Row]:
        return self.conn.execute(
            "SELECT * FROM snapshots WHERE url=? ORDER BY id DESC LIMIT ?",
            (url, max(1, int(limit))),
        ).fetchall()

    def stats(self) -> dict[str, Any]:
        targets = self.conn.execute("SELECT COUNT(*) c FROM targets").fetchone()["c"]
        snapshots = self.conn.execute("SELECT COUNT(*) c FROM snapshots").fetchone()["c"]
        changes = self.conn.execute(
            "SELECT COUNT(*) c FROM snapshots WHERE changed=1"
        ).fetchone()["c"]
        size = self.path.stat().st_size if self.path.exists() else 0
        return {"targets": targets, "snapshots": snapshots, "changes": changes, "bytes": size}


def load_config(path: Path) -> dict[str, Any]:
    cfg = dict(DEFAULTS)
    if path.is_file():
        data = json.loads(path.read_text(encoding="utf-8"))
        if isinstance(data, dict):
            cfg.update(data)
    else:
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(
            json.dumps(cfg, indent=2, ensure_ascii=False) + "\n", encoding="utf-8"
        )
    return cfg


def resolve_db(cfg: dict[str, Any]) -> Path:
    storage = cfg.get("storage")
    if not storage:
        return DEFAULT_DB
    path = Path(storage).expanduser()
    return path if path.is_absolute() else (DATA_DIR / path)


def read_telegram() -> tuple[str, str] | None:
    token = trim_env("TELEGRAM_BOT_TOKEN")
    chat = trim_env("TELEGRAM_CHAT_ID")
    if token and chat:
        return token, chat
    file_path = DATA_DIR / "telegram.json"
    if file_path.is_file():
        try:
            data = json.loads(file_path.read_text(encoding="utf-8"))
        except Exception:
            return None
        token = str(data.get("bot_token") or "").strip()
        chat = str(data.get("chat_id") or "").strip()
        if token and chat:
            return token, chat
    return None


def trim_env(name: str) -> str:
    value = os.environ.get(name)
    return value.strip() if value else ""


def normalize_wa_number(raw: str) -> str:
    """0813xxxxxxx / +62813xxxxxxx / 62813xxxxxxx -> 62813xxxxxxx (E.164 digits)."""
    digits = re.sub(r"\D", "", raw or "")
    if not digits:
        return ""
    if digits.startswith("00"):
        digits = digits[2:]
    if digits.startswith("0"):
        digits = "62" + digits[1:]
    if len(digits) < 8 or len(digits) > 15:
        return ""
    return digits


def telegram_send(text: str) -> tuple[bool, str]:
    creds = read_telegram()
    if not creds:
        return False, "no-telegram-credentials"
    token, chat = creds
    url = f"https://api.telegram.org/bot{urllib.parse.quote(token, safe='')}/sendMessage"
    body = urllib.parse.urlencode(
        {"chat_id": chat, "text": text, "disable_web_page_preview": "true"}
    ).encode()
    request = urllib.request.Request(
        url, data=body, headers={"Content-Type": "application/x-www-form-urlencoded"}
    )
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            payload = json.loads(response.read().decode("utf-8", "replace"))
        if payload.get("ok"):
            return True, "telegram"
        return False, f"telegram-error: {payload.get('description')}"
    except Exception as exc:
        return False, f"telegram-error: {type(exc).__name__}: {exc}"


def read_whatsapp() -> dict[str, Any] | None:
    """WhatsApp Cloud API credentials from env or DATA_DIR/whatsapp.json."""
    token = trim_env("WHATSAPP_ACCESS_TOKEN")
    phone_id = trim_env("WHATSAPP_PHONE_NUMBER_ID")
    to = trim_env("WHATSAPP_TO")
    data: dict[str, Any] = {}
    file_path = DATA_DIR / "whatsapp.json"
    if file_path.is_file():
        try:
            loaded = json.loads(file_path.read_text(encoding="utf-8"))
        except Exception:
            return None
        if isinstance(loaded, dict):
            data = loaded
        else:
            return None
        token = token or str(data.get("access_token") or "").strip()
        phone_id = phone_id or str(data.get("phone_number_id") or "").strip()
        to = to or str(data.get("to") or "").strip()
    to = normalize_wa_number(to)
    if not (token and phone_id and to):
        return None
    template = data.get("template")
    return {
        "access_token": token,
        "phone_number_id": phone_id,
        "to": to,
        "api_version": str(data.get("api_version") or "21.0"),
        "template": template if isinstance(template, dict) and template.get("name") else None,
    }


def whatsapp_send(text: str) -> tuple[bool, str]:
    """Send one text (or template) message via the WhatsApp Cloud API."""
    creds = read_whatsapp()
    if not creds:
        return False, "no-whatsapp-credentials"

    template = creds.get("template")
    if template:
        payload = {
            "messaging_product": "whatsapp",
            "recipient_type": "individual",
            "to": creds["to"],
            "type": "template",
            "template": {
                "name": template["name"],
                "language": {"code": str(template.get("language") or "en")},
                "components": [
                    {
                        "type": "body",
                        "parameters": [
                            {"type": "text", "text": text[:1024]},
                        ],
                    }
                ],
            },
        }
    else:
        payload = {
            "messaging_product": "whatsapp",
            "recipient_type": "individual",
            "to": creds["to"],
            "type": "text",
            "text": {"body": text[:4096]},
        }

    url = (
        f"https://graph.facebook.com/{creds['api_version']}/"
        f"{creds['phone_number_id']}/messages"
    )
    request = urllib.request.Request(
        url,
        data=json.dumps(payload).encode("utf-8"),
        headers={
            "Authorization": f"Bearer {creds['access_token']}",
            "Content-Type": "application/json",
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(request, timeout=15) as response:
            result = json.loads(response.read().decode("utf-8", "replace"))
        if result.get("messages"):
            return True, "whatsapp"
        error = result.get("error") or {}
        return False, f"whatsapp-error: {error.get('message') or result}"
    except urllib.error.HTTPError as exc:
        raw = exc.read().decode("utf-8", "replace")
        try:
            error = json.loads(raw).get("error") or {}
        except Exception:
            error = {}
        return False, f"whatsapp-error: {exc.code} {error.get('message') or raw[:200]}"
    except Exception as exc:
        return False, f"whatsapp-error: {type(exc).__name__}: {exc}"


def deliver(
    text: str,
    cfg: dict[str, Any],
    log_path: Path | None = None,
) -> str:
    """Try the configured alert channels in order, then log. Returns channel code."""
    order = [str(channel) for channel in (cfg.get("alert_channels") or ["telegram", "whatsapp", "log"])]
    errors: list[str] = []
    for channel in order:
        if channel == "telegram":
            ok, code = telegram_send(text)
        elif channel == "whatsapp":
            ok, code = whatsapp_send(text)
        elif channel == "log":
            append_alert_log(text, log_path)
            return "log"
        else:
            errors.append(f"unknown-channel:{channel}")
            continue
        if ok:
            return channel
        errors.append(code)
    fallback = log_path or (DATA_DIR / "page_monitor_alerts.log")
    append_alert_log(text + f"\n[log fallback: {'; '.join(errors)}]", fallback)
    return "log(" + "; ".join(errors) + ")"


def append_alert_log(text: str, log_path: Path | None = None) -> None:
    path = log_path or (DATA_DIR / "page_monitor_alerts.log")
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("a", encoding="utf-8") as handle:
        handle.write(f"{now_iso()} {text}\n")


def notify(
    text: str,
    store: Store,
    url: str,
    cfg: dict[str, Any],
    log_path: Path | None = None,
) -> str:
    """Send or log an alert, honouring the per-target rate limit. Returns channel."""
    interval = int(cfg.get("alert_min_interval_seconds", 3600))
    last = store.last_alert_ts(url)
    if last and (int(time.time()) - last) < interval:
        return "rate-limited"
    channel = deliver(text, cfg, log_path)
    store.set_last_alert(url, int(time.time()))
    return channel


def build_alert(
    row: sqlite3.Row,
    similarity: float | None,
    diff: dict[str, Any],
    dashboard_url: str = "",
) -> str:
    lines = ["[racoon page monitor] PERUBAHAN", f"URL: {row['url']}"]
    lines.append(f"Waktu: {row['ts']}")
    status = row["status"] if row["status"] is not None else "-"
    lines.append(f"Status: {status} (final: {row['final_url'] or '-'})")
    if similarity is not None:
        lines.append(f"Similarity: {similarity * 100:.2f}% (threshold)")
    lines.append(
        f"Perubahan: +{diff.get('added', 0)} / -{diff.get('removed', 0)} baris/fragment"
    )
    for sample in diff.get("added_samples", [])[:3]:
        lines.append(f"+ {sample}")
    for sample in diff.get("removed_samples", [])[:3]:
        lines.append(f"- {sample}")
    lines.append("Detail lengkap: ops/page_monitor.py history <url>")
    if dashboard_url:
        lines.append(f"Dashboard: {dashboard_url}")
    return "\n".join(lines)


def check_target(
    url: str,
    cfg: dict[str, Any],
    store: Store,
    init: bool = False,
    alert_budget: dict[str, int] | None = None,
) -> dict[str, Any]:
    result = fetch(url, cfg)
    store.ensure_targets([url])
    ts = now_iso()
    row: dict[str, Any] = {
        "url": url,
        "ts": ts,
        "status": result.status,
        "final_url": result.final_url,
        "title": result.title,
        "raw_bytes": result.raw_bytes,
        "norm_bytes": len(result.norm),
        "norm_sha256": hashlib.sha256(result.norm.encode("utf-8")).hexdigest(),
        "similarity": None,
        "changed": False,
        "challenge": result.challenge,
        "error": result.error,
    }

    if result.error:
        row["diff"] = {"mode": None, "added": 0, "removed": 0}
        row["similarity"] = None
        store.insert(row, "")
        store.prune(url, int(cfg.get("history_per_target", 100)))
        message = (
            "[racoon page monitor] GAGAL FETCH\n"
            f"URL: {url}\nWaktu: {ts}\nError: {result.error}"
        )
        channel = "log" if not init else "none"
        if not init:
            channel = notify(message, store, url, cfg, store.path.parent / "page_monitor_alerts.log")
        return {**row, "alert": True, "channel": channel}

    if result.challenge and not cfg.get("alert_on_challenge"):
        row["diff"] = {"mode": None, "added": 0, "removed": 0}
        store.insert(row, result.norm)
        store.prune(url, int(cfg.get("history_per_target", 100)))
        return {**row, "alert": False, "channel": "challenge"}

    previous = None if init else store.previous(url)
    if previous is None:
        row["similarity"] = None
        row["changed"] = False
        row["diff"] = {"mode": None, "added": 0, "removed": 0}
        store.insert(row, result.norm)
        store.prune(url, int(cfg.get("history_per_target", 100)))
        return {**row, "alert": False, "channel": "baseline"}

    prev_norm = previous["norm_text"] or ""
    score = similarity(prev_norm, result.norm)
    diff = diff_summary(prev_norm, result.norm)
    changed = (
        score < float(cfg.get("similarity_threshold", 0.995))
        or (result.final_url or url) != (previous["final_url"] or url)
        or (result.status != previous["status"])
        or (result.title or "") != (previous["title"] or "")
    )
    row["similarity"] = round(score, 6)
    row["changed"] = changed
    row["diff"] = diff
    store.insert(row, result.norm)
    store.prune(url, int(cfg.get("history_per_target", 100)))

    channel = "none"
    if changed and not init:
        message = build_alert(row, score, diff, str(cfg.get("dashboard_url") or ""))
        if alert_budget is not None and alert_budget.get("remaining", 0) <= 0:
            channel = "suppressed"
        else:
            channel = notify(
                message, store, url, cfg, store.path.parent / "page_monitor_alerts.log"
            )
            if alert_budget is not None and channel not in ("rate-limited", "suppressed"):
                alert_budget["remaining"] = alert_budget.get("remaining", 0) - 1
    return {**row, "alert": changed, "channel": channel}


def run_cycle(cfg: dict[str, Any], store: Store, init: bool = False) -> dict[str, Any]:
    targets = list(cfg.get("targets") or DEFAULT_TARGETS)
    started = time.monotonic()
    results = []
    alerts = 0
    budget = {"remaining": int(cfg.get("max_alerts_per_run", 3))}
    for url in targets:
        try:
            result = check_target(url, cfg, store, init=init, alert_budget=budget)
        except Exception as exc:
            result = {
                "url": url,
                "error": f"{type(exc).__name__}: {exc}",
                "changed": False,
                "alert": False,
                "channel": "exception",
            }
        results.append(result)
        if result.get("alert") and result.get("channel") not in (
            None, "none", "baseline", "challenge", "suppressed", "rate-limited"
        ):
            alerts += 1
    # Permanently removed targets must not leave stale snapshots behind.
    # Skip when the config has no targets so an accidental empty list cannot
    # wipe history; removal should go through clear --remove-target/UI instead.
    configured = [str(t) for t in (cfg.get("targets") or [])]
    if configured:
        placeholders = ",".join("?" for _ in configured)
        for table in ("snapshots", "alert_state", "targets"):
            store.conn.execute(
                f"DELETE FROM {table} WHERE url NOT IN ({placeholders})", configured
            )
        store.conn.commit()
    return {
        "ok": True,
        "init": init,
        "generated_at": now_iso(),
        "elapsed_ms": int((time.monotonic() - started) * 1000),
        "count": len(results),
        "alerts": alerts,
        "results": results,
    }


def print_result(payload: dict[str, Any]) -> None:
    for item in payload.get("results", []):
        if "error" in item and "status" not in item:
            print(f"ERROR  {item['url']}: {item['error']}")
            continue
        status = item.get("status")
        similarity = item.get("similarity")
        changed = "CHANGED" if item.get("changed") else "ok"
        sim = f"{similarity * 100:.2f}%" if isinstance(similarity, float) else "-"
        print(
            f"{changed:8} status={status} sim={sim} "
            f"bytes={item.get('norm_bytes')} url={item['url']}"
        )
        if item.get("alert"):
            print(f"         alert via {item.get('channel')}")


def cmd_init(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    print_result(run_cycle(cfg, store, init=True))
    return 0


def cmd_run(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    payload = run_cycle(cfg, store, init=False)
    print_result(payload)
    if args.json:
        print(json.dumps(payload, ensure_ascii=False, default=str))
    return 0


def cmd_watch(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    interval = max(10, int(cfg.get("interval_seconds", 300)))
    print(f"watching {len(cfg.get('targets') or DEFAULT_TARGETS)} target(s) every {interval}s; Ctrl+C to stop")
    try:
        while True:
            print_result(run_cycle(cfg, store, init=False))
            time.sleep(interval)
    except KeyboardInterrupt:
        print("\nstopped")
        return 0


def cmd_list(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    for url in cfg.get("targets") or DEFAULT_TARGETS:
        latest = store.latest(url)
        if latest is None:
            print(f"{url}: no data yet")
            continue
        sim = latest["similarity"]
        print(
            f"{url} status={latest['status']} sim={'-' if sim is None else f'{sim * 100:.2f}%'} "
            f"changed={bool(latest['changed'])} challenge={bool(latest['challenge'])} "
            f"last={latest['ts']} error={latest['error'] or '-'}"
        )
    return 0


def cmd_history(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    url = args.url
    if not any(url == item for item in (cfg.get("targets") or DEFAULT_TARGETS)):
        print(f"unknown target: {url}", file=sys.stderr)
        return 2
    rows = store.history(url, args.limit)
    if not rows:
        print(f"no history for {url}")
        return 0
    for row in rows:
        sim = row["similarity"]
        print(
            f"{row['ts']} status={row['status']} sim={'-' if sim is None else f'{sim * 100:.2f}%'} "
            f"changed={bool(row['changed'])} challenge={bool(row['challenge'])} "
            f"error={row['error'] or '-'}"
        )
        if row["diff_samples"]:
            try:
                samples = json.loads(row["diff_samples"])
            except Exception:
                samples = {}
            for sample in (samples.get("added") or [])[:2]:
                print(f"  + {sample}")
            for sample in (samples.get("removed") or [])[:2]:
                print(f"  - {sample}")
    return 0


def cmd_stats(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    print(json.dumps(store.stats(), ensure_ascii=False, default=str))
    return 0


def cmd_test_alert(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    message = f"[racoon page monitor] tes alert {now_iso()}"
    print(message)
    if not read_telegram() and not read_whatsapp():
        print("no telegram/whatsapp credentials configured")
        print(f"whatsapp file: {DATA_DIR / 'whatsapp.json'} (chmod 600, outside the repo)")
        print("or set WHATSAPP_ACCESS_TOKEN / WHATSAPP_PHONE_NUMBER_ID / WHATSAPP_TO")
    # Always use a temp log so a test never writes into the live alert log.
    tmp_log = Path(tempfile.mkdtemp(prefix="pm-test-alert-")) / "alerts.log"
    channel = deliver(message, cfg, tmp_log)
    print(f"channel={channel}")
    if channel == "log" or channel.startswith("log("):
        print(f"test copy: {tmp_log} (live alert log not touched)")
        print(tmp_log.read_text(encoding="utf-8").strip())
    else:
        print("sent through the configured channel")
    return 0 if not channel.startswith("log(") else 1


def cmd_targets(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    for url in cfg.get("targets") or []:
        print(url)
    return 0


def cmd_prune(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    keep = args.keep if args.keep is not None else int(cfg.get("history_per_target", 100))
    if keep < 1:
        print("--keep must be >= 1", file=sys.stderr)
        return 2
    urls = [args.url] if args.url else list(cfg.get("targets") or [])
    if not urls:
        urls = [str(r[0]) for r in store.conn.execute("SELECT DISTINCT url FROM snapshots").fetchall()]
    deleted = 0
    for url in urls:
        deleted += store.prune(url, keep)
    print(f"pruned keep={keep} deleted={deleted}")
    return 0


def cmd_clear(args: argparse.Namespace, cfg: dict[str, Any], store: Store) -> int:
    if args.all:
        cur = store.conn.execute("DELETE FROM snapshots")
        store.conn.execute("DELETE FROM alert_state")
        store.conn.commit()
        print(f"cleared all deleted={cur.rowcount}")
        return 0
    if not args.url:
        print("provide a URL or --all", file=sys.stderr)
        return 2
    cur = store.conn.execute("DELETE FROM snapshots WHERE url = ?", (args.url,))
    store.conn.execute("DELETE FROM alert_state WHERE url = ?", (args.url,))
    store.conn.commit()
    if not args.remove_target:
        print(f"cleared {args.url} deleted={cur.rowcount} (target kept)")
        return 0
    for table in ("targets",):
        store.conn.execute(f"DELETE FROM {table} WHERE url = ?", (args.url,))
    store.conn.commit()
    targets = [t for t in (cfg.get("targets") or []) if t != args.url]
    cfg["targets"] = targets
    path = Path(args.config)
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(json.dumps(cfg, indent=2) + "\n", encoding="utf-8")
    tmp.replace(path)
    print(f"removed permanently {args.url} deleted={cur.rowcount}")
    return 0


def acquire_lock(db_path: Path) -> Any:
    import fcntl

    lock_path = db_path.with_suffix(db_path.suffix + ".lock")
    lock_path.parent.mkdir(parents=True, exist_ok=True)
    handle = lock_path.open("w")
    try:
        fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        handle.close()
        return None
    handle.write(str(os.getpid()))
    handle.flush()
    return handle


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="racoon page change monitor")
    parser.add_argument("--config", default=str(DEFAULT_CONFIG))
    sub = parser.add_subparsers(dest="command", required=True)

    sub.add_parser("init", help="seed baseline without alerts")
    run_parser = sub.add_parser("run", help="run one pass")
    run_parser.add_argument("--json", action="store_true", help="also print JSON payload")
    sub.add_parser("watch", help="loop every interval_seconds")
    sub.add_parser("list", help="show latest state per target")
    history_parser = sub.add_parser("history", help="show recent snapshots")
    history_parser.add_argument("url")
    history_parser.add_argument("--limit", type=int, default=20)
    sub.add_parser("stats", help="show storage stats")
    sub.add_parser("targets", help="print configured target URLs")
    prune_parser = sub.add_parser("prune", help="prune snapshots to retention")
    prune_parser.add_argument("url", nargs="?", help="limit to one target")
    prune_parser.add_argument("--keep", type=int)
    clear_parser = sub.add_parser("clear", help="delete snapshot history")
    clear_parser.add_argument("url", nargs="?")
    clear_parser.add_argument("--all", action="store_true", help="clear all targets")
    clear_parser.add_argument("--remove-target", action="store_true", help="also delete target from config")
    sub.add_parser("test-alert", help="send a test notification or log")

    args = parser.parse_args(argv)
    cfg = load_config(Path(args.config))
    db_path = resolve_db(cfg)

    # Writers take an exclusive lock so runs never overlap; read-only commands
    # skip it so `list`/`history`/`stats` stay usable during a cron run.
    lock = None
    if args.command in ("init", "run", "watch", "prune", "clear"):
        lock = acquire_lock(db_path)
        if lock is None:
            print(f"another instance is writing to {db_path}; exiting", file=sys.stderr)
            return 0
    store = Store(db_path)
    try:
        if args.command == "init":
            return cmd_init(args, cfg, store)
        if args.command == "run":
            return cmd_run(args, cfg, store)
        if args.command == "watch":
            return cmd_watch(args, cfg, store)
        if args.command == "list":
            return cmd_list(args, cfg, store)
        if args.command == "history":
            return cmd_history(args, cfg, store)
        if args.command == "stats":
            return cmd_stats(args, cfg, store)
        if args.command == "targets":
            return cmd_targets(args, cfg, store)
        if args.command == "prune":
            return cmd_prune(args, cfg, store)
        if args.command == "clear":
            return cmd_clear(args, cfg, store)
        if args.command == "test-alert":
            return cmd_test_alert(args, cfg, store)
        return 2
    finally:
        store.close()
        if lock is not None:
            lock.close()


if __name__ == "__main__":
    sys.exit(main())