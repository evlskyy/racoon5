#!/usr/bin/env python3
"""Uji deploy/setup_tunnel.py dan helper .env install.py tanpa jaringan."""
from __future__ import annotations

import importlib.util
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def load(name: str, path: Path):
    spec = importlib.util.spec_from_file_location(name, path)
    mod = importlib.util.module_from_spec(spec)
    assert spec.loader is not None
    spec.loader.exec_module(mod)
    return mod


st = load("setup_tunnel", ROOT / "deploy" / "setup_tunnel.py")
install = load("racoon_install", ROOT / "install.py")


class DomainTests(unittest.TestCase):
    def test_normalize(self):
        self.assertEqual(st.normalize_domain("HTTPS://Racoon.DomainKamu.com/p.php?x=1"), "racoon.domainkamu.com")
        self.assertEqual(st.normalize_domain("racoon.domainkamu.com."), "racoon.domainkamu.com")

    def test_normalize_invalid(self):
        for bad in ("", "localhost", "dua kata.com"):
            with self.assertRaises(st.CloudflareError):
                st.normalize_domain(bad)

    def test_zone_candidates(self):
        self.assertEqual(st.zone_candidates("racoon.domainkamu.com"), ["domainkamu.com"])
        self.assertEqual(st.zone_candidates("a.b.domainkamu.com"), ["b.domainkamu.com", "domainkamu.com"])


class IngressTests(unittest.TestCase):
    def test_collector_only(self):
        rules = st.build_ingress("racoon.domainkamu.com")
        self.assertEqual(len(rules), 6)
        self.assertEqual(rules[-1], {"service": "http_status:404"})
        host_rules = [r for r in rules if r.get("hostname")]
        self.assertTrue(all(r["hostname"] == "racoon.domainkamu.com" for r in host_rules))
        self.assertTrue(all(r["service"] in (st.COLLECTOR_SERVICE, "http_status:404") for r in rules))
        # dashboard tidak pernah diekspos lewat tunnel
        self.assertFalse(any("/racoon" in r.get("path", "") for r in rules))

    def test_waf_host_optional(self):
        rules = st.build_ingress("racoon.domainkamu.com", "racoonwaf.domainkamu.com")
        self.assertEqual(len(rules), 7)
        self.assertEqual(rules[-1], {"service": "http_status:404"})
        waf = [r for r in rules if r.get("hostname") == "racoonwaf.domainkamu.com"]
        self.assertEqual(waf, [{"hostname": "racoonwaf.domainkamu.com", "service": st.WAF_SERVICE}])
        # host collector tetap dibatasi ke jalur collector
        collector = [r for r in rules if r.get("hostname") == "racoon.domainkamu.com"]
        self.assertTrue(all(r.get("path") or r.get("service") == "http_status:404" for r in collector))

    def test_waf_host_invalid(self):
        with self.assertRaises(st.CloudflareError):
            st.build_ingress("racoon.domainkamu.com", "bukan domain")


class ApiTests(unittest.TestCase):
    def setUp(self):
        self.calls = []
        self.orig = st.api_call

    def tearDown(self):
        st.api_call = self.orig

    def test_find_zone_uses_suffix(self):
        zone = {"id": "z1", "name": "domainkamu.com", "account": {"id": "a1", "name": "akun"}}

        def api_call(token, method, path, payload=None):
            self.calls.append((method, path))
            if path == "/zones?name=b.domainkamu.com":
                return []
            if path == "/zones?name=domainkamu.com":
                return [zone]
            raise AssertionError(path)

        st.api_call = api_call
        got = st.find_zone("t", "a.b.domainkamu.com")
        self.assertEqual(got["id"], "z1")
        self.assertEqual(got["account_id"], "a1")
        self.assertEqual(len(self.calls), 2)

    def test_find_zone_missing(self):
        st.api_call = lambda *a, **k: []
        with self.assertRaises(st.CloudflareError):
            st.find_zone("t", "racoon.domainkamu.com")

    def test_ensure_tunnel_reuse(self):
        st.api_call = lambda token, method, path, payload=None: [
            {"id": "t1", "name": "racoon", "config_src": "local"}
        ]
        got = st.ensure_tunnel("t", "a1", "racoon")
        self.assertTrue(got["reused"])
        self.assertEqual(got["id"], "t1")
        self.assertEqual(got["config_src"], "local")

    def test_ensure_tunnel_create(self):
        calls = []

        def api_call(token, method, path, payload=None):
            calls.append((method, path, payload))
            return [] if method == "GET" else {"id": "t2", "name": "racoon"}

        st.api_call = api_call
        got = st.ensure_tunnel("t", "a1", "racoon")
        self.assertFalse(got["reused"])
        self.assertEqual(got["config_src"], "cloudflare")
        self.assertEqual(calls[-1][0], "POST")
        self.assertEqual(calls[-1][2]["config_src"], "cloudflare")

    def test_upsert_dns_update(self):
        calls = []

        def api_call(token, method, path, payload=None):
            calls.append((method, path, payload))
            return [{"id": "rec1"}] if method == "GET" else {"id": "rec1"}

        st.api_call = api_call
        got = st.upsert_dns("t", "z1", "racoon.domainkamu.com", "tun1")
        self.assertEqual(got["action"], "diperbarui")
        self.assertTrue(calls[-1][2]["proxied"])

    def test_upsert_dns_create(self):
        st.api_call = lambda token, method, path, payload=None: [] if method == "GET" else {"id": "rec2"}
        got = st.upsert_dns("t", "z1", "racoon.domainkamu.com", "tun1")
        self.assertEqual(got["action"], "dibuat")
        self.assertEqual(got["content"], "tun1.cfargotunnel.com")


class EnvTests(unittest.TestCase):
    def test_quote_env(self):
        self.assertEqual(install.quote_env("abc-123_x.y"), "abc-123_x.y")
        self.assertEqual(install.quote_env("a b"), '"a b"')

    def test_upsert_env_preserves_other_keys(self):
        with tempfile.TemporaryDirectory() as tmp:
            env = Path(tmp) / ".env"
            env.write_text("domain=lama.local\nlain=keep\nTUNNEL_TOKEN=lama\n")
            install.upsert_env(env, {"domain": "baru.example.com", "TUNNEL_TOKEN": "baru"})
            text = env.read_text()
            self.assertIn("domain=baru.example.com", text)
            self.assertIn("TUNNEL_TOKEN=baru", text)
            self.assertIn("lain=keep", text)
            self.assertEqual(env.stat().st_mode & 0o777, 0o600)

    def test_upsert_env_creates_header(self):
        with tempfile.TemporaryDirectory() as tmp:
            env = Path(tmp) / ".env"
            install.upsert_env(env, {"domain": "x.example.com"})
            text = env.read_text()
            self.assertTrue(text.startswith("# racoon5 install\n"))
            self.assertIn("domain=x.example.com", text)


if __name__ == "__main__":
    unittest.main()
