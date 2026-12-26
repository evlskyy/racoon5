#!/usr/bin/env python3
"""Tests for install.py --enable-monitor cron handling.

Run: python3 tests/test_install_monitor_cron.py

Uses a fake crontab on PATH, so the real user crontab is never touched.
"""

import importlib.util
import os
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def load_installer():
    spec = importlib.util.spec_from_file_location("racoon_install", ROOT / "install.py")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def test_install_monitor_cron_is_idempotent():
    mod = load_installer()
    with tempfile.TemporaryDirectory() as td:
        root = Path(td)
        install = root / "opt" / "racoon"
        data = root / "data"
        (install / "ops").mkdir(parents=True)
        (install / "ops" / "page_monitor.py").write_text("#!/usr/bin/env python3\n")
        (install / "ops" / "page_monitor.json").write_text('{"targets": []}')
        data.mkdir()

        binp = root / "bin"
        binp.mkdir()
        fake = binp / "crontab"
        fake.write_text(
            "#!/bin/sh\n"
            "if [ \"$1\" = \"-l\" ]; then cat \"$CRONTAB_FILE\" 2>/dev/null; exit 0; fi\n"
            "if [ \"$1\" = \"-\" ]; then cat > \"$CRONTAB_FILE\"; exit 0; fi\n"
            "exit 1\n"
        )
        fake.chmod(0o755)

        old_path = os.environ.get("PATH", "")
        os.environ["PATH"] = f"{binp}:{old_path}"
        os.environ["CRONTAB_FILE"] = str(root / "crontab")
        try:
            assert mod.install_monitor_cron(install, data)
            first = (root / "crontab").read_text()
            assert mod.MONITOR_CRON_MARKER in first
            assert "page_monitor.py run" in first

            assert mod.install_monitor_cron(install, data)
            second = (root / "crontab").read_text()
            assert second.count(mod.MONITOR_CRON_MARKER) == 1
            assert second.count("page_monitor.py run") == 1
            assert list(data.glob("crontab.backup-*"))
        finally:
            os.environ["PATH"] = old_path
            os.environ.pop("CRONTAB_FILE", None)


def test_install_monitor_cron_dry_run_does_not_write():
    mod = load_installer()
    with tempfile.TemporaryDirectory() as td:
        root = Path(td)
        install = root / "opt" / "racoon"
        data = root / "data"
        (install / "ops").mkdir(parents=True)
        (install / "ops" / "page_monitor.py").write_text("#!/usr/bin/env python3\n")
        (install / "ops" / "page_monitor.json").write_text('{"targets": []}')
        data.mkdir()

        binp = root / "bin"
        binp.mkdir()
        fake = binp / "crontab"
        fake.write_text(
            "#!/bin/sh\n"
            "if [ \"$1\" = \"-l\" ]; then cat \"$CRONTAB_FILE\" 2>/dev/null; exit 0; fi\n"
            "if [ \"$1\" = \"-\" ]; then cat > \"$CRONTAB_FILE\"; exit 0; fi\n"
            "exit 1\n"
        )
        fake.chmod(0o755)

        old_path = os.environ.get("PATH", "")
        os.environ["PATH"] = f"{binp}:{old_path}"
        os.environ["CRONTAB_FILE"] = str(root / "crontab")
        try:
            assert mod.install_monitor_cron(install, data, dry_run=True)
            assert not (root / "crontab").exists()
        finally:
            os.environ["PATH"] = old_path
            os.environ.pop("CRONTAB_FILE", None)


def main() -> int:
    failures = 0
    tests = [
        (name, obj)
        for name, obj in sorted(globals().items())
        if name.startswith("test_") and callable(obj)
    ]
    for name, fn in tests:
        try:
            fn()
        except Exception as exc:
            failures += 1
            print(f"FAIL {name}: {type(exc).__name__}: {exc}")
        else:
            print(f"ok   {name}")
    print(f"\n{len(tests) - failures}/{len(tests)} passed")
    return 1 if failures else 0


if __name__ == "__main__":
    raise SystemExit(main())