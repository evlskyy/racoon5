#!/usr/bin/env python3
"""Regression tests for SecCollection containment (seccollection.resolve).

Run: python3 tests/test_seccollection.py
"""
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "skyx-engine"))
os.environ["SKYX_DATA"] = tempfile.mkdtemp(prefix="skyx-seccollection-")
os.environ["SKYX_SECCOLLECTION_PATH"] = ""

import seccollection  # noqa: E402


class SecCollectionTest(unittest.TestCase):
    def setUp(self):
        self.parent = Path(tempfile.mkdtemp(prefix="secparent-"))
        self.base = self.parent / "base"
        self.base.mkdir()
        self.data = Path(tempfile.mkdtemp(prefix="skyxdat-"))
        os.environ["SKYX_DATA"] = str(self.data)
        os.environ["SKYX_SECCOLLECTION_PATH"] = str(self.base)
        (self.base / "Exploiting").mkdir(parents=True)
        (self.base / "Exploiting" / "top.txt").write_text("top")
        (self.base / "Exploiting" / "web").mkdir(parents=True)
        (self.base / "Exploiting" / "web" / "payloads.txt").write_text("payload")
        (self.base / "Discovery-and-Fuzzing" / "xss").mkdir(parents=True)
        (self.base / "Discovery-and-Fuzzing" / "xss" / "fuzz.txt").write_text("fuzz")
        (self.base / "Subdomains" / "Small").mkdir(parents=True)
        (self.base / "Subdomains" / "Small" / "sub.txt").write_text("sub")
        (self.base / "Usernames" / "Common").mkdir(parents=True)
        (self.base / "Usernames" / "Common" / "users.txt").write_text("user")
        (self.base / "Passwords" / "Dumps").mkdir(parents=True)
        (self.base / "Passwords" / "Dumps" / "dump.txt").write_text("secret")
        self.outside = self.parent / "outside.txt"
        self.outside.write_text("outside")

    def tearDown(self):
        os.environ.pop("SKYX_SECCOLLECTION_PATH", None)
        os.environ.pop("SKYX_DATA", None)
        import shutil

        shutil.rmtree(self.parent, ignore_errors=True)
        shutil.rmtree(self.data, ignore_errors=True)

    def test_discover_groups_and_excludes_dumps(self):
        groups = seccollection.discover()
        keys = {g["key"] for g in groups}
        self.assertIn("exploiting", keys)
        self.assertIn("exploiting-web", keys)
        self.assertIn("usernames", keys)
        self.assertIn("subdomains-small", keys)
        self.assertNotIn("passwords", keys)
        self.assertNotIn("passwords-dumps", keys)
        self.assertTrue(any(f["name"] == "payloads.txt" for f in next(g for g in groups if g["key"] == "exploiting-web")["files"]))

    def test_resolve_inside_group(self):
        groups = seccollection.discover()
        payload_rel = next(
            f["rel"]
            for g in groups
            if g["key"] == "exploiting-web"
            for f in g["files"]
            if f["name"] == "payloads.txt"
        )
        self.assertTrue(payload_rel)
        path = seccollection.resolve("exploiting-web", payload_rel)
        self.assertIsNotNone(path)
        self.assertEqual(path.read_text(), "payload")

    def test_resolve_parent_escape_rejected(self):
        self.assertIsNone(seccollection.resolve("exploiting-web", "../outside.txt"))
        self.assertIsNone(seccollection.resolve("exploiting-web", "../../etc/passwd"))

    def test_resolve_absolute_path_rejected(self):
        self.assertIsNone(seccollection.resolve("exploiting-web", str(self.outside)))

    def test_resolve_symlink_escape_rejected(self):
        link = self.base / "Exploiting" / "web" / "escape.txt"
        try:
            link.symlink_to(self.outside)
        except OSError:
            self.skipTest("symlink tidak didukung")
        self.assertIsNone(seccollection.resolve("exploiting-web", "escape.txt"))

    def test_resolve_unknown_group_and_missing_file(self):
        self.assertIsNone(seccollection.resolve("nope", "payloads.txt"))
        self.assertIsNone(seccollection.resolve("exploiting-web", "missing.txt"))

    def test_resolve_key_pipe_format(self):
        groups = seccollection.discover()
        payload_rel = next(
            f["rel"]
            for g in groups
            if g["key"] == "exploiting-web"
            for f in g["files"]
            if f["name"] == "payloads.txt"
        )
        self.assertIsNotNone(seccollection.resolve_key(f"exploiting-web|{payload_rel}"))
        self.assertIsNone(seccollection.resolve_key("exploiting-web|../../outside.txt"))
        self.assertIsNone(seccollection.resolve_key("exploiting-web"))


if __name__ == "__main__":
    unittest.main()