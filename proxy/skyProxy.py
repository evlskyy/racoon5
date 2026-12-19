#!/usr/bin/env python3
import argparse
import asyncio
import base64
import functools
import hashlib
import hmac
import http.client
import json
import logging
import os
import re
import signal
import sqlite3
import ssl
import struct
import sys
import time
import urllib.request
import uuid
import zlib
from collections import deque
from urllib.parse import unquote, urlsplit

"""
skyProxy is a standalone persistent reverse proxy for racoon⁵.

It is a fork of the upstream 5.0 persistent proxy (stdlib-only) with the branding changed to
racoon⁵ / skyProxy. Start `serve`, then point your payload/client at the printed
http://<clientid>.skyproxy URL. No upstream API or installation is required.
"""

BANNER = """
░█▀▀░█░█░█░█░█▀█░█▀▄░█▀█░█░█░█░█
░▀▀█░█▀▄░░█░░█▀▀░█▀▄░█░█░▄▀▄░░█░
░▀▀▀░▀░▀░░▀░░▀░░░▀░▀░▀░▀▀▀░▀░▀░░▀░

    racoon⁵  ·  persistent proxy  ·  fork of racProxy.py
    made with 🖤
"""

WS_GUID = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11"

MAX_MESSAGE_SIZE = 10 * 1024 * 1024
MAX_REQUEST_HEADER_SIZE = 64 * 1024
MAX_PENDING_PER_CLIENT = 32
MAX_PENDING_TOTAL = 512
MAX_BAD_MESSAGES = 25
REQUEST_TIMEOUT = 30
HANDSHAKE_TIMEOUT = 15
# Bound how long a peer may hold a WebSocket relay open without sending a message.
WS_IDLE_TIMEOUT = 300
# Cap concurrent WebSocket peers so idle sockets cannot exhaust file descriptors.
MAX_WS_CONNECTIONS = 256

# Registry/pending mutations are synchronous, but a lock keeps check-then-set
# sequences atomic across concurrent client handlers.
STATE_LOCK = asyncio.Lock()

RATE_WINDOW_SECONDS = 60.0
RATE_MAX_REQUESTS = int(os.getenv("PR_RATE_MAX_REQUESTS", "120"))
RATE_MAX_WS_HANDSHAKES = int(os.getenv("PR_RATE_MAX_WS", "20"))
# Failed Basic-auth comparisons per IP per window (successful requests are not counted).
RATE_MAX_AUTH_FAILURES = int(os.getenv("PR_RATE_MAX_AUTH_FAILURES", "20"))
_rate_buckets: dict[tuple[str, str], deque] = {}

SECRET_SCAN = os.getenv("PR_SECRET_SCAN", "0") in ("1", "true", "yes", "on")
AUDIT_LOG = None
WEBHOOK = None
WS_ORIGIN_ALLOW: set[str] = set()

# Baseline-64 inflates by ~4/3; anything longer cannot decode to <= MAX_MESSAGE_SIZE.
_MAX_ENCODED_BODY = (MAX_MESSAGE_SIZE // 3) * 4 + 8

logger = logging.getLogger("skyproxy")

try:
    _default_plugin_dir = os.environ.get("RACOON_PLUGIN_DIR") or os.path.join(
        os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "racoon-data", "plugins"
    )
    sys.path.insert(0, _default_plugin_dir)
    from runtime import plugin_host_from_config  # type: ignore
except Exception:  # pragma: no cover - plugin runtime is optional
    plugin_host_from_config = None  # type: ignore

PLUGIN_HOST = None

connected_clients = {}
passed_origins = {}
pending_requests = {}
pending_by_client = {}
# Number of WebSocket peers currently admitted by handle_websocket.
_ws_connections = 0

# Sentinel queued into a waiting request when its client disappears.
_CLIENT_GONE = object()

# ---------------------------------------------------------------------------
# Precomputed lookup tables / constants (avoid per-call work on hot paths)
# ---------------------------------------------------------------------------

# Characters stripped by _logsafe(): everything below 0x20 plus DEL.
_LOGSAFE_TABLE = {i: None for i in range(0x20)}
_LOGSAFE_TABLE[0x7F] = None

_REWRITABLE_TOKENS = ("html", "css", "javascript", "ecmascript")

_HOP_BY_HOP = frozenset((
    "content-length", "transfer-encoding",
    "connection", "keep-alive", "proxy-authenticate",
    "proxy-authorization", "te", "trailer", "upgrade",
))

_PACK_H = struct.Struct("!H").pack
_PACK_Q = struct.Struct("!Q").pack
_UNPACK_H = struct.Struct("!H").unpack
_UNPACK_Q = struct.Struct("!Q").unpack

_AUTH_TOKENS = ("true", "1", "yes", "on")

_BASIC_AUTH_CACHE = None  # kept for backwards-compatible inspection; real cache is lru_cache

_SECRET_HEADERS = ("x-skyproxy-secret", "x-skyproxy-key", "authorization", "proxy-authorization")

# Client IDs derived from the Host header must be plain, predictable tokens.
_CLIENT_ID_RE = re.compile(r"\A[a-z0-9][a-z0-9._-]{0,127}\Z")

_BODILESS_STATUSES = frozenset((204, 304))


def _logsafe(value, limit=100):
    """Strip control characters from an untrusted value before it is printed or logged."""
    return str(value).translate(_LOGSAFE_TABLE)[:limit]


def _no_crlf(value):
    """Strip CR/LF and all other control characters from a header name or value."""
    return str(value).translate(_LOGSAFE_TABLE)


def _peer_ip(writer) -> str:
    try:
        peer = writer.get_extra_info("peername")
    except Exception:
        return ""
    if isinstance(peer, tuple) and peer:
        return str(peer[0])
    return ""


def _rate_allow(ip: str, limit: int, consume: bool = True, scope: str = "default") -> bool:
    """Token-bucket-ish sliding-window limiter per IP and scope.

    With consume=False the budget is only checked, not spent, so a caller can
    count just the attempts that should count (e.g. failed authentications).
    """
    key = (scope, ip)
    now = time.monotonic()
    bucket = _rate_buckets.get(key)
    if bucket is None:
        bucket = deque()
        _rate_buckets[key] = bucket
    while bucket and now - bucket[0] >= RATE_WINDOW_SECONDS:
        bucket.popleft()
    if len(bucket) >= limit:
        return False
    if consume:
        bucket.append(now)
    # Keep the bucket table bounded under many source IPs.
    if len(_rate_buckets) > 10000:
        for key, value in list(_rate_buckets.items()):
            if not value or now - value[-1] >= RATE_WINDOW_SECONDS:
                _rate_buckets.pop(key, None)
    return True


def _security_headers(include_hsts: bool = False) -> list[tuple[str, str]]:
    headers = [
        ("X-Content-Type-Options", "nosniff"),
        ("Referrer-Policy", "no-referrer"),
        ("X-Frame-Options", "SAMEORIGIN"),
        ("Cross-Origin-Resource-Policy", "same-origin"),
    ]
    if include_hsts:
        headers.append(("Strict-Transport-Security", "max-age=31536000; includeSubDomains"))
    return headers


def _header_has(headers, name: str) -> bool:
    wanted = name.lower()
    return any(str(k).lower() == wanted for k, _ in headers)


def _add_header(headers, name: str, value: str):
    headers = [(k, v) for k, v in headers if str(k).lower() != name.lower()]
    return list(headers) + [(name, value)]


class AuditLog:
    """Optional SQLite append-only event log for client lifecycle and plugin blocks."""

    def __init__(self, path: str):
        self.path = path
        self._started = False

    async def start(self) -> None:
        if self._started:
            return

        def _init() -> None:
            con = sqlite3.connect(self.path)
            try:
                con.execute(
                    "CREATE TABLE IF NOT EXISTS events ("
                    "id INTEGER PRIMARY KEY AUTOINCREMENT, "
                    "ts TEXT NOT NULL, kind TEXT NOT NULL, client_id TEXT, ip TEXT, "
                    "host TEXT, path TEXT, status INTEGER, detail TEXT)"
                )
                con.execute("CREATE INDEX IF NOT EXISTS events_ts ON events(ts)")
                con.commit()
            finally:
                con.close()

        await asyncio.to_thread(_init)
        self._started = True
        logger.info("audit log enabled: %s", self.path)

    async def event(self, kind: str, **fields) -> None:
        def _insert() -> None:
            con = sqlite3.connect(self.path, timeout=5)
            try:
                con.execute(
                    "INSERT INTO events (ts, kind, client_id, ip, host, path, status, detail) "
                    "VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    (
                        time.strftime("%Y-%m-%dT%H:%M:%S%z", time.localtime()),
                        kind,
                        str(fields.get("client_id", "") or ""),
                        str(fields.get("ip", "") or ""),
                        str(fields.get("host", "") or ""),
                        str(fields.get("path", "") or "")[:2000],
                        int(fields["status"]) if fields.get("status") is not None else None,
                        str(fields.get("detail", ""))[:4000] or None,
                    ),
                )
                con.commit()
            finally:
                con.close()

        try:
            await asyncio.to_thread(_insert)
        except Exception as exc:  # pragma: no cover - disk failure must not drop the request
            logger.warning("audit write failed: %s", exc)

    async def stop(self) -> None:
        return


