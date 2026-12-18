#!/usr/bin/env python3
"""Mine JavaScript/HTML for endpoints, parameters and masked secrets."""
import argparse
import asyncio
import json
import re
import sys
import time
from pathlib import Path
from urllib.parse import urljoin, urlparse, parse_qsl

import httpx

try:
    from bs4 import BeautifulSoup
except Exception:
    BeautifulSoup = None

DATA = Path(__file__).resolve().parents[1].parent / "racoon-data" / "nexus" / "js"
SECRET_RE = re.compile(
    r"(api[_-]?key|apikey|token|secret|password|passwd|authorization|auth)"
    r"\s*[:=]\s*[\"']([^\"']{6,})[\"']",
    re.I,
)
URL_RE = re.compile(r"https?://[^\s\"'<>\\)]+")
PATH_RE = re.compile(r"[\"'`](/(?:[A-Za-z0-9_\-\.~%( )]+/?)[^\"'`]*)[\"'`]")
PARAM_RE = re.compile(r"[?&]([A-Za-z0-9_\-\[\]]{2,})=")
ENDPOINT_HINT = re.compile(
    r"(api|graphql|rest|\.php|\.json|\.asp|\.aspx|\.jsp|\.action|admin|user|login|"
    r"search|proxy|upload|webhook|hook|v\d+/|mutation|query)",
    re.I,
)


def mask(value: str) -> str:
    value = str(value)
    if len(value) <= 8:
        return "*" * len(value)
    return value[:2] + "*" * max(2, len(value) - 6) + value[-2:]


def clean_url(value: str) -> str:
    value = value.strip().strip("\"'`<>),;.")
    if value.startswith(("//", "/")):
        return value
    return value


def add_endpoint(endpoints, url, source, kind="endpoint"):
    url = clean_url(url)
    if not url or url.startswith(("javascript:", "data:", "mailto:")):
        return
    if url.startswith("//"):
        url = "https:" + url
    if url.startswith("/"):
        url = urljoin(source, url)
    if not re.match(r"^https?://", url):
        return
    parsed = urlparse(url)
    if not parsed.netloc:
        return
    for item in endpoints:
        if item["url"] == url:
            if source not in item["sources"]:
                item["sources"].append(source)
            return
    endpoints.append({
        "url": url,
        "path": parsed.path or "/",
        "kind": kind,
        "sources": [source],
    })


def extract_text(text, base, source, endpoints, params, secrets):
    for match in URL_RE.finditer(text):
        url = clean_url(match.group(0))
        if not url.startswith(("http://", "https://", "//")):
            continue
        if ENDPOINT_HINT.search(url) or urlparse(url).path.endswith((".php", ".json", ".asp", ".aspx", ".jsp")):
            add_endpoint(endpoints, url, source)
    for match in PATH_RE.finditer(text):
        path = match.group(1).strip()
        if not path or len(path) > 500:
            continue
        if ENDPOINT_HINT.search(path) or re.search(r"\.(php|json|asp|aspx|jsp)(?:\?|$)", path, re.I):
            add_endpoint(endpoints, urljoin(base, path), source)
    for match in PARAM_RE.finditer(" ".join(item["url"] for item in endpoints)):
        params.setdefault(match.group(1), set())
    for match in SECRET_RE.finditer(text):
        name = match.group(1).strip()
        value = match.group(2)
        secrets.append({
            "name": name,
            "masked": mask(value),
            "length": len(value),
            "source": source,
        })


def collect_params(endpoints, params):
    for item in endpoints:
        query = urlparse(item["url"]).query
        for key, _ in parse_qsl(query, keep_blank_values=True):
            params.setdefault(key, set())


async def main_async(args):
    DATA.mkdir(parents=True, exist_ok=True)
    endpoints, params, secrets = [], {}, []
    js_files = []
    timeout = httpx.Timeout(15.0, connect=8.0)

    async with httpx.AsyncClient(timeout=timeout, follow_redirects=True, verify=False) as client:
        try:
            page = await client.get(args.url)
        except Exception as exc:
            print(json.dumps({"ok": False, "error": str(exc)}))
            return 2
        page_url = str(page.url)
        html = page.text
        scripts = []
        if BeautifulSoup is not None:
            soup = BeautifulSoup(html, "html.parser")
            for tag in soup.find_all("script"):
                src = tag.get("src")
                if src:
                    scripts.append(urljoin(page_url, src))
                if tag.string and len(tag.string.strip()) > 40:
                    extract_text(tag.string, page_url, "inline", endpoints, params, secrets)
        else:
            for match in re.finditer(r"<script[^>]+src=[\"']([^\"']+)", html, re.I):
                scripts.append(urljoin(page_url, match.group(1)))
            for match in re.finditer(r"<script[^>]*>(.*?)</script>", html, re.S | re.I):
                if match.group(1).strip():
                    extract_text(match.group(1), page_url, "inline", endpoints, params, secrets)

        extract_text(html, page_url, "html", endpoints, params, secrets)

        seen = set()
        for script in scripts[: args.max_js]:
            if script in seen:
                continue
            seen.add(script)
            if urlparse(script).netloc != urlparse(page_url).netloc:
                continue
            try:
                response = await client.get(script)
            except Exception:
                continue
            if response.status_code != 200 or len(response.content) > args.max_js_bytes:
                continue
            js_files.append(script)
            extract_text(response.text, script, "js", endpoints, params, secrets)

        collect_params(endpoints, params)

    # Keep API-like paths; deduplicate and sort.
    endpoints = [e for e in endpoints if e["url"]]
    endpoints.sort(key=lambda e: e["url"])
    unique = []
    seen_urls = set()
    for item in endpoints:
        if item["url"] in seen_urls:
            continue
        seen_urls.add(item["url"])
        unique.append(item)
    params_out = [{"name": k, "used_by": sorted(v)[:5]} for k, v in sorted(params.items())]
    secrets_out = []
    seen_secrets = set()
    for item in secrets:
        key = (item["name"], item["masked"], item["source"])
        if key in seen_secrets:
            continue
        seen_secrets.add(key)
        secrets_out.append(item)

    result = {
        "ok": True,
        "source_url": page_url,
        "generated_at": time.strftime("%Y-%m-%dT%H:%M:%S%z"),
        "endpoints": unique,
        "params": params_out,
        "secrets": secrets_out,
        "js_files": js_files,
        "stats": {
            "endpoints": len(unique),
            "params": len(params_out),
            "secrets": len(secrets_out),
            "js_files": len(js_files),
        },
    }
    out = Path(args.out) if args.out else DATA / (urlparse(page_url).netloc.replace(":", "_") + ".json")
    out.parent.mkdir(parents=True, exist_ok=True)
    tmp = out.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(result, indent=2, ensure_ascii=False))
    tmp.replace(out)
    print(json.dumps({"ok": True, "path": str(out), **result["stats"]}, ensure_ascii=False))
    return 0


def main():
    parser = argparse.ArgumentParser(description="Mine JS/HTML for endpoints and parameters")
    parser.add_argument("url")
    parser.add_argument("--out", default="")
    parser.add_argument("--max-js", type=int, default=8)
    parser.add_argument("--max-js-bytes", type=int, default=1200000)
    args = parser.parse_args()
    try:
        return asyncio.run(main_async(args))
    except Exception as exc:
        print(json.dumps({"ok": False, "error": str(exc)}))
        return 1


if __name__ == "__main__":
    sys.exit(main())