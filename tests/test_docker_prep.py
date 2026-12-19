#!/usr/bin/env python3
import importlib.util
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("docker_prep", ROOT / "deploy/docker-prep.py")
if spec is None:
    raise RuntimeError("Gagal memuat deploy/docker-prep.py")
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)


class DockerPrepTest(unittest.TestCase):
    def test_rewrites_both_bare_metal_ports(self):
        self.assertEqual(
            mod.rewrite_target("http://127.0.0.1:8080/p.php"),
            "http://racoon:80/p.php",
        )
        self.assertEqual(
            mod.rewrite_target("http://127.0.0.1:8099/beacon.php"),
            "http://racoon:80/beacon.php",
        )

    def test_leaves_unrelated_targets(self):
        self.assertEqual(
            mod.rewrite_target("http://127.0.0.1:18081/x"),
            "http://127.0.0.1:18081/x",
        )


if __name__ == "__main__":
    unittest.main()