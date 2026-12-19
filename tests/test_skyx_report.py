#!/usr/bin/env python3
"""Regression tests for the uniform skyX job report schema/Markdown.

Run: python3 tests/test_skyx_report.py
"""
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "skyx-engine"))
os.environ["SKYX_DATA"] = tempfile.mkdtemp(prefix="skyx-report-test-")

import skyx_report  # noqa: E402


class SkyXReportTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="skyx-report-"))
        self.report_dir = self.tmp / "reports" / "job1"
        self.report_dir.mkdir(parents=True)

    def write(self, name, data):
        path = self.report_dir / name
        path.write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")
        return path

    def test_recon_findings_uniform(self):
        recon = {
            "target": "example.test",
            "nuclei": {"status": "done", "findings": [
                {"template": "cve-x", "name": "CVE test", "severity": "high",
                 "host": "https://example.test", "matched": "https://example.test/api"},
            ]},
            "skyxss_patch": {
                "target": "https://example.test/",
                "reflected": [
                    {"payload": "<script>x</script>", "url": "https://example.test/?q=...",
                     "status": 200, "kind": "reflection", "elapsed": 0.2},
                ],
            },
        }
        self.write("recon.json", recon)
        job = {"id": "job1", "command": "recon", "target": "example.test",
               "status": "done", "recon_report": str(self.report_dir / "recon.json")}
        report = skyx_report.build_report(job, self.report_dir)
        self.assertEqual(report["schema"], "racoon.job-report/v1")
        self.assertEqual(report["summary"]["total"], 2)
        self.assertEqual(report["summary"]["by_severity"]["high"], 2)
        sources = {f["source"] for f in report["findings"]}
        self.assertEqual(sources, {"recon-nuclei", "recon-patch"})
        md = skyx_report.render_markdown(report)
        self.assertIn("CVE test", md)
        self.assertIn("reflection reflected", md)

    def test_nettacker_and_cve(self):
        findings = self.report_dir / "nettacker.findings.json"
        findings.write_text(json.dumps({"findings": [
            {"module": "xss", "severity": "medium", "title": "Reflected XSS",
             "target": "example.test", "description": "reflected"},
        ]}), encoding="utf-8")
        job = {"id": "j2", "command": "nettacker", "target": "example.test",
               "status": "done", "nettacker_findings": str(findings)}
        report = skyx_report.build_report(job, self.report_dir)
        self.assertEqual(report["summary"]["total"], 1)
        self.assertEqual(report["findings"][0]["source"], "nettacker")

        cve = self.report_dir / "cve-2026-32746.json"
        cve.write_text(json.dumps({
            "verdict": "likely-vulnerable", "target": "example.test:23",
            "host": "example.test", "port": 23, "baseline": "alive", "probe": "reset",
        }), encoding="utf-8")
        job2 = {"id": "j3", "command": "cve-2026-32746", "target": "example.test",
                "status": "done", "report": str(cve)}
        report2 = skyx_report.build_report(job2, self.report_dir)
        self.assertEqual(report2["summary"]["total"], 1)
        self.assertEqual(report2["findings"][0]["severity"], "high")

    def test_write_job_reports_sets_fields(self):
        self.write("recon.json", {"target": "example.test", "nuclei": {"findings": []},
                                 "skyxss_patch": {"reflected": []}})
        job = {"id": "j4", "command": "recon", "target": "example.test",
               "status": "done", "recon_report": str(self.report_dir / "recon.json")}
        result = skyx_report.write_job_reports(job, self.report_dir)
        self.assertEqual(result["summary"]["total"], 0)
        self.assertTrue(Path(job["report_json"]).is_file())
        self.assertTrue(Path(job["report_markdown"]).is_file())
        self.assertEqual(job["findings_count"], 0)
        self.assertIn("# skyX report", Path(job["report_markdown"]).read_text(encoding="utf-8"))

    def test_finalize_job_report_integration(self):
        self.write("recon.json", {"target": "example.test", "nuclei": {"findings": [
            {"template": "t", "name": "n", "severity": "low", "host": "h", "matched": "u"},
        ]}, "skyxss_patch": {"reflected": []}})
        job = {"id": "j5", "command": "recon", "target": "example.test",
               "status": "running", "recon_report": str(self.report_dir / "recon.json")}
        private = self.report_dir / "nettacker.json"
        private.write_text("{}", encoding="utf-8")
        private.chmod(0o600)
        report = skyx_report.finalize_job_report(job, self.report_dir, status="done")
        self.assertEqual(report["summary"]["total"], 1)
        self.assertEqual(job["status"], "done")
        self.assertEqual(job["findings_count"], 1)
        self.assertTrue(Path(job["report_json"]).is_file())
        self.assertTrue(Path(job["report_markdown"]).is_file())
        # Web (www-data) harus bisa membaca artefak worker lewat grup/ACL.
        for path in (job["report_json"], job["report_markdown"], str(private)):
            self.assertEqual(os.stat(path).st_mode & 0o777, 0o660, path)

    def test_terminal_job_writes_uniform_report(self):
        job = {
            "id": "j6",
            "command": "terminal",
            "target": "/tmp",
            "status": "done",
            "started": "2026-12-16T10:00:00+00:00",
            "finished": "2026-12-16T10:05:00+00:00",
            "exit": 0,
        }
        result = skyx_report.write_job_reports(job, self.report_dir)
        self.assertEqual(result["schema"], "racoon.job-report/v1")
        self.assertEqual(result["summary"]["total"], 0)
        self.assertEqual(result["summary"]["by_source"], {})
        self.assertEqual(job["findings_count"], 0)
        self.assertTrue(Path(job["report_json"]).is_file())
        self.assertTrue(Path(job["report_markdown"]).is_file())
        md = Path(job["report_markdown"]).read_text(encoding="utf-8")
        self.assertIn("Ringkasan sumber", md)
        self.assertIn("Tidak ada temuan normalisasi", md)
        self.assertIn("/tmp", md)


if __name__ == "__main__":
    unittest.main()