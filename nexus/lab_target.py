#!/usr/bin/env python3
"""Deliberately vulnerable local lab for calibrating skyX (localhost only)."""
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import parse_qs, urlparse

INTERNAL_PREFIXES = (
    "http://127.0.0.1",
    "http://localhost",
    "http://169.254.169.254",
    "http://[::1]",
    "file://",
)


class Handler(BaseHTTPRequestHandler):
    def _send(self, code, body, content_type="text/html; charset=utf-8", headers=None):
        if isinstance(body, str):
            body = body.encode()
        self.send_response(code)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        for key, value in (headers or {}).items():
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(body)

    def _params(self, parsed):
        length = int(self.headers.get("Content-Length") or 0)
        raw = self.rfile.read(length).decode("utf-8", "replace") if length else ""
        if self.command == "POST" and raw:
            return {k: v[0] for k, v in parse_qs(raw, keep_blank_values=True).items()}
        return {k: v[0] for k, v in parse_qs(parsed.query, keep_blank_values=True).items()}

    def _handle(self):
        parsed = urlparse(self.path)
        params = self._params(parsed)
        if parsed.path == "/internal":
            self._send(200, "INTERNAL-MARKER internal lab resource")
            return
        if "q" in params:
            body = f"<html><body><form><input name='q' value=''></form><p>Result: {params['q']}</p></body></html>"
            self._send(200, body)
            return
        if "id" in params:
            value = params["id"]
            if value.isdigit():
                self._send(200, "<html><body>ok</body></html>")
            else:
                self._send(500, "SQL syntax error near syntax error: quoted string not terminated")
            return
        if "url" in params:
            target = params["url"]
            if target.startswith(INTERNAL_PREFIXES):
                self._send(200, f"INTERNAL-MARKER fetched {target}")
            else:
                self._send(200, "not an internal target")
            return
        if "next" in params:
            target = params["next"]
            if target.startswith(("http://", "https://", "//")):
                self._send(302, "", headers={"Location": target})
                return
            self._send(200, "<html><body>not a redirect</body></html>")
            return
        if parsed.path in ("/", "/index.html"):
            body = """<html><body>
              <h1>SkyX Local Lab</h1>
              <form method="get">
                <input name="q" placeholder="q"> <input name="id" placeholder="id">
                <input name="url" placeholder="url"> <input name="next" placeholder="next">
                <button>Test</button>
              </form>
            </body></html>"""
            # Deliberately no X-Frame-Options / frame-ancestors.
            self._send(200, body)
            return
        self._send(404, "not found")

    def do_GET(self):
        self._handle()

    def do_POST(self):
        self._handle()

    def log_message(self, *args):
        pass


def main():
    HTTPServer(("127.0.0.1", 8097), Handler).serve_forever()


if __name__ == "__main__":
    main()