#!/usr/bin/env python3
"""Regression tests for skyX worker command construction and input validation.

Run: python3 tests/test_skyx_worker.py
"""
import os
import stat
import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "skyx-engine"))
os.environ["SKYX_DATA"] = tempfile.mkdtemp(prefix="skyx-worker-")

import skyx_worker  # noqa: E402


class NettackerInputTest(unittest.TestCase):
    def test_valid_nettacker_inputs(self):
        job = {"target": "192.0.2.10", "modules": "port_scan,http_title", "format": "json", "threads": 20}
        self.assertEqual(
            skyx_worker.validate_nettacker_inputs(job),
            ("192.0.2.10", "port_scan,http_title", "json", 20),
        )

    def test_invalid_nettacker_inputs(self):
        cases = [
            {},
            {"target": "", "modules": "port_scan"},
            {"target": "ftp://example.com", "modules": "port_scan"},
            {"target": "example.com", "modules": ""},
            {"target": "example.com", "modules": "port scan"},
            {"target": "example.com", "modules": "port_scan;rm"},
            {"target": "example.com", "modules": "port_scan", "format": "xml"},
            {"target": "example.com", "modules": "port_scan", "threads": 0},
            {"target": "example.com", "modules": "port_scan", "threads": 65},
        ]
        for job in cases:
            with self.subTest(job=job):
                with self.assertRaises(RuntimeError):
                    skyx_worker.validate_nettacker_inputs(job)

    def test_nettacker_command(self):
        with tempfile.TemporaryDirectory() as tmp:
            fake = Path(tmp) / "nettacker"
            fake.write_text("#!/bin/sh\nexit 0\n")
            fake.chmod(fake.stat().st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
            old = os.environ.get("NETTACKER_BIN")
            os.environ["NETTACKER_BIN"] = str(fake)
            try:
                cmd, report_dir = skyx_worker.build_nettacker_command(
                    {"target": "192.0.2.10", "modules": "port_scan", "format": "json", "threads": 12},
                    Path(tmp) / "report",
                )
            finally:
                if old is None:
                    os.environ.pop("NETTACKER_BIN", None)
                else:
                    os.environ["NETTACKER_BIN"] = old
            self.assertEqual(cmd[:4], [str(fake), "-i", "192.0.2.10", "-m"])
            self.assertEqual(cmd[4:8], ["port_scan", "-t", "12", "-o"])
            self.assertEqual(cmd[-1], str(Path(tmp) / "report" / "nettacker.json"))

    def test_nettacker_proxy_rejected(self):
        with self.assertRaises(RuntimeError):
            skyx_worker.build_nettacker_command(
                {"target": "example.com", "modules": "port_scan", "proxy": True},
                Path(tempfile.gettempdir()) / "report",
            )


class TargetOriginTest(unittest.TestCase):
    def test_origin_keeps_port(self):
        self.assertEqual(skyx_worker._recon_origin_of("http://127.0.0.1:8099/x"), "http://127.0.0.1:8099")
        self.assertEqual(skyx_worker._recon_origin_of("127.0.0.1:8099"), "https://127.0.0.1:8099")
        self.assertEqual(skyx_worker._recon_origin_of("contoh.id"), "https://contoh.id")
        self.assertEqual(skyx_worker._recon_host_of("http://127.0.0.1:8099/x"), "127.0.0.1")


class JsAnalysisTest(unittest.TestCase):
    def _with_js(self, js_bytes, urls):
        orig = skyx_worker._recon_http
        skyx_worker._recon_http = lambda url, **kw: (200, js_bytes, url)
        try:
            with tempfile.TemporaryDirectory(prefix="skyx-js-") as tmp:
                return skyx_worker.analyze_js_files(urls, Path(tmp))
        finally:
            skyx_worker._recon_http = orig

    def test_no_js_files_is_empty_not_failure(self):
        with tempfile.TemporaryDirectory(prefix="skyx-js-") as tmp:
            analysis, tool = skyx_worker.analyze_js_files([], Path(tmp))
        self.assertEqual(analysis, [])
        self.assertIn("jsluice", tool)

    def test_routes_and_secrets_extracted(self):
        js = b'const a="/api/users"; const b="/img/logo.png"; const c={api_key: "abcd1234"};'
        analysis, _ = self._with_js(js, ["https://x.example/app.js"])
        self.assertEqual(len(analysis), 1)
        paths = [r["path"] for r in analysis[0]["routes"]]
        self.assertIn("/api/users", paths)
        self.assertNotIn("/img/logo.png", paths)
        self.assertEqual(analysis[0]["secrets"][0]["kind"], "api_key")
        self.assertEqual(analysis[0]["secrets"][0]["value"], "abcd1234")

    def test_fetch_failure_skips_file(self):
        orig = skyx_worker._recon_http
        skyx_worker._recon_http = lambda url, **kw: (0, b"", url)
        try:
            with tempfile.TemporaryDirectory(prefix="skyx-js-") as tmp:
                analysis, _ = skyx_worker.analyze_js_files(["https://x.example/off.js"], Path(tmp))
        finally:
            skyx_worker._recon_http = orig
        self.assertEqual(analysis, [])


class TerminalCancelTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix="skyx-terminal-cancel-")
        self.root = Path(self.tmp.name)
        self.jobs = self.root / "jobs"
        self.logs = self.root / "logs"
        self.reports = self.root / "reports"
        for d in (self.jobs, self.logs, self.reports):
            d.mkdir()

        self._old = {
            name: getattr(skyx_worker, name)
            for name in ("JOBS", "LOGS", "REPORTS", "SETTINGS", "save_job", "finalize_job_report")
        }
        skyx_worker.JOBS = self.jobs
        skyx_worker.LOGS = self.logs
        skyx_worker.REPORTS = self.reports
        skyx_worker.SETTINGS = {"terminal_shell": "/bin/sh", "terminal_timeout": 30}
        skyx_worker.save_job = lambda job: None
        skyx_worker.finalize_job_report = lambda *args, **kwargs: None
        self.addCleanup(self._restore_globals)

    def _restore_globals(self):
        for name, value in self._old.items():
            setattr(skyx_worker, name, value)
        self.tmp.cleanup()

    def test_cancel_terminal_job_kills_shell(self):
        job = {
            "id": "term-cancel",
            "command": "terminal",
            "target": str(self.root),
            "terminal": {"timeout": 30},
            "log": str(self.logs / "term-cancel.log"),
            "status": "queued",
        }
        worker = threading.Thread(
            target=skyx_worker.run_terminal_job,
            args=(job, self.reports),
            daemon=True,
        )
        worker.start()

        deadline = time.time() + 10
        while time.time() < deadline and not job.get("pid"):
            time.sleep(0.05)
        self.assertIsNotNone(job.get("pid"), "terminal shell did not start")
        self.assertEqual(job.get("status"), "running")

        (self.jobs / "term-cancel.stop").write_text("")
        deadline = time.time() + 10
        while time.time() < deadline and job.get("status") not in ("cancelled", "failed", "done"):
            time.sleep(0.05)
        worker.join(timeout=12)

        self.assertFalse(worker.is_alive(), "worker did not exit after cancel")
        self.assertEqual(job.get("status"), "cancelled")
        self.assertIsNotNone(job.get("exit"))
        pid = job.get("pid")
        if pid:
            with self.assertRaises(ProcessLookupError):
                os.kill(int(pid), 0)


if __name__ == "__main__":
    unittest.main()