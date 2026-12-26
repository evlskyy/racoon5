#!/usr/bin/env python3
"""Regression tests for Nettacker output parsing in skyx_worker.

Run: python3 tests/test_nettacker_parser.py
"""
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "skyx-engine"))
os.environ["SKYX_DATA"] = tempfile.mkdtemp(prefix="skyx-worker-test-")

import skyx_worker  # noqa: E402


class SeverityTest(unittest.TestCase):
    def test_severity_aliases_and_default(self):
        self.assertEqual(skyx_worker._severity("CRITICAL"), "critical")
        self.assertEqual(skyx_worker._severity("High"), "high")
        self.assertEqual(skyx_worker._severity("moderate"), "medium")
        self.assertEqual(skyx_worker._severity("LOW"), "low")
        self.assertEqual(skyx_worker._severity(""), "info")
        self.assertEqual(skyx_worker._severity(None), "info")


class TargetTest(unittest.TestCase):
    def test_valid_targets(self):
        for target in ("http://example.com/path", "https://127.0.0.1:8080/x", "192.0.2.1", "192.0.2.0/24", "example.com", "sub.example.co.id"):
            with self.subTest(target=target):
                self.assertTrue(skyx_worker._valid_nettacker_target(target))

    def test_invalid_targets(self):
        for target in ("ftp://example.com", "http://user:pass@example.com", "http://", "-example.com", "", "not a target"):
            with self.subTest(target=target):
                self.assertFalse(skyx_worker._valid_nettacker_target(target))


class FindingTest(unittest.TestCase):
    def test_module_entry_uses_json_event_target_and_port(self):
        payload = {
            "results": [
                {
                    "module_name": "port_scan",
                    "event": "running_service: http",
                    "json_event": {"port": 80, "running_service": "http", "host": "10.0.0.5"},
                    "severity": "high",
                }
            ]
        }
        findings = skyx_worker.extract_nettacker_findings(payload, "10.0.0.5")
        self.assertEqual(len(findings), 1)
        entry = findings[0]
        self.assertEqual(entry["module"], "port_scan")
        self.assertEqual(entry["severity"], "high")
        self.assertEqual(entry["target"], "10.0.0.5")
        self.assertEqual(entry["port"], 80)
        self.assertIn("Open port 80/tcp", entry["title"])
        self.assertIn("http", entry["description"])

    def test_nested_generic_finding_and_dedupe(self):
        payload = {
            "scan_results": [
                {"module": "xss", "severity": "medium", "title": "Reflected XSS", "description": "input reflected"},
                {"module": "xss", "severity": "medium", "title": "Reflected XSS", "description": "input reflected"},
                {"module": "sqli", "severity": "high", "title": "SQLi", "description": "injection"},
            ]
        }
        findings = skyx_worker.extract_nettacker_findings(payload, "example.com")
        self.assertEqual(len(findings), 2)
        self.assertEqual(findings[0]["module"], "xss")
        self.assertEqual(findings[0]["severity"], "medium")
        self.assertEqual(findings[1]["module"], "sqli")
        self.assertEqual(findings[1]["severity"], "high")

    def test_max_findings(self):
        payload = {"findings": [{"module": "scan", "title": f"f{i}", "description": "x"} for i in range(600)]}
        findings = skyx_worker.extract_nettacker_findings(payload, "example.com")
        self.assertEqual(len(findings), skyx_worker.MAX_FINDINGS)

    def test_fallback_target(self):
        payload = {"findings": [{"module": "recon", "title": "header", "description": "x"}]}
        findings = skyx_worker.extract_nettacker_findings(payload, "example.org")
        self.assertEqual(findings[0]["target"], "example.org")


if __name__ == "__main__":
    unittest.main()