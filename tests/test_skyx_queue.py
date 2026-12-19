#!/usr/bin/env python3
"""Regression tests for skyX queue retry/stop behavior.

Run: python3 tests/test_skyx_queue.py
"""
import json
import os
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "skyx-engine"))
os.environ["SKYX_DATA"] = tempfile.mkdtemp(prefix="skyx-queue-test-")

import skyx_queue  # noqa: E402


class SkyXQueueTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="skyx-queue-"))
        skyx_queue.BASE = self.tmp
        skyx_queue.JOBS = self.tmp / "jobs"
        skyx_queue.LOGS = self.tmp / "logs"
        skyx_queue.JOBS.mkdir()
        skyx_queue.LOGS.mkdir()
        (self.tmp / "settings.json").write_text(json.dumps({"enabled": True, "max_attempts": 3}))
        self.spawned = []
        skyx_queue.ctrl.spawn = lambda job: self.spawned.append(job["id"])
        skyx_queue.ctrl.proxy_up = lambda: True
        skyx_queue.worker_alive = lambda job_id: False
        skyx_queue.pid_alive = lambda pid: False
        skyx_queue._last_state.clear()

    def make_job(self, job_id, status, **overrides):
        job = {
            "id": job_id,
            "command": "scan",
            "target": "127.0.0.1",
            "status": status,
            "attempts": 0,
            "error": None,
            "created": time.strftime("%Y-%m-%dT%H:%M:%S%z", time.gmtime(time.time() - 120)),
            "started": None,
            "finished": None,
            "pid": None,
        }
        job.update(overrides)
        (self.tmp / "jobs" / f"{job_id}.json").write_text(json.dumps(job))
        return job

    def read_job(self, job_id):
        return json.loads((self.tmp / "jobs" / f"{job_id}.json").read_text())

    def test_queued_without_worker_is_dispatched(self):
        self.make_job("queued", "queued")
        skyx_queue.run_once(__import__("logging").getLogger("test"), 3)
        self.assertEqual(self.read_job("queued")["attempts"], 1)
        self.assertEqual(self.spawned, ["queued"])

    def test_stop_requested_cancels_queued_job(self):
        self.make_job("stop-queued", "queued")
        (self.tmp / "jobs" / "stop-queued.stop").write_text("")
        skyx_queue.run_once(__import__("logging").getLogger("test"), 3)
        job = self.read_job("stop-queued")
        self.assertEqual(job["status"], "cancelled")
        self.assertEqual(job["error"], "dibatalkan")
        self.assertEqual(self.spawned, [])

    def test_stale_running_with_stop_is_cancelled_not_retried(self):
        self.make_job("stop-running", "running", attempts=1, pid=999999)
        (self.tmp / "jobs" / "stop-running.stop").write_text("")
        skyx_queue.run_once(__import__("logging").getLogger("test"), 3)
        job = self.read_job("stop-running")
        self.assertEqual(job["status"], "cancelled")
        self.assertEqual(job["error"], "dibatalkan")
        self.assertEqual(self.spawned, [])

    def test_stale_running_with_stop_kills_process(self):
        proc = subprocess.Popen(["sleep", "60"])
        try:
            self.make_job("kill-stop", "running", attempts=1, pid=proc.pid)
            (self.tmp / "jobs" / "kill-stop.stop").write_text("")
            skyx_queue.worker_alive = lambda job_id: False
            skyx_queue.pid_alive = lambda pid: proc.poll() is None and int(pid) == proc.pid
            skyx_queue.run_once(__import__("logging").getLogger("test"), 3)
            job = self.read_job("kill-stop")
            self.assertEqual(job["status"], "cancelled")
            self.assertEqual(job["error"], "dibatalkan")
            self.assertIsNotNone(proc.poll())
        finally:
            if proc.poll() is None:
                proc.terminate()
                proc.wait(timeout=5)

    def test_stale_running_is_retried(self):
        self.make_job("stale", "running", attempts=1, pid=999999)
        skyx_queue.run_once(__import__("logging").getLogger("test"), 3)
        job = self.read_job("stale")
        self.assertEqual(job["attempts"], 2)
        self.assertEqual(self.spawned, ["stale"])

    def test_transient_failure_retries_until_max(self):
        self.make_job("transient", "failed", attempts=3, error="connection refused")
        skyx_queue.run_once(__import__("logging").getLogger("test"), 3)
        job = self.read_job("transient")
        self.assertEqual(job["status"], "failed")
        self.assertEqual(self.spawned, [])

    def test_permanent_failure_is_not_retried(self):
        self.make_job("permanent", "failed", attempts=1, error="target invalid")
        skyx_queue.run_once(__import__("logging").getLogger("test"), 3)
        job = self.read_job("permanent")
        self.assertEqual(job["status"], "failed")
        self.assertEqual(self.spawned, [])


if __name__ == "__main__":
    unittest.main()