class WebhookNotifier:
    """Bounded async worker that POSTs lifecycle events with optional HMAC signing."""

    def __init__(self, url: str, secret: str | None = None, timeout: float = 5.0,
                 retries: int = 3, max_queue: int = 100):
        self.url = url
        self.secret = secret
        self.timeout = timeout
        self.retries = retries
        self.max_queue = max_queue
        self._queue: asyncio.Queue = asyncio.Queue(maxsize=max_queue)
        self._task: asyncio.Task | None = None

    async def start(self) -> None:
        if self._task is None:
            self._task = asyncio.create_task(self._worker())

    def notify(self, payload: dict) -> None:
        try:
            self._queue.put_nowait(payload)
        except asyncio.QueueFull:
            # Drop the oldest event rather than buffering forever.
            try:
                self._queue.get_nowait()
            except asyncio.QueueEmpty:
                pass
            try:
                self._queue.put_nowait(payload)
            except asyncio.QueueFull:
                pass

    async def _worker(self) -> None:
        while True:
            payload = await self._queue.get()
            if payload is None:
                break
            for attempt in range(max(1, self.retries)):
                if await asyncio.to_thread(self._send, payload):
                    break
                if attempt + 1 < self.retries:
                    await asyncio.sleep(0.5 * (2 ** attempt))

    def _send(self, payload: dict) -> bool:
        body = json.dumps(payload, separators=(",", ":")).encode("utf-8")
        headers = {"Content-Type": "application/json", "User-Agent": "skyProxy/2"}
        if self.secret:
            digest = hmac.new(self.secret.encode(), body, hashlib.sha256).hexdigest()
            headers["X-SkyProxy-Signature"] = "sha256=" + digest
        req = urllib.request.Request(self.url, data=body, headers=headers, method="POST")
        try:
            with urllib.request.urlopen(req, timeout=self.timeout) as resp:
                return 200 <= int(getattr(resp, "status", 200)) < 300
        except Exception as exc:
            logger.warning("webhook delivery failed: %s", exc)
            return False

    async def stop(self) -> None:
        if self._task is not None:
            self._queue.put_nowait(None)
            try:
                await asyncio.wait_for(self._task, timeout=3)
            except Exception:
                self._task.cancel()
                await asyncio.gather(self._task, return_exceptions=True)
            self._task = None


