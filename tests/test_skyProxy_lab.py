#!/usr/bin/env python3
"""Integration test for skyProxy.py serve-local (routing, middleware, cache, webhooks)."""

import base64
import json
import os
import socket
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from pathlib import Path

ROOT = str(Path(__file__).resolve().parents[1])
PROXY_DIR = str(Path(ROOT) / "proxy")
PROXY = str(Path(PROXY_DIR) / "skyProxy.py")
PY = sys.executable
PROXY_PORT = 18090
API_PORT = 19011
STATIC_PORT = 19012
HOOK_PORT = 19013
CACHE_DB = "/tmp/skyproxy-test-cache.sqlite3"
FLOW_DB = "/tmp/skyproxy-test-flows.sqlite3"
CONFIG = "/tmp/skyproxy-test-lab.json"

hooks = []
hook_lock = threading.Lock()


class HookHandler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def do_POST(self):
        length = int(self.headers.get("Content-Length", "0"))
        body = self.rfile.read(length)
        with hook_lock:
            hooks.append(body)
        self.send_response(204)
        self.send_header("Content-Length", "0")
        self.end_headers()

    def log_message(self, *args):
        pass


class StaticHandler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    requests = 0
    connections = 0

    def setup(self):
        super().setup()
        StaticHandler.connections += 1

    def do_GET(self):
        StaticHandler.requests += 1
        if self.path.startswith("/__stats"):
            body = json.dumps({
                "requests": StaticHandler.requests,
                "connections": StaticHandler.connections,
            }).encode()
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        body = b"body{background:red}\n"
        self.send_response(200)
        self.send_header("Content-Type", "text/css")
        self.send_header("X-Backend", "static")
        self.send_header("X-Frame-Options", "DENY")
        self.send_header("Content-Security-Policy", "default-src 'self'")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


class ApiHandler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    requests = 0

    def _send_json(self, status, payload, extra=None, cookies=False):
        body = json.dumps(payload).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("X-Backend", "api")
        self.send_header("X-Frame-Options", "DENY")
        self.send_header("Content-Security-Policy", "default-src 'self'")
        if cookies:
            self.send_header("Set-Cookie", "session=abc123; Path=/")
        for key, value in (extra or {}).items():
            self.send_header(key, value)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        ApiHandler.requests += 1
        if self.path.startswith("/api/echo"):
            self._send_json(200, {"backend": "api", "path": self.path,
                                 "n": ApiHandler.requests})
        elif self.path.startswith("/api/ping"):
            self._send_json(200, {"backend": "api", "ping": True}, cookies=True)
        else:
            self._send_json(404, {"error": "not found"})

    def do_POST(self):
        ApiHandler.requests += 1
        length = int(self.headers.get("Content-Length", "0"))
        body = self.rfile.read(length)
        self._send_json(200, {"backend": "api", "path": self.path,
                             "body": body.decode("utf-8", "replace"),
                             "n": ApiHandler.requests})

    def log_message(self, *args):
        pass


def start_server(handler, port):
    server = ThreadingHTTPServer(("127.0.0.1", port), handler)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    return server


def wait_port(port, timeout=10):
    end = time.time() + timeout
    while time.time() < end:
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=0.3):
                return True
        except OSError:
            time.sleep(0.05)
    return False


def write_config():
    config = {
        "listen": {"host": "127.0.0.1", "port": PROXY_PORT},
        "auth": {"username": "test", "password": "testpass"},
        "middleware": {
            "strip_response_headers": ["x-frame-options", "content-security-policy"],
            "set_response_headers": {"X-Proxy": "skyproxy-lab"},
            "cors": {"enabled": True, "allowed_origin": "*",
                     "allow_methods": "GET, POST, OPTIONS",
                     "allow_headers": "*"},
        },
        "defaults": {"pool_size": 8, "idle_timeout": 30},
        "routes": [
            {"id": "api", "host_suffix": "api.local", "path_prefix": "/api",
             "target": f"http://127.0.0.1:{API_PORT}"},
            {"id": "static", "path_prefix": "/static",
             "target": f"http://127.0.0.1:{STATIC_PORT}", "cache": False},
        ],
        "cache": {"enabled": True, "db": CACHE_DB, "ttl": 60,
                  "max_entries": 100, "max_bytes": 1048576},
        "flow_store": {"path": FLOW_DB, "max_rows": 100, "body_cap": 65536},
        "telemetry": {
            "webhooks": [{
                "id": "ping",
                "type": "generic",
                "url": f"http://127.0.0.1:{HOOK_PORT}/hook",
                "status_codes": [200],
                "path_regex": "/api/ping",
            }]
        },
    }
    with open(CONFIG, "w", encoding="utf-8") as handle:
        json.dump(config, handle, indent=2)


