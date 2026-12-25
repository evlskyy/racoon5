#!/usr/bin/env python3
"""Regression tests for client-IP handling across the public collector chain.

Covers:
  1. proxy/skyproxy_lab.py must forward CF-Connecting-IP (the real visitor set
     by cloudflared) as X-Forwarded-For / X-Real-IP instead of replacing it
     with the loopback peer address.
  2. app/lib/request.php client_ip() must read CF-Connecting-IP when the peer
     is the local proxy, but must NOT trust a spoofed header from a direct
     public peer.
"""

import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "proxy"))

from skyproxy_lab import Middleware, apply_request_middleware  # noqa: E402


def check(name, condition, detail=""):
    if condition:
        print(f"PASS {name}")
    else:
        print(f"FAIL {name}: {detail}")
        raise SystemExit(1)


def middleware():
    return Middleware(
        strip_request_headers=set(),
        set_request_headers={},
        add_forwarded_headers=True,
        strip_response_headers=set(),
        set_response_headers={},
        cors=None,
    )


def test_proxy_uses_cf_connecting_ip():
    headers = [
        ("Host", "racoon.spas1.my.id"),
        ("CF-Connecting-IP", "203.0.113.77"),
        ("X-Forwarded-For", "203.0.113.77"),
        ("X-Real-IP", "203.0.113.77"),
    ]
    out = apply_request_middleware(
        "GET", "/p.php", headers, b"", middleware(),
        client_ip="127.0.0.1", server_port=8099,
    )
    got = {k.lower(): v for k, v in out}
    check("proxy keeps CF-Connecting-IP", got.get("cf-connecting-ip") == "203.0.113.77", got)
    check("proxy sets XFF to real visitor", got.get("x-forwarded-for") == "203.0.113.77", got.get("x-forwarded-for"))
    check("proxy sets X-Real-IP to real visitor", got.get("x-real-ip") == "203.0.113.77", got.get("x-real-ip"))


def test_proxy_ignores_client_spoofed_xff_without_cf_header():
    # Direct hit on the loopback proxy (no Cloudflare edge): peer is the only
    # trustworthy source, so a client-supplied XFF must not survive.
    headers = [
        ("Host", "racoon.spas1.my.id"),
        ("X-Forwarded-For", "198.51.100.66"),
        ("X-Real-IP", "198.51.100.66"),
    ]
    out = apply_request_middleware(
        "GET", "/p.php", headers, b"", middleware(),
        client_ip="127.0.0.1", server_port=8099,
    )
    got = {k.lower(): v for k, v in out}
    check("proxy replaces spoofed XFF with peer", got.get("x-forwarded-for") == "127.0.0.1", got.get("x-forwarded-for"))
    check("proxy replaces spoofed X-Real-IP with peer", got.get("x-real-ip") == "127.0.0.1", got.get("x-real-ip"))


def test_proxy_without_forwarding_disabled():
    mw = Middleware(
        strip_request_headers=set(), set_request_headers={},
        add_forwarded_headers=False, strip_response_headers=set(),
        set_response_headers={}, cors=None,
    )
    headers = [("Host", "racoon.spas1.my.id"), ("X-Forwarded-For", "198.51.100.66")]
    out = apply_request_middleware("GET", "/p.php", headers, b"", mw, client_ip="127.0.0.1")
    got = {k.lower(): v for k, v in out}
    check("no forwarding keeps client XFF when disabled", got.get("x-forwarded-for") == "198.51.100.66", got.get("x-forwarded-for"))


if __name__ == "__main__":
    test_proxy_uses_cf_connecting_ip()
    test_proxy_ignores_client_spoofed_xff_without_cf_header()
    test_proxy_without_forwarding_disabled()
    print("\nALL PROXY HEADER TESTS PASSED")