#!/usr/bin/env python3
"""Regression tests for the cbh-skill-map skyX plugin.

Covers the advisory enrichment fired via the ``skyx.report.enrich`` plugin
hook: CBH attack-class -> hunt-* skill mapping, probe hints and the
triage-validation NEVER SUBMIT advisory.
"""
import importlib.util
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def _load(name: str, path: Path):
    spec = importlib.util.spec_from_file_location(name, path)
    mod = importlib.util.module_from_spec(spec)
    sys.modules[name] = mod
    spec.loader.exec_module(mod)
    return mod


class CbhSkillMapPluginTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.plugin = _load(
            "cbh_skill_map_plugin_under_test",
            ROOT / "plugins-src" / "cbh-skill-map" / "plugin.py",
        )

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix="cbh-skill-map-test-")
        self.report_dir = Path(self.tmp.name)

    def tearDown(self):
        self.tmp.cleanup()

    def test_enrich_report_attaches_advisories(self):
        payload = {
            "job": {"id": "t1", "command": "recon", "target": "https://example.com"},
            "report": {
                "schema": "racoon.job-report/v1",
                "findings": [
                    {
                        "id": "f1",
                        "source": "recon-nuclei",
                        "tool": "nuclei",
                        "kind": "sqli",
                        "title": "SQLi in search param",
                        "severity": "high",
                        "target": "https://example.com/search",
                        "description": "The search parameter is injectable with ' OR '1'='1--",
                        "evidence": "nuclei found injection",
                    },
                    {
                        "id": "f2",
                        "source": "job",
                        "tool": "job",
                        "kind": "info",
                        "title": "Missing CSP header",
                        "severity": "low",
                        "target": "https://example.com",
                        "description": "Response has no Content-Security-Policy",
                    },
                ],
            },
            "report_dir": str(self.report_dir),
        }
        plugin = self.plugin.CbhSkillMapPlugin.__new__(
            self.plugin.CbhSkillMapPlugin
        )
        plugin.enrich_report(payload)
        report = payload["report"]
        f1 = report["findings"][0]
        self.assertEqual(f1["cbh_advisory"]["attack_class"], "sqli")
        self.assertIn("hunt-sqli", f1["cbh_advisory"]["skills"])
        self.assertIsNotNone(f1["cbh_advisory"]["probe"])
        self.assertEqual(
            f1["cbh_advisory"]["triage"]["status"], "pending_human_validation"
        )
        f2 = report["findings"][1]
        self.assertEqual(
            f2["cbh_advisory"]["triage"]["status"], "likely_never_submit"
        )
        self.assertIn("cbh_advisory", report)
        self.assertIn(
            "cbh-skill-map.md", [p.name for p in self.report_dir.iterdir()]
        )

    def test_enrich_without_report_dir(self):
        payload = {
            "job": {"id": "t2", "command": "recon"},
            "report": {
                "schema": "racoon.job-report/v1",
                "findings": [
                    {
                        "id": "f1",
                        "source": "nettacker",
                        "tool": "Nettacker",
                        "kind": "sqli",
                        "title": "SQLi",
                        "severity": "high",
                        "target": "https://example.com/x",
                        "description": "injectable",
                    }
                ],
            },
            "report_dir": None,
        }
        plugin = self.plugin.CbhSkillMapPlugin.__new__(
            self.plugin.CbhSkillMapPlugin
        )
        plugin.enrich_report(payload)
        f = payload["report"]["findings"][0]
        self.assertEqual(f["id"], "f1")
        self.assertEqual(f["severity"], "high")
        self.assertIn("cbh_advisory", f)


if __name__ == "__main__":
    unittest.main()