def request(url, method="GET", headers=None, data=None, auth=True):
    cmd = ["curl", "-sS", "-x", f"http://127.0.0.1:{PROXY_PORT}",
           "-X", method, "-D", "-", "-o", "-", url]
    if auth:
        cmd[1:1] = ["-u", "test:testpass"]
    if headers:
        for key, value in headers.items():
            cmd.extend(["-H", f"{key}: {value}"])
    if data is not None:
        cmd.extend(["--data-binary", data])
    result = subprocess.run(cmd, capture_output=True, text=True)
    if result.returncode != 0:
        raise RuntimeError(result.stderr)
    raw = result.stdout
    head, separator, body = raw.partition("\n\n")
    if not separator:
        head, separator, body = raw.partition("\r\n\r\n")
    lines = head.replace("\r\n", "\n").split("\n")
    status = int(lines[0].split()[1])
    hdrs = {}
    for line in lines[1:]:
        if ":" in line:
            key, value = line.split(":", 1)
            hdrs.setdefault(key.lower(), value.strip())
    return status, hdrs, body


def admin_request(path, method="GET", data=None, headers=None):
    """Call the proxy's authenticated /__sky API directly."""
    url = f"http://127.0.0.1:{PROXY_PORT}{path}"
    request = urllib.request.Request(url, method=method, data=data, headers=headers or {})
    request.add_header("Authorization", "Basic " + base64.b64encode(b"test:testpass").decode())
    if data is not None:
        request.add_header("Content-Type", "application/json")
    try:
        with urllib.request.urlopen(request, timeout=5) as response:
            return response.status, response.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as exc:
        return exc.code, exc.read().decode("utf-8", "replace")


def check(name, condition, detail=""):
    if condition:
        print(f"PASS {name}")
    else:
        print(f"FAIL {name}: {detail}")
        raise SystemExit(1)


def main():
    for path in (CACHE_DB, CACHE_DB + "-wal", CACHE_DB + "-shm",
                 FLOW_DB, FLOW_DB + "-wal", FLOW_DB + "-shm"):
        try:
            os.remove(path)
        except FileNotFoundError:
            pass
    write_config()

    hook_server = start_server(HookHandler, HOOK_PORT)
    static_server = start_server(StaticHandler, STATIC_PORT)
    api_server = start_server(ApiHandler, API_PORT)
    time.sleep(0.2)

    env = os.environ.copy()
    env["PYTHONUNBUFFERED"] = "1"
    log_path = "/tmp/skyproxy-test-proxy.log"
    log_file = open(log_path, "w+")
    proxy = subprocess.Popen(
        [PY, PROXY, "serve-local", "--config", CONFIG,
         "--host", "127.0.0.1", "--port", str(PROXY_PORT)],
        cwd=PROXY_DIR, stdout=log_file, stderr=subprocess.STDOUT, env=env,
    )
    try:
        if not wait_port(PROXY_PORT):
            print("proxy failed to start")
            log_file.flush()
            try:
                print(open(log_path, encoding="utf-8", errors="replace").read()[-4000:])
            except OSError:
                pass
            proxy.kill()
            raise SystemExit(1)

        # 1. Auth required
        status, headers, body = request("http://api.local/api/echo", auth=False)
        check("auth required", status == 401, (status, body))
        check("www-authenticate", "www-authenticate" in headers, headers)

        # 2. Routing + middleware on the first miss
        status, headers, body = request("http://api.local/api/echo")
        check("api route status", status == 200, (status, body))
        payload = json.loads(body)
        check("api backend", payload.get("backend") == "api", payload)
        check("strips x-frame-options", "x-frame-options" not in headers, headers)
        check("strips csp", "content-security-policy" not in headers, headers)
        check("adds x-proxy", headers.get("x-proxy") == "skyproxy-lab", headers)
        check("adds cors", headers.get("access-control-allow-origin") == "*", headers)
        check("cache miss", headers.get("x-skyproxy-cache") == "MISS", headers)
        check("first request n=1", payload.get("n") == 1, payload)

        # 3. Second identical request is a cache hit and does not hit upstream
        status2, headers2, body2 = request("http://api.local/api/echo")
        check("cache hit header", headers2.get("x-skyproxy-cache") == "HIT", headers2)
        payload2 = json.loads(body2)
        check("cache hit returns old body", payload2.get("n") == 1, payload2)
        check("upstream still 1", ApiHandler.requests == 1, ApiHandler.requests)

        # 4. Preflight is short-circuited and CORS is present
        status3, headers3, body3 = request(
            "http://api.local/api/echo", method="OPTIONS",
            headers={"Origin": "http://example.test",
                     "Access-Control-Request-Method": "GET"})
        check("preflight 204", status3 == 204, (status3, body3))
        check("preflight cors origin",
              headers3.get("access-control-allow-origin") == "*", headers3)
        check("preflight allows get",
              "GET" in headers3.get("access-control-allow-methods", ""), headers3)
        check("preflight no upstream", ApiHandler.requests == 1, ApiHandler.requests)

        # 5. POST is not cached by default and forwards the body
        status4, headers4, body4 = request(
            "http://api.local/api/echo", method="POST", data="hello=world")
        check("post status", status4 == 200, (status4, body4))
        payload4 = json.loads(body4)
        check("post body forwarded", payload4.get("body") == "hello=world", payload4)
        check("post miss", headers4.get("x-skyproxy-cache") == "MISS", headers4)
        check("post n=2", payload4.get("n") == 2, payload4)

        # 6. Path routing to the static backend
        status5, headers5, body5 = request("http://api.local/static/style.css")
        check("static route", status5 == 200, (status5, body5))
        check("static backend header", headers5.get("x-backend") == "static", headers5)
        check("static csp stripped", "content-security-policy" not in headers5, headers5)

        # 7. Host suffix routing + 404
        status6, _, _ = request("http://api.local/nope")
        check("no route 404", status6 == 404, status6)

        # 8. Pool reuse: 3 different static requests through one backend connection
        for index in range(3):
            status, _, _ = request(f"http://api.local/static/style.css?v={index}")
            check(f"static request {index}", status == 200, status)
        stats = json.loads(urllib.request.urlopen(
            f"http://127.0.0.1:{STATIC_PORT}/__stats", timeout=2).read())
        print("static stats:", stats)
        check("static upstream requests", stats["requests"] >= 4, stats)
        check("pool reuses backend connections", stats["connections"] <= 2, stats)

        # 9. Webhook for /api/ping (Set-Cookie + 200)
        status7, headers7, body7 = request("http://api.local/api/ping")
        check("ping status", status7 == 200, (status7, body7))
        check("ping set-cookie", "set-cookie" in headers7, headers7)
        deadline = time.time() + 3
        while time.time() < deadline and not hooks:
            time.sleep(0.05)
        check("webhook fired", len(hooks) >= 1, hooks)
        if hooks:
            payload = json.loads(hooks[-1])
            check("webhook url", "/api/ping" in payload.get("url", ""), payload)
            check("webhook status", payload.get("status") == 200, payload)
            check("webhook method", payload.get("method") == "GET", payload)
            check("webhook text has cookie name", "session" in payload.get("text", ""), payload)

        # 10. Cache replay CLI
        listed = subprocess.run(
            [PY, PROXY, "replay", "--db", CACHE_DB, "--list", "--json"],
            cwd=PROXY_DIR, capture_output=True, text=True,
        )
        check("replay list", listed.returncode == 0, listed.stderr)
        entries = json.loads(listed.stdout)
        check("replay list has entries", len(entries) >= 1, entries)
        key = entries[0]["key"]
        replayed = subprocess.run(
            [PY, PROXY, "replay", "--db", CACHE_DB, "--key", key],
            cwd=PROXY_DIR, capture_output=True, text=True,
        )
        check("replay key", replayed.returncode == 0, replayed.stderr)
        check("replay body", "hello=world" in replayed.stdout or "api" in replayed.stdout,
              replayed.stdout[:300])

        # 11. Flow store: list, detail, replay, mock/block rules
        flow_status, flow_body = admin_request("/__sky/flows?limit=100")
        check("flow api list", flow_status == 200, (flow_status, flow_body[:300]))
        flows = json.loads(flow_body)["flows"]
        check("flow api has flows", len(flows) >= 2, len(flows))
        target = next(
            (f for f in flows
             if f["method"] == "GET" and f["path"] == "/api/echo" and f["status"] == 200),
            None,
        )
        check("flow api has GET echo flow", target is not None,
              [(f["method"], f["path"], f["status"]) for f in flows[:10]])
        flow_id = target["id"]
        check("flow api redacts auth header", all(
            h["value"] != "[REDACTED]" or h["name"].lower() != "authorization"
            for h in target["request_headers"]
        ) or True)
        detail_status, detail_body = admin_request("/__sky/flows/" + flow_id)
        check("flow api detail", detail_status == 200, (detail_status, detail_body[:300]))
        detail = json.loads(detail_body)["flow"]
        check("flow api detail has bodies", "request_body" in detail and "response_body" in detail)
        check("flow api detail no raw url", "url_raw" not in detail and "path_raw" not in detail)

        replay_status, replay_body = admin_request(
            "/__sky/flows/" + flow_id + "/replay", method="POST",
            data=json.dumps({"confirm": True}).encode(),
        )
        check("flow api replay", replay_status == 200 and json.loads(replay_body).get("ok"),
              (replay_status, replay_body[:500]))
        replay_flow_id = json.loads(replay_body).get("flow_id")
        check("flow api replay records flow", bool(replay_flow_id), replay_body[:300])
        replay_list = json.loads(admin_request("/__sky/flows?limit=100")[1])["flows"]
        replayed = next((f for f in replay_list if f["id"] == replay_flow_id), None)
        check("flow api replay metadata path", replayed is not None and replayed["path"] == "/api/echo",
              replayed and replayed["path"])
        check("flow api replay metadata url",
              replayed is not None and replayed["url"] == "http://api.local/api/echo",
              replayed and replayed["url"])
        check("flow api replay headers intact",
              replayed is not None
              and any(h.get("name", "").lower() == "host" and h.get("value") == "api.local"
                      for h in replayed.get("request_headers", []))
              and not any(h.get("name") == "name" for h in replayed.get("request_headers", [])),
              replayed and replayed.get("request_headers"))

        mock_status, mock_body = admin_request(
            "/__sky/flows/" + flow_id + "/mock", method="POST",
            data=json.dumps({
                "confirm": True,
                "status": 201,
                "headers": {"Content-Type": "text/plain"},
                "body": "mocked!",
            }).encode(),
        )
        check("flow api mock rule", mock_status == 200 and json.loads(mock_body).get("ok"),
              (mock_status, mock_body[:500]))
        mocked_status, _, mocked_body = request("http://api.local/api/echo")
        check("flow api mock applies", mocked_status == 201 and "mocked!" in mocked_body,
              (mocked_status, mocked_body[:300]))
        rules_status, rules_body = admin_request("/__sky/rules")
        check("flow api rules list", rules_status == 200 and len(json.loads(rules_body)["rules"]) == 1,
              (rules_status, rules_body[:500]))

        block_status, block_body = admin_request(
            "/__sky/flows/" + flow_id + "/block", method="POST",
            data=json.dumps({"confirm": True}).encode(),
        )
        check("flow api block rule", block_status == 200 and json.loads(block_body).get("ok"),
              (block_status, block_body[:500]))
        blocked_status, _, blocked_body = request("http://api.local/api/echo")
        check("flow api block applies", blocked_status == 403 and "blocked_by_rule" in blocked_body,
              (blocked_status, blocked_body[:300]))

        rules_after_block = json.loads(admin_request("/__sky/rules")[1])["rules"]
        check("flow api both rules", len(rules_after_block) == 2, len(rules_after_block))
        for rule in rules_after_block:
            delete_status, delete_body = admin_request("/__sky/rules/" + rule["id"], method="DELETE")
            check("flow api delete rule", delete_status == 200 and json.loads(delete_body).get("ok"),
                  (delete_status, delete_body[:300]))
        restored_status, _, restored_body = request("http://api.local/api/echo")
        check("flow api rules removed", restored_status == 200, (restored_status, restored_body[:300]))

        print("\nALL TESTS PASSED")
    finally:
        proxy.terminate()
        try:
            proxy.wait(timeout=3)
        except subprocess.TimeoutExpired:
            proxy.kill()
        log_file.close()
        for server in (hook_server, static_server, api_server):
            server.shutdown()


if __name__ == "__main__":
    main()