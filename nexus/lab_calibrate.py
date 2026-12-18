#!/usr/bin/env python3
"""Run skyX vuln against the local lab and save normalized findings."""
import json
import os
import re
import subprocess
import sys
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
DATA = HERE.parent.parent / "racoon-data" / "nexus" / "lab"
TARGET = "http://127.0.0.1:8097"


def _detect_skyx() -> Path:
    override = os.environ.get("SKYX_HOME")
    candidates = [Path(override)] if override else []
    candidates += [Path("/opt/skyX"), Path.home() / "skyX⁵", Path.home() / "skyX"]
    for candidate in candidates:
        if (candidate / "main.py").is_file():
            return candidate
    raise SystemExit("skyX main.py tidak ditemukan; set SKYX_HOME")


SKYX = _detect_skyx()
PYTHON = os.environ.get("SKYX_PYTHON", str(SKYX / "venv/bin/python3"))
if not os.path.isfile(PYTHON):
    PYTHON = "/opt/skyX/venv/bin/python3"

RESULT_LINE = re.compile(r"💥\s*\[([^\]]+)\]\s*(.*?)\s*—\s*(.*?)\s*—\s*(.*)$")
SEVERITY_MAP = {
    "CRITICAL": "Critical",
    "HIGH": "High",
    "MEDIUM": "Medium",
    "LOW": "Low",
    "INFO": "Info",
}


def _looks_like_header(param: str) -> bool:
    return "-" in param and re.fullmatch(r"[A-Za-z0-9-]{2,}", param) is not None


def parse_output(output):
    findings = []
    seen = set()
    for line in output.splitlines():
        match = RESULT_LINE.search(line)
        if not match:
            continue
        severity_raw, title, param, detail = (part.strip() for part in match.groups())
        key = (title, param)
        if key in seen:
            continue
        seen.add(key)
        url = TARGET if _looks_like_header(param) else f"{TARGET}/?{param}=test"
        findings.append({
            "title": title,
            "severity": SEVERITY_MAP.get(severity_raw.upper(), severity_raw.title()),
            "url": url,
            "param": param or "-",
            "payload": "lab payload",
            "detail": f"skyX vuln reported {title} against the local lab.",
            "evidence": "skyX console/table output",
            "impact": "Local calibration finding; validate impact in an authorized environment.",
            "remediation": "Apply secure coding/input validation and retest.",
        })
    return findings


def main():
    DATA.mkdir(parents=True, exist_ok=True)
    server = subprocess.Popen([sys.executable, str(HERE / "lab_target.py")])
    time.sleep(1)
    try:
        proc = subprocess.run(
            [PYTHON, str(SKYX / "main.py"), "vuln", TARGET, "-t", "5"],
            cwd=SKYX,
            capture_output=True,
            text=True,
            timeout=90,
        )
        output = (proc.stdout or "") + (proc.stderr or "")
        findings = parse_output(output)
        result = {
            "ok": proc.returncode == 0,
            "target": TARGET,
            "generated_at": time.strftime("%Y-%m-%dT%H:%M:%S%z"),
            "exit": proc.returncode,
            "findings": findings,
            "raw_tail": "\n".join(output.splitlines()[-80:]),
        }
        out = DATA / "calibration.json"
        out.write_text(json.dumps(result, indent=2, ensure_ascii=False))
        print(json.dumps({
            "ok": result["ok"],
            "findings": len(findings),
            "types": sorted({f["title"] for f in findings}),
            "path": str(out),
        }, ensure_ascii=False))
        return 0 if result["ok"] else 1
    finally:
        server.terminate()
        try:
            server.wait(timeout=5)
        except Exception:
            server.kill()


if __name__ == "__main__":
    sys.exit(main())