#!/usr/bin/env python3
"""Regression tests for skyX skill jobs (schema + no-tool worker)."""
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "skyx-engine"))

import skyx_worker  # noqa: E402

PHP_LIB = ROOT / "app" / "lib" / "skyx_jobs.php"


class SkillSchemaTest(unittest.TestCase):
    def normalize(self, skill):
        script = (
            "require " + json.dumps(str(PHP_LIB)) + ";"
            "$input = json_decode(stream_get_contents(STDIN), true);"
            "$out = skyx_normalize_skill_job($input);"
            "echo json_encode($out);"
        )
        proc = subprocess.run(
            ["php", "-r", script],
            input=json.dumps(skill),
            text=True,
            capture_output=True,
            check=False,
        )
        self.assertEqual(proc.returncode, 0, proc.stderr)
        return json.loads(proc.stdout)

    def test_valid_skill_job_locks_tools_empty(self):
        result = self.normalize({
            "name": "subagent-driven-development",
            "task": "Uji skema job skill",
            "runtime": "dry-run",
            "timeout": 30,
            "args": {"focus": "test"},
            "tools": [],
        })
        self.assertTrue(result["ok"], result.get("error"))
        job = result["job"]
        self.assertEqual(job["skill"]["name"], "subagent-driven-development")
        self.assertEqual(job["skill"]["task"], "Uji skema job skill")
        self.assertEqual(job["skill"]["tools"], [])
        self.assertEqual(job["skill"]["args"], {"focus": "test"})
        self.assertEqual(job["target"], "skill: subagent-driven-development")
        self.assertEqual(job["threads"], 1)
        self.assertEqual(job["format"], "json")

    def test_rejects_non_empty_tools(self):
        result = self.normalize({
            "name": "test-skill",
            "task": "task",
            "runtime": "dry-run",
            "timeout": 30,
            "tools": ["bash"],
        })
        self.assertFalse(result["ok"])
        self.assertIn("tools", result["error"])

    def test_rejects_missing_task(self):
        result = self.normalize({"name": "test-skill", "runtime": "dry-run", "timeout": 30})
        self.assertFalse(result["ok"])
        self.assertIn("tugas", result["error"])

    def test_rejects_bad_runtime_and_timeout(self):
        for skill in (
            {"name": "test-skill", "task": "task", "runtime": "shell", "timeout": 30},
            {"name": "test-skill", "task": "task", "runtime": "dry-run", "timeout": 9},
            {"name": "test-skill", "task": "task", "runtime": "dry-run", "timeout": 901},
        ):
            with self.subTest(skill=skill):
                result = self.normalize(skill)
                self.assertFalse(result["ok"])

    def test_rejects_bad_args_json(self):
        result = self.normalize({
            "name": "test-skill",
            "task": "task",
            "runtime": "dry-run",
            "timeout": 30,
            "args": "not-json",
        })
        self.assertFalse(result["ok"])
        self.assertIn("args", result["error"])

    def test_accepts_args_and_tools_as_json_strings(self):
        result = self.normalize({
            "name": "test-skill",
            "task": "task",
            "runtime": "dry-run",
            "timeout": 30,
            "args": '{"a": 1}',
            "tools": "[]",
        })
        self.assertTrue(result["ok"], result.get("error"))
        self.assertEqual(result["job"]["skill"]["args"], {"a": 1})
        self.assertEqual(result["job"]["skill"]["tools"], [])


class SkillWorkerTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix="skyx-skill-test-")
        self.root = Path(self.tmp.name)
        self.jobs = self.root / "jobs"
        self.logs = self.root / "logs"
        self.reports = self.root / "reports"
        self.skills = self.root / "skills"
        for d in (self.jobs, self.logs, self.reports, self.skills / "test-skill" / "references"):
            d.mkdir(parents=True)
        (self.skills / "test-skill" / "SKILL.md").write_text(
            "# test-skill\n\nA tiny skill for tests.\n", encoding="utf-8"
        )
        (self.skills / "test-skill" / "references" / "plan.md").write_text(
            "Plan first, then report.\n", encoding="utf-8"
        )

        self._old = {
            name: getattr(skyx_worker, name)
            for name in ("JOBS", "LOGS", "REPORTS", "SKILL_ROOTS", "SETTINGS", "save_job")
        }
        skyx_worker.JOBS = self.jobs
        skyx_worker.LOGS = self.logs
        skyx_worker.REPORTS = self.reports
        skyx_worker.SKILL_ROOTS = (self.skills,)
        skyx_worker.SETTINGS = {}
        skyx_worker.save_job = lambda job: None
        self.addCleanup(self._restore)

    def _restore(self):
        for name, value in self._old.items():
            setattr(skyx_worker, name, value)
        self.tmp.cleanup()

    def _job(self, name="test-skill", tools=None, **overrides):
        job = {
            "id": "skill-test",
            "command": "skill",
            "target": "skill: " + name,
            "skill": {
                "name": name,
                "runtime": "dry-run",
                "timeout": 30,
                "task": "Jalankan skill untuk test",
                "args": {},
                "tools": [] if tools is None else tools,
            },
            "status": "queued",
            "log": str(self.logs / "skill-test.log"),
        }
        job.update(overrides)
        return job

    def test_dry_run_writes_report_and_no_tools(self):
        job = self._job()
        code = skyx_worker.run_skill_job(job, self.reports / "skill-test")
        self.assertEqual(code, 0)
        self.assertEqual(job["status"], "done")
        self.assertIsNone(job["error"])
        report = json.loads((self.reports / "skill-test" / "skill-report.json").read_text())
        self.assertEqual(report["status"], "done")
        self.assertEqual(report["tools"], [])
        self.assertIn("[dry-run]", report["output"])
        self.assertEqual({item["path"] for item in report["skill_files"]}, {"SKILL.md", "references/plan.md"})
        self.assertTrue((self.reports / "skill-test" / "prompt.md").is_file())

    def test_cancel_before_start_marks_cancelled(self):
        (self.jobs / "skill-test.stop").write_text("")
        job = self._job()
        code = skyx_worker.run_skill_job(job, self.reports / "skill-test")
        self.assertEqual(code, 1)
        self.assertEqual(job["status"], "cancelled")
        self.assertIn("dibatalkan", job["error"])

    def test_missing_skill_fails(self):
        job = self._job(name="does-not-exist")
        code = skyx_worker.run_skill_job(job, self.reports / "skill-test")
        self.assertEqual(code, 1)
        self.assertEqual(job["status"], "failed")
        self.assertIn("tidak ditemukan", job["error"])

    def test_non_empty_tools_fails(self):
        job = self._job(tools=["bash"])
        code = skyx_worker.run_skill_job(job, self.reports / "skill-test")
        self.assertEqual(code, 1)
        self.assertEqual(job["status"], "failed")
        self.assertIn("tools", job["error"])


if __name__ == "__main__":
    unittest.main()