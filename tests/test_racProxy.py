import asyncio
import base64
import json
import os
import struct
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "proxy"))

import racProxy  # noqa: E402


def make_cfg(**overrides):
    parser = racProxy.build_parser()
    cfg = parser.parse_args(["serve", "--cert", "dummy.pem", "--key", "dummy.key"])
    cfg.suffix = ".racoon"
    cfg.origin_allow = []
    cfg.ws_secret = None
    cfg.request_timeout = 2
    cfg.handshake_timeout = 2
    cfg.ws_idle_timeout = 5
    cfg.max_pending_per_client = 32
    cfg.max_pending_total = 512
    cfg.max_conns = 256
    cfg.use_login = False
    cfg.username = ""
    cfg.password = ""
    for key, value in overrides.items():
        setattr(cfg, key, value)
    return cfg


def mask_frame(payload, opcode=0x1):
    if isinstance(payload, str):
        payload = payload.encode("utf-8")
    mask = os.urandom(4)
    masked = bytes(b ^ mask[i % 4] for i, b in enumerate(payload))
    header = bytearray([0x80 | opcode])
    n = len(masked)
    if n < 126:
        header.append(0x80 | n)
    elif n < (1 << 16):
        header.append(0x80 | 126)
        header += struct.pack("!H", n)
    else:
        header.append(0x80 | 127)
        header += struct.pack("!Q", n)
    return bytes(header) + mask + masked


async def read_frame(reader):
    head = await reader.readexactly(2)
    opcode = head[0] & 0x0F
    n = head[1] & 0x7F
    if n == 126:
        n = struct.unpack("!H", await reader.readexactly(2))[0]
    elif n == 127:
        n = struct.unpack("!Q", await reader.readexactly(8))[0]
    data = await reader.readexactly(n) if n else b""
    return opcode, data


async def ws_connect(host, port):
    reader, writer = await asyncio.open_connection(host, port)
    key = base64.b64encode(os.urandom(16)).decode()
    writer.write(
        ("GET / HTTP/1.1\r\nHost: %s:%d\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
         "Sec-WebSocket-Key: %s\r\nSec-WebSocket-Version: 13\r\n\r\n" % (host, port, key)).encode()
    )
    await writer.drain()
    head = await reader.readuntil(b"\r\n\r\n")
    return reader, writer, head


async def http_request(host, port, host_header, path="/", headers=None, method="GET", body=b""):
    reader, writer = await asyncio.open_connection(host, port)
    lines = ["%s %s HTTP/1.1" % (method, path), "Host: %s" % host_header, "Connection: close"]
    for name, value in (headers or {}).items():
        lines.append("%s: %s" % (name, value))
    if body:
        lines.append("Content-Length: %d" % len(body))
    writer.write(("\r\n".join(lines) + "\r\n\r\n").encode() + body)
    await writer.drain()
    raw = await reader.read()
    writer.close()
    head, _, payload = raw.partition(b"\r\n\r\n")
    return head.decode("iso-8859-1", "replace"), payload


