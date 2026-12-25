"""Local reverse-proxy features for skyProxy.py.

This module implements the "one door" lab proxy:

* Host / path based dynamic routing to local HTTP(S) ports.
* Layered request/response middleware (header strip/set, CORS, preflight).
* SQLite response cache with automatic replay.
* Async webhook/telemetry fan-out (Telegram, Discord, generic).

It is intentionally dependency-free (stdlib only).  The persistent
WebSocket client proxy in skyProxy.py is untouched; `skyProxy.py serve-local`
uses this module.
"""

from __future__ import annotations

import argparse
import asyncio
import base64
import hashlib
import hmac
import json
import logging
import os
import re
import signal
import sqlite3
import ssl
import sys
import threading
import time
import uuid
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone
from dataclasses import dataclass, field
from http.client import HTTPConnection, HTTPSConnection, RemoteDisconnected, responses as http_responses
from typing import Any, Iterable, Mapping, Sequence

logger = logging.getLogger("skyproxy.lab")

_DEFAULT_PLUGIN_DIR = os.environ.get("RACOON_PLUGIN_DIR") or os.path.join(
    os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "racoon-data", "plugins"
)

try:
    sys.path.insert(0, _DEFAULT_PLUGIN_DIR)
    from runtime import PluginHost  # type: ignore
except Exception:  # pragma: no cover - runtime is optional
    PluginHost = None  # type: ignore


def _plugin_host_from_config(config: Mapping[str, Any]) -> "PluginHost | None":
    cfg = config.get("plugins") if isinstance(config, dict) else None
    if cfg is None:
        return None
    if isinstance(cfg, bool):
        enabled, options = cfg, {}
    elif isinstance(cfg, dict):
        enabled = bool(cfg.get("enabled", False))
        options = cfg
    else:
        return None
    if not enabled or PluginHost is None:
        return None
    directory = str(
        options.get("dir")
        or os.environ.get("RACOON_PLUGIN_DIR")
        or _DEFAULT_PLUGIN_DIR
    )
    try:
        host = PluginHost(directory, load=True)
        if host.plugins:
            logger.info(
                "plugins loaded: %s",
                ", ".join(f"{p.id}:{p.host}" for p in host.list()),
            )
        return host
    except Exception as exc:  # noqa: BLE001 - a plugin failure must not block the proxy
        logger.warning("plugin load failed: %s", exc)
        return None

def _env(key: str, default: str = "") -> str:
    return os.environ.get(key, default)

MAX_HEADER_SIZE = 64 * 1024
MAX_BODY_SIZE = 10 * 1024 * 1024
DEFAULT_TIMEOUT = 30.0
CONNECT_IDLE_TIMEOUT = 60.0
MAX_CONNECT_TUNNELS = 16

HOP_BY_HOP = {
    "connection",
    "keep-alive",
    "proxy-authenticate",
    "proxy-authorization",
    "te",
    "trailer",
    "transfer-encoding",
    "upgrade",
}
HOP_BY_HOP_REQUEST = HOP_BY_HOP | {"proxy-connection", "expect"}


class ProxyError(Exception):
    pass


# ---------------------------------------------------------------------------
# Header helpers
# ---------------------------------------------------------------------------

def _header_items(headers: Any) -> list[tuple[str, str]]:
    if headers is None:
        return []
    if isinstance(headers, dict):
        return [(str(k), str(v)) for k, v in headers.items()]
    return [(str(k), str(v)) for k, v in headers]


def _as_set(value: Any) -> set[str]:
    if value is None:
        return set()
    if isinstance(value, str):
        return {value}
    return {str(item) for item in value}


def _as_int_set(value: Any) -> set[int] | None:
    if value is None:
        return None
    if isinstance(value, (int, float)):
        return {int(value)}
    return {int(item) for item in value}


def _get_header(headers: Any, name: str) -> str | None:
    target = name.lower()
    for key, value in _header_items(headers):
        if key.lower() == target:
            return value
    return None


def _has_header(headers: Any, name: str) -> bool:
    return _get_header(headers, name) is not None


def _cache_request_allowed(headers: Any) -> bool:
    # Range/conditional requests must not be served from a cached full body.
    return not any(_has_header(headers, name) for name in
                   ("range", "if-modified-since", "if-none-match"))


def _remove_headers(headers: Any, names: Iterable[str]) -> list[tuple[str, str]]:
    remove = {str(name).lower() for name in names}
    return [(key, value) for key, value in _header_items(headers) if key.lower() not in remove]


def _set_header(headers: Any, name: str, value: str) -> list[tuple[str, str]]:
    target = name.lower()
    out = [(key, val) for key, val in _header_items(headers) if key.lower() != target]
    out.append((name, str(value)))
    return out


def _set_headers(headers: Any, mapping: Mapping[str, Any] | None) -> list[tuple[str, str]]:
    out = list(_header_items(headers))
    for key, value in (mapping or {}).items():
        out = _set_header(out, key, value)
    return out


def _add_vary(headers: Any, value: str) -> list[tuple[str, str]]:
    existing = _get_header(headers, "vary")
    if existing is None:
        return _set_header(headers, "vary", value)
    parts = [part.strip() for part in existing.split(",") if part.strip()]
    if value.lower() not in [part.lower() for part in parts]:
        parts.append(value)
    return _set_header(headers, "vary", ", ".join(parts))


# ---------------------------------------------------------------------------
# Middleware
# ---------------------------------------------------------------------------

@dataclass
class Middleware:
    strip_request_headers: set[str]
    set_request_headers: dict[str, str]
    add_forwarded_headers: bool
    strip_response_headers: set[str]
    set_response_headers: dict[str, str]
    cors: dict[str, Any] | None

    @classmethod
    def from_config(cls, global_cfg: Mapping[str, Any] | None,
                    route_cfg: Mapping[str, Any] | None = None) -> "Middleware":
        g = global_cfg or {}
        r = (route_cfg or {}).get("middleware") or {}

        strip_req = _as_set(g.get("strip_request_headers"))
        strip_req |= _as_set(r.get("strip_request_headers"))
        set_req = dict(g.get("set_request_headers") or {})
        set_req.update(r.get("set_request_headers") or {})

        strip_resp = _as_set(g.get("strip_response_headers"))
        strip_resp |= _as_set(r.get("strip_response_headers"))
        set_resp = dict(g.get("set_response_headers") or {})
        set_resp.update(r.get("set_response_headers") or {})

        cors = r.get("cors")
        if cors is None:
            cors = g.get("cors")
        elif isinstance(cors, dict):
            merged = dict(g.get("cors") or {})
            merged.update(cors)
            cors = merged

        add_fwd = r.get("add_forwarded_headers", g.get("add_forwarded_headers", True))
        return cls(
            strip_request_headers=strip_req,
            set_request_headers=set_req,
            add_forwarded_headers=bool(add_fwd),
            strip_response_headers=strip_resp,
            set_response_headers=set_resp,
            cors=cors if isinstance(cors, dict) else None,
        )


def _cors_headers(request_headers: Any, cors: Mapping[str, Any]) -> list[tuple[str, str]]:
    if not cors or not cors.get("enabled", True):
        return []

    origin = _get_header(request_headers, "origin")
    credentials = bool(cors.get("allow_credentials", False))
    allowed = cors.get("allowed_origin", "*")
    allowed_list = cors.get("allowed_origins")
    explicit = [allowed] if allowed not in ("*", "echo") else []
    if allowed_list:
        explicit.extend(allowed_list if isinstance(allowed_list, list) else [allowed_list])

    def origin_matches(value: str) -> bool:
        if credentials:
            # A browser only accepts an explicit origin together with
            # credentials, so wildcard/echo must never be reflected for one.
            return value != "null" and value in explicit
        if allowed in ("*", "echo"):
            return True
        return value in explicit

    acao: str | None = None
    if origin:
        if origin_matches(origin):
            if credentials:
                acao = origin
            elif allowed == "*":
                acao = "*"
            else:
                acao = origin
        elif credentials:
            # Do not hint at other CORS capabilities for a rejected origin.
            return []
    elif not credentials and allowed == "*":
        acao = "*"

    out: list[tuple[str, str]] = []
    if acao:
        out.append(("Access-Control-Allow-Origin", acao))
        if credentials:
            out.append(("Access-Control-Allow-Credentials", "true"))
        out = _add_vary(out, "Origin")

    out.append(("Access-Control-Allow-Methods",
                str(cors.get("allow_methods", "GET, POST, PUT, PATCH, DELETE, OPTIONS"))))
    requested_headers = _get_header(request_headers, "access-control-request-headers")
    allow_headers = cors.get("allow_headers", "*")
    if requested_headers:
        allow_headers = requested_headers
    if credentials and str(allow_headers) == "*":
        allow_headers = "authorization,content-type,x-requested-with"
    out.append(("Access-Control-Allow-Headers", str(allow_headers)))
    out.append(("Access-Control-Max-Age", str(int(cors.get("max_age", 86400)))))
    return out


def _apply_cors(headers: list[tuple[str, str]], request_headers: Any,
                cors: Mapping[str, Any]) -> list[tuple[str, str]]:
    headers = _remove_headers(headers, {
        "access-control-allow-origin",
        "access-control-allow-methods",
        "access-control-allow-headers",
        "access-control-allow-credentials",
        "access-control-max-age",
    })
    return headers + _cors_headers(request_headers, cors)


def is_preflight(request_headers: Any) -> bool:
    return (_get_header(request_headers, "access-control-request-method") is not None
            and (_get_header(request_headers, "origin") or "").lower() != "null")


def apply_request_middleware(method: str, path: str, headers: Any, body: bytes,
                             middleware: Middleware,
                             client_ip: str | None = None,
                             server_port: int | None = None) -> list[tuple[str, str]]:
    out = _remove_headers(
        headers,
        set(HOP_BY_HOP_REQUEST)
        | {"content-length", "transfer-encoding"}
        | middleware.strip_request_headers,
    )
    out = _set_headers(out, middleware.set_request_headers)

    if middleware.add_forwarded_headers:
        host = _get_header(out, "host") or ""
        # The edge (cloudflared) sets CF-Connecting-IP to the real visitor and
        # is the only upstream that can reach this loopback listener. Prefer it
        # over the peer address; otherwise fall back to the peer. Never trust a
        # client-supplied X-Forwarded-For here, because it is rewritten below.
        real_ip = _get_header(out, "cf-connecting-ip") or client_ip
        if real_ip:
            out = _set_header(out, "x-forwarded-for", real_ip)
            out = _set_header(out, "x-real-ip", real_ip)
        else:
            out = _remove_headers(out, {"x-forwarded-for", "x-real-ip"})
        out = _set_header(out, "x-forwarded-proto", "http")
        out = _set_header(out, "x-forwarded-host", host)
        if server_port is not None:
            out = _set_header(out, "x-forwarded-port", str(int(server_port)))
        else:
            out = _remove_headers(out, {"x-forwarded-port"})
    return out


def apply_response_middleware(response: "LocalResponse", request_headers: Any,
                              middleware: Middleware) -> "LocalResponse":
    headers = _remove_headers(response.headers, middleware.strip_response_headers)
    headers = _set_headers(headers, middleware.set_response_headers)
    if middleware.cors and middleware.cors.get("enabled", True):
        headers = _apply_cors(headers, request_headers, middleware.cors)
    return LocalResponse(response.status, headers, response.body, response.reason)


# ---------------------------------------------------------------------------
# Routes
# ---------------------------------------------------------------------------