def _scan_secrets(data: bytes, limit: int = 20) -> list[dict]:
    """Return hash-only fingerprint matches for common credential formats."""
    if not data:
        return []
    text = data[:1024 * 1024].decode("utf-8", "replace")
    patterns = (
        ("aws_access_key", re.compile(r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b")),
        ("github_token", re.compile(r"\bgh[pousr]_[A-Za-z0-9]{36,}\b")),
        ("slack_token", re.compile(r"\bxox[abposr]-[A-Za-z0-9-]{10,}\b")),
        ("google_api_key", re.compile(r"\bAIza[0-9A-Za-z_-]{35}\b")),
        ("jwt", re.compile(r"\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b")),
        ("private_key", re.compile(r"-----BEGIN [A-Z ]*PRIVATE KEY-----")),
    )
    findings = []
    for name, pattern in patterns:
        for match in pattern.finditer(text):
            digest = hashlib.sha256(match.group(0).encode("utf-8")).hexdigest()[:16]
            findings.append({"type": name, "sha256_16": digest, "index": match.start()})
            if len(findings) >= limit:
                return findings
    return findings


def _audit_event(kind: str, **fields) -> None:
    log = AUDIT_LOG
    if log is None:
        return
    try:
        asyncio.create_task(log.event(kind, **fields))
    except RuntimeError:
        pass


def _notify_webhook(event: str, **fields) -> None:
    notifier = WEBHOOK
    if notifier is None:
        return
    try:
        notifier.notify({"event": event, "ts": time.time(), **fields})
    except Exception:
        logger.debug("webhook notify failed", exc_info=True)


def _split_host(value):
    """Return a lowercase hostname with scheme, userinfo, port and trailing dot removed."""
    text = str(value or "").strip()
    if not text:
        return ""
    if "://" in text:
        text = text.split("://", 1)[1]
    text = text.split("/", 1)[0]
    try:
        host = urlsplit("//" + text).hostname
    except ValueError:
        return ""
    if not host:
        return ""
    return host.rstrip(".")


def _unmask(data, mask):
    """XOR a client-masked WebSocket payload with its 4-byte mask (C-speed big-int path)."""
    n = len(data)
    if n < 64:
        return bytes([b ^ mask[i & 3] for i, b in enumerate(data)])
    repeated = (mask * (n >> 2) + mask)[:n]
    return (int.from_bytes(data, "big") ^ int.from_bytes(repeated, "big")).to_bytes(n, "big")


class WebSocketError(Exception):
    pass


class RequestFramingError(Exception):
    """Raised when a browser request has ambiguous or unsupported message framing."""


class WebSocketConnection:
    OP_CONT = 0x0
    OP_TEXT = 0x1
    OP_BIN = 0x2
    OP_CLOSE = 0x8
    OP_PING = 0x9
    OP_PONG = 0xA

    def __init__(self, reader, writer):
        self.reader = reader
        self.writer = writer
        self._send_lock = asyncio.Lock()
        self.closed = False
        self.headers = {}
        self.request_target = ""

    @property
    def peer(self):
        try:
            return self.writer.get_extra_info("peername")
        except Exception:
            return None

    async def handshake(self):
        raw = await self.reader.readuntil(b"\r\n\r\n")
        lines = raw.decode("iso-8859-1").split("\r\n")

        parts = lines[0].split(" ") if lines else []
        self.request_target = parts[1] if len(parts) > 1 else ""

        headers = {}
        for line in lines[1:]:
            sep = line.find(":")
            if sep > 0:
                headers[line[:sep].strip().lower()] = line[sep + 1:].strip()
        self.headers = headers

        key = headers.get("sec-websocket-key")
        upgrade = headers.get("upgrade", "").lower()
        if upgrade != "websocket" or not key:
            self.writer.write(b"HTTP/1.1 400 Bad Request\r\n\r\n")
            await self.writer.drain()
            raise WebSocketError("not a WebSocket upgrade request")

        accept = base64.b64encode(
            hashlib.sha1((key + WS_GUID).encode("ascii")).digest()
        ).decode("ascii")

        response = (
            "HTTP/1.1 101 Switching Protocols\r\n"
            "Upgrade: websocket\r\n"
            "Connection: Upgrade\r\n"
            "Sec-WebSocket-Accept: " + accept + "\r\n\r\n"
        )
        self.writer.write(response.encode("ascii"))
        await self.writer.drain()

    async def _read_exact(self, n):
        return await self.reader.readexactly(n)

    async def _read_frame(self):
        readexactly = self.reader.readexactly
        header = await readexactly(2)
        b0 = header[0]
        b1 = header[1]
        fin = b0 >= 0x80
        opcode = b0 & 0x0F
        masked = b1 >= 0x80
        length = b1 & 0x7F

        if (opcode & 0x08) and (not fin or length > 125):
            raise WebSocketError("invalid control frame")

        if length == 126:
            length = _UNPACK_H(await readexactly(2))[0]
        elif length == 127:
            length = _UNPACK_Q(await readexactly(8))[0]

        if length > MAX_MESSAGE_SIZE:
            raise WebSocketError("frame exceeds MAX_MESSAGE_SIZE")

        if not masked:
            raise WebSocketError("received unmasked frame from client")

        mask = await readexactly(4)
        data = await readexactly(length) if length else b""

        if data:
            data = _unmask(data, mask)

        return fin, opcode, data

    async def recv(self):
        fin, opcode, data = await self._read_frame()

        # Fast path: unfragmented data frame (the overwhelmingly common case).
        if fin and (opcode == self.OP_TEXT or opcode == self.OP_BIN):
            if len(data) > MAX_MESSAGE_SIZE:
                raise WebSocketError("message exceeds MAX_MESSAGE_SIZE")
            if opcode == self.OP_TEXT:
                return data.decode("utf-8", "replace")
            return data

        chunks = []
        total = 0
        msg_opcode = None
        while True:
            if opcode == self.OP_CLOSE:
                await self.close()
                raise WebSocketError("connection closed by peer")
            if opcode == self.OP_PING:
                await self._send(self.OP_PONG, data)
            elif opcode == self.OP_PONG:
                pass
            else:
                if opcode == self.OP_TEXT or opcode == self.OP_BIN:
                    msg_opcode = opcode
                elif opcode != self.OP_CONT:
                    raise WebSocketError("unexpected opcode %s" % opcode)

                chunks.append(data)
                total += len(data)
                if total > MAX_MESSAGE_SIZE:
                    raise WebSocketError("message exceeds MAX_MESSAGE_SIZE")

                if fin:
                    break

            fin, opcode, data = await self._read_frame()

        payload = b"".join(chunks)
        if msg_opcode == self.OP_TEXT:
            return payload.decode("utf-8", "replace")
        return payload

    async def _send(self, opcode, data):
        if isinstance(data, str):
            data = data.encode("utf-8")
        length = len(data)
        if length < 126:
            header = bytes((0x80 | opcode, length))
        elif length < 65536:
            header = bytes((0x80 | opcode, 126)) + _PACK_H(length)
        else:
            header = bytes((0x80 | opcode, 127)) + _PACK_Q(length)

        async with self._send_lock:
            self.writer.write(header + data)
            await self.writer.drain()

    async def send(self, text):
        await self._send(self.OP_TEXT, text)

    async def close(self, code=None, reason=""):
        if self.closed:
            return
        self.closed = True
        try:
            payload = b""
            if code is not None:
                payload = struct.pack("!H", int(code) & 0xFFFF)
                if reason:
                    payload += str(reason).encode("utf-8")[:123]
            await self._send(self.OP_CLOSE, payload)
        except Exception:
            pass
        try:
            self.writer.close()
            await self.writer.wait_closed()
        except Exception:
            pass


def _provided_secret(ws):
    """Read a shared secret from the handshake headers or the query string."""
    for name in _SECRET_HEADERS:
        value = ws.headers.get(name)
        if not value:
            continue
        if " " in value:
            value = value.split(" ", 1)[1].strip()
        if value:
            return value
    try:
        query = urlsplit(ws.request_target or "").query
    except ValueError:
        query = ""
    if query:
        for part in query.split("&"):
            key, _, value = part.partition("=")
            if key.lower() in ("secret", "key", "token") and value:
                return unquote(value)
    return ""


def _secret_matches(expected, provided):
    """Constant-time shared-secret comparison."""
    if not expected:
        return True
    if not provided:
        return False
    return hmac.compare_digest(str(provided).encode("utf-8"), str(expected).encode("utf-8"))


async def handle_websocket(reader, writer, cfg):
    """Admit a WebSocket peer under the concurrency cap, then run the relay loop."""
    global _ws_connections
    async with STATE_LOCK:
        admitted = _ws_connections < MAX_WS_CONNECTIONS
        if admitted:
            _ws_connections += 1
    if not admitted:
        logger.warning(
            "Rejecting WebSocket connection from %s: %d connections already open",
            _peer_ip(writer), MAX_WS_CONNECTIONS,
        )
        try:
            writer.close()
            await writer.wait_closed()
        except Exception:
            pass
        return
    try:
        await _handle_websocket(reader, writer, cfg)
    finally:
        async with STATE_LOCK:
            _ws_connections -= 1


async def _handle_websocket(reader, writer, cfg):
    ws = WebSocketConnection(reader, writer)
    client_id = None
    bad_messages = 0
    authorised = False
    expected_secret = getattr(cfg, "ws_secret", None)

    try:
        await asyncio.wait_for(ws.handshake(), timeout=HANDSHAKE_TIMEOUT)
    except Exception as exc:
        logger.debug("WebSocket handshake failed: %s", exc)
        try:
            writer.close()
        except Exception:
            pass
        return

    origin = ws.headers.get("origin")
    if WS_ORIGIN_ALLOW and origin and origin not in WS_ORIGIN_ALLOW:
        logger.warning("Rejected WebSocket client from disallowed origin %s", _logsafe(origin))
        try:
            await ws.close(code=1008, reason="origin not allowed")
        except Exception:
            pass
        return

    if not _rate_allow(_peer_ip(writer), RATE_MAX_WS_HANDSHAKES):
        logger.warning("WebSocket handshake rate limit exceeded for %s", _peer_ip(writer))
        try:
            await ws.close(code=1013, reason="too many handshakes")
        except Exception:
            pass
        return

    try:
        if expected_secret:
            if _secret_matches(expected_secret, _provided_secret(ws)):
                authorised = True
            else:
                logger.debug("Client %s must authenticate in its first message", _logsafe(ws.peer))
        else:
            logger.debug("No shared WebSocket secret configured; accepting %s", _logsafe(ws.peer))

        while True:
            # An unauthenticated peer gets only the handshake budget for its first
            # message; afterwards an idle peer is cut off instead of holding the
            # relay, socket and buffers forever.
            timeout = (HANDSHAKE_TIMEOUT
                       if client_id is None and expected_secret and not authorised
                       else WS_IDLE_TIMEOUT)
            try:
                message = await asyncio.wait_for(ws.recv(), timeout=timeout)
            except asyncio.TimeoutError:
                logger.warning("Closing %s: no WebSocket message within %ss",
                               _logsafe(ws.peer), timeout)
                break
            except WebSocketError:
                break

            try:
                data = json.loads(message)
            except (json.JSONDecodeError, TypeError) as exc:
                bad_messages += 1
                logger.error("Failed to parse JSON message (%d/%d): %s", bad_messages, MAX_BAD_MESSAGES, exc)
                if bad_messages >= MAX_BAD_MESSAGES:
                    logger.warning("Closing %s: too many malformed messages", _logsafe(ws.peer))
                    break
                continue

            if not isinstance(data, dict):
                bad_messages += 1
                logger.error("Ignoring non-object message (%d/%d)", bad_messages, MAX_BAD_MESSAGES)
                if bad_messages >= MAX_BAD_MESSAGES:
                    logger.warning("Closing %s: too many malformed messages", _logsafe(ws.peer))
                    break
                continue

            if client_id is None:
                if expected_secret and not authorised:
                    provided = data.get("secret") or data.get("key") or data.get("token")
                    if not _secret_matches(expected_secret, provided):
                        logger.warning(
                            "Rejecting unauthenticated WebSocket client %s", _logsafe(ws.peer)
                        )
                        break
                    authorised = True

                candidate = str(data.get("clientid") or "").lower()
                if not candidate:
                    logger.error("No client ID provided in initial message")
                    bad_messages += 1
                    if bad_messages >= MAX_BAD_MESSAGES:
                        break
                    continue
                if not _CLIENT_ID_RE.match(candidate):
                    logger.error("Rejecting invalid client ID %s", _logsafe(candidate))
                    bad_messages += 1
                    if bad_messages >= MAX_BAD_MESSAGES:
                        break
                    continue

                client_id = candidate

                old = None
                async with STATE_LOCK:
                    old = connected_clients.get(client_id)
                    connected_clients[client_id] = ws
                if old is not None:
                    logger.info("Client %s reconnecting - closing old connection", _logsafe(client_id))
                    await old.close()
                    await _purge_pending(client_id)

                print("\n[!] Client connected with client ID: %s" % _logsafe(client_id))
                print("[!] Origin: %s" % _logsafe(_split_host(data.get("origin")) or "unknown"))
                _audit_event(
                    "client_connected",
                    client_id=client_id,
                    ip=_peer_ip(writer),
                    host=_split_host(data.get("origin")) or "",
                    detail="connected",
                )
                _notify_webhook("client_connected", client_id=client_id)

                bad_messages = 0
                if str(data.get("pass", "")).lower() in _AUTH_TOKENS:
                    origin = _split_host(data.get("origin"))
                    if origin:
                        held = passed_origins.get(origin)
                        if held and held != client_id and held in connected_clients:
                            logger.warning(
                                "Refusing to remap live origin %s (held by %s)",
                                _logsafe(origin), _logsafe(held),
                            )
                            print("[>] Accessible on http://%s.skyproxy" % _logsafe(client_id))
                        else:
                            print("[>] Accessible on http://%s.skyproxy and http://%s"
                                  % (_logsafe(client_id), _logsafe(origin)))
                            passed_origins[origin] = client_id
                else:
                    print("[>] Accessible on http://%s.skyproxy" % _logsafe(client_id))
            else:
                if "body" not in data:
                    logger.debug(
                        "Non-response message from client %s: %s", client_id, _logsafe(data.get("type", "unknown"))
                    )
                    bad_messages = 0
                    continue

                if connected_clients.get(client_id) is not ws:
                    logger.debug("Ignoring response from stale connection for %s", client_id)
                    continue

                request_id = data.get("request_id")
                if not request_id:
                    logger.warning("Response missing request_id from client %s", _logsafe(client_id))
                else:
                    request_id = str(request_id)
                    queue = pending_requests.get(request_id)
                    if queue is None:
                        logger.warning("Response for unknown request_id: %s", _logsafe(request_id))
                    elif request_id not in pending_by_client.get(client_id, ()):
                        logger.warning(
                            "Client %s tried to answer request %s it does not own",
                            _logsafe(client_id), _logsafe(request_id),
                        )
                    elif not queue.empty():
                        logger.debug("Duplicate response for request_id %s ignored", _logsafe(request_id))
                    else:
                        try:
                            queue.put_nowait(message)
                        except asyncio.QueueFull:
                            logger.warning("Response queue full for request_id: %s", _logsafe(request_id))
                        else:
                            logger.info("Response queued for request_id: %s", _logsafe(request_id))
                bad_messages = 0
    except Exception as exc:
        logger.error("Error in websocket handler for client %s: %s", _logsafe(client_id), exc)
    finally:
        await ws.close()
        if client_id is not None and connected_clients.get(client_id) is ws:
            async with STATE_LOCK:
                connected_clients.pop(client_id, None)
                for origin in [o for o, cid in passed_origins.items() if cid == client_id]:
                    passed_origins.pop(origin, None)
            await _purge_pending(client_id)
            _audit_event(
                "client_disconnected",
                client_id=client_id,
                ip=_peer_ip(writer),
                detail="disconnected",
            )
            _notify_webhook("client_disconnected", client_id=client_id)


async def _purge_pending(client_id):
    """Drop every in-flight request for a client, waking the waiting browser handlers."""
    async with STATE_LOCK:
        reqs = pending_by_client.pop(client_id, None)
        if not reqs:
            return
        for req_id in reqs:
            queue = pending_requests.pop(req_id, None)
            if queue is None:
                continue
            try:
                queue.put_nowait(_CLIENT_GONE)
            except Exception:
                pass


def _basic_auth_token(username, password):
    return base64.b64encode(("%s:%s" % (username, password)).encode("utf-8")).decode("utf-8")


@functools.lru_cache(maxsize=64)
def _expected_auth(username, password):
    return "Basic " + _basic_auth_token(username, password)


def _is_rewritable(content_type):
    """Only markup/script bodies may have https:// rewritten to http://."""
    ct = str(content_type or "").lower()
    if not ct:
        return False
    if ct.startswith("text/html") or ct.startswith("text/css"):
        return True
    return any(token in ct for token in _REWRITABLE_TOKENS)


def _iter_header_pairs(headers):
    """Normalise client-supplied headers into an ordered list of (name, value) pairs."""
    pairs = []
    if isinstance(headers, dict):
        iterable = list(headers.items())
    elif isinstance(headers, (list, tuple)):
        iterable = list(headers)
    else:
        return pairs

    for item in iterable:
        if isinstance(item, str):
            sep = item.find(":")
            if sep <= 0:
                continue
            name, value = item[:sep], item[sep + 1:]
        elif isinstance(item, (list, tuple)) and len(item) == 2:
            name, value = item
        else:
            continue

        name = str(name).strip()
        if not name:
            continue
        if isinstance(value, (list, tuple)):
            for sub in value:
                pairs.append((name, str(sub)))
        else:
            pairs.append((name, str(value)))
    return pairs


async def _read_request_head(reader):
    """Read request headers terminated by a strict CRLF CRLF sequence."""
    buf = bytearray()
    scan_from = 0
    terminator = b"\r\n\r\n"
    while True:
        idx = buf.find(terminator, scan_from)
        if idx != -1:
            return bytes(buf[:idx]), bytes(buf[idx + 4:])
        if len(buf) > MAX_REQUEST_HEADER_SIZE:
            raise WebSocketError("request headers exceed MAX_REQUEST_HEADER_SIZE")
        # A terminator may straddle the previous chunk; rescan only that tail.
        scan_from = len(buf) - 3 if len(buf) > 3 else 0
        chunk = await reader.read(4096)
        if not chunk:
            return None, b""
        buf += chunk


def _parse_framing(head_lines):
    """Return the request body length (or None), rejecting ambiguous framing."""
    lengths = []
    for line in head_lines[1:]:
        sep = line.find(":")
        if sep <= 0:
            continue
        name = line[:sep].strip().lower()
        value = line[sep + 1:].strip()
        if name == "content-length":
            lengths.append(value)
        elif name == "transfer-encoding":
            raise RequestFramingError("Transfer-Encoding is not supported")

    if not lengths:
        return None

    parsed = []
    for value in lengths:
        if not value.isdigit():
            raise RequestFramingError("invalid Content-Length %r" % _logsafe(value))
        parsed.append(int(value))
    if len(set(parsed)) != 1:
        raise RequestFramingError("conflicting Content-Length headers")
    return parsed[0]


async def _send_simple(writer, status, body, extra_headers=()):
    """Send a small self-contained error response."""
    reason = http.client.responses.get(status, "")
    head = [
        "HTTP/1.1 %d %s" % (status, reason),
        "Content-Type: text/plain; charset=utf-8",
        "Content-Length: %s" % len(body),
        "Connection: close",
    ]
    head.extend(_security_headers())
    head.extend(extra_headers)
    try:
        writer.write(("\r\n".join(head) + "\r\n\r\n").encode("latin-1", "replace"))
        if body:
            writer.write(body)
        await writer.drain()
    except Exception:
        pass


async def _await_client_response(queue, deadline, full_uri):
    """Wait for the first usable client response, honouring the overall deadline."""
    loop = asyncio.get_running_loop()
    while True:
        remaining = deadline - loop.time()
        if remaining <= 0:
            return None
        try:
            msg = await asyncio.wait_for(queue.get(), timeout=remaining)
        except asyncio.TimeoutError:
            return None

        if msg is _CLIENT_GONE:
            return _CLIENT_GONE

        try:
            data = json.loads(msg)
        except (json.JSONDecodeError, TypeError):
            logger.warning("Discarding malformed client response for %s", _logsafe(full_uri))
            continue
        if not isinstance(data, dict):
            logger.warning("Discarding non-object client response for %s", _logsafe(full_uri))
            continue
        if "body" not in data:
            logger.warning("Response missing body for %s", _logsafe(full_uri))
            continue

        body_data = data["body"]
        if not isinstance(body_data, str):
            logger.warning("Discarding non-string response body for %s", _logsafe(full_uri))
            continue
        if len(body_data) > _MAX_ENCODED_BODY:
            logger.warning(
                "Refusing response body of %s chars for %s (limit %s)",
                len(body_data), _logsafe(full_uri), _MAX_ENCODED_BODY,
            )
            return (b"Proxy client response exceeds the maximum allowed size",
                    "text/plain; charset=utf-8", [], 502, "")

        try:
            if data.get("compressed", False):
                client_response = decompress_response(body_data, True)
            else:
                client_response = base64.b64decode(body_data)
        except Exception as exc:
            logger.warning("Failed to decode body for %s: %s", _logsafe(full_uri), exc)
            client_response = body_data.encode("utf-8", "replace")

        pairs = _iter_header_pairs(data.get("headers"))
        content_type = data.get("content_type") or "text/html"
        if not isinstance(content_type, str):
            content_type = "text/html"
        content_encoding = ""
        for name, value in pairs:
            lowered = name.lower()
            if lowered == "content-type":
                content_type = value
            elif lowered == "content-encoding":
                content_encoding = value

        try:
            status_code = int(data.get("statusCode", 200) or 200)
        except (TypeError, ValueError):
            status_code = 200
        if status_code < 100 or status_code > 599:
            status_code = 200

        if SECRET_SCAN:
            findings = _scan_secrets(client_response)
            if findings:
                logger.warning(
                    "Possible secret material in response for %s: %s",
                    _logsafe(full_uri),
                    ", ".join(f["type"] + ":" + f["sha256_16"] for f in findings[:5]),
                )
                _audit_event(
                    "secret_suspected",
                    path=full_uri,
                    detail=", ".join(f["type"] for f in findings),
                )
                _notify_webhook("secret_suspected", path=full_uri, findings=findings)

        logger.info(
            "Response received for %s (%s bytes, upstream status %s)",
            _logsafe(full_uri), len(client_response), status_code,
        )
        return client_response, content_type, pairs, status_code, content_encoding


async def _relay_request(client_id, method, full_uri, request_body, host=None):
    """Relay one browser request to a connected client; always returns a usable response."""
    global PLUGIN_HOST

    if PLUGIN_HOST is not None:
        verdict = await PLUGIN_HOST.fire("skyproxy.request.before", {
            "method": method,
            "host": host or f"{client_id}.skyproxy",
            "path": full_uri,
            "body_size": len(request_body),
        })
        if isinstance(verdict, dict) and verdict.get("blocked"):
            status = int(verdict.get("status") or 403)
            body = verdict.get("body")
            if isinstance(body, str):
                body = body.encode("utf-8")
            elif body is None:
                body = b"403 Forbidden\n"
            headers = verdict.get("headers")
            if isinstance(headers, dict):
                headers = list(headers.items())
            elif not isinstance(headers, list):
                headers = [("Content-Type", "text/plain; charset=utf-8")]
            headers = [(_no_crlf(k), _no_crlf(v)) for k, v in headers
                       if k.lower() not in ("content-length", "connection")]
            headers = list(headers) + [("X-SkyProxy-Plugin", "scope-guard")]
            logger.warning("Plugin blocked %s %s for client %s (%s)",
                           _logsafe(method), _logsafe(full_uri), _logsafe(client_id), verdict.get("reason", "blocked"))
            _audit_event(
                "plugin_blocked",
                client_id=client_id,
                host=host or f"{client_id}.skyproxy",
                path=full_uri,
                status=status,
                detail=str(verdict.get("reason", "blocked")),
            )
            _notify_webhook("plugin_blocked", client_id=client_id, path=full_uri,
                            status=status, reason=verdict.get("reason", "blocked"))
            return body, "text/plain; charset=utf-8", headers, status, ""

    async with STATE_LOCK:
        client_ws = connected_clients.get(client_id)
        if client_ws is None:
            return ('No connected client found with client ID "%s"' % client_id).encode("utf-8"), \
                "text/plain; charset=utf-8", [], 502, ""

        if len(pending_requests) >= MAX_PENDING_TOTAL:
            logger.warning("Rejecting %s: %d requests already in flight", _logsafe(full_uri), len(pending_requests))
            return (b"Proxy is busy, try again", "text/plain; charset=utf-8", [], 503, "")

        if len(pending_by_client.get(client_id, ())) >= MAX_PENDING_PER_CLIENT:
            logger.warning("Rejecting %s: client %s has too many requests in flight",
                           _logsafe(full_uri), _logsafe(client_id))
            return (b"Too many in-flight requests for this client", "text/plain; charset=utf-8", [], 429, "")

        request_id = "%s_%s" % (client_id, uuid.uuid4().hex)
        queue = asyncio.Queue(maxsize=1)
        pending_requests[request_id] = queue
        pending_by_client.setdefault(client_id, set()).add(request_id)
    try:
        payload = json.dumps({
            "method": method,
            "request_uri": full_uri,
            "postData": request_body.decode("ISO-8859-1"),
            "request_id": request_id,
        })
        try:
            await client_ws.send(payload)
        except Exception as exc:
            logger.warning("Failed to send %s to client %s: %s",
                           request_id, _logsafe(client_id), exc)
            return (b"Proxy client connection failed", "text/plain; charset=utf-8", [], 502, "")

        deadline = asyncio.get_running_loop().time() + REQUEST_TIMEOUT
        result = await _await_client_response(queue, deadline, full_uri)
    finally:
        async with STATE_LOCK:
            pending_requests.pop(request_id, None)
            reqs = pending_by_client.get(client_id)
            if reqs is not None:
                reqs.discard(request_id)
                if not reqs:
                    pending_by_client.pop(client_id, None)

    if result is _CLIENT_GONE:
        logger.warning("Client %s disconnected while answering %s", _logsafe(client_id), _logsafe(full_uri))
        return (b"Proxy client disconnected before responding", "text/plain; charset=utf-8", [], 502, "")
    if result is None:
        logger.warning("Timeout waiting for response to %s", _logsafe(full_uri))
        return (("No response received for %s within %s seconds" % (full_uri, REQUEST_TIMEOUT)).encode("utf-8"),
                "text/plain; charset=utf-8", [], 504, "")
    return result


async def handle_proxy(reader, writer, cfg):
    try:
        try:
            request_head, leftover = await asyncio.wait_for(
                _read_request_head(reader), timeout=HANDSHAKE_TIMEOUT
            )
        except asyncio.TimeoutError:
            return
        except WebSocketError:
            logger.warning("Request headers exceed the read buffer limit")
            return
        if request_head is None:
            return

        head_lines = request_head.decode("iso-8859-1").split("\r\n")
        if not head_lines or not head_lines[0]:
            return

        # Obsolete line folding makes header interpretation ambiguous; refuse it.
        for line in head_lines[1:]:
            if line[:1] in (" ", "\t"):
                logger.warning("Rejecting request with obsolete header folding")
                await _send_simple(writer, 400, b"Bad Request")
                return

        parts = head_lines[0].split(" ")
        if len(parts) < 2:
            return
        request_method, request_uri = parts[0], parts[1]

        if cfg.use_login:
            peer_ip = _peer_ip(writer)
            # Check (without spending) the failure budget before comparing, so
            # guessed credentials are limited; only failures consume the budget.
            if not _rate_allow(peer_ip, RATE_MAX_AUTH_FAILURES, consume=False, scope="auth"):
                logger.warning("Basic auth attempt limit exceeded for %s", peer_ip)
                await _send_simple(writer, 429, b"Too many authentication attempts",
                                   extra_headers=("Retry-After: 60",))
                return
            expected = _expected_auth(cfg.username, cfg.password).encode("iso-8859-1", "replace")
            auth_value = None
            for h in head_lines[1:]:
                sep = h.find(":")
                if sep <= 0:
                    continue
                if h[:sep].strip().lower() in ("authorization", "proxy-authorization"):
                    auth_value = h[sep + 1:].strip()
                    break
            got = auth_value.encode("iso-8859-1", "replace") if auth_value else b""
            if auth_value is None or not hmac.compare_digest(got, expected):
                _rate_allow(peer_ip, RATE_MAX_AUTH_FAILURES, scope="auth")
                await _send_simple(
                    writer, 401, b"",
                    extra_headers=(
                        'WWW-Authenticate: Basic realm="Proxy"',
                        'Proxy-Authenticate: Basic realm="Proxy"',
                    ),
                )
                return

        if not _rate_allow(_peer_ip(writer), RATE_MAX_REQUESTS):
            logger.warning("Rate limit exceeded for %s", _peer_ip(writer))
            await _send_simple(writer, 429, b"Too many requests",
                               extra_headers=("Retry-After: 60",))
            return

        try:
            content_length = _parse_framing(head_lines)
        except RequestFramingError as exc:
            logger.warning("Rejecting request: %s", exc)
            await _send_simple(writer, 400, b"Bad Request")
            return

        if content_length is not None and content_length > MAX_MESSAGE_SIZE:
            logger.warning("Rejecting request with invalid Content-Length %s", content_length)
            await _send_simple(writer, 413, b"Payload Too Large")
            return

        if content_length is None:
            request_body = leftover
        elif content_length <= len(leftover):
            request_body = leftover[:content_length]
        else:
            try:
                request_body = leftover + await asyncio.wait_for(
                    reader.readexactly(content_length - len(leftover)), timeout=REQUEST_TIMEOUT
                )
            except asyncio.IncompleteReadError as exc:
                request_body = leftover + exc.partial
            except asyncio.TimeoutError:
                logger.warning("Timed out reading request body (%s bytes expected)", content_length)
                return

        try:
            parsed = urlsplit(request_uri)
            host = _split_host(parsed.netloc)
        except ValueError:
            logger.warning("Rejecting request with unparsable URI")
            await _send_simple(writer, 400, b"Bad Request")
            return

        content_type = "text/html; charset=utf-8"
        response_headers = []
        content_encoding = ""
        status_code = 200
        response_body = b"You can not browse the internet while on the skyProxy."

        client_id = None
        do_proxy = False
        if host.endswith(".skyproxy"):
            candidate = host[:-len(".skyproxy")]
            if _CLIENT_ID_RE.match(candidate):
                client_id = candidate
                do_proxy = True
            else:
                logger.warning("Refusing request for invalid client id %s", _logsafe(candidate))
        elif host in passed_origins:
            client_id = passed_origins[host]
            do_proxy = True

        if do_proxy and client_id:
            full_uri = (parsed.path or "/") + (("?" + parsed.query) if parsed.query else "")
            logger.info("Browser request: %s %s (client: %s)",
                        _logsafe(request_method), _logsafe(full_uri), _logsafe(client_id))
            response_body, content_type, response_headers, status_code, content_encoding = (
                await _relay_request(client_id, request_method, full_uri, request_body, host=host)
            )

        if not isinstance(response_body, bytes):
            response_body = str(response_body).encode("utf-8")

        # Never touch an encoded body: rewriting bytes inside gzip corrupts it.
        if not content_encoding and _is_rewritable(content_type):
            response_body = response_body.replace(b"https://", b"http://")

        reason = http.client.responses.get(status_code, "")
        head = ["HTTP/1.1 %d %s" % (status_code, reason)]
        has_content_type = False
        for name, value in response_headers:
            name_str = _no_crlf(name).strip()
            if not name_str:
                continue
            lowered = name_str.lower()
            if lowered in _HOP_BY_HOP:
                continue
            if lowered == "content-type":
                has_content_type = True
            head.append("%s: %s" % (name_str, _no_crlf(value)))

        if not _header_has(response_headers, "x-content-type-options"):
            head.append("X-Content-Type-Options: nosniff")
        if not _header_has(response_headers, "referrer-policy"):
            head.append("Referrer-Policy: no-referrer")

        status_forbids_body = (100 <= status_code < 200) or status_code in _BODILESS_STATUSES
        is_head = request_method.upper() == "HEAD"
        if not status_forbids_body:
            head.append("Content-Length: %s" % len(response_body))
        head.append("Connection: close")
        if not has_content_type:
            head.append("Content-Type: %s" % _no_crlf(content_type))

        writer.write(("\r\n".join(head) + "\r\n\r\n").encode("latin-1", "replace"))
        if not status_forbids_body and not is_head and response_body:
            writer.write(response_body)
        await writer.drain()
    except Exception as exc:
        logger.error("Error while processing request: %s", exc)
    finally:
        try:
            writer.close()
            await writer.wait_closed()
        except Exception:
            pass


def decompress_response(data, is_compressed):
    decoded = base64.b64decode(data)
    if not is_compressed:
        return decoded
    d = zlib.decompressobj(32 + zlib.MAX_WBITS)
    out = d.decompress(decoded, MAX_MESSAGE_SIZE + 1)
    if len(out) > MAX_MESSAGE_SIZE or d.unconsumed_tail:
        raise WebSocketError("decompressed response exceeds MAX_MESSAGE_SIZE")
    return out + d.flush()


async def run_serve(cfg):
    global PLUGIN_HOST, WS_ORIGIN_ALLOW, SECRET_SCAN
    SECRET_SCAN = bool(getattr(cfg, "secret_scan", False)) or SECRET_SCAN
    WS_ORIGIN_ALLOW = {p.strip() for p in str(getattr(cfg, "ws_origin_allow", "") or "").split(",") if p.strip()}
    cfg.ws_origin_allow = WS_ORIGIN_ALLOW
    if plugin_host_from_config is not None:
        PLUGIN_HOST = plugin_host_from_config({
            "plugins": {
                "enabled": bool(getattr(cfg, "plugins", False)),
                "dir": getattr(cfg, "plugin_dir", _default_plugin_dir),
            }
        })
        if PLUGIN_HOST is not None and PLUGIN_HOST.plugins:
            logger.info("plugins loaded: %s",
                        ", ".join(f"{p.id}:{p.host}" for p in PLUGIN_HOST.list()))
    else:
        PLUGIN_HOST = None

    ssl_context = ssl.create_default_context(ssl.Purpose.CLIENT_AUTH)
    ssl_context.minimum_version = ssl.TLSVersion.TLSv1_2
    try:
        ssl_context.load_cert_chain(cfg.cert, keyfile=cfg.key)
    except Exception as exc:
        raise SystemExit("Error while loading SSL cert: %s" % exc)

    global WEBHOOK, AUDIT_LOG
    if getattr(cfg, "webhook", None):
        WEBHOOK = WebhookNotifier(cfg.webhook, getattr(cfg, "webhook_secret", None))
        await WEBHOOK.start()
    if getattr(cfg, "db", None):
        AUDIT_LOG = AuditLog(cfg.db)
        await AUDIT_LOG.start()

    ws_server = await asyncio.start_server(
        lambda r, w: handle_websocket(r, w, cfg), cfg.host, cfg.ws_port, ssl=ssl_context
    )
    proxy_server = await asyncio.start_server(lambda r, w: handle_proxy(r, w, cfg), cfg.host, cfg.proxy_port)
    servers = [ws_server, proxy_server]
    health_port = int(getattr(cfg, "health_port", 0) or 0)
    if health_port > 0:
        servers.append(await asyncio.start_server(_handle_health, cfg.host, health_port))

    print("[#] WebSocket (wss) running on %s:%s" % (cfg.hostname, cfg.ws_port))
    print("[#] HTTP proxy running on %s:%s" % (cfg.hostname, cfg.proxy_port))
    if health_port > 0:
        print("[#] Health endpoint on %s:%s" % (cfg.hostname, health_port))
    print("")

    stop = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGINT, signal.SIGTERM):
        try:
            loop.add_signal_handler(sig, stop.set)
        except NotImplementedError:
            pass
    tasks = [asyncio.create_task(server.serve_forever()) for server in servers]
    tasks.append(asyncio.create_task(stop.wait()))
    try:
        await stop.wait()
    finally:
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
        for server in servers:
            server.close()
            try:
                await server.wait_closed()
            except Exception:
                pass
        if WEBHOOK is not None:
            await WEBHOOK.stop()
        if AUDIT_LOG is not None:
            await AUDIT_LOG.stop()


async def _handle_health(reader, writer):
    """Minimal JSON health/status endpoint, loopback by default."""
    try:
        await asyncio.wait_for(reader.readuntil(b"\r\n\r\n"), timeout=HANDSHAKE_TIMEOUT)
        payload = json.dumps({
            "ok": True,
            "clients": len(connected_clients),
            "pending": len(pending_requests),
            "plugins": len(PLUGIN_HOST.plugins) if PLUGIN_HOST is not None else 0,
        }, separators=(",", ":")).encode()
        head = [
            "HTTP/1.1 200 OK",
            "Content-Type: application/json",
            "Content-Length: %s" % len(payload),
            "Cache-Control: no-store",
            "Connection: close",
        ]
        writer.write(("\r\n".join(head) + "\r\n\r\n").encode("latin-1") + payload)
        await writer.drain()
    except Exception:
        pass
    finally:
        try:
            writer.close()
            await writer.wait_closed()
        except Exception:
            pass


def cmd_serve(cfg):
    try:
        asyncio.run(run_serve(cfg))
    except KeyboardInterrupt:
        print("\n[#] Shutting down")


def _env(name, default=None):
    value = os.getenv(name)
    return value if value not in (None, "") else default


def _env_bool(name):
    return _env(name) in ("1", "true", "True", "yes", "on")


def _env_int(name, default):
    value = _env(name)
    if value is None:
        return default
    try:
        return int(value)
    except ValueError:
        raise SystemExit("%s must be an integer (got %r)" % (name, value))


def build_parser():
    parser = argparse.ArgumentParser(description="skyProxy for racoon⁵ - persistent + local lab proxy (stdlib-only).")
    sub = parser.add_subparsers(dest="command", required=True)

    serve = sub.add_parser("serve", help="Run the WebSocket relay + HTTP proxy servers.")
    serve.add_argument("--host", default=_env("prHost", "127.0.0.1"),
                       help="Bind address. Defaults to loopback; set 0.0.0.0 (or prHost) to expose it.")
    serve.add_argument("--ws-port", type=int, default=_env_int("prWebPort", 8443))
    serve.add_argument("--proxy-port", type=int, default=_env_int("prProxyPort", 8080))
    serve.add_argument("--cert", default=_env("prCertFile"), help="TLS certificate (PEM).")
    serve.add_argument("--key", default=_env("prKeyFile"), help="TLS private key (PEM).")
    serve.add_argument("--hostname", default=_env("prHostname", _env("prHost", "localhost")),
                       help="Public hostname printed in URLs (replaces the 4.x cert-CN lookup).")
    serve.add_argument("--ws-secret", default=_env("prWsSecret"),
                       help="Shared secret required from WebSocket clients (header, ?secret= or first message).")
    serve.add_argument("--use-login", action="store_true", default=_env_bool("prUseLogin"),
                       help="Require HTTP Basic auth on the proxy port.")
    serve.add_argument("--user", dest="username", default=_env("prUser", ""))
    serve.add_argument("--password", default=_env("prPassword", ""))
    serve.add_argument("--log-level", default=_env("prLogLevel", "WARNING"))
    serve.add_argument("--plugins", action="store_true", default=_env_bool("prPlugins"),
                       help="Load enabled plugins from the plugin directory")
    serve.add_argument("--plugin-dir", default=_env("prPluginDir", _default_plugin_dir),
                       help="Plugin directory (default: RACOON_PLUGIN_DIR or racoon-data/plugins)")
    serve.add_argument("--ws-origin-allow", default=_env("prWsOriginAllow", ""),
                       help="Comma-separated Origin allowlist for WebSocket clients (empty = any).")
    serve.add_argument("--health-port", type=int, default=_env_int("prHealthPort", 0),
                       help="Optional JSON health endpoint port (0 = disabled).")
    serve.add_argument("--webhook", default=_env("prWebhook"), help="POST events here (optional).")
    serve.add_argument("--webhook-secret", default=_env("prWebhookSecret"),
                       help="Optional HMAC secret for webhook events.")
    serve.add_argument("--db", default=_env("prDb"), help="Optional SQLite audit log path.")
    serve.add_argument("--secret-scan", action="store_true", default=_env_bool("prSecretScan"),
                       help="Scan proxied responses for credential-shaped data and warn/audit (never logs values).")

    local = sub.add_parser(
        "serve-local",
        help="Local reverse proxy: Host/path routing, middleware, SQLite cache/replay, async webhooks.",
    )
    local.add_argument("--config", default=_env("prConfig", "skyProxy.json"),
                       help="Lab config JSON (default: skyProxy.json).")
    local.add_argument("--host", default=None,
                       help="Bind address (default: config listen.host or 127.0.0.1).")
    local.add_argument("--port", type=int, default=None,
                       help="Bind port (default: config listen.port or 8080).")
    local.add_argument("--use-login", action="store_true", default=_env_bool("prUseLogin"),
                       help="Require HTTP Basic auth (with --user/--password or config auth).")
    local.add_argument("--user", dest="username", default=_env("prUser", ""))
    local.add_argument("--password", default=_env("prPassword", ""))
    local.add_argument("--cache", action="store_true", default=False,
                       help="Enable the SQLite cache even if the config does not enable it.")
    local.add_argument("--no-cache", action="store_true", default=False,
                       help="Disable the SQLite cache even if the config enables it.")
    local.add_argument("--log-level", default=_env("prLogLevel", "WARNING"))

    replay = sub.add_parser(
        "replay",
        help="List or print responses cached by serve-local (SQLite).",
    )
    replay.add_argument("--db", default=_env("prCacheDb", "skyproxy-cache.sqlite3"),
                        help="Cache database path (default: skyproxy-cache.sqlite3).")
    replay.add_argument("--list", action="store_true", dest="list_entries",
                        help="List cache entries (default when --key is omitted).")
    replay.add_argument("--key", default=None, help="Replay one cache key.")
    replay.add_argument("--json", action="store_true", help="JSON output for --list.")

    return parser


def main(argv=None):
    cfg = build_parser().parse_args(argv)
    if cfg.command != "replay":
        print(BANNER)

    if cfg.command == "serve":
        logging.basicConfig(
            level=getattr(logging, str(cfg.log_level).upper(), logging.WARNING),
            format="%(asctime)s - %(levelname)s - %(message)s",
        )
        if not cfg.cert or not cfg.key:
            raise SystemExit("serve requires --cert and --key (or prCertFile / prKeyFile)")

        # An empty host is the wildcard for asyncio (AI_PASSIVE), not loopback.
        loopback = ("127.0.0.1", "::1", "localhost")
        if cfg.host not in loopback and not cfg.use_login:
            raise SystemExit(
                "Refusing to bind the proxy to a non-loopback host (%s) without --use-login.\n"
                "The HTTP proxy port exposes the captured session to anyone who can reach it.\n"
                "Either add --use-login (with --user/--password), or bind 127.0.0.1 and reach it "
                "over an SSH tunnel." % cfg.host
            )
        if cfg.host not in loopback and not cfg.ws_secret:
            raise SystemExit(
                "Refusing to expose the WebSocket relay on %s without --ws-secret.\n"
                "Without a shared secret any reachable peer can register a client ID, hijack "
                "pending requests and feed forged responses to the browser.\n"
                "Add --ws-secret <token> (or prWsSecret) - it must also be configured on the client."
                % cfg.host
            )
        if cfg.use_login and (not cfg.username or not cfg.password):
            raise SystemExit("--use-login requires a non-empty --user and --password (prUser / prPassword).")
        if not cfg.ws_secret:
            logger.warning(
                "No --ws-secret configured: WebSocket clients are accepted from any reachable peer. "
                "Use --ws-secret for anything beyond local testing."
            )

        cmd_serve(cfg)

    elif cfg.command == "serve-local":
        logging.basicConfig(
            level=getattr(logging, str(cfg.log_level).upper(), logging.WARNING),
            format="%(asctime)s - %(levelname)s - %(message)s",
        )
        from skyproxy_lab import cmd_serve_local
        cmd_serve_local(cfg)

    elif cfg.command == "replay":
        from skyproxy_lab import cmd_replay
        cmd_replay(cfg)


if __name__ == "__main__":
    main(sys.argv[1:])