class RelayTests(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        racProxy.connected_clients.clear()
        racProxy.passed_origins.clear()
        racProxy.pending_requests.clear()
        racProxy.pending_by_client.clear()
        self.cfg = make_cfg()
        self.proxy = await asyncio.start_server(
            lambda r, w: racProxy.handle_proxy(r, w, self.cfg), "127.0.0.1", 0)
        self.ws = await asyncio.start_server(
            lambda r, w: racProxy.handle_websocket(r, w, self.cfg), "127.0.0.1", 0)
        self.proxy_port = self.proxy.sockets[0].getsockname()[1]
        self.ws_port = self.ws.sockets[0].getsockname()[1]

    async def asyncTearDown(self):
        self.proxy.close()
        self.ws.close()
        await self.proxy.wait_closed()
        await self.ws.wait_closed()

    async def connect_client(self, client_id="abc123", extra=None):
        reader, writer, head = await ws_connect("127.0.0.1", self.ws_port)
        self.assertIn(b"101", head)
        msg = {"clientid": client_id, "origin": "http://target.test"}
        msg.update(extra or {})
        writer.write(mask_frame(json.dumps(msg)))
        await writer.drain()
        await asyncio.sleep(0.05)
        return reader, writer

    async def test_relay_request_and_response(self):
        ws_reader, ws_writer = await self.connect_client()
        req_task = asyncio.create_task(
            http_request("127.0.0.1", self.proxy_port, "abc123.racoon", "http://abc123.racoon/hello?x=1"))

        opcode, data = await asyncio.wait_for(read_frame(ws_reader), 2)
        self.assertEqual(opcode, 0x1)
        forwarded = json.loads(data)
        self.assertEqual(forwarded["method"], "GET")
        self.assertEqual(forwarded["request_uri"], "/hello?x=1")
        self.assertIn("request_id", forwarded)

        ws_writer.write(mask_frame(json.dumps({
            "request_id": forwarded["request_id"],
            "body": base64.b64encode(b"hello from target").decode(),
            "content_type": "text/plain",
            "statusCode": 200,
        })))
        await ws_writer.drain()

        head, body = await asyncio.wait_for(req_task, 3)
        self.assertIn("200 OK", head)
        self.assertEqual(body, b"hello from target")
        ws_writer.close()

    async def test_502_when_client_offline(self):
        head, body = await http_request("127.0.0.1", self.proxy_port, "offline.racoon", "http://offline.racoon/")
        self.assertIn("502", head)
        self.assertIn(b"No connected client", body)

    async def test_504_when_client_does_not_answer(self):
        self.cfg.request_timeout = 0.2
        ws_reader, ws_writer = await self.connect_client()
        req_task = asyncio.create_task(
            http_request("127.0.0.1", self.proxy_port, "abc123.racoon", "http://abc123.racoon/slow"))
        await asyncio.wait_for(read_frame(ws_reader), 2)
        head, body = await asyncio.wait_for(req_task, 3)
        self.assertIn("504", head)
        ws_writer.close()

    async def test_401_when_login_required(self):
        self.cfg.use_login = True
        self.cfg.username = "u"
        self.cfg.password = "p"
        head, _ = await http_request("127.0.0.1", self.proxy_port, "abc123.racoon", "http://abc123.racoon/")
        self.assertIn("401", head)
        good = "Basic " + base64.b64encode(b"u:p").decode()
        head, _ = await http_request("127.0.0.1", self.proxy_port, "abc123.racoon", "http://abc123.racoon/",
                                     headers={"Proxy-Authorization": good})
        self.assertIn("502", head)  # auth lolos, client belum ada

    async def test_429_when_pending_limit_reached(self):
        self.cfg.max_pending_per_client = 0
        ws_reader, ws_writer = await self.connect_client()
        head, body = await http_request("127.0.0.1", self.proxy_port, "abc123.racoon", "http://abc123.racoon/")
        self.assertIn("429", head)
        ws_writer.close()

    async def test_ws_secret_rejected(self):
        self.cfg.ws_secret = "s3cret"
        reader, writer, head = await ws_connect("127.0.0.1", self.ws_port)
        self.assertIn(b"101", head)
        writer.write(mask_frame(json.dumps({"clientid": "x", "origin": "http://t.test"})))
        await writer.drain()
        opcode, data = await asyncio.wait_for(read_frame(reader), 2)
        self.assertIn(b"unauthorized", data)
        writer.close()

    async def test_ws_secret_accepted(self):
        self.cfg.ws_secret = "***"
        reader, writer = await self.connect_client(extra={"secret": "***"})
        req_task = asyncio.create_task(
            http_request("127.0.0.1", self.proxy_port, "abc123.racoon", "http://abc123.racoon/ok"))
        opcode, data = await asyncio.wait_for(read_frame(reader), 2)
        self.assertEqual(opcode, 0x1)
        forwarded = json.loads(data)
        writer.write(mask_frame(json.dumps({
            "request_id": forwarded["request_id"],
            "body": "",
            "content_type": "text/plain",
            "statusCode": 204,
        })))
        await writer.drain()
        head, _body = await asyncio.wait_for(req_task, 3)
        self.assertIn("204", head)
        writer.close()

    async def test_origin_allowlist(self):
        self.cfg.origin_allow = ["*.example.test"]
        reader, writer, head = await ws_connect("127.0.0.1", self.ws_port)
        writer.write(mask_frame(json.dumps({"clientid": "x", "origin": "http://evil.test"})))
        await writer.drain()
        opcode, data = await asyncio.wait_for(read_frame(reader), 2)
        self.assertIn(b"origin_not_allowed", data)
        writer.close()

    async def test_unmasked_client_frame_closes(self):
        reader, writer, head = await ws_connect("127.0.0.1", self.ws_port)
        writer.write(b"\x81\x02hi")  # frame tanpa mask
        await writer.drain()
        opcode, _ = await asyncio.wait_for(read_frame(reader), 2)
        self.assertEqual(opcode, 0x8)  # close frame
        rest = await asyncio.wait_for(reader.read(), 2)
        self.assertEqual(rest, b"")
        writer.close()

    async def test_bad_upgrade_gets_400(self):
        reader, writer = await asyncio.open_connection("127.0.0.1", self.ws_port)
        writer.write(b"GET / HTTP/1.1\r\nHost: x\r\n\r\n")
        await writer.drain()
        data = await asyncio.wait_for(reader.read(200), 2)
        self.assertIn(b"400", data)
        writer.close()


class StubApiHandler(BaseHTTPRequestHandler):
    records = []

    def do_GET(self):
        self._handle()

    def do_POST(self):
        self._handle()

    def _handle(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length) if length else b""
        type(self).records.append((self.command, self.path, body))
        if self.path.startswith("/api.php?surface=sessions"):
            payload = {"data": [{"id": 7}]}
        else:
            payload = {"data": {"message": "queued"}}
        raw = json.dumps(payload).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def log_message(self, *args):
        pass


class ApiClientTests(unittest.TestCase):
    def setUp(self):
        StubApiHandler.records = []
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), StubApiHandler)
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()
        self.base = "http://127.0.0.1:%d" % self.server.server_address[1]

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()

    def cfg(self, command, **extra):
        argv = [command, "--client", "abc", "--api-url", self.base, "--api-token", "tk"]
        if command == "connect":
            argv += ["--ipport", "127.0.0.1:9443"]
        return racProxy.build_parser().parse_args(argv)

    def test_connect_resolves_session_and_queues_proxy(self):
        racProxy.cmd_connect(self.cfg("connect"))
        self.assertEqual(len(StubApiHandler.records), 2)
        method, path, _ = StubApiHandler.records[0]
        self.assertEqual((method, path), ("GET", "/api.php?surface=sessions&client_id=abc"))
        method, path, body = StubApiHandler.records[1]
        self.assertEqual((method, path), ("POST", "/api.php?surface=console&action=proxy&client_id=7"))
        self.assertEqual(json.loads(body), {"ipport": "127.0.0.1:9443", "passorigin": False, "autoreconnect": False})

    def test_kill_queues_stop(self):
        racProxy.cmd_kill(self.cfg("kill"))
        method, path, body = StubApiHandler.records[1]
        self.assertEqual((method, path), ("POST", "/api.php?surface=console&action=kill&client_id=7"))
        self.assertEqual(json.loads(body), {})


if __name__ == "__main__":
    unittest.main()
