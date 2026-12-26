#!/usr/bin/env python3
"""Adapter tests for the Nettacker -> skyX worker.

The fake "nettacker" executable is a test double. It writes a JSON/HTML report
or exits in a controlled way; it does not perform any scan.
"""
import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

WORKER = Path(__file__).resolve().parents[1] / "skyx-engine" / "skyx_worker.py"
ROOT = WORKER.parent
sys.path.insert(0, str(ROOT))


def load_worker_module():
    spec = importlib.util.spec_from_file_location("skyx_worker_under_test", WORKER)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module

FAKE = '''#!/usr/bin/env python3
import argparse
import json
import os
import sys
from pathlib import Path

p = argparse.ArgumentParser()
p.add_argument("-i", "--input", required=True)
p.add_argument("-m", "--modules", required=True)
p.add_argument("-t", "--threads", type=int, default=10)
p.add_argument("-o", "--output", required=True)
a = p.parse_args()

mode = os.environ.get("FAKE_MODE", "json")
if mode == "none":
    print("mock: no output")
    sys.exit(0)
if mode == "fail":
    Path(a.output).write_text(json.dumps({
        "target": a.input,
        "results": [{"module": "port_scan", "severity": "high", "title": "Before failure", "description": "partial", "target": a.input}],
    }))
    print("mock: forced failure")
    sys.exit(3)
if mode == "html":
    Path(a.output).write_text("<html><body>mock html report</body></html>")
else:
    report = {
        "target": a.input,
        "results": [
            {"module": "port_scan", "severity": "high", "title": "Open port 22", "description": "SSH service detected", "target": a.input, "port": 22},
            {"module": "http_headers", "severity": "medium", "title": "Missing security header", "description": "X-Frame-Options missing", "target": a.input},
        ],
    }
    Path(a.output).write_text(json.dumps(report))
print("mock: ok")
'''


class NettackerAdapterTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.base = Path(self.tmp.name)
        for name in ("jobs", "reports", "logs", "bin"):
            (self.base / name).mkdir()
        self.fake = self.base / "bin" / "nettacker"
        self.fake.write_text(FAKE)
        self.fake.chmod(0o755)
        # Scope policy lab eksplisit: target loopback/privat hanya boleh lewat
        # opt-in policy, sesuai perilaku worker yang di-hardening.
        policy = {
            "version": 1,
            "authorization": {"reference": "test-scope", "owner": "test-owner", "expires_at": ""},
            "targets": {
                "mode": "allowlist",
                "domains": ["example.com", "localhost"],
                "ip_cidrs": ["127.0.0.0/8", "192.168.0.0/24"],
                "allow_subdomains": True,
            },
            "tools": {"mode": "allowlist", "allow": ["nettacker"], "deny": []},
            "actions": {"mode": "allowlist", "allow": ["command_run"], "deny": []},
            "limits": {"max_requests": 100, "max_runtime_sec": 300, "max_parallel": 1},
            "approval": {"required": [], "mode": "human"},
            "audit": {"path": str(self.base / "audit.jsonl")},
        }
        (self.base / "scope.json").write_text(json.dumps(policy))
        (self.base / "settings.json").write_text(
            json.dumps({"scope_policy": str(self.base / "scope.json")})
        )

    def tearDown(self):
        self.tmp.cleanup()

    def make_job(self, job_id, **overrides):
        job = {
            "id": job_id,
            "command": "nettacker",
            "target": "127.0.0.1",
            "threads": 2,
            "format": "json",
            "modules": "port_scan,http_headers",
            "verbose": False,
            "proxy": False,
            "status": "queued",
            "pid": None,
            "started": None,
            "finished": None,
            "exit": None,
            "report": None,
            "log": None,
            "error": None,
            "created": "2026-12-12T00:00:00+07:00",
        }
        job.update(overrides)
        path = self.base / "jobs" / f"{job_id}.json"
        path.write_text(json.dumps(job))
        return job

    def run_worker(self, job_id, mode="json", extra_env=None):
        env = os.environ.copy()
        env["SKYX_DATA"] = str(self.base)
        env["SKYX_HOME"] = str(ROOT)
        env["NETTACKER_BIN"] = str(self.fake)
        env["FAKE_MODE"] = mode
        if extra_env:
            env.update(extra_env)
        proc = subprocess.run(
            [sys.executable, str(WORKER), job_id],
            env=env,
            capture_output=True,
            text=True,
        )
        job = json.loads((self.base / "jobs" / f"{job_id}.json").read_text())
        return proc, job

    def test_json_job_creates_report_and_findings(self):
        self.make_job("ok")
        proc, job = self.run_worker("ok")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertEqual(job["status"], "done")
        self.assertEqual(job["exit"], 0)
        self.assertTrue(job["report"].endswith("nettacker.json"))
        self.assertTrue(Path(job["report"]).is_file())
        self.assertTrue(Path(job["nettacker_findings"]).is_file())
        self.assertEqual(job["findings_count"], 2)
        findings = json.loads(Path(job["nettacker_findings"]).read_text())
        self.assertEqual(findings["count"], 2)
        self.assertEqual(findings["findings"][0]["module"], "port_scan")
        self.assertEqual(findings["findings"][0]["severity"], "high")
        self.assertEqual(findings["findings"][0]["port"], 22)
        self.assertEqual(findings["findings"][1]["severity"], "medium")

    def test_nettacker_event_json_is_normalized(self):
        payload = [{
            "scan_id": "mockscan",
            "target": "127.0.0.1",
            "module_name": "port_scan",
            "date": "2026-12-12 10:00:00",
            "port": 22,
            "event": "host: 127.0.0.1 method: tcp_connect_send_and_receive port: 22 timeout: 3 conditions: log: \"{'running_service': 'ssh', 'default_service': 'ssh', 'ssl_flag': False}\" service: - ... ssh: - SSH-2.0-OpenSSH_10",
            "json_event": {"timeout": 3, "host": "127.0.0.1", "port": 22},
        }]
        spec = importlib.util.spec_from_file_location("skyx_worker_under_test", WORKER)
        worker = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(worker)
        findings = worker.extract_nettacker_findings(payload, "127.0.0.1")
        self.assertEqual(len(findings), 1)
        self.assertEqual(findings[0]["module"], "port_scan")
        self.assertEqual(findings[0]["title"], "Open port 22/tcp (ssh)")
        self.assertEqual(findings[0]["port"], 22)
        self.assertIn("SSH-2.0-OpenSSH_10", findings[0]["description"])

    def test_severity_normalization(self):
        worker = load_worker_module()
        self.assertEqual(worker._severity("CRITICAL"), "critical")
        self.assertEqual(worker._severity("High"), "high")
        self.assertEqual(worker._severity("MODERATE"), "medium")
        self.assertEqual(worker._severity("LOW"), "low")
        self.assertEqual(worker._severity(""), "info")
        self.assertEqual(worker._severity("unknown"), "info")

    def test_parser_handles_nested_results_and_deduplicates(self):
        worker = load_worker_module()
        payload = {
            "target": "example.test",
            "results": [
                {"module": "xss", "severity": "high", "title": "Reflected XSS",
                 "description": "payload reflected", "target": "https://example.test/a"},
                {"module": "xss", "severity": "high", "title": "Reflected XSS",
                 "description": "payload reflected", "target": "https://example.test/a"},
                {"module": "sqli", "severity": "critical", "title": "SQLi",
                 "description": "quote error", "target": "127.0.0.1"},
            ],
            "summary": {"findings": 2},
        }
        findings = worker.extract_nettacker_findings(payload, "example.test")
        self.assertEqual(len(findings), 2)
        self.assertEqual(findings[0]["severity"], "high")
        self.assertEqual(findings[1]["severity"], "critical")

    def test_parser_ignores_malformed_and_non_finding_nodes(self):
        worker = load_worker_module()
        payload = {
            "results": [
                "not-a-finding",
                {"module": "headers", "severity": "info"},
                {"module": "headers", "severity": "low", "title": "Missing header",
                 "description": "X-Frame-Options missing", "target": "example.test"},
                [],
                {"junk": "not a finding"},
            ]
        }
        findings = worker.extract_nettacker_findings(payload, "example.test")
        self.assertEqual(len(findings), 2)
        low = [f for f in findings if f["severity"] == "low"]
        info = [f for f in findings if f["severity"] == "info"]
        self.assertEqual(len(low), 1)
        self.assertEqual(low[0]["module"], "headers")
        self.assertEqual(len(info), 1)
        self.assertEqual(info[0]["module"], "headers")

    def test_nettacker_target_validation_edges(self):
        worker = load_worker_module()
        valid = (
            "http://example.com",
            "https://example.com/path?q=1",
            "https://[::1]/",
            "127.0.0.1",
            "192.168.0.0/24",
            "localhost",
            "example.com",
        )
        invalid = (
            "",
            "ftp://example.com",
            "javascript:alert(1)",
            "https://user:pass@example.com",
            "https://",
            "127.0.0.1;id",
            "example.com/../evil",
        )
        for target in valid:
            self.assertTrue(worker._valid_nettacker_target(target), target)
        for target in invalid:
            self.assertFalse(worker._valid_nettacker_target(target), target)

    def test_missing_binary_fails_clearly(self):
        self.make_job("missing")
        proc, job = self.run_worker("missing", extra_env={"NETTACKER_BIN": "/nonexistent/nettacker"})
        self.assertEqual(proc.returncode, 1)
        self.assertEqual(job["status"], "failed")
        self.assertIn("tidak terpasang", job["error"])

    def test_invalid_target_fails(self):
        self.make_job("bad_target", target="127.0.0.1;id")
        proc, job = self.run_worker("bad_target")
        self.assertEqual(job["status"], "failed")
        self.assertIn("target Nettacker tidak valid", job["error"])
        self.assertFalse((self.base / "reports" / "bad_target" / "nettacker.json").exists())

    def test_invalid_modules_fails(self):
        self.make_job("bad_modules", modules="port_scan http_headers")
        proc, job = self.run_worker("bad_modules")
        self.assertEqual(job["status"], "failed")
        self.assertIn("modul Nettacker tidak valid", job["error"])

    def test_invalid_format_fails(self):
        self.make_job("bad_format", format="xml")
        proc, job = self.run_worker("bad_format")
        self.assertEqual(job["status"], "failed")
        self.assertIn("format Nettacker tidak valid", job["error"])

    def test_proxy_is_rejected(self):
        self.make_job("proxy", proxy=True)
        proc, job = self.run_worker("proxy")
        self.assertEqual(job["status"], "failed")
        self.assertIn("proxy", job["error"])

    def test_html_report_is_done_but_not_parsed(self):
        self.make_job("html", format="html")
        proc, job = self.run_worker("html", mode="html")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertEqual(job["status"], "done")
        self.assertEqual(job["findings_count"], 0)
        self.assertIn("bukan JSON", job["nettacker_parse_error"])

    def test_no_report_fails(self):
        self.make_job("no_report")
        proc, job = self.run_worker("no_report", mode="none")
        self.assertEqual(proc.returncode, 1)
        self.assertEqual(job["status"], "failed")
        self.assertIn("tidak menghasilkan file report", job["error"])

    def test_nonzero_exit_with_report_fails_but_keeps_report(self):
        self.make_job("fail_report")
        proc, job = self.run_worker("fail_report", mode="fail")
        self.assertEqual(proc.returncode, 1)
        self.assertEqual(job["status"], "failed")
        self.assertIn("exit code 3", job["error"])
        self.assertTrue(Path(job["report"]).is_file())

    def test_url_cidr_and_localhost_targets(self):
        for index, target in enumerate(("https://example.com/path?q=1", "192.168.0.0/24", "localhost")):
            job_id = f"target{index}"
            self.make_job(job_id, target=target)
            proc, job = self.run_worker(job_id)
            self.assertEqual(proc.returncode, 0, proc.stderr)
            self.assertEqual(job["status"], "done")

    def test_url_with_credentials_is_rejected(self):
        self.make_job("creds", target="https://user:pass@example.com/")
        proc, job = self.run_worker("creds")
        self.assertEqual(job["status"], "failed")
        self.assertIn("target Nettacker tidak valid", job["error"])


if __name__ == "__main__":
    unittest.main()