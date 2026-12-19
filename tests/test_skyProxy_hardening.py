#!/usr/bin/env python3
"""Unit tests for skyProxy.py hardening and plugin block path.

Run: python3 tests/test_skyProxy_hardening.py
"""
import asyncio
import importlib.util
import os
import sqlite3
import tempfile
import unittest
from pathlib import Path


def load_skyProxy():
    path = Path(__file__).resolve().parents[1] / "proxy" / "skyProxy.py"
    spec = importlib.util.spec_from_file_location("skyproxy_under_test", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class SkyProxyHardeningTest(unittest.TestCase):
    def setUp(self):
        self.sky = load_skyProxy()

    def test_scan_secrets_returns_hash_only(self):
        secret = "ghp_" + "a" * 36
        findings = self.sky._scan_secrets(("token " + secret).encode())
        self.assertTrue(findings)
        self.assertEqual(findings[0]["type"], "github_token")
        self.assertNotIn(secret.encode(), repr(findings).encode())
        self.assertEqual(len(findings[0]["sha256_16"]), 16)

    def test_rate_limit(self):
        self.sky._rate_buckets.clear()
        self.assertEqual(
            [self.sky._rate_allow("10.0.0.1", 2) for _ in range(4)],
            [True, True, False, False],
        )

    def test_plugin_block_returns_synthetic_response(self):
        class FakeHost:
            async def fire(self, hook, data):
                return {
                    "blocked": True,
                    "status": 403,
                    "body": "blocked by test",
                    "headers": {"Content-Type": "text/plain"},
                    "reason": "test",
                }

        old = self.sky.PLUGIN_HOST
        self.sky.PLUGIN_HOST = FakeHost()
        try:
            body, ctype, headers, status, encoding = asyncio.run(
                self.sky._relay_request("client-1", "GET", "/blocked", b"", host="evil.test")
            )
        finally:
            self.sky.PLUGIN_HOST = old
        self.assertEqual(status, 403)
        self.assertEqual(body, b"blocked by test")
        self.assertEqual(ctype, "text/plain; charset=utf-8")
        self.assertIn(("X-SkyProxy-Plugin", "scope-guard"), headers)
        self.assertEqual(encoding, "")

    def test_audit_log_event(self):
        fd, path = tempfile.mkstemp(suffix=".sqlite3")
        os.close(fd)
        os.unlink(path)

        async def run():
            log = self.sky.AuditLog(path)
            await log.start()
            await log.event("client_connected", client_id="c1", ip="127.0.0.1", host="x", detail="ok")
            await log.stop()

        asyncio.run(run())
        con = sqlite3.connect(path)
        try:
            row = con.execute("SELECT kind, client_id FROM events").fetchone()
        finally:
            con.close()
            os.unlink(path)
        self.assertEqual(row, ("client_connected", "c1"))


if __name__ == "__main__":
    unittest.main()