@dataclass
class Route:
    id: str
    target: str
    target_path: str = ""
    timeout: float = DEFAULT_TIMEOUT
    pool_size: int = 8
    idle_timeout: float = 30.0
    host_exact: str | None = None
    host_suffix: str | None = None
    host_regex: str | None = None
    path_prefix: str | None = None
    path_regex: str | None = None
    methods: set[str] | None = None
    strip_response_headers: set[str] = field(default_factory=set)
    set_response_headers: dict[str, str] = field(default_factory=dict)
    cors: dict[str, Any] | None = None
    set_request_headers: dict[str, str] = field(default_factory=dict)
    strip_request_headers: set[str] = field(default_factory=set)
    host_header: str | None = None
    strip_prefix: bool = False
    insecure: bool = False
    enabled: bool = True
    cache_enabled: bool = True
    middleware: dict[str, Any] | None = None

    @classmethod
    def from_config(cls, raw: Mapping[str, Any],
                    defaults: Mapping[str, Any] | None = None) -> "Route":
        target = str(raw.get("target") or raw.get("upstream") or "")
        parsed = urllib.parse.urlsplit(target)
        if parsed.scheme not in ("http", "https") or not parsed.hostname:
            raise ValueError("route %r has invalid target %r (need http://host:port)"
                             % (raw.get("id", "?"), target))
        d = defaults or {}
        methods = raw.get("methods")
        methods_set = {str(m).upper() for m in _as_set(methods)} if methods else None
        cache_cfg = raw.get("cache", d.get("cache", True))
        cache_enabled = (bool(cache_cfg.get("enabled", True))
                         if isinstance(cache_cfg, dict) else bool(cache_cfg))
        return cls(
            id=str(raw.get("id") or target),
            target=target,
            target_path=parsed.path.rstrip("/") if parsed.path and parsed.path != "/" else "",
            timeout=float(raw.get("timeout", d.get("timeout", DEFAULT_TIMEOUT))),
            pool_size=max(1, int(raw.get("pool_size", d.get("pool_size", 8)))),
            idle_timeout=float(raw.get("idle_timeout", d.get("idle_timeout", 30.0))),
            host_exact=(str(raw["host_exact"]) if raw.get("host_exact") else
                       (str(raw["host"]) if raw.get("host") else None)),
            host_suffix=str(raw["host_suffix"]) if raw.get("host_suffix") else None,
            host_regex=str(raw["host_regex"]) if raw.get("host_regex") else None,
            path_prefix=str(raw["path_prefix"]) if raw.get("path_prefix") else None,
            path_regex=str(raw["path_regex"]) if raw.get("path_regex") else None,
            methods=methods_set,
            strip_response_headers=_as_set(raw.get("strip_response_headers")),
            set_response_headers={str(k): str(v) for k, v in (raw.get("set_response_headers") or {}).items()},
            cors=raw.get("cors") if isinstance(raw.get("cors"), dict) else None,
            set_request_headers={str(k): str(v) for k, v in (raw.get("set_request_headers") or {}).items()},
            strip_request_headers=_as_set(raw.get("strip_request_headers")),
            host_header=str(raw["host_header"]) if raw.get("host_header") else None,
            strip_prefix=bool(raw.get("strip_prefix", False)),
            insecure=bool(raw.get("insecure", False)),
            enabled=bool(raw.get("enabled", True)),
            cache_enabled=cache_enabled,
            middleware=raw.get("middleware") if isinstance(raw.get("middleware"), dict) else None,
        )

    def matches(self, host: str, path: str, method: str) -> bool:
        if not self.enabled:
            return False
        if self.methods and method.upper() not in self.methods:
            return False
        host_l = host.lower()
        if self.host_exact and host_l != self.host_exact.lower():
            return False
        if self.host_suffix:
            suffix = self.host_suffix.lower()
            if suffix.startswith("."):
                matched = host_l.endswith(suffix)
            else:
                matched = host_l == suffix or host_l.endswith("." + suffix)
            if not matched:
                return False
        if self.host_regex and not re.search(self.host_regex, host, re.I):
            return False
        if self.path_prefix:
            prefix = self.path_prefix.rstrip("/")
            if not (path == prefix or path.startswith(prefix + "/")):
                return False
        if self.path_regex and not re.search(self.path_regex, path):
            return False
        return True

    def backend_path(self, path: str, query: str) -> str:
        result = path or "/"
        if self.strip_prefix and self.path_prefix:
            prefix = self.path_prefix.rstrip("/")
            if result == prefix:
                result = "/"
            elif prefix and result.startswith(prefix + "/"):
                result = result[len(prefix):] or "/"
        full = (self.target_path or "") + result
        if query:
            full += "?" + query
        return full


def _parse_headers(head_lines: Sequence[str]) -> list[tuple[str, str]]:
    out: list[tuple[str, str]] = []
    for line in list(head_lines)[1:]:
        if ":" in line:
            key, value = line.split(":", 1)
            out.append((key.strip(), value.strip()))
    return out


def _host_only(value: str | None) -> str:
    if not value:
        return ""
    value = value.strip()
    if value.startswith("["):
        end = value.find("]")
        return value[1:end] if end != -1 else value
    if value.count(":") == 1:
        return value.split(":", 1)[0]
    if ":" in value and not value.startswith("["):
        # IPv6 without brackets is not valid in a Host header; keep it as-is.
        return value
    return value


def _request_target(uri: str) -> tuple[str, str, str]:
    parsed = urllib.parse.urlsplit(uri)
    host = parsed.hostname or ""
    path = parsed.path or "/"
    return host, path, parsed.query


def _normalize_path(path: str) -> str | None:
    """Resolve dot segments (RFC 3986) in an origin-form path.

    Percent-encoded dot segments are resolved too so the upstream cannot
    re-interpret them after routing.  Returns None when the path climbs above
    the root, which the caller must reject.
    """
    if not path.startswith("/"):
        return path
    out: list[str] = []
    trailing_slash = False
    for segment in path.split("/")[1:]:
        decoded = urllib.parse.unquote(segment)
        if decoded == ".":
            trailing_slash = True
            continue
        if decoded == "..":
            if not out:
                return None
            out.pop()
            trailing_slash = True
            continue
        out.append(segment)
        trailing_slash = False
    result = "/" + "/".join(out)
    if trailing_slash and not result.endswith("/"):
        result += "/"
    return result or "/"


def _check_basic_auth(headers: Any, credentials: tuple[str, str]) -> str | None:
    """Return the header name carrying valid proxy credentials, if any."""
    for name in ("proxy-authorization", "authorization"):
        value = _get_header(headers, name) or ""
        if not value.lower().startswith("basic "):
            continue
        try:
            decoded = base64.b64decode(value[6:].strip(), validate=False).decode("utf-8")
        except Exception:
            continue
        username, separator, password = decoded.partition(":")
        if not separator:
            continue
        if (hmac.compare_digest(username, credentials[0])
                and hmac.compare_digest(password, credentials[1])):
            return name
    return None


# ---------------------------------------------------------------------------
# Backend pool
# ---------------------------------------------------------------------------

@dataclass
class LocalResponse:
    status: int
    headers: list[tuple[str, str]]
    body: bytes
    reason: str = ""

    def header_list(self) -> list[tuple[str, str]]:
        return list(self.headers)


class BackendPool:
    def __init__(self, target: str, pool_size: int, idle_timeout: float,
                 ssl_context: ssl.SSLContext | None = None):
        parsed = urllib.parse.urlsplit(target)
        self.scheme = parsed.scheme
        self.host = parsed.hostname or ""
        self.port = parsed.port or (443 if parsed.scheme == "https" else 80)
        self.base_path = parsed.path.rstrip("/") if parsed.path and parsed.path != "/" else ""
        self.pool_size = max(1, int(pool_size))
        self.idle_timeout = max(0.0, float(idle_timeout))
        self.ssl_context = ssl_context
        self.idle: list[tuple[HTTPConnection | HTTPSConnection, float]] = []
        self._sem: asyncio.Semaphore | None = None

    def _connection(self) -> HTTPConnection | HTTPSConnection:
        if self.scheme == "https":
            return HTTPSConnection(self.host, self.port, timeout=DEFAULT_TIMEOUT,
                                   context=self.ssl_context)
        return HTTPConnection(self.host, self.port, timeout=DEFAULT_TIMEOUT)

    async def _semaphore(self) -> asyncio.Semaphore:
        if self._sem is None:
            self._sem = asyncio.Semaphore(self.pool_size)
        return self._sem

    def _take(self):
        now = time.monotonic()
        for index, (conn, created) in enumerate(self.idle):
            if self.idle_timeout and now - created > self.idle_timeout:
                try:
                    conn.close()
                except Exception:
                    pass
                self.idle.pop(index)
                break
        if self.idle:
            conn, _ = self.idle.pop(0)
            return conn, None
        return self._connection(), time.monotonic()

    def _give(self, conn, reused: bool) -> None:
        if reused and len(self.idle) < self.pool_size:
            self.idle.append((conn, time.monotonic()))
        else:
            try:
                conn.close()
            except Exception:
                pass

    @staticmethod
    def _request_sync(conn, method: str, path: str, headers: Any,
                      body: bytes | None, timeout: float) -> dict[str, Any] | None:
        if timeout and timeout > 0:
            conn.timeout = float(timeout)
            if getattr(conn, "sock", None) is not None:
                try:
                    conn.sock.settimeout(float(timeout))
                except OSError:
                    pass
        if not isinstance(headers, dict):
            headers = dict(headers)
        try:
            conn.request(method, path, body=body, headers=headers)
            response = conn.getresponse()
            data = response.read()
            connection_header = str(response.getheader("connection") or "").lower()
            return {
                "status": int(response.status),
                "reason": str(response.reason or ""),
                "headers": [(str(k), str(v)) for k, v in response.getheaders()],
                "body": data,
                "reusable": "close" not in connection_header,
            }
        except Exception:
            try:
                conn.close()
            except Exception:
                pass
            raise

    async def request(self, method: str, path: str, headers: list[tuple[str, str]],
                      body: bytes | None, timeout: float | None = None) -> LocalResponse:
        sem = await self._semaphore()
        async with sem:
            conn, created = self._take()
            reused = created is None
            result = None
            try:
                try:
                    result = await asyncio.to_thread(
                        self._request_sync, conn, method, path, headers, body,
                        float(timeout or DEFAULT_TIMEOUT),
                    )
                except (RemoteDisconnected, ConnectionResetError, BrokenPipeError) as exc:
                    # A pooled keep-alive socket can be stale after the backend
                    # restarted. Retry safe methods once with a fresh connection.
                    if reused and method.upper() in {"GET", "HEAD"}:
                        try:
                            conn.close()
                        except Exception:
                            pass
                        conn = self._connection()
                        result = await asyncio.to_thread(
                            self._request_sync, conn, method, path, headers, body,
                            float(timeout or DEFAULT_TIMEOUT),
                        )
                    else:
                        raise
            finally:
                self._give(conn, bool(result and result.get("reusable")))
            if result is None:
                raise ProxyError("upstream connection closed")
            return LocalResponse(result["status"], result["headers"], result["body"],
                                 result.get("reason", ""))


# ---------------------------------------------------------------------------
# SQLite cache / replay
# ---------------------------------------------------------------------------

@dataclass
class CachedResponse:
    status: int
    headers: list[tuple[str, str]]
    body: bytes
    url: str
    created_at: float
    hit_count: int = 0


# Request headers that select the response and are therefore part of the key.
CACHE_KEY_HEADERS = (
    "accept", "accept-language", "accept-encoding", "content-type",
    "cookie", "authorization", "origin", "referer", "x-api-key",
)
# A request carrying any other credential-like header must not be cached:
# its response could later be served to a different identity.
CACHE_CREDENTIAL_HEADER = re.compile(
    r"auth|cookie|token|key|secret|session|credential|password", re.IGNORECASE)


def _cache_key_safe(headers: Any) -> bool:
    for name, _value in _header_items(headers):
        lower = str(name).lower()
        if lower in CACHE_KEY_HEADERS:
            continue
        if CACHE_CREDENTIAL_HEADER.search(lower):
            return False
    return True


class SqliteCache:
    def __init__(self, db_path: str, ttl: float = 0, max_entries: int = 1000,
                 max_bytes: int = 2 * 1024 * 1024, methods: Sequence[str] = ("GET", "HEAD"),
                 set_cookie: bool = False, status_min: int = 200,
                 status_max: int = 399, store_url: bool = True):
        self.db_path = os.path.abspath(os.path.expanduser(db_path))
        self.ttl = max(0.0, float(ttl))
        self.max_entries = max(1, int(max_entries))
        self.max_bytes = max(1, int(max_bytes))
        self.methods = {str(m).upper() for m in _as_set(methods)}
        self.set_cookie = bool(set_cookie)
        self.status_min = int(status_min)
        self.status_max = int(status_max)
        self.store_url = bool(store_url)
        self._lock = threading.Lock()
        self._init()

    def _connect(self) -> sqlite3.Connection:
        conn = sqlite3.connect(self.db_path, timeout=5.0)
        conn.execute("PRAGMA journal_mode=WAL")
        conn.execute("PRAGMA synchronous=NORMAL")
        conn.execute("PRAGMA busy_timeout=5000")
        return conn

    def _init(self) -> None:
        with self._lock:
            db = self._connect()
            try:
                db.execute("""
                    CREATE TABLE IF NOT EXISTS responses (
                        key TEXT PRIMARY KEY,
                        method TEXT NOT NULL,
                        url TEXT NOT NULL,
                        status INTEGER NOT NULL,
                        headers TEXT NOT NULL,
                        body BLOB NOT NULL,
                        created_at REAL NOT NULL,
                        last_access REAL NOT NULL,
                        hit_count INTEGER NOT NULL DEFAULT 0,
                        expires_at REAL NOT NULL DEFAULT 0
                    )
                """)
                db.execute("CREATE INDEX IF NOT EXISTS idx_skyproxy_access "
                           "ON responses(last_access)")
                db.commit()
            finally:
                db.close()
        try:
            os.chmod(self.db_path, 0o600)
        except OSError:
            pass

    @staticmethod
    def make_key(method: str, url: str, headers: Any, body: bytes | None,
                 route_id: str | None = None) -> str:
        digest = hashlib.sha256()
        digest.update(method.upper().encode("ascii", "ignore"))
        digest.update(b"\n")
        digest.update(url.encode("utf-8", "surrogatepass"))
        digest.update(b"\n")
        if route_id:
            digest.update(route_id.encode("utf-8", "surrogatepass"))
            digest.update(b"\n")
        for name in CACHE_KEY_HEADERS:
            value = _get_header(headers, name)
            if value is not None:
                digest.update(name.lower().encode("ascii", "ignore"))
                digest.update(b"\n")
                digest.update(value.encode("utf-8", "surrogatepass"))
                digest.update(b"\n")
        if body:
            digest.update(hashlib.sha256(body).digest())
        return digest.hexdigest()

    def _eligible(self, method: str, response: LocalResponse) -> bool:
        if method.upper() not in self.methods:
            return False
        if not (self.status_min <= response.status <= self.status_max):
            return False
        if len(response.body) > self.max_bytes:
            return False
        headers = _header_items(response.headers)
        covered = set(CACHE_KEY_HEADERS) | {"host"}
        for key, value in headers:
            name = key.lower()
            if name == "set-cookie" and not self.set_cookie:
                return False
            if name == "cache-control":
                directives = value.lower()
                if any(token in directives
                       for token in ("no-store", "no-cache", "private")):
                    return False
            if name == "vary":
                names = {part.strip().lower() for part in value.split(",") if part.strip()}
                # '*' can never be satisfied and an uncovered header would be
                # served across identities, so only cache fully keyed responses.
                if "*" in names or not names <= covered:
                    return False
        return True

    def put(self, key: str, method: str, url: str, response: LocalResponse,
            route_id: str | None = None) -> bool:
        if not self._eligible(method, response):
            return False
        now = time.time()
        expires = now + self.ttl if self.ttl > 0 else 0.0
        headers_json = json.dumps([[str(k), str(v)] for k, v in response.headers],
                                  ensure_ascii=False)
        with self._lock:
            db = self._connect()
            try:
                db.execute(
                    """INSERT INTO responses
                       (key, method, url, status, headers, body, created_at,
                        last_access, hit_count, expires_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)
                       ON CONFLICT(key) DO UPDATE SET
                         method=excluded.method, url=excluded.url,
                         status=excluded.status, headers=excluded.headers,
                         body=excluded.body, created_at=excluded.created_at,
                         last_access=excluded.last_access,
                         hit_count=0, expires_at=excluded.expires_at""",
                    (key, method.upper(), url if self.store_url else "", int(response.status),
                     headers_json, sqlite3.Binary(response.body), now, now, expires),
                )
                count = db.execute("SELECT COUNT(*) FROM responses").fetchone()[0]
                if count > self.max_entries:
                    db.execute(
                        "DELETE FROM responses WHERE key IN ("
                        "SELECT key FROM responses ORDER BY last_access ASC LIMIT ?)",
                        (count - self.max_entries,),
                    )
                db.commit()
            finally:
                db.close()
        return True

    def get(self, key: str) -> CachedResponse | None:
        now = time.time()
        with self._lock:
            db = self._connect()
            try:
                row = db.execute(
                    "SELECT method,url,status,headers,body,created_at,hit_count,expires_at "
                    "FROM responses WHERE key = ?", (key,)
                ).fetchone()
                if row is None:
                    return None
                if row[7] and float(row[7]) < now:
                    db.execute("DELETE FROM responses WHERE key = ?", (key,))
                    db.commit()
                    return None
                db.execute("UPDATE responses SET last_access = ?, hit_count = hit_count + 1 "
                           "WHERE key = ?", (now, key))
                db.commit()
                headers = json.loads(row[3]) if row[3] else []
                return CachedResponse(
                    status=int(row[2]),
                    headers=[(str(k), str(v)) for k, v in headers],
                    body=bytes(row[4] or b""),
                    url=str(row[1] or ""),
                    created_at=float(row[5] or now),
                    hit_count=int(row[6] or 0) + 1,
                )
            finally:
                db.close()

    async def aget(self, key: str) -> CachedResponse | None:
        return await asyncio.to_thread(self.get, key)

    async def aput(self, key: str, method: str, url: str, response: LocalResponse,
                   route_id: str | None = None) -> bool:
        return await asyncio.to_thread(self.put, key, method, url, response, route_id)

    def stats(self) -> dict[str, Any]:
        with self._lock:
            db = self._connect()
            try:
                row = db.execute(
                    "SELECT COUNT(*), COALESCE(SUM(LENGTH(body)), 0) FROM responses"
                ).fetchone()
                return {"db": self.db_path, "entries": int(row[0] or 0),
                        "body_bytes": int(row[1] or 0)}
            finally:
                db.close()

    def list(self, limit: int = 100) -> list[dict[str, Any]]:
        with self._lock:
            db = self._connect()
            try:
                rows = db.execute(
                    "SELECT key,method,url,status,created_at,hit_count FROM responses "
                    "ORDER BY last_access DESC LIMIT ?", (int(limit),)
                ).fetchall()
                return [
                    {"key": r[0], "method": r[1], "url": r[2], "status": r[3],
                     "created_at": r[4], "hit_count": r[5]}
                    for r in rows
                ]
            finally:
                db.close()

    def clear(self) -> int:
        with self._lock:
            db = self._connect()
            try:
                count = db.execute("SELECT COUNT(*) FROM responses").fetchone()[0]
                db.execute("DELETE FROM responses")
                db.commit()
                return int(count)
            finally:
                db.close()


# ---------------------------------------------------------------------------
# Flow store (SQLite) for the dashboard / TUI
# ---------------------------------------------------------------------------

FLOW_SENSITIVE_HEADERS = {
    "authorization",
    "proxy-authorization",
    "cookie",
    "set-cookie",
    "x-api-key",
    "x-auth-token",
    "x-csrf-token",
}
FLOW_SENSITIVE_PARAM = re.compile(
    r"(token|key|secret|password|passwd|session|sid|auth|code|signature|sig|credential)",
    re.IGNORECASE,
)


def _redact_flow_headers(headers: Any) -> list[tuple[str, str]]:
    out = []
    for key, value in _header_items(headers):
        if str(key).lower() in FLOW_SENSITIVE_HEADERS:
            value = "[REDACTED]"
        out.append((str(key), str(value)))
    return out


def _redact_flow_query(query: str) -> str:
    if not query:
        return ""
    pairs = []
    for key, value in urllib.parse.parse_qsl(query, keep_blank_values=True):
        if FLOW_SENSITIVE_PARAM.search(key):
            value = "[REDACTED]"
        pairs.append((key, value))
    return urllib.parse.urlencode(pairs, doseq=True)


def _redact_flow_url(url: str) -> str:
    try:
        parts = urllib.parse.urlsplit(url)
    except ValueError:
        return url
    return urllib.parse.urlunsplit((
        parts.scheme,
        parts.netloc,
        parts.path,
        _redact_flow_query(parts.query),
        parts.fragment,
    ))


def _redact_flow_path(path: str) -> str:
    if "?" not in path:
        return path
    base, query = path.split("?", 1)
    redacted = _redact_flow_query(query)
    return base + ("?" + redacted if redacted else "")


def _redact_target_credentials(target: str) -> str:
    """Drop userinfo from a route target before it is shown to a client.

    urlsplit treats everything up to the last '@' as userinfo, so rebuilding
    from hostname/port only never leaks a password that contains '@'.
    """
    try:
        parts = urllib.parse.urlsplit(target)
    except ValueError:
        return "[invalid-target]"
    if parts.username is None and parts.password is None:
        return target
    host = parts.hostname or ""
    if ":" in host and not host.startswith("["):
        host = f"[{host}]"
    try:
        port = parts.port
    except ValueError:
        port = None
    if port is not None:
        host = f"{host}:{port}"
    return urllib.parse.urlunsplit(
        (parts.scheme, host, parts.path, parts.query, parts.fragment)
    )


def _redact_flow_json(value: Any) -> Any:
    if isinstance(value, dict):
        out: dict[str, Any] = {}
        for key, item in value.items():
            if FLOW_SENSITIVE_PARAM.search(str(key)):
                out[key] = "[REDACTED]"
            else:
                out[key] = _redact_flow_json(item)
        return out
    if isinstance(value, list):
        return [_redact_flow_json(item) for item in value]
    return value


def _redact_flow_text_secrets(text: str) -> str:
    # Redact common query/form secrets in non-JSON bodies.
    return re.sub(
        r"(?i)\b(token|password|passwd|secret|auth|session|sid|api[_-]?key|code)="
        r"([^&\s\"'\\]{1,})",
        r"\1=[REDACTED]",
        text,
    )


def _redact_flow_json_text(text: str | None) -> str | None:
    if text is None:
        return None
    try:
        data = json.loads(text)
    except (TypeError, ValueError):
        return _redact_flow_text_secrets(text)
    return json.dumps(_redact_flow_json(data), ensure_ascii=False)


def _redact_flow_for_webhook(flow: dict[str, Any]) -> dict[str, Any]:
    """Sinks must never receive session credentials or opaque base64 bodies."""
    out = dict(flow)
    out["url"] = _redact_flow_url(str(flow.get("url") or ""))
    out["path"] = _redact_flow_path(str(flow.get("path") or "/"))
    out["request_headers"] = _redact_flow_headers(flow.get("request_headers") or [])
    out["response_headers"] = _redact_flow_headers(flow.get("response_headers") or [])
    for prefix in ("request", "response"):
        out[f"{prefix}_body"] = _redact_flow_json_text(out.get(f"{prefix}_body"))
        out.pop(f"{prefix}_body_base64", None)
    return out


def _flow_body_size(text: str | None, b64: str | None) -> int:
    if text is not None:
        return len(text.encode("utf-8", "surrogatepass"))
    if b64:
        try:
            return len(base64.b64decode(b64))
        except Exception:
            return len(b64)
    return 0


def _headers_from_json(raw: str | None) -> list[dict[str, str]]:
    try:
        data = json.loads(raw or "[]")
    except (TypeError, ValueError):
        return []
    if not isinstance(data, list):
        return []
    out = []
    for item in data:
        if isinstance(item, dict) and "name" in item:
            out.append({"name": str(item.get("name") or ""),
                        "value": str(item.get("value") or "")})
        elif isinstance(item, (list, tuple)) and len(item) >= 2:
            out.append({"name": str(item[0]), "value": str(item[1])})
    return out


def _headers_to_json(headers: Any) -> str:
    return json.dumps([[str(k), str(v)] for k, v in _header_items(headers)],
                      ensure_ascii=False)


def _parse_header_lines(raw: str) -> list[tuple[str, str]]:
    out = []
    for line in str(raw or "").splitlines():
        line = line.strip()
        if not line or ":" not in line:
            continue
        key, value = line.split(":", 1)
        out.append((key.strip(), value.strip()))
    return out


class FlowStore:
    """SQLite store for captured proxy flows and mock/block rules.

    Metadata and capped bodies are stored; sensitive headers/query values are
    redacted in every API-facing row. Raw URL/path/headers are kept only so a
    replay can reconstruct the upstream request, and are never exposed by the
    list/detail API.
    """

    def __init__(self, db_path: str, max_rows: int = 1000, body_cap: int = 65536,
                 max_rules: int = 500) -> None:
        self.db_path = os.path.abspath(os.path.expanduser(db_path))
        self.max_rows = max(1, int(max_rows))
        self.body_cap = max(0, int(body_cap))
        self.max_rules = max(1, int(max_rules))
        self._lock = threading.Lock()
        parent = os.path.dirname(self.db_path)
        if parent:
            os.makedirs(parent, exist_ok=True)
        self._init()

    def _connect(self) -> sqlite3.Connection:
        conn = sqlite3.connect(self.db_path, timeout=5.0)
        conn.execute("PRAGMA journal_mode=WAL")
        conn.execute("PRAGMA synchronous=NORMAL")
        conn.execute("PRAGMA busy_timeout=5000")
        return conn

    def _init(self) -> None:
        with self._lock:
            db = self._connect()
            try:
                db.execute("""
                    CREATE TABLE IF NOT EXISTS flows (
                        id TEXT PRIMARY KEY,
                        node_id TEXT NOT NULL,
                        started_at TEXT NOT NULL,
                        completed_at TEXT NOT NULL,
                        method TEXT NOT NULL,
                        host TEXT NOT NULL,
                        path TEXT NOT NULL,
                        url TEXT NOT NULL,
                        status INTEGER NOT NULL,
                        bytes INTEGER NOT NULL DEFAULT 0,
                        latency_ms INTEGER NOT NULL DEFAULT 0,
                        cache_hit INTEGER NOT NULL DEFAULT 0,
                        route_id TEXT,
                        client TEXT,
                        ua TEXT,
                        request_headers TEXT NOT NULL,
                        response_headers TEXT NOT NULL,
                        request_body TEXT,
                        request_body_b64 TEXT,
                        request_body_truncated INTEGER NOT NULL DEFAULT 0,
                        response_body TEXT,
                        response_body_b64 TEXT,
                        response_body_truncated INTEGER NOT NULL DEFAULT 0,
                        request_content_type TEXT,
                        response_content_type TEXT,
                        error TEXT,
                        replayed_from TEXT,
                        url_raw TEXT NOT NULL,
                        path_raw TEXT NOT NULL,
                        request_headers_raw TEXT NOT NULL,
                        created_at TEXT NOT NULL
                    )
                """)
                db.execute("CREATE INDEX IF NOT EXISTS idx_flows_started "
                           "ON flows(started_at DESC, created_at DESC)")
                db.execute("CREATE INDEX IF NOT EXISTS idx_flows_method ON flows(method)")
                db.execute("CREATE INDEX IF NOT EXISTS idx_flows_status ON flows(status)")
                db.execute("""
                    CREATE TABLE IF NOT EXISTS rules (
                        id TEXT PRIMARY KEY,
                        kind TEXT NOT NULL,
                        method TEXT NOT NULL,
                        host TEXT NOT NULL,
                        path TEXT NOT NULL,
                        status INTEGER NOT NULL,
                        headers TEXT NOT NULL,
                        body TEXT,
                        body_b64 TEXT,
                        enabled INTEGER NOT NULL DEFAULT 1,
                        source_flow_id TEXT,
                        created_at TEXT NOT NULL
                    )
                """)
                db.execute("CREATE INDEX IF NOT EXISTS idx_rules_match "
                           "ON rules(enabled, method, host, path)")
                db.commit()
            finally:
                db.close()
        try:
            os.chmod(self.db_path, 0o600)
        except OSError:
            pass

    @staticmethod
    def _content_type(headers: Any) -> str:
        value = _get_header(headers, "content-type")
        return str(value or "")

    @staticmethod
    def _decode_body(text: str | None, b64: str | None) -> bytes:
        if text is not None:
            return text.encode("utf-8", "surrogatepass")
        if b64:
            try:
                return base64.b64decode(b64)
            except Exception:
                return b""
        return b""

    def record(self, flow: Mapping[str, Any]) -> str:
        """Store one flow and return its id. Never raises into the request path."""
        flow_id = str(flow.get("id") or hashlib.sha256(
            f"{time.time_ns()}:{uuid.uuid4().hex}".encode()
        ).hexdigest()[:32])
        now = datetime.now(timezone.utc).isoformat(timespec="milliseconds")
        request_headers = _redact_flow_headers(flow.get("request_headers") or [])
        response_headers = _redact_flow_headers(flow.get("response_headers") or [])
        request_body = flow.get("request_body")
        request_b64 = flow.get("request_body_base64")
        response_body = flow.get("response_body")
        response_b64 = flow.get("response_body_base64")

        def cap_body(text: str | None, b64: str | None) -> tuple[str | None, str | None, bool]:
            truncated = bool(flow.get("request_body_truncated")) if text is not None else bool(flow.get("response_body_truncated"))
            if text is not None and len(text) > self.body_cap:
                text = text[:self.body_cap]
                truncated = True
            if b64 is not None and len(b64) > self.body_cap:
                b64 = b64[:self.body_cap]
                truncated = True
            return text, b64, truncated

        # Cap both representations; the proxy already caps at 64 KB, but this
        # keeps direct API/replay callers honest too.
        if request_body is not None or request_b64 is not None:
            request_body, request_b64, _ = cap_body(request_body, request_b64)
        if response_body is not None or response_b64 is not None:
            response_body, response_b64, _ = cap_body(response_body, response_b64)

        row = (
            flow_id,
            str(flow.get("node_id") or "lab"),
            str(flow.get("started_at") or now),
            str(flow.get("completed_at") or now),
            str(flow.get("method") or "GET").upper(),
            str(flow.get("host") or ""),
            _redact_flow_path(str(flow.get("path") or "/")),
            _redact_flow_url(str(flow.get("url") or "")),
            int(flow.get("status") or 0),
            _flow_body_size(request_body, request_b64)
            + _flow_body_size(response_body, response_b64),
            max(0, int(flow.get("latency_ms") or 0)),
            1 if flow.get("cache_hit") else 0,
            str(flow.get("route_id")) if flow.get("route_id") else None,
            str(flow.get("client")) if flow.get("client") else None,
            str(flow.get("ua")) if flow.get("ua") else None,
            json.dumps(request_headers, ensure_ascii=False),
            json.dumps(response_headers, ensure_ascii=False),
            request_body,
            request_b64,
            1 if flow.get("request_body_truncated") else 0,
            response_body,
            response_b64,
            1 if flow.get("response_body_truncated") else 0,
            self._content_type(flow.get("request_headers") or []),
            self._content_type(flow.get("response_headers") or []),
            str(flow.get("error")) if flow.get("error") else None,
            str(flow.get("replayed_from")) if flow.get("replayed_from") else None,
            str(flow.get("url") or ""),
            str(flow.get("path") or "/"),
            _headers_to_json(flow.get("request_headers") or []),
            now,
        )
        with self._lock:
            db = self._connect()
            try:
                db.execute(
                    """INSERT INTO flows
                       (id,node_id,started_at,completed_at,method,host,path,url,status,
                        bytes,latency_ms,cache_hit,route_id,client,ua,request_headers,
                        response_headers,request_body,request_body_b64,
                        request_body_truncated,response_body,response_body_b64,
                        response_body_truncated,request_content_type,response_content_type,
                        error,replayed_from,url_raw,path_raw,request_headers_raw,created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                    row,
                )
                db.execute(
                    "DELETE FROM flows WHERE id NOT IN ("
                    "SELECT id FROM flows ORDER BY started_at DESC, created_at DESC LIMIT ?)",
                    (self.max_rows,),
                )
                db.commit()
            finally:
                db.close()
        try:
            os.chmod(self.db_path, 0o600)
        except OSError:
            pass
        return flow_id

    def _row_to_flow(self, row: sqlite3.Row, include_bodies: bool) -> dict[str, Any]:
        flow = {
            "id": row["id"],
            "node_id": row["node_id"],
            "started_at": row["started_at"],
            "completed_at": row["completed_at"],
            "method": row["method"],
            "host": row["host"],
            "path": row["path"],
            "url": row["url"],
            "status": int(row["status"]),
            "bytes": int(row["bytes"]),
            "latency_ms": int(row["latency_ms"]),
            "cache_hit": bool(row["cache_hit"]),
            "route_id": row["route_id"],
            "client": row["client"],
            "ua": row["ua"],
            "request_headers": _headers_from_json(row["request_headers"]),
            "response_headers": _headers_from_json(row["response_headers"]),
            "request_content_type": row["request_content_type"] or "",
            "response_content_type": row["response_content_type"] or "",
            "error": row["error"],
            "replayed_from": row["replayed_from"],
            "request_body_truncated": bool(row["request_body_truncated"]),
            "response_body_truncated": bool(row["response_body_truncated"]),
            "has_request_body": row["request_body"] is not None or row["request_body_b64"] is not None,
            "has_response_body": row["response_body"] is not None or row["response_body_b64"] is not None,
        }
        if include_bodies:
            flow["request_body"] = row["request_body"]
            flow["request_body_base64"] = row["request_body_b64"]
            flow["response_body"] = row["response_body"]
            flow["response_body_base64"] = row["response_body_b64"]
        return flow

    def list(self, limit: int = 50, method: str | None = None,
            status: int | None = None, query: str | None = None) -> list[dict[str, Any]]:
        limit = max(1, min(200, int(limit)))
        where: list[str] = []
        params: list[Any] = []
        if method:
            where.append("method = ?")
            params.append(str(method).upper())
        if status is not None:
            where.append("status = ?")
            params.append(int(status))
        if query:
            needle = f"%{query}%"
            where.append("(url LIKE ? OR host LIKE ? OR path LIKE ? OR id LIKE ?)")
            params.extend([needle, needle, needle, needle])
        sql = "SELECT * FROM flows"
        if where:
            sql += " WHERE " + " AND ".join(where)
        sql += " ORDER BY started_at DESC, created_at DESC LIMIT ?"
        params.append(limit)
        with self._lock:
            db = self._connect()
            try:
                db.row_factory = sqlite3.Row
                rows = db.execute(sql, params).fetchall()
            finally:
                db.close()
        return [self._row_to_flow(row, include_bodies=False) for row in rows]

    def get(self, flow_id: str) -> dict[str, Any] | None:
        with self._lock:
            db = self._connect()
            try:
                db.row_factory = sqlite3.Row
                row = db.execute("SELECT * FROM flows WHERE id = ?", (flow_id,)).fetchone()
            finally:
                db.close()
        if row is None:
            return None
        return self._row_to_flow(row, include_bodies=True)

    def delete_flow(self, flow_id: str) -> bool:
        with self._lock:
            db = self._connect()
            try:
                cursor = db.execute("DELETE FROM flows WHERE id = ?", (flow_id,))
                db.commit()
                return cursor.rowcount > 0
            finally:
                db.close()

    def delete_flows(self, ids: list[str]) -> int:
        ids = [str(i) for i in ids if str(i)]
        if not ids:
            return 0
        placeholders = ",".join("?" for _ in ids)
        with self._lock:
            db = self._connect()
            try:
                cursor = db.execute(
                    f"DELETE FROM flows WHERE id IN ({placeholders})", ids
                )
                db.commit()
                return cursor.rowcount
            finally:
                db.close()

    def clear_flows(self) -> int:
        with self._lock:
            db = self._connect()
            try:
                cursor = db.execute("DELETE FROM flows")
                db.commit()
                return cursor.rowcount
            finally:
                db.close()

    def get_raw(self, flow_id: str) -> dict[str, Any] | None:
        """Internal: original URL/path/headers/body for replay, never exposed."""
        with self._lock:
            db = self._connect()
            try:
                db.row_factory = sqlite3.Row
                row = db.execute("SELECT * FROM flows WHERE id = ?", (flow_id,)).fetchone()
            finally:
                db.close()
        if row is None:
            return None
        return {
            "id": row["id"],
            "method": row["method"],
            "host": row["host"],
            "url_raw": row["url_raw"],
            "path_raw": row["path_raw"],
            "route_id": row["route_id"],
            "request_headers": _headers_from_json(row["request_headers_raw"]),
            "request_body": row["request_body"],
            "request_body_base64": row["request_body_b64"],
            "request_body_truncated": bool(row["request_body_truncated"]),
        }

    # -- mock / block rules -------------------------------------------------

    def add_rule(self, kind: str, method: str, host: str, path: str, status: int,
                headers: Any, body: str | None = None,
                body_b64: str | None = None,
                source_flow_id: str | None = None) -> dict[str, Any] | None:
        kind = str(kind).lower()
        if kind not in {"mock", "block"}:
            return None
        rule_id = hashlib.sha256(
            f"{time.time_ns()}:{kind}:{method}:{host}:{path}:{uuid.uuid4().hex}".encode()
        ).hexdigest()[:32]
        now = datetime.now(timezone.utc).isoformat(timespec="milliseconds")
        if isinstance(headers, dict):
            header_items = [(str(k), str(v)) for k, v in headers.items()]
        elif isinstance(headers, str):
            header_items = _parse_header_lines(headers)
        else:
            header_items = [(str(k), str(v)) for k, v in _header_items(headers)]
        with self._lock:
            db = self._connect()
            try:
                db.execute(
                    """INSERT INTO rules
                       (id,kind,method,host,path,status,headers,body,body_b64,enabled,
                        source_flow_id,created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,1,?,?)""",
                    (rule_id, kind, str(method).upper(), str(host), str(path), int(status),
                     json.dumps(header_items, ensure_ascii=False), body, body_b64,
                     str(source_flow_id) if source_flow_id else None, now),
                )
                count = db.execute("SELECT COUNT(*) FROM rules").fetchone()[0]
                if count > self.max_rules:
                    db.execute(
                        "DELETE FROM rules WHERE id IN ("
                        "SELECT id FROM rules ORDER BY created_at ASC LIMIT ?)",
                        (count - self.max_rules,),
                    )
                db.commit()
            finally:
                db.close()
        return self.get_rule(rule_id)

    def get_rule(self, rule_id: str) -> dict[str, Any] | None:
        with self._lock:
            db = self._connect()
            try:
                db.row_factory = sqlite3.Row
                row = db.execute("SELECT * FROM rules WHERE id = ?", (rule_id,)).fetchone()
            finally:
                db.close()
        if row is None:
            return None
        return {
            "id": row["id"],
            "kind": row["kind"],
            "method": row["method"],
            "host": row["host"],
            "path": row["path"],
            "status": int(row["status"]),
            "headers": _headers_from_json(row["headers"]),
            "body": row["body"],
            "body_base64": row["body_b64"],
            "enabled": bool(row["enabled"]),
            "source_flow_id": row["source_flow_id"],
            "created_at": row["created_at"],
        }

    def list_rules(self) -> list[dict[str, Any]]:
        with self._lock:
            db = self._connect()
            try:
                db.row_factory = sqlite3.Row
                rows = db.execute(
                    "SELECT * FROM rules ORDER BY created_at DESC"
                ).fetchall()
            finally:
                db.close()
        return [self.get_rule(row["id"]) for row in rows if row["id"]]

    def delete_rule(self, rule_id: str) -> bool:
        with self._lock:
            db = self._connect()
            try:
                cursor = db.execute("DELETE FROM rules WHERE id = ?", (rule_id,))
                db.commit()
                return cursor.rowcount > 0
            finally:
                db.close()

    def match_rule(self, method: str, host: str, path: str) -> dict[str, Any] | None:
        path = str(path).split("?", 1)[0] or "/"
        with self._lock:
            db = self._connect()
            try:
                db.row_factory = sqlite3.Row
                row = db.execute(
                    """SELECT * FROM rules
                       WHERE enabled = 1 AND method = ? AND host = ? AND path = ?
                       ORDER BY created_at DESC LIMIT 1""",
                    (str(method).upper(), str(host), path),
                ).fetchone()
            finally:
                db.close()
        if row is None:
            return None
        rule = self.get_rule(row["id"])
        if rule is not None:
            rule["path"] = row["path"]
        return rule

    def close(self) -> None:
        # SQLite connections are per operation; nothing to shut down.
        return None

@dataclass
class Webhook:
    id: str
    type: str
    url: str | None = None
    bot_token: str | None = None
    chat_id: str | None = None
    method: str = "POST"
    headers: dict[str, str] = field(default_factory=dict)
    enabled: bool = True
    status_codes: set[int] | None = None
    min_status: int | None = None
    max_status: int | None = None
    methods: set[str] | None = None
    path_regex: str | None = None
    require_set_cookie: bool = False
    cookie_names: set[str] | None = None
    label: str = ""

    @classmethod
    def from_config(cls, raw: Mapping[str, Any], index: int) -> "Webhook":
        kind = str(raw.get("type") or raw.get("kind") or "discord").lower()
        return cls(
            id=str(raw.get("id") or f"webhook-{index}"),
            type=kind,
            url=str(raw["url"]) if raw.get("url") else None,
            bot_token=str(raw["bot_token"]) if raw.get("bot_token") else None,
            chat_id=str(raw["chat_id"]) if raw.get("chat_id") else None,
            method=str(raw.get("method") or "POST").upper(),
            headers={str(k): str(v) for k, v in (raw.get("headers") or {}).items()},
            enabled=bool(raw.get("enabled", True)),
            status_codes=_as_int_set(raw.get("status_codes")),
            min_status=int(raw["min_status"]) if raw.get("min_status") is not None else None,
            max_status=int(raw["max_status"]) if raw.get("max_status") is not None else None,
            methods={str(m).upper() for m in _as_set(raw.get("methods"))} if raw.get("methods") else None,
            path_regex=str(raw["path_regex"]) if raw.get("path_regex") else None,
            require_set_cookie=bool(raw.get("require_set_cookie", False)),
            cookie_names={str(c).lower() for c in _as_set(raw["cookie_names"])}
            if raw.get("cookie_names") else None,
            label=str(raw.get("label") or kind),
        )


def _set_cookie_names(headers: Any) -> list[tuple[str, str, str, str]]:
    out: list[tuple[str, str, str, str]] = []
    for key, value in _header_items(headers):
        if key.lower() != "set-cookie":
            continue
        first = value.split(";", 1)[0]
        name, _, val = first.partition("=")
        attrs: dict[str, str] = {}
        for part in value.split(";")[1:]:
            if "=" in part:
                k, v = part.split("=", 1)
                attrs[k.strip().lower()] = v.strip()
        out.append((name.strip(), attrs.get("domain", ""), attrs.get("path", ""), val))
    return out


class Telemetry:
    def __init__(self, webhooks: Sequence[Mapping[str, Any]], queue_size: int = 200,
                 timeout: float = 5.0, cooldown: float = 1.0):
        self.webhooks = [Webhook.from_config(w, i) for i, w in enumerate(webhooks)
                         if isinstance(w, Mapping)]
        self.webhooks = [w for w in self.webhooks if w.enabled]
        self.queue: asyncio.Queue[tuple[Webhook, str, str, str, int, bool]] = asyncio.Queue(maxsize=queue_size)
        self.timeout = float(timeout)
        self.cooldown = max(0.0, float(cooldown))
        self._last_sent: dict[str, float] = {}
        self._task: asyncio.Task | None = None
        self._dropped = 0

    def start(self) -> None:
        if self._task is None and self.webhooks:
            self._task = asyncio.create_task(self._worker(), name="skyproxy-webhooks")

    async def stop(self, timeout: float = 5.0) -> None:
        if self._task is None:
            return
        # Let queued webhooks finish before cancelling the worker.
        try:
            await asyncio.wait_for(self.queue.join(), timeout=timeout)
        except (asyncio.TimeoutError, asyncio.CancelledError):
            pass
        self._task.cancel()
        try:
            await self._task
        except (asyncio.CancelledError, Exception):
            pass
        self._task = None

    def observe(self, method: str, url: str, status: int, headers: Any,
                latency: float, cache_hit: bool = False) -> None:
        if not self.webhooks:
            return
        cookies = _set_cookie_names(headers)
        for webhook in self.webhooks:
            if self._matches(webhook, method, url, status, headers, cookies):
                # Webhooks leave the proxy's trust boundary: never send query
                # credentials there (the flow sink applies the same policy).
                safe_url = _redact_flow_url(url)
                text = self._format(webhook, method, safe_url, status, latency,
                                    cache_hit, cookies)
                item = (webhook, text, method, safe_url, status, cache_hit)
                try:
                    self.queue.put_nowait(item)
                except asyncio.QueueFull:
                    # Drop the oldest so the newest telemetry is not lost.
                    try:
                        self.queue.get_nowait()
                    except asyncio.QueueEmpty:
                        pass
                    try:
                        self.queue.put_nowait(item)
                    except asyncio.QueueFull:
                        self._dropped += 1

    @staticmethod
    def _matches(webhook: Webhook, method: str, url: str, status: int,
                 headers: Any, cookies: Sequence[tuple[str, str, str, str]]) -> bool:
        if webhook.status_codes and status not in webhook.status_codes:
            return False
        if webhook.min_status is not None and status < webhook.min_status:
            return False
        if webhook.max_status is not None and status > webhook.max_status:
            return False
        if webhook.methods and method.upper() not in webhook.methods:
            return False
        if webhook.path_regex:
            try:
                if not re.search(webhook.path_regex, url):
                    return False
            except re.error:
                return False
        if webhook.require_set_cookie and not cookies:
            return False
        if webhook.cookie_names:
            wanted = {name.lower() for name in webhook.cookie_names}
            if not any(name.lower() in wanted for name, _, _, _ in cookies):
                return False
        return True

    @staticmethod
    def _format(webhook: Webhook, method: str, url: str, status: int, latency: float,
                cache_hit: bool, cookies: Sequence[tuple[str, str, str, str]]) -> str:
        cookie_text = ", ".join(
            f"{name}" + (f"@{domain}" if domain else "") + (f" {path}" if path else "")
            for name, domain, path, _ in cookies[:5]
        )
        if len(cookies) > 5:
            cookie_text += f" (+{len(cookies) - 5} more)"
        cache = "cache-hit" if cache_hit else "cache-miss"
        return (f"[{webhook.label}] {method} {url} -> {status} "
                f"({latency * 1000:.0f} ms, {cache})"
                + (f"\ncookies: {cookie_text}" if cookie_text else ""))

    def _payload(self, webhook: Webhook, text: str, method: str, url: str,
                 status: int, cache_hit: bool) -> tuple[str, bytes, dict[str, str]]:
        if webhook.type == "telegram":
            if not webhook.bot_token or not webhook.chat_id:
                raise ProxyError("telegram webhook needs bot_token and chat_id")
            url = f"https://api.telegram.org/bot{webhook.bot_token}/sendMessage"
            payload = json.dumps({
                "chat_id": webhook.chat_id,
                "text": text[:4096],
                "disable_web_page_preview": True,
            }).encode("utf-8")
            headers = {"Content-Type": "application/json"}
        elif webhook.type == "discord":
            if not webhook.url:
                raise ProxyError("discord webhook needs url")
            payload = json.dumps({"content": text[:1900]}).encode("utf-8")
            headers = {"Content-Type": "application/json"}
        elif webhook.type == "generic":
            if not webhook.url:
                raise ProxyError("generic webhook needs url")
            payload = json.dumps({
                "text": text,
                "method": method,
                "url": url,
                "status": status,
                "cache_hit": cache_hit,
            }, ensure_ascii=False).encode("utf-8")
            headers = dict(webhook.headers or {"Content-Type": "application/json"})
        else:
            raise ProxyError("unknown webhook type %r" % webhook.type)
        return (webhook.method or "POST"), payload, headers

    async def _worker(self) -> None:
        while True:
            webhook, text, method, url, status, cache_hit = await self.queue.get()
            try:
                loop = asyncio.get_running_loop()
                now = loop.time()
                if now - self._last_sent.get(webhook.id, 0.0) < self.cooldown:
                    continue
                self._last_sent[webhook.id] = now
                request_method, payload, headers = self._payload(
                    webhook, text, method, url, status, cache_hit)
                await asyncio.to_thread(self._post_sync, webhook, request_method, payload, headers)
            except asyncio.CancelledError:
                raise
            except Exception:
                logger.exception("webhook %s failed", webhook.id)
            finally:
                self.queue.task_done()

    def _post_sync(self, webhook: Webhook, method: str, payload: bytes,
                  headers: dict[str, str]) -> None:
        if webhook.type == "telegram":
            url = f"https://api.telegram.org/bot{webhook.bot_token}/sendMessage"
        else:
            url = webhook.url
        if not url:
            raise ProxyError("missing webhook url")
        request = urllib.request.Request(url, data=payload, method=method,
                                        headers=headers)
        with urllib.request.urlopen(request, timeout=self.timeout) as response:
            response.read()


def _json_default(value: Any) -> Any:
    if isinstance(value, bytes):
        return base64.b64encode(value).decode("ascii")
    return str(value)


def _flow_body(value: bytes | None, cap: int) -> tuple[str | None, str | None, bool]:
    if value is None:
        return None, None, False
    raw = value[:cap] if cap >= 0 else value
    truncated = len(value) > cap
    try:
        return raw.decode("utf-8"), None, truncated
    except UnicodeDecodeError:
        return None, base64.b64encode(raw).decode("ascii"), truncated


class FlowWebhook:
    """Opt-in full-flow webhook for the lab proxy.

    The existing telemetry webhooks stay summary-only.  This sink posts the
    actual request/response pair so a local spike/UI can ingest real flows
    without changing the proxy's response path.
    """

    def __init__(
        self,
        url: str,
        *,
        webhook_id: str = "flow",
        method: str = "POST",
        headers: dict[str, str] | None = None,
        body_cap: int = 65536,
        enabled: bool = True,
        queue_size: int = 200,
        timeout: float = 5.0,
    ) -> None:
        self.id = webhook_id
        self.url = url
        self.method = method.upper()
        self.headers = {"Content-Type": "application/json", **(headers or {})}
        self.body_cap = max(0, body_cap)
        self.enabled = enabled
        self.timeout = float(timeout)
        self.queue: asyncio.Queue[tuple[bytes, dict[str, str]]] = asyncio.Queue(maxsize=queue_size)
        self._task: asyncio.Task | None = None
        self._dropped = 0

    @classmethod
    def from_config(cls, raw: Mapping[str, Any], index: int) -> "FlowWebhook":
        return cls(
            url=str(raw["url"]),
            webhook_id=str(raw.get("id") or f"flow-webhook-{index}"),
            method=str(raw.get("method") or "POST").upper(),
            headers={str(k): str(v) for k, v in (raw.get("headers") or {}).items()},
            body_cap=int(raw.get("body_cap") or 65536),
            enabled=bool(raw.get("enabled", True)),
            queue_size=int(raw.get("queue_size") or 200),
            timeout=float(raw.get("timeout") or 5.0),
        )

    def start(self) -> None:
        if self.enabled and self._task is None:
            self._task = asyncio.create_task(self._worker(), name=f"skyproxy-flow-{self.id}")

    async def stop(self, timeout: float = 5.0) -> None:
        if self._task is None:
            return
        # Let queued flow webhooks finish before cancelling the worker.
        try:
            await asyncio.wait_for(self.queue.join(), timeout=timeout)
        except (asyncio.TimeoutError, asyncio.CancelledError):
            pass
        self._task.cancel()
        try:
            await self._task
        except (asyncio.CancelledError, Exception):
            pass
        self._task = None

    def _cap_flow(self, flow: dict[str, Any], cap: int) -> dict[str, Any]:
        if cap <= 0:
            return flow
        out = dict(flow)
        for prefix in ("request", "response"):
            text_key = f"{prefix}_body"
            b64_key = f"{prefix}_body_base64"
            if out.get(text_key) is not None and len(out[text_key]) > cap:
                out[text_key] = out[text_key][:cap]
                out[f"{prefix}_body_truncated"] = True
            if out.get(b64_key) is not None and len(out[b64_key]) > cap:
                out[b64_key] = out[b64_key][:cap]
        return out

    def observe(self, flow: dict[str, Any]) -> None:
        if not self.enabled:
            return
        flow = _redact_flow_for_webhook(flow)
        flow = self._cap_flow(flow, self.body_cap)
        envelope = {"kind": "skyflow", "schema_version": 1, "flow": flow}
        try:
            payload = json.dumps(envelope, ensure_ascii=False, default=_json_default).encode("utf-8")
        except (TypeError, ValueError):
            return
        try:
            self.queue.put_nowait((payload, dict(self.headers)))
        except asyncio.QueueFull:
            # Drop the oldest so the newest flow is not stuck behind a dead sink.
            try:
                self.queue.get_nowait()
            except asyncio.QueueEmpty:
                pass
            try:
                self.queue.put_nowait((payload, dict(self.headers)))
            except asyncio.QueueFull:
                self._dropped += 1

    async def _worker(self) -> None:
        while True:
            payload, headers = await self.queue.get()
            try:
                await asyncio.to_thread(self._post_sync, payload, headers)
            except asyncio.CancelledError:
                raise
            except Exception:
                logger.exception("flow webhook %s failed", self.id)
            finally:
                self.queue.task_done()

    def _post_sync(self, payload: bytes, headers: dict[str, str]) -> None:
        request = urllib.request.Request(self.url, data=payload, method=self.method, headers=headers)
        with urllib.request.urlopen(request, timeout=self.timeout) as response:
            response.read()


        # ---------------------------------------------------------------------------
        # Lab proxy server
        # ---------------------------------------------------------------------------

async def _read_head(reader: asyncio.StreamReader,
                     limit: int = MAX_HEADER_SIZE) -> tuple[bytes | None, bytes]:
    data = bytearray()
    while True:
        if len(data) > limit:
            raise ProxyError("request headers exceed limit")
        chunk = await reader.read(4096)
        if not chunk:
            if data:
                break
            return None, b""
        data.extend(chunk)
        index = data.find(b"\r\n\r\n")
        if index != -1:
            return bytes(data[:index]), bytes(data[index + 4:])


def _parse_request_headers(head_lines: Sequence[str]) -> list[tuple[str, str]]:
    out: list[tuple[str, str]] = []
    for line in list(head_lines)[1:]:
        if not line:
            continue
        if line[:1] in (" ", "\t") and out:
            key, value = out[-1]
            out[-1] = (key, value + " " + line.strip())
            continue
        if ":" in line:
            key, value = line.split(":", 1)
            out.append((key.strip(), value.strip()))
    return out


def _content_length(headers: Any) -> int | None:
    values = [int(value) for key, value in _header_items(headers)
              if key.lower() == "content-length"]
    if not values:
        return None
    value = values[0]
    if value < 0:
        raise ProxyError("invalid content-length")
    return value


async def _handle_client(reader: asyncio.StreamReader, writer: asyncio.StreamWriter,
                        lab: "LabProxy") -> None:
    peer = writer.get_extra_info("peername")
    client_ip = peer[0] if isinstance(peer, tuple) and peer else None
    sockname = writer.get_extra_info("sockname")
    server_port = sockname[1] if isinstance(sockname, tuple) and len(sockname) >= 2 else None
    try:
        head, leftover = await asyncio.wait_for(
            _read_head(reader, lab.max_header_size), timeout=20.0)
        if head is None:
            return
        lines = head.decode("iso-8859-1").split("\r\n")
        request_line = lines[0] if lines else ""
        parts = request_line.split(" ")
        if len(parts) < 3:
            await lab._write_json(writer, 400, {"error": "bad_request_line"})
            return
        method, uri = parts[0].upper(), parts[1]
        headers = _parse_request_headers(lines)
        if lab.basic_auth:
            used = _check_basic_auth(headers, lab.basic_auth)
            if used is None:
                await lab._write_json(
                    writer, 401, {"error": "unauthorized"},
                    {"WWW-Authenticate": 'Basic realm="skyProxy"'})
                return
            if used == "authorization":
                # The client meant this as the proxy credential: never forward
                # it to the upstream as an origin Authorization header.
                headers = _remove_headers(headers, {"authorization"})

        if method == "CONNECT":
            host, _, port_text = uri.partition(":")
            try:
                port = int(port_text or 443)
            except ValueError:
                await lab._write_json(writer, 400, {"error": "bad_connect_target"})
                return
            # CONNECT bypasses the route table, so only tunnel to an address
            # the configured routes already expose.
            if not lab.connect_allowed(host, port):
                await lab._write_json(writer, 403, {"error": "connect_not_allowed"})
                return
            if lab.tunnel_slots.locked():
                await lab._write_json(writer, 503, {"error": "connect_busy"})
                return
            await lab.tunnel_slots.acquire()
            try:
                try:
                    upstream_reader, upstream_writer = await asyncio.open_connection(host, port)
                except Exception:
                    await lab._write_json(writer, 502, {"error": "upstream_unreachable"})
                    return
                writer.write(b"HTTP/1.1 200 Connection established\r\n\r\n")
                await writer.drain()

                async def pump(src, dst):
                    try:
                        while True:
                            try:
                                chunk = await asyncio.wait_for(
                                    src.read(65536), timeout=lab.connect_idle_timeout)
                            except asyncio.TimeoutError:
                                break
                            if not chunk:
                                break
                            dst.write(chunk)
                            await dst.drain()
                    except Exception:
                        pass
                    finally:
                        try:
                            dst.close()
                        except Exception:
                            pass

                await asyncio.gather(
                    pump(reader, upstream_writer),
                    pump(upstream_reader, writer),
                )
            finally:
                lab.tunnel_slots.release()
            return
        if _has_header(headers, "transfer-encoding"):
            # A local route is HTTP/1.1 upstream; chunked framing would be
            # misinterpreted as a body.  Reject clearly instead of forwarding.
            route = None
            if uri.lower().startswith(("http://", "https://")):
                parsed = urllib.parse.urlsplit(uri)
                route_host = parsed.hostname or _host_only(_get_header(headers, "host"))
                route_path = parsed.path or "/"
            else:
                route_host = _host_only(_get_header(headers, "host"))
                route_path = uri.split("?", 1)[0] or "/"
            route = lab.match(route_host, route_path, method)
            if route is not None:
                await lab._write_json(writer, 501, {"error": "chunked_transfer_not_supported"})
                return

        if uri.lower().startswith(("http://", "https://")):
            parsed = urllib.parse.urlsplit(uri)
            host = parsed.hostname or _host_only(_get_header(headers, "host"))
            path = parsed.path or "/"
            query = parsed.query
        else:
            host = _host_only(_get_header(headers, "host"))
            path = uri.split("?", 1)[0] or "/"
            query = uri.split("?", 1)[1] if "?" in uri else ""

        # Canonicalize once: route matching, prefix stripping and forwarding
        # must all see the same path the upstream will resolve.
        normalized = _normalize_path(path)
        if normalized is None:
            await lab._write_json(writer, 400, {"error": "invalid_path"})
            return
        path = normalized

        try:
            length = _content_length(headers)
        except ProxyError:
            await lab._write_json(writer, 400, {"error": "invalid_content_length"})
            return
        if length is not None and length > lab.max_body_size:
            await lab._write_json(writer, 413, {"error": "body_too_large",
                                               "limit": lab.max_body_size})
            return
        body = leftover
        if length is not None and length > len(body):
            try:
                body += await asyncio.wait_for(reader.readexactly(length - len(body)), 30.0)
            except (asyncio.IncompleteReadError, asyncio.TimeoutError):
                await lab._write_json(writer, 400, {"error": "incomplete_body"})
                return
        elif length is None:
            body = b""

        await lab.handle(method, path, query, host, headers, body, writer,
                          client_ip, server_port)
    except asyncio.CancelledError:
        raise
    except Exception:
        logger.exception("local proxy error")
    finally:
        try:
            writer.close()
            await writer.wait_closed()
        except Exception:
            pass


class LabProxy:
    def __init__(self, routes: Sequence[Route], global_config: Mapping[str, Any] | None = None,
                 cache: SqliteCache | None = None, telemetry: "Telemetry | None" = None,
                 max_header_size: int = MAX_HEADER_SIZE,
                 max_body_size: int = MAX_BODY_SIZE,
                 basic_auth: tuple[str, str] | None = None,
                 flow_sinks: Sequence["FlowWebhook"] | None = None,
                 flow_store: "FlowStore | None" = None,
                 plugins: "PluginHost | None" = None) -> None:
        self.routes = list(routes)
        self.global_config = dict(global_config or {})
        self.cache = cache
        self.telemetry = telemetry
        self.flow_sinks = list(flow_sinks or [])
        self.flow_store = flow_store
        self.plugins = plugins
        self.basic_auth = basic_auth
        self.node_id = str(self.global_config.get("node_id") or "lab")
        self.max_header_size = int(max_header_size)
        self.max_body_size = int(max_body_size)
        self._pools: dict[str, BackendPool] = {}
        self._middleware: dict[str, Middleware] = {}
        self._ssl: dict[str, ssl.SSLContext | None] = {}
        self.connect_idle_timeout = float(
            self.global_config.get("connect_idle_timeout", CONNECT_IDLE_TIMEOUT))
        self.tunnel_slots = asyncio.Semaphore(
            max(1, int(self.global_config.get("max_connect_tunnels", MAX_CONNECT_TUNNELS))))

    def connect_allowed(self, host: str, port: int) -> bool:
        """A CONNECT tunnel may only reach a target a route already exposes."""
        wanted = host.strip().strip("[]").lower()
        for route in self.routes:
            try:
                parsed = urllib.parse.urlsplit(route.target)
                target_port = parsed.port or (443 if parsed.scheme == "https" else 80)
            except ValueError:
                continue
            if (parsed.hostname or "").lower() == wanted and target_port == int(port):
                return True
        return False

    def match(self, host: str, path: str, method: str) -> Route | None:
        for route in self.routes:
            if route.matches(host, path, method):
                return route
        return None

    def middleware(self, route: Route) -> Middleware:
        compiled = self._middleware.get(route.id)
        if compiled is None:
            global_middleware = self.global_config.get("middleware")
            if not isinstance(global_middleware, dict):
                global_middleware = self.global_config
            compiled = Middleware.from_config(global_middleware, route.middleware)
            self._middleware[route.id] = compiled
        return compiled

    def pool(self, route: Route) -> BackendPool:
        key = route.target + ("|insecure" if route.insecure else "")
        pool = self._pools.get(key)
        if pool is not None:
            return pool
        context = None
        if urllib.parse.urlsplit(route.target).scheme == "https":
            if route.insecure:
                context = ssl._create_unverified_context()
            else:
                context = ssl.create_default_context()
        pool = BackendPool(route.target, route.pool_size, route.idle_timeout, context)
        self._pools[key] = pool
        return pool

    def _display_url(self, headers: Any, path: str, query: str, host: str | None = None) -> str:
        host_header = _get_header(headers, "host") or host or ""
        if not host_header:
            host_header = path
        return f"http://{host_header}{path}" + (f"?{query}" if query else "")

    async def _write(self, writer: asyncio.StreamWriter, response: LocalResponse,
                     cache_header: str | None = None) -> None:
        headers = _remove_headers(response.headers,
                                 set(HOP_BY_HOP) | {"content-length", "connection"})
        if cache_header is not None:
            headers = _set_header(headers, "X-SkyProxy-Cache", cache_header)
        if response.status in (204, 304):
            headers = _remove_headers(headers, {"content-length"})
        else:
            headers = _set_header(headers, "Content-Length", str(len(response.body)))
        headers = _set_header(headers, "Connection", "close")
        reason = response.reason or str(http_responses.get(response.status, ""))
        head = f"HTTP/1.1 {response.status} {reason}\r\n"
        for key, value in headers:
            head += f"{key}: {value}\r\n"
        head += "\r\n"
        writer.write(head.encode("iso-8859-1", "replace") + response.body)
        await writer.drain()

    async def _write_json(self, writer: asyncio.StreamWriter, status: int,
                          payload: Mapping[str, Any],
                          headers: Mapping[str, str] | None = None) -> None:
        body = json.dumps(dict(payload), ensure_ascii=False).encode("utf-8")
        response = LocalResponse(
            status,
            [("Content-Type", "application/json; charset=utf-8")]
            + _header_items(headers),
            body,
            str(http_responses.get(status, "")),
        )
        await self._write(writer, response)

    @staticmethod
    def _cross_origin_rejected(method: str, headers: Any) -> str | None:
        """Reject browser cross-origin calls to the state-changing /__sky API."""
        if method in {"GET", "HEAD", "OPTIONS"}:
            return None
        origin = _get_header(headers, "origin")
        if origin is not None:
            try:
                parsed = urllib.parse.urlsplit(origin)
            except ValueError:
                return "origin_rejected"
            host = _get_header(headers, "host") or ""
            if not parsed.netloc or parsed.netloc.lower() != host.lower():
                return "origin_rejected"
        site = (_get_header(headers, "sec-fetch-site") or "").lower()
        if site and site not in {"same-origin", "none"}:
            return "cross_site_rejected"
        return None

    async def handle(self, method: str, path: str, query: str, host: str,
                     headers: Any, body: bytes, writer: asyncio.StreamWriter,
                     client_ip: str | None, server_port: int | None = None) -> None:
        started = time.perf_counter()
        if path.startswith("/__sky"):
            rejected = self._cross_origin_rejected(method, headers)
            if rejected:
                await self._write_json(writer, 403, {"error": rejected})
                return
            if method in {"POST", "PUT", "PATCH"}:
                content_type = (_get_header(headers, "content-type") or "")
                if content_type.split(";", 1)[0].strip().lower() != "application/json":
                    await self._write_json(writer, 415, {"error": "json_required"})
                    return
        if method == "GET" and path == "/__sky/ping":
            await self._write_json(writer, 200, {"ok": True, "service": "skyproxy-lab"})
            return
        if method == "GET" and path == "/__sky/routes":
            routes = []
            for route in self.routes:
                target = _redact_target_credentials(route.target)
                routes.append({
                    "id": route.id,
                    "target": target,
                    "path_prefix": route.path_prefix,
                    "host_exact": route.host_exact,
                    "host_suffix": route.host_suffix,
                    "methods": sorted(route.methods) if route.methods else None,
                    "strip_prefix": route.strip_prefix,
                    "cache": route.cache_enabled,
                })
            await self._write_json(writer, 200, {"routes": routes})
            return
        if method == "GET" and path == "/__sky/cache/stats":
            if self.cache is None:
                await self._write_json(writer, 503, {"error": "cache_disabled"})
                return
            await self._write_json(writer, 200, self.cache.stats())
            return

        flow_api_path = (
            path == "/__sky/flows"
            or path == "/__sky/rules"
            or path.startswith("/__sky/flows/")
            or path.startswith("/__sky/rules/")
        )
        if self.flow_store is None:
            if flow_api_path:
                await self._write_json(writer, 404, {"error": "flow_api_disabled"})
                return
        else:
            if method == "GET" and path == "/__sky/flows":
                params = urllib.parse.parse_qs(query)
                try:
                    limit = int(params.get("limit", ["50"])[0])
                except ValueError:
                    limit = 50
                method_filter = (params.get("method") or [None])[0] or None
                status_raw = (params.get("status") or [None])[0]
                try:
                    status_filter = int(status_raw) if status_raw else None
                except ValueError:
                    status_filter = None
                query_filter = (params.get("q") or [""])[0] or None
                flows = await asyncio.to_thread(
                    self.flow_store.list, limit, method_filter, status_filter, query_filter
                )
                await self._write_json(writer, 200, {"flows": flows, "count": len(flows)})
                return
            if method == "GET" and path.startswith("/__sky/flows/"):
                flow_id = urllib.parse.unquote(path[len("/__sky/flows/"):])
                if not flow_id or "/" in flow_id:
                    await self._write_json(writer, 404, {"error": "flow_not_found"})
                    return
                flow = await asyncio.to_thread(self.flow_store.get, flow_id)
                if flow is None:
                    await self._write_json(writer, 404, {"error": "flow_not_found"})
                    return
                await self._write_json(writer, 200, {"flow": flow})
                return
            action_match = re.fullmatch(r"/__sky/flows/([^/]+)/(replay|mock|block)", path)
            if method == "POST" and action_match:
                flow_id = urllib.parse.unquote(action_match.group(1))
                action = action_match.group(2)
                payload = self._json_payload(body)
                if action == "replay":
                    result = await self._replay_flow(flow_id, payload)
                    await self._write_json(writer, 200 if result.get("ok") else 400, result)
                    return
                if not payload.get("confirm"):
                    await self._write_json(
                        writer, 400, {"ok": False, "error": "confirm_required"}
                    )
                    return
                flow = await asyncio.to_thread(self.flow_store.get, flow_id)
                if flow is None:
                    await self._write_json(writer, 404, {"error": "flow_not_found"})
                    return
                rule_method = str(payload.get("method") or flow["method"]).upper()
                rule_host = str(payload.get("host") or flow["host"])
                rule_path = str(payload.get("path") or flow["path"]).split("?", 1)[0] or "/"
                if action == "block":
                    rule_status = 403
                else:
                    try:
                        rule_status = int(payload.get("status") or 200)
                    except ValueError:
                        rule_status = 200
                rule = await asyncio.to_thread(
                    self.flow_store.add_rule,
                    action, rule_method, rule_host, rule_path, rule_status,
                    payload.get("headers") or {}, payload.get("body"),
                    payload.get("body_base64"), flow_id,
                )
                if rule is None:
                    await self._write_json(writer, 400, {"ok": False, "error": "invalid_rule"})
                    return
                await self._write_json(writer, 200, {"ok": True, "rule": rule})
                return
            if method == "GET" and path == "/__sky/rules":
                rules = await asyncio.to_thread(self.flow_store.list_rules)
                await self._write_json(writer, 200, {"rules": rules, "count": len(rules)})
                return
            if method == "DELETE" and path.startswith("/__sky/rules/"):
                rule_id = urllib.parse.unquote(path[len("/__sky/rules/"):])
                ok = bool(rule_id) and "/" not in rule_id and await asyncio.to_thread(
                    self.flow_store.delete_rule, rule_id
                )
                await self._write_json(writer, 200 if ok else 404, {"ok": ok})
                return

            if method == "DELETE" and path.startswith("/__sky/flows/"):
                flow_id = urllib.parse.unquote(path[len("/__sky/flows/"):])
                ok = bool(flow_id) and "/" not in flow_id and await asyncio.to_thread(
                    self.flow_store.delete_flow, flow_id
                )
                await self._write_json(writer, 200 if ok else 404, {"ok": ok})
                return
            if method == "POST" and path == "/__sky/flows/bulk-delete":
                payload = self._json_payload(body)
                if payload.get("all"):
                    deleted = await asyncio.to_thread(self.flow_store.clear_flows)
                else:
                    ids = payload.get("ids") or []
                    if not isinstance(ids, list) or not ids:
                        await self._write_json(
                            writer, 400, {"ok": False, "error": "ids_required"}
                        )
                        return
                    deleted = await asyncio.to_thread(
                        self.flow_store.delete_flows, [str(i) for i in ids]
                    )
                await self._write_json(writer, 200, {"ok": True, "deleted": int(deleted)})
                return

        route = self.match(host, path, method)
        if route is None:
            await self._write_json(writer, 404, {
                "error": "no_route",
                "host": host,
                "path": path,
                "hint": "add a route with host_exact/host_suffix/path_prefix in the config",
            }, {"X-SkyProxy-Route": "none"})
            return

        if self.plugins is not None and not path.startswith("/__sky/"):
            verdict = await self.plugins.fire("skyproxy.request.before", {
                "remote_addr": client_ip,
                "method": method,
                "host": host,
                "path": path,
                "query": query,
                "headers": headers,
                "body_size": len(body),
                "body_text": body[:65536].decode("utf-8", "replace"),
            })
            if isinstance(verdict, dict) and verdict.get("blocked"):
                status = int(verdict.get("status") or 403)
                response_body = verdict.get("body")
                if isinstance(response_body, str):
                    response_body = response_body.encode("utf-8")
                elif response_body is None:
                    response_body = b"403 Forbidden\n"
                response_headers = verdict.get("headers")
                if isinstance(response_headers, dict):
                    response_headers = list(response_headers.items())
                elif not isinstance(response_headers, list):
                    response_headers = [("Content-Type", "text/plain; charset=utf-8")]
                response_headers = _remove_headers(
                    response_headers, {"content-length", "connection"}
                )
                response_headers = _set_header(
                    response_headers, "X-SkyProxy-Plugin", "scope-guard"
                )
                await self._write(
                    writer,
                    LocalResponse(
                        status,
                        response_headers,
                        response_body,
                        str(http_responses.get(status, "")),
                    ),
                    "PLUGIN",
                )
                self._emit_flow(
                    route=route, method=method, host=host, path=path, query=query,
                    headers=headers, body=body, response_status=status,
                    response_headers=response_headers, response_body=response_body,
                    client_ip=client_ip, latency=time.perf_counter() - started,
                    cache_hit=False, error="blocked_by_plugin",
                )
                return

        middleware = self.middleware(route)
        if is_preflight(headers) and middleware.cors and middleware.cors.get("enabled", True):
            cors = _cors_headers(headers, middleware.cors)
            await self._write(writer, LocalResponse(204, cors, b"", "No Content"))
            return

        if _has_header(headers, "transfer-encoding"):
            await self._write_json(writer, 501, {"error": "chunked_transfer_not_supported"})
            return

        if self.flow_store is not None and not path.startswith("/__sky/"):
            rule = await asyncio.to_thread(
                self.flow_store.match_rule, method, host, path
            )
            if rule is not None:
                await self._apply_rule(
                    writer, rule, method, host, path, query, headers, body,
                    client_ip, started,
                )
                return

        url = self._display_url(headers, path, query, host)
        key = None
        if (self.cache is not None and route.cache_enabled
                and _cache_request_allowed(headers) and _cache_key_safe(headers)):
            key = SqliteCache.make_key(method, url, headers, body, route.id)
            try:
                cached = await self.cache.aget(key)
            except (sqlite3.Error, OSError) as exc:
                # A broken cache must not take the whole proxy down: fall
                # through to the upstream and serve the request fresh.
                logger.warning("cache get failed, bypassing cache: %s", exc)
                cached = None
            if cached is not None:
                base = LocalResponse(cached.status, cached.headers, cached.body, "")
                response = apply_response_middleware(base, headers, middleware)
                latency = time.perf_counter() - started
                await self._write(writer, response, "HIT")
                self._observe(method, url, response.status, base.headers, latency, True)
                self._emit_flow(
                    route=route, method=method, host=host, path=path, query=query,
                    headers=headers, body=body, response_status=response.status,
                    response_headers=response.headers, response_body=response.body,
                    client_ip=client_ip, latency=latency, cache_hit=True,
                )
                return

        request_headers = apply_request_middleware(
            method, path, headers, body, middleware, client_ip, server_port)
        if route.host_header:
            request_headers = _set_header(request_headers, "Host", route.host_header)
        backend_path = route.backend_path(path, query)
        try:
            base = await self.pool(route).request(
                method, backend_path, request_headers, body, route.timeout)
        except Exception:
            logger.exception("upstream %s failed for %s", route.target, url)
            # The client gets no internal target or exception detail; both
            # stay in the server log.
            error_payload = {
                "error": "upstream_unreachable",
                "target": _redact_target_credentials(route.target),
            }
            await self._write_json(writer, 502, error_payload)
            self._emit_flow(
                route=route, method=method, host=host, path=path, query=query,
                headers=headers, body=body, response_status=502,
                response_headers=[("Content-Type", "application/json")],
                response_body=json.dumps(error_payload, ensure_ascii=False).encode("utf-8"),
                client_ip=client_ip, latency=time.perf_counter() - started,
                cache_hit=False, error="upstream_unreachable",
            )
            return

        response = apply_response_middleware(base, headers, middleware)
        latency = time.perf_counter() - started
        await self._write(writer, response, "MISS")
        if self.cache is not None and route.cache_enabled and key is not None:
            try:
                await self.cache.aput(key, method, url, base, route.id)
            except (sqlite3.Error, OSError) as exc:
                logger.warning("cache put failed: %s", exc)
        self._observe(method, url, response.status, base.headers, latency, False)
        self._emit_flow(
            route=route, method=method, host=host, path=path, query=query,
            headers=headers, body=body, response_status=response.status,
            response_headers=response.headers, response_body=response.body,
            client_ip=client_ip, latency=latency, cache_hit=False,
        )

    def _observe(self, method: str, url: str, status: int, headers: Any,
                 latency: float, cache_hit: bool) -> None:
        if self.telemetry is not None:
            try:
                self.telemetry.observe(method, url, status, headers, latency, cache_hit)
            except Exception:
                logger.exception("telemetry observe failed")

    def _flow_dict(self, *, route: Route | None, method: str, host: str, path: str,
                   query: str, headers: Any, body: bytes, response_status: int,
                   response_headers: Any, response_body: bytes, client_ip: str | None,
                   latency: float, cache_hit: bool,
                   error: str | None = None) -> dict[str, Any]:
        now = datetime.now(timezone.utc)
        url = self._display_url(headers, path, query)
        request_body, request_b64, request_truncated = _flow_body(body, 65536)
        response_text, response_b64, response_truncated = _flow_body(response_body, 65536)
        return {
            "id": hashlib.sha256(f"{time.time_ns()}:{method}:{url}".encode()).hexdigest()[:32],
            "node_id": self.node_id,
            "method": method,
            "path": path + (f"?{query}" if query else ""),
            "url": url,
            "host": host,
            "status": response_status,
            "client": client_ip,
            "ua": _get_header(headers, "user-agent") or "",
            "started_at": (now - timedelta(milliseconds=max(0.0, latency * 1000.0))).isoformat(timespec="milliseconds"),
            "completed_at": now.isoformat(timespec="milliseconds"),
            "latency_ms": max(0, int(round(latency * 1000.0))),
            "request_headers": _header_items(headers),
            "request_body": request_body,
            "request_body_base64": request_b64,
            "request_body_truncated": request_truncated,
            "response_headers": _header_items(response_headers),
            "response_body": response_text,
            "response_body_base64": response_b64,
            "response_body_truncated": response_truncated,
            "cache_hit": bool(cache_hit),
            "route_id": route.id if route is not None else None,
            "error": error,
        }

    def _emit_flow(self, *, route: Route | None, method: str, host: str, path: str,
                   query: str, headers: Any, body: bytes, response_status: int,
                   response_headers: Any, response_body: bytes, client_ip: str | None,
                   latency: float, cache_hit: bool,
                   error: str | None = None) -> None:
        flow = self._flow_dict(
            route=route, method=method, host=host, path=path, query=query,
            headers=headers, body=body, response_status=response_status,
            response_headers=response_headers, response_body=response_body,
            client_ip=client_ip, latency=latency, cache_hit=cache_hit, error=error,
        )
        if self.flow_store is not None:
            try:
                self.flow_store.record(flow)
            except Exception:
                logger.exception("flow store write failed for %s", flow.get("id"))
        for sink in self.flow_sinks:
            try:
                sink.observe(flow)
            except Exception:
                logger.exception("flow sink %s failed", getattr(sink, "id", "?"))

    @staticmethod
    def _json_payload(body: bytes) -> dict[str, Any]:
        try:
            data = json.loads(body.decode("utf-8") or "{}")
        except Exception:
            return {}
        return data if isinstance(data, dict) else {}

    def _route_by_id(self, route_id: str | None) -> Route | None:
        if not route_id:
            return None
        for route in self.routes:
            if route.id == route_id:
                return route
        return None

    async def _replay_flow(self, flow_id: str,
                          payload: Mapping[str, Any]) -> dict[str, Any]:
        raw = self.flow_store.get_raw(flow_id) if self.flow_store is not None else None
        if raw is None:
            return {"ok": False, "error": "flow_not_found"}
        route = self._route_by_id(raw.get("route_id"))
        if route is None:
            return {"ok": False, "error": "route_unavailable"}

        method = str(payload.get("method") or raw["method"]).upper()
        if method not in {"GET", "HEAD", "POST", "PUT", "PATCH", "DELETE"}:
            return {"ok": False, "error": "method_not_allowed"}
        if method not in {"GET", "HEAD"} and not payload.get("confirm"):
            return {"ok": False, "error": "confirm_required", "method": method}

        path_raw = str(raw.get("path_raw") or "/")
        path, _, query = path_raw.partition("?")
        if not path:
            path = "/"
        normalized = _normalize_path(path)
        if normalized is None:
            return {"ok": False, "error": "invalid_path"}
        path = normalized

        headers: list[tuple[str, str]] = []
        for item in (raw.get("request_headers") or []):
            if isinstance(item, dict):
                headers.append((str(item.get("name") or ""), str(item.get("value") or "")))
            elif isinstance(item, (list, tuple)) and len(item) >= 2:
                headers.append((str(item[0]), str(item[1])))
        hop_by_hop = {
            "content-length", "transfer-encoding", "connection",
            "keep-alive", "proxy-connection", "expect", "upgrade",
        }
        headers = [(k, v) for k, v in headers if k.lower() not in hop_by_hop]
        if not any(k.lower() == "host" for k, _ in headers):
            headers.append(("Host", raw["host"]))
        if any(k.lower() == "accept-encoding" for k, _ in headers):
            headers = [(k, "identity" if k.lower() == "accept-encoding" else v)
                       for k, v in headers]
        else:
            headers.append(("Accept-Encoding", "identity"))

        if method in {"GET", "HEAD"}:
            data = None
        elif "body" in payload and payload.get("body") is not None:
            data = str(payload.get("body")).encode("utf-8")
        elif payload.get("body_base64"):
            try:
                data = base64.b64decode(str(payload.get("body_base64")))
            except Exception:
                return {"ok": False, "error": "invalid_body_base64"}
        else:
            data = FlowStore._decode_body(
                raw.get("request_body"), raw.get("request_body_base64")
            )

        # Replay must follow the same middleware/host rules as a live request,
        # otherwise it can send credentials that normal traffic strips.
        middleware = self.middleware(route)
        headers = apply_request_middleware(
            method, path, headers, data, middleware, None)
        if route.host_header:
            headers = _set_header(headers, "Host", route.host_header)

        started = time.perf_counter()
        try:
            response = await self.pool(route).request(
                method, route.backend_path(path, query), headers, data, route.timeout
            )
        except Exception as exc:
            logger.exception("replay failed for %s", flow_id)
            return {"ok": False, "error": "upstream_unreachable", "detail": str(exc)}
        latency = time.perf_counter() - started

        replay_flow = self._flow_dict(
            route=route, method=method, host=raw["host"], path=path,
            query=query, headers=headers,
            body=data or b"", response_status=response.status,
            response_headers=response.headers, response_body=response.body,
            client_ip="replay", latency=latency, cache_hit=False,
        )
        replay_flow["replayed_from"] = flow_id
        replay_id = None
        if self.flow_store is not None:
            try:
                replay_id = self.flow_store.record(replay_flow)
            except Exception:
                logger.exception("replay flow store failed for %s", flow_id)

        body_bytes = response.body
        truncated = len(body_bytes) > 1024 * 1024
        if truncated:
            body_bytes = body_bytes[:1024 * 1024]
        try:
            text = body_bytes.decode("utf-8")
            b64 = None
        except UnicodeDecodeError:
            text = None
            b64 = base64.b64encode(body_bytes).decode("ascii")
        return {
            "ok": True,
            "status": response.status,
            "status_line": f"HTTP/1.1 {response.status} {http_responses.get(response.status, '')}",
            "headers": [{"name": k, "value": v} for k, v in response.headers],
            "body": text,
            "body_base64": b64,
            "body_truncated": truncated,
            "duration_ms": max(0, int(round(latency * 1000))),
            "flow_id": replay_id,
        }

    async def _apply_rule(self, writer: asyncio.StreamWriter,
                        rule: Mapping[str, Any], method: str, host: str,
                        path: str, query: str, headers: Any, body: bytes,
                        client_ip: str | None, started: float) -> bool:
        if str(rule.get("kind")) == "block":
            payload = {"error": "blocked_by_rule", "rule_id": rule.get("id")}
            response_body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
            response_headers = [
                ("Content-Type", "application/json; charset=utf-8"),
                ("X-SkyProxy-Rule", str(rule.get("id") or "")),
            ]
            await self._write_json(
                writer, 403, payload, {"X-SkyProxy-Rule": str(rule.get("id") or "")}
            )
            self._emit_flow(
                route=None, method=method, host=host, path=path, query=query,
                headers=headers, body=body, response_status=403,
                response_headers=response_headers, response_body=response_body,
                client_ip=client_ip, latency=time.perf_counter() - started,
                cache_hit=False, error="blocked_by_rule",
            )
            return True

        status = int(rule.get("status") or 200)
        response_headers = [
            (str(k), str(v)) for k, v in (rule.get("headers") or [])
            if str(k).lower() not in {"content-length", "transfer-encoding", "connection"}
        ]
        if not any(str(k).lower() == "content-type" for k, _ in response_headers):
            response_headers.append(("Content-Type", "text/plain; charset=utf-8"))
        if rule.get("body_base64"):
            try:
                response_body = base64.b64decode(str(rule.get("body_base64")))
            except Exception:
                response_body = b""
        else:
            response_body = str(rule.get("body") or "").encode("utf-8")
        response = LocalResponse(
            status, response_headers, response_body,
            str(http_responses.get(status, "")),
        )
        await self._write(writer, response, "MOCK")
        self._emit_flow(
            route=None, method=method, host=host, path=path, query=query,
            headers=headers, body=body, response_status=status,
            response_headers=response_headers, response_body=response_body,
            client_ip=client_ip, latency=time.perf_counter() - started,
            cache_hit=False, error="mocked_by_rule",
        )
        return True

    def _observe(self, method: str, url: str, status: int, headers: Any,
                 latency: float, cache_hit: bool) -> None:
        if self.telemetry is not None:
            try:
                self.telemetry.observe(method, url, status, headers, latency, cache_hit)
            except Exception:
                logger.exception("telemetry observe failed")


def _load_config(path: str) -> dict[str, Any]:
    with open(path, "r", encoding="utf-8") as handle:
        config = json.load(handle)
    if not isinstance(config, dict):
        raise ValueError("config root must be a JSON object")
    return config


def _build_lab(config: Mapping[str, Any], *,
               cli_cache: bool = False, cli_no_cache: bool = False,
               username: str | None = None, password: str | None = None,
               max_header_size: int = MAX_HEADER_SIZE,
               max_body_size: int = MAX_BODY_SIZE) -> tuple[
        LabProxy, str, int, tuple[str, str] | None, str]:
    defaults = config.get("defaults") if isinstance(config.get("defaults"), dict) else {}
    raw_routes = config.get("routes")
    if not isinstance(raw_routes, list) or not raw_routes:
        raise ValueError("config must contain a non-empty routes array")
    routes: list[Route] = []
    for index, item in enumerate(raw_routes):
        if isinstance(item, str):
            item = {"id": f"route-{index}", "target": item}
        if not isinstance(item, dict):
            raise ValueError(f"route #{index} must be an object")
        routes.append(Route.from_config(item, defaults))

    cache_cfg = config.get("cache")
    if isinstance(cache_cfg, bool):
        cache_cfg = {"enabled": cache_cfg}
    elif cache_cfg is None:
        cache_cfg = {}
    elif not isinstance(cache_cfg, dict):
        raise ValueError("cache must be an object or boolean")
    if cli_no_cache:
        cache_cfg = {"enabled": False}
    elif cli_cache:
        merged = dict(cache_cfg)
        merged["enabled"] = True
        cache_cfg = merged
    cache = None
    if cache_cfg.get("enabled", False):
        cache = SqliteCache(
            os.path.expanduser(str(cache_cfg.get("db", "skyproxy-cache.sqlite3"))),
            ttl=float(cache_cfg.get("ttl", 0)),
            max_entries=int(cache_cfg.get("max_entries", 1000)),
            max_bytes=int(cache_cfg.get("max_bytes", 2 * 1024 * 1024)),
            methods=cache_cfg.get("methods") or ("GET", "HEAD"),
            set_cookie=bool(cache_cfg.get("set_cookie", False)),
            status_min=int(cache_cfg.get("status_min", 200)),
            status_max=int(cache_cfg.get("status_max", 399)),
        )

    telemetry_cfg = config.get("telemetry")
    if not isinstance(telemetry_cfg, dict):
        telemetry_cfg = {}
    webhooks = telemetry_cfg.get("webhooks")
    if not isinstance(webhooks, list):
        webhooks = config.get("webhooks")
    if not isinstance(webhooks, list):
        webhooks = []
    telemetry = None
    if webhooks:
        telemetry = Telemetry(
            webhooks,
            queue_size=int(telemetry_cfg.get("queue_size", 200)),
            timeout=float(telemetry_cfg.get("timeout", 5.0)),
            cooldown=float(telemetry_cfg.get("cooldown", 1.0)),
        )

    flow_webhooks = telemetry_cfg.get("flow_webhooks")
    if not isinstance(flow_webhooks, list):
        flow_webhooks = config.get("flow_webhooks")
    if not isinstance(flow_webhooks, list):
        flow_webhooks = []
    flow_sinks = [
        FlowWebhook.from_config(item, index)
        for index, item in enumerate(flow_webhooks)
        if isinstance(item, Mapping)
    ]

    auth_cfg = config.get("auth") if isinstance(config.get("auth"), dict) else {}
    final_username = username or (str(auth_cfg["username"]) if auth_cfg.get("username") else None)
    final_password = password or (str(auth_cfg["password"]) if auth_cfg.get("password") else None)
    basic_auth = (final_username, final_password) if final_username and final_password else None

    flow_store = None
    if basic_auth is not None:
        flow_cfg = config.get("flow_store")
        if not isinstance(flow_cfg, dict):
            flow_cfg = {}
        flow_store = FlowStore(
            os.path.expanduser(str(flow_cfg.get("path") or "skyproxy-flows.sqlite3")),
            max_rows=int(flow_cfg.get("max_rows", 1000)),
            body_cap=int(flow_cfg.get("body_cap", 65536)),
            max_rules=int(flow_cfg.get("max_rules", 500)),
        )

    listen_cfg = config.get("listen") if isinstance(config.get("listen"), dict) else {}
    host = str(listen_cfg.get("host") or "127.0.0.1")
    port = int(listen_cfg.get("port") or 8080)
    plugins = _plugin_host_from_config(config)
    lab = LabProxy(routes, config, cache, telemetry, max_header_size,
                   max_body_size, basic_auth, flow_sinks=flow_sinks,
                   flow_store=flow_store, plugins=plugins)
    return (lab, host, port, basic_auth, cache.db_path if cache else "")


async def _serve_local(lab: LabProxy, host: str, port: int) -> None:
    if lab.telemetry is not None:
        lab.telemetry.start()
    for sink in lab.flow_sinks:
        sink.start()
    server = await asyncio.start_server(
        lambda reader, writer: _handle_client(reader, writer, lab), host, port,
        limit=max(lab.max_header_size, 8192))
    addresses = ", ".join(str(sock.getsockname()) for sock in server.sockets or [])
    print(f"skyProxy local lab listening on {addresses}")
    print(f"routes: {', '.join(route.id for route in lab.routes)}")
    if lab.cache is not None:
        print(f"cache: {lab.cache.db_path}")
    if lab.telemetry is not None:
        print(f"webhooks: {len(lab.telemetry.webhooks)}")
    if lab.flow_store is not None:
        print(f"flows: {lab.flow_store.db_path}")

    stop = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGTERM, signal.SIGINT):
        try:
            loop.add_signal_handler(sig, stop.set)
        except NotImplementedError:
            pass

    try:
        async with server:
            await stop.wait()
    finally:
        # Stop accepting new connections, then drain webhook queues briefly.
        server.close()
        await server.wait_closed()
        drain = 5.0
        for sink in reversed(lab.flow_sinks):
            await sink.stop(drain)
        if lab.telemetry is not None:
            await lab.telemetry.stop(drain)
        if lab.flow_store is not None:
            lab.flow_store.close()


def cmd_replay(cfg: argparse.Namespace) -> None:
    """List or print responses stored by `serve-local` (SQLite cache/replay)."""
    cache = SqliteCache(cfg.db, ttl=0, max_entries=1, max_bytes=1, methods=())
    if cfg.key:
        cached = cache.get(cfg.key)
        if cached is None:
            print(f"cache miss: {cfg.key}", file=sys.stderr)
            raise SystemExit(1)
        print(f"HTTP/1.1 {cached.status} {http_responses.get(cached.status, '')}")
        for key, value in cached.headers:
            if key.lower() in {"content-length", "connection", "transfer-encoding", "keep-alive"}:
                continue
            print(f"{key}: {value}")
        print()
        sys.stdout.flush()
        sys.stdout.buffer.write(cached.body)
        sys.stdout.buffer.flush()
        return

    entries = cache.list(100)
    if cfg.json:
        print(json.dumps(entries, indent=2, ensure_ascii=False))
        return
    print(f"{'KEY':64} {'METHOD':8} {'STATUS':>5} {'HITS':>5}  URL")
    for entry in entries:
        print(f"{entry['key']:64} {entry['method']:8} {entry['status']:5} "
              f"{entry['hit_count']:5}  {entry['url']}")


def cmd_serve_local(cfg: argparse.Namespace) -> None:
    import skyproxy_lab

    config_path = cfg.config or _env("prConfig") or "skyProxy.json"
    if not os.path.exists(config_path):
        raise SystemExit(f"config not found: {config_path} (create one or pass --config)")
    config = _load_config(config_path)
    try:
        lab, cfg_host, cfg_port, basic_auth, cache_path = skyproxy_lab._build_lab(
            config,
            cli_cache=bool(cfg.cache),
            cli_no_cache=bool(cfg.no_cache),
            username=cfg.username,
            password=cfg.password,
            max_header_size=skyproxy_lab.MAX_HEADER_SIZE,
            max_body_size=skyproxy_lab.MAX_BODY_SIZE,
        )
    except (ValueError, KeyError, TypeError) as exc:
        raise SystemExit(f"invalid config: {exc}")
    if basic_auth is None and os.environ.get("SKYPROXY_LAB_ALLOW_NO_AUTH") != "1":
        raise SystemExit("lab auth missing: set prUser/prPassword (or SKYPROXY_LAB_ALLOW_NO_AUTH=1 for a trusted local lab)")
    host = cfg.host or cfg_host
    port = int(cfg.port or cfg_port)

    loopback = host in ("127.0.0.1", "::1", "localhost", "")
    if not loopback and not basic_auth and os.environ.get("SKYPROXY_ALLOW_INSECURE_BIND") != "1":
        raise SystemExit("refusing to bind a non-loopback address without auth "
                         "(use --use-login --user/--password or config auth, "
                         "or set SKYPROXY_ALLOW_INSECURE_BIND=1 inside a trusted container network)")
    if cfg.use_login and not basic_auth:
        raise SystemExit("--use-login needs --user and --password (or config auth)")
    if (cfg.username or cfg.password) and not (cfg.username and cfg.password):
        raise SystemExit("--user and --password must be used together")

    asyncio.run(_serve_local(lab, host, port))