#!/usr/bin/env python3
"""Crawl one same-origin site with a mitmproxy injector and collect reports.

The crawler opens each URL in headless Chromium through the injector proxy.
The proxy injects p.php, which runs the full collector (and the optional
built-in 5-link spider). This is an external crawler for "visit every page";
the payload's built-in spider stays limited to 5 same-origin link reports.

Examples:
  python3 tools/spider.py --start http://127.0.0.1:8100/ --max-pages 20
  python3 tools/spider.py --start https://example.test/ --slug racoon \
      --proxy http://127.0.0.1:18083 --start-proxy --reports-json ./reports.json
"""

import argparse
import json
import os
import shutil
import subprocess
import sys
import time
from html.parser import HTMLParser
from urllib.parse import urljoin, urlsplit, urlunsplit
from urllib.request import Request, urlopen


class LinkParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.links = []

    def handle_starttag(self, tag, attrs):
        if tag.lower() != "a":
            return
        attributes = dict(attrs)
        href = attributes.get("href")
        if href:
            self.links.append(href)


def normalize_url(url: str) -> str:
    parts = urlsplit(url)
    if parts.scheme not in ("http", "https") or not parts.hostname:
        return ""
    return urlunsplit((parts.scheme, parts.netloc, parts.path or "/", parts.query, ""))


def in_scope(url: str, start_host: str, allow_subdomains: bool) -> bool:
    parts = urlsplit(url)
    host = parts.hostname or ""
    if host != start_host:
        if allow_subdomains and start_host and host.endswith("." + start_host):
            pass
        else:
            return False
    return True


def robots_allows(url: str, robots_text: str) -> bool:
    """Small robots.txt parser: longest matching Disallow/Allow wins."""
    if not robots_text:
        return True
    rules = []
    user_agents = []
    current = None
    for raw in robots_text.splitlines():
        line = raw.split("#", 1)[0].strip()
        if not line or ":" not in line:
            continue
        key, value = line.split(":", 1)
        key = key.strip().lower()
        value = value.strip()
        if key == "user-agent":
            current = value.lower()
            user_agents.append(current)
        elif key in ("disallow", "allow") and current is not None:
            rules.append((current, key, value))
    if not rules:
        return True
    path = urlsplit(url).path or "/"
    best = None
    for agent, action, rule in rules:
        if agent != "*" and agent not in user_agents:
            continue
        if rule and (path == rule or path.startswith(rule.rstrip("/") + "/")):
            if best is None or len(rule) > len(best[2]):
                best = (agent, action, rule)
    if best is None:
        return True
    return best[1] == "allow"


def extract_links(dom: str, base: str):
    parser = LinkParser()
    try:
        parser.feed(dom)
    except Exception:
        pass
    return [normalize_url(urljoin(base, href)) for href in parser.links if href.strip()]


def fetch_robots(start_url: str, proxy: str, timeout: int) -> str:
    parts = urlsplit(start_url)
    robots = urlunsplit((parts.scheme, parts.netloc, "/robots.txt", "", ""))
    request = Request(robots, headers={"User-Agent": "skyX-spider/1.0"})
    opener = None
    if proxy:
        # urllib does not expose a simple proxy per request without a handler;
        # use the same proxy Chromium uses via an environment variable.
        proxy_handler = None
    try:
        if proxy:
            # Let urllib use http_proxy/https_proxy for the fetch.
            os.environ["http_proxy"] = proxy
            os.environ["https_proxy"] = proxy
        with urlopen(request, timeout=timeout) as response:
            return response.read().decode("utf-8", "replace")
    except Exception:
        return ""


def wait_for_port(port: int, timeout: float = 5.0) -> bool:
    import socket

    deadline = time.time() + timeout
    while time.time() < deadline:
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=0.5):
                return True
        except OSError:
            time.sleep(0.1)
    return False


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--start", required=True, help="starting URL")
    parser.add_argument("--slug", default="racoon", help="payload slug")
    parser.add_argument("--collector", default="http://127.0.0.1:8099")
    parser.add_argument("--proxy", default="http://127.0.0.1:18083")
    parser.add_argument("--start-proxy", action="store_true", help="start mitmdump for this run")
    parser.add_argument("--addon", default=os.path.join(os.path.dirname(__file__), "inject_addon.py"))
    parser.add_argument("--port", type=int, default=18083)
    parser.add_argument("--chromium", default=os.environ.get("CHROMIUM", "/snap/bin/chromium"))
    parser.add_argument("--max-pages", type=int, default=50)
    parser.add_argument("--max-links", type=int, default=100)
    parser.add_argument("--delay", type=float, default=0.75)
    parser.add_argument("--settle", type=float, default=1.5)
    parser.add_argument("--timeout", type=int, default=45)
    parser.add_argument("--allow-subdomains", action="store_true")
    parser.add_argument("--ignore-robots", action="store_true")
    parser.add_argument("--reports-json", default="", help="optional reports.json to count new reports")
    args = parser.parse_args()

    start = normalize_url(args.start)
    if not start:
        print("invalid start URL", file=sys.stderr)
        return 2
    start_host = urlsplit(start).hostname or ""
    proxy = args.proxy
    if args.start_proxy:
        proxy = f"http://127.0.0.1:{args.port}"

    proxy_proc = None
    if args.start_proxy:
        mitmdump = shutil.which("mitmdump")
        if not mitmdump:
            print("mitmdump not found; install mitmproxy or pass --proxy", file=sys.stderr)
            return 2
        env = os.environ.copy()
        env["RACOON_SLUG"] = args.slug
        env["RACOON_COLLECTOR"] = args.collector
        env["RACOON_STRIP_CSP"] = os.environ.get("RACOON_STRIP_CSP", "1")
        proxy_proc = subprocess.Popen(
            [
                mitmdump,
                "-s",
                args.addon,
                "--listen-port",
                str(args.port),
                "--set",
                "flow_detail=0",
            ],
            env=env,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        if not wait_for_port(args.port):
            print("injector proxy did not start on port " + str(args.port), file=sys.stderr)
            proxy_proc.terminate()
            return 2

    try:
        robots = "" if args.ignore_robots else fetch_robots(start, proxy, args.timeout)
        queue = [start]
        seen = {start}
        visited = 0
        new_reports = 0
        reports = None
        if args.reports_json:
            try:
                with open(args.reports_json, encoding="utf-8") as handle:
                    reports = json.load(handle)
                if not isinstance(reports, list):
                    reports = []
            except Exception:
                reports = []

        def report_count():
            if reports is None:
                return None
            try:
                with open(args.reports_json, encoding="utf-8") as handle:
                    data = json.load(handle)
                if isinstance(data, dict):
                    return len(data)
                return len(data) if isinstance(data, list) else 0
            except Exception:
                return None

        baseline = report_count()

        while queue and visited < args.max_pages:
            url = queue.pop(0)
            if not in_scope(url, start_host, args.allow_subdomains):
                continue
            if not args.ignore_robots and not robots_allows(url, robots):
                print("skip robots: " + url)
                continue
            visited += 1
            print(f"[{visited}/{args.max_pages}] {url}", flush=True)
            chromium = args.chromium
            if not os.path.exists(chromium) and shutil.which(chromium) is None:
                print("chromium not found: " + chromium, file=sys.stderr)
                return 2
            cmd = [
                chromium,
                "--headless=new",
                "--no-sandbox",
                "--disable-gpu",
                "--no-first-run",
                "--disable-dev-shm-usage",
                "--proxy-server=" + proxy,
                "--proxy-bypass-list=<-loopback>",
                "--ignore-certs-errors",
                "--virtual-time-budget=8000",
                "--user-agent=skyX-spider/1.0",
                "--dump-dom",
                url,
            ]
            try:
                result = subprocess.run(cmd, capture_output=True, text=True, timeout=args.timeout)
                dom = result.stdout or ""
            except subprocess.TimeoutExpired:
                print("  timeout", flush=True)
                dom = ""
            except Exception as exc:
                print("  chromium error: " + str(exc), flush=True)
                dom = ""

            before = report_count()
            time.sleep(args.settle)
            after = report_count()
            if before is not None and after is not None:
                new_reports += max(0, after - before)

            for href in extract_links(dom, url):
                if len(seen) >= args.max_links:
                    break
                if href in seen:
                    continue
                if not in_scope(href, start_host, args.allow_subdomains):
                    continue
                if not args.ignore_robots and not robots_allows(href, robots):
                    continue
                seen.add(href)
                queue.append(href)

            time.sleep(args.delay)

        final_reports = report_count()
        if baseline is not None and final_reports is not None:
            new_reports = max(0, final_reports - baseline)

        print(f"crawl complete: {visited} pages, {max(0, len(seen) - 1)} queued/seen links")
        if args.reports_json:
            print(f"new reports detected: {new_reports}")
        return 0
    finally:
        if proxy_proc is not None:
            proxy_proc.terminate()
            try:
                proxy_proc.wait(timeout=3)
            except Exception:
                proxy_proc.kill()


if __name__ == "__main__":
    raise SystemExit(main())