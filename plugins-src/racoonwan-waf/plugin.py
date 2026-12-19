"""racoonwanWAF: request inspection for the racoon dashboard lane.

Runs as a skyproxy plugin on the dedicated skyProxy_WAF instance
(serve-local). It blocks common injection/traversal/scanner patterns
in the path, query, user-agent and (bounded) request body, and rate
limits per client IP. Collector paths (/p.php, /beacon.php) are
excluded wholesale: blind-XSS callback traffic is the lab's own
payload traffic and must never be blocked by the WAF.
"""
from __future__ import annotations

import ipaddress
import json
import posixpath
import re
import sqlite3
import time
from collections import OrderedDict, deque
from pathlib import Path
from typing import Any
from urllib.parse import unquote, unquote_plus

from runtime import PluginBase

RULES: list[tuple[str, re.Pattern[str]]] = [
    ("sqli-union", re.compile(r"\bunion\s+(all\s+)?select\b", re.I)),
    ("sqli-or", re.compile(r"(\bor\b|\band\b)\s+['\"]?\d+['\"]?\s*=\s*['\"]?\d+|'\s*or\s+'", re.I)),
    ("sqli-time", re.compile(r"\b(sleep|benchmark)\s*\(", re.I)),
    ("sqli-schema", re.compile(r"information_schema|sqlite_master|pg_sleep|waitfor\s+delay", re.I)),
    ("xss-script-tag", re.compile(r"<\s*script\b", re.I)),
    ("xss-handler", re.compile(r"\bon\w{2,}\s*=", re.I)),
    ("xss-js-uri", re.compile(r"javascript\s*:", re.I)),
    ("traversal", re.compile(r"(\.\./|\.\.\\)", re.I)),
    ("scanner-ua", re.compile(r"sqlmap|nuclei|nmap|masscan|hydra|gobuster|dirbuster", re.I)),
    ("canary-credential-path", re.compile(r"(?i)(login\sdata|web\sdata|key4\.db|logins\.json|wallet\.dat|\.kdbx|id_rsa|id_ed25519|/\.aws/credentials|filezilla\.xml|/tdata/)")),
]

DEFAULT_EXCLUDE = [r"^/p\.php", r"^/beacon\.php", r"^/__sky/", r"^/assets/", r"^/favicon"]

# Upper bound for the per-client rate-limit buckets kept in memory.
RATE_BUCKETS_MAX = 4096

_CONTROL_RE = re.compile(r"[\x00-\x1f\x7f-\x9f]")
_ENCODED_SEPARATOR_RE = re.compile(r"%2f|%5c", re.I)


def _log_value(value: Any) -> str:
    """Escape control bytes so log lines cannot inject terminal sequences."""
    return _CONTROL_RE.sub(lambda m: "\\x%02x" % ord(m.group()), str(value))


def _parse_ip(value: str) -> Any:
    try:
        return ipaddress.ip_address(str(value).strip())
    except ValueError:
        return None


def _canonical_path(path: str) -> str | None:
    """Return the path the origin will act on, or None when it is ambiguous."""
    if _CONTROL_RE.search(path) or _ENCODED_SEPARATOR_RE.search(path):
        return None
    try:
        decoded = unquote(path, errors="strict")
    except UnicodeDecodeError:
        return None
    if _CONTROL_RE.search(decoded) or "\\" in decoded:
        return None
    trailing = decoded.endswith("/")
    normalized = posixpath.normpath(decoded or "/")
    if not normalized.startswith("/"):
        normalized = "/" + normalized
    if trailing and normalized != "/" and not normalized.endswith("/"):
        normalized += "/"
    return normalized


def _header_value(headers: Any, name: str) -> str:
    lname = name.lower()
    if isinstance(headers, dict):
        for key, value in headers.items():
            if str(key).lower() == lname:
                return str(value or "")
        return ""
    try:
        for key, value in headers or []:
            if str(key).lower() == lname:
                return str(value or "")
    except (TypeError, ValueError):
        return ""
    return ""


class RacoonwanWaf(PluginBase):
    def __init__(self, context):
        super().__init__(context)
        settings = context.config if isinstance(context.config, dict) else {}
        self.mode = str(settings.get("mode") or "enforce").lower()
        if self.mode not in ("enforce", "log"):
            self.mode = "enforce"
        try:
            self.block_status = int(settings.get("block_status") or 403)
        except (TypeError, ValueError):
            self.block_status = 403
        if not 400 <= self.block_status <= 599:
            self.block_status = 403
        raw_exclude = settings.get("exclude_paths") or DEFAULT_EXCLUDE
        self._exclude: list[re.Pattern[str]] = []
        for item in raw_exclude or []:
            try:
                self._exclude.append(re.compile(str(item)))
            except re.error:
                continue
        try:
            self.rate_max = max(1, int(settings.get("rate_max") or 300))
        except (TypeError, ValueError):
            self.rate_max = 300
        try:
            self.rate_window = max(1, int(settings.get("rate_window") or 60))
        except (TypeError, ValueError):
            self.rate_window = 60
        self._deny_ips, self._allow_ips, self._deny_hosts = self._parse_lists(settings)
        try:
            self._manifest_path = Path(__file__).resolve().parent / "plugin.manifest.json"
        except Exception:
            self._manifest_path = None
        self._manifest_mtime_seen = self._manifest_mtime()
        self._hits: OrderedDict[str, deque[float]] = OrderedDict()
        self._db = None
        try:
            context.data_dir.mkdir(parents=True, exist_ok=True)
            self._db = sqlite3.connect(str(context.data_dir / "waf-log.sqlite3"))
            self._db.execute(
                "CREATE TABLE IF NOT EXISTS decisions "
                "(ts REAL, ip TEXT, host TEXT, path TEXT, decision TEXT, reason TEXT)"
            )
            self._db.commit()
        except Exception:
            self._db = None

    def _remember(self, ip: str, host: str, path: str, decision: str, reason: str) -> None:
        if self._db is None:
            return
        try:
            self._db.execute(
                "INSERT INTO decisions(ts, ip, host, path, decision, reason) VALUES (?, ?, ?, ?, ?, ?)",
                (time.time(), ip, host, path, decision, reason),
            )
            self._db.commit()
        except Exception:
            pass

    def _decision(self, data: dict[str, Any], ip: str, host: str, path: str,
                  allowed: bool, reason: str, status: int) -> dict[str, Any]:
        if allowed:
            self._remember(ip, host, path, "allow", reason)
            self.logger.debug("waf allow %s %s (%s)", _log_value(host), _log_value(path), reason)
            data["racoonwan_waf"] = {"decision": "allow", "reason": reason, "mode": self.mode}
            return data
        self.logger.warning(
            "waf block %s %s ip=%s (%s)",
            _log_value(host), _log_value(path), _log_value(ip), reason,
        )
        if self.mode == "log":
            self._remember(ip, host, path, "would_block", reason)
            data["racoonwan_waf"] = {"decision": "would_block", "reason": reason, "mode": self.mode}
            return data
        self._remember(ip, host, path, "block", reason)
        return {
            "blocked": True,
            "status": status,
            "body": f"Blocked by racoonwanWAF ({reason})\n".encode("utf-8"),
            "headers": [
                ("Content-Type", "text/plain; charset=utf-8"),
                ("X-Content-Type-Options", "nosniff"),
                ("X-Frame-Options", "DENY"),
                ("Cache-Control", "no-store"),
                ("X-Racoonwan-WAF", f"blocked:{reason}"),
            ],
            "reason": reason,
            "host": host,
            "path": path,
            "racoonwan_waf": {"decision": "block", "reason": reason, "mode": self.mode},
        }

    def _parse_lists(self, settings):
        deny: list = []
        allow: list = []
        for key, dest in (("deny_ips", deny), ("allow_ips", allow)):
            for item in settings.get(key) or []:
                try:
                    s = str(item).strip()
                    dest.append(ipaddress.ip_network(s, strict=False) if "/" in s else ipaddress.ip_address(s))
                except ValueError:
                    continue
        hosts = {str(h).strip().lower().split(":")[0] for h in (settings.get("deny_hosts") or []) if str(h).strip()}
        return deny, allow, hosts

    def _manifest_mtime(self) -> float:
        try:
            return self._manifest_path.stat().st_mtime if self._manifest_path else 0.0
        except OSError:
            return 0.0

    def _maybe_reload_lists(self) -> None:
        mtime = self._manifest_mtime()
        if not mtime or mtime == self._manifest_mtime_seen:
            return
        self._manifest_mtime_seen = mtime
        try:
            data = json.loads(self._manifest_path.read_text(encoding="utf-8"))
            settings = data.get("settings") if isinstance(data, dict) else None
            if isinstance(settings, dict):
                self._deny_ips, self._allow_ips, self._deny_hosts = self._parse_lists(settings)
        except Exception:
            pass

    def _client_ip(self, data: dict[str, Any]) -> str:
        peer = str(data.get("remote_addr") or "").strip()
        addr = _parse_ip(peer.split("%")[0])
        # Forwarding headers are only trusted when the connection comes from
        # the local edge (the tunnel / docker gateway): a direct remote client
        # must not be able to choose its allow/deny/rate-limit identity.
        if addr is None or not (addr.is_loopback or addr.is_private):
            return peer or "unknown"
        cf = _header_value(data.get("headers"), "cf-connecting-ip").strip()
        if _parse_ip(cf) is not None:
            return cf
        xff = _header_value(data.get("headers"), "x-forwarded-for")
        if xff:
            # The edge appends the real client address last.
            last = xff.split(",")[-1].strip()
            if _parse_ip(last) is not None:
                return last
        return peer or "unknown"

    def _ip_in(self, ip: str, nets: list) -> bool:
        try:
            addr = ipaddress.ip_address(ip)
        except ValueError:
            return False
        for item in nets:
            if isinstance(item, (ipaddress.IPv4Network, ipaddress.IPv6Network)):
                if addr in item:
                    return True
            elif addr == item:
                return True
        return False

    def on_request_before(self, data: dict[str, Any]) -> dict[str, Any]:
        data = dict(data or {})
        path = str(data.get("path") or "/")
        host = str(data.get("host") or "")
        ip = self._client_ip(data)
        host_l = host.split(":")[0].lower()
        canonical = _canonical_path(path)

        # Match exclusions against the path the origin will resolve, not the
        # raw request target: /assets/../login.php must not skip inspection.
        if canonical is not None:
            for pattern in self._exclude:
                if pattern.search(canonical):
                    return data

        self._maybe_reload_lists()

        if self._ip_in(ip, self._allow_ips):
            return self._decision(data, ip, host, path, True, "allowlist_ip", 200)
        if self._ip_in(ip, self._deny_ips):
            return self._decision(data, ip, host, path, False, "ip_blocked", self.block_status)
        if host_l in self._deny_hosts:
            return self._decision(data, ip, host, path, False, "host_blocked", self.block_status)

        now = time.time()
        hits = self._hits.get(ip)
        if hits is None:
            hits = self._hits[ip] = deque()
        else:
            self._hits.move_to_end(ip)
            while hits and hits[0] <= now - self.rate_window:
                hits.popleft()
        hits.append(now)
        while len(self._hits) > RATE_BUCKETS_MAX:
            self._hits.popitem(last=False)
        if len(hits) > self.rate_max:
            return self._decision(data, ip, host, path, False, "rate_limit", 429)

        ua = _header_value(data.get("headers"), "user-agent")
        haystack = unquote_plus(f"{path}?{data.get('query') or ''}\n{ua}\n{data.get('body_text') or ''}")
        if canonical is not None and canonical != path:
            haystack += "\n" + canonical
        haystack += "\n" + unquote_plus(haystack)
        for name, rx in RULES:
            if rx.search(haystack):
                return self._decision(data, ip, host, path, False, name, self.block_status)

        return self._decision(data, ip, host, path, True, "allow", 200)
