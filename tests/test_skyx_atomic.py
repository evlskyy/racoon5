#!/usr/bin/env python3
"""Regression tests for atomic JSON writes (skyx_atomic.save_json_atomic).

Run: python3 tests/test_skyx_atomic.py
"""
import json
import os
import sys
import tempfile
import unittest
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "skyx-engine"))
from skyx_atomic import save_json_atomic  # noqa: E402


class AtomicJsonTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.path = Path(self.tmp.name) / "jobs" / "job.json"

    def tearDown(self):
        self.tmp.cleanup()

    def test_write_is_complete_and_leaves_no_temp(self):
        save_json_atomic(self.path, {"id": "a", "value": 1})
        self.assertEqual(json.loads(self.path.read_text())["id"], "a")
        self.assertEqual(list(self.path.parent.glob("*.tmp")), [])
        self.assertTrue(self.path.with_name(self.path.name + ".lock").exists())

    def test_concurrent_writers_never_leave_partial_json(self):
        def write(i):
            save_json_atomic(self.path, {"i": i, "payload": "x" * 2000})

        with ThreadPoolExecutor(max_workers=12) as pool:
            list(pool.map(write, range(50)))
        data = json.loads(self.path.read_text())
        self.assertIn("i", data)
        self.assertEqual(list(self.path.parent.glob("*.tmp")), [])


if __name__ == "__main__":
    unittest.main()