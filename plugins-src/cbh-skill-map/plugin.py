"""racoon-cbh-skill-map: advisory enrichment of skyX job reports.

Reads the uniform skyX report payload, maps each finding's text to the
Claude-BugHunter attack-class -> hunt-* skill mapping and the triage
validation 7-Question Gate / NEVER SUBMIT advisory (vendored rules from
elementalsouls/Claude-BugHunter: engine/skill_map.py and skills/
triage-validation/SKILL.md). Read-only: never executes probes, never
changes findings or severities.
"""
from __future__ import annotations

import importlib.util
import sys
from pathlib import Path
from typing import Any

_here = Path(__file__).resolve().parent
if str(_here) not in sys.path:
    sys.path.insert(0, str(_here))

# Import the plugin runtime (PluginBase) from the sibling runtime.py
# without depending on sys.path.
def _find_runtime_py() -> Path:
    """Locate runtime.py next to this plugin (installed side by side) or one
    directory above it."""
    for base in (_here, _here.parent):
        cand = base / "runtime.py"
        if cand.is_file():
            return cand
    raise FileNotFoundError("runtime.py not found next to the cbh-skill-map plugin")


_spec = importlib.util.spec_from_file_location(
    "_racoon_runtime_for_cbh", _find_runtime_py()
)
_runtime_mod = importlib.util.module_from_spec(_spec)
sys.modules.setdefault(_spec.name, _runtime_mod)
_spec.loader.exec_module(_runtime_mod)

from cbh_rules import (  # noqa: E402
    CLASS_PROBE,
    CLASS_SKILL,
    GATE_QUESTIONS,
    NEVER_SUBMIT_PATTERNS,
    TECH_SKILL,
    infer_class,
    triage_assessment,
)

PluginBase = _runtime_mod.PluginBase


def _text_of(finding: dict[str, Any]) -> str:
    parts = []
    for key in ("kind", "title", "description", "target", "url", "source", "tool"):
        value = finding.get(key)
        if value is not None and str(value).strip():
            parts.append(str(value))
    return " ".join(parts)


def _advisory_for(finding: dict[str, Any]) -> dict[str, Any]:
    text = _text_of(finding)
    attack_class = infer_class(text)
    skills = list(CLASS_SKILL.get(attack_class) or [])
    tech_text = " ".join(
        str(finding.get(k) or "")
        for k in ("source", "tool", "kind")
    ).lower()
    for tech, tech_skills in TECH_SKILL.items():
        if tech in tech_text:
            for s in tech_skills:
                if s not in skills:
                    skills.append(s)
    return {
        "attack_class": attack_class,
        "skills": sorted(set(skills)),
        "probe": CLASS_PROBE.get(attack_class),
        "triage": triage_assessment(text),
    }


def _write_sidecar(report_dir: Path, report: dict[str, Any]) -> None:
    lines = [
        "# Claude-BugHunter skill map & triage advisory (advisory only)",
        "",
        "Read-only enrichment attached to the skyX uniform report.",
        "Findings are unchanged; severities are unchanged.",
        "",
    ]
    for finding in report.get("findings", []) or []:
        if not isinstance(finding, dict):
            continue
        adv = finding.get("cbh_advisory") or {}
        lines.append(f"- id: {finding.get('id')}")
        lines.append(f"  kind: {finding.get('kind') or '-'}")
        lines.append(f"  title: {finding.get('title') or '-'}")
        lines.append(f"  attack_class: {adv.get('attack_class') or '-'}")
        lines.append(f"  cbh_skills: {', '.join(adv.get('skills') or []) or '-'}")
        if adv.get("probe"):
            lines.append(f"  probe: {adv['probe']}")
        tri = (adv.get("triage") or {}).get("status")
        if tri:
            lines.append(f"  triage: {tri}")
        lines.append("")
    report_dir.mkdir(parents=True, exist_ok=True)
    (report_dir / "cbh-skill-map.md").write_text("\n".join(lines), encoding="utf-8")


class CbhSkillMapPlugin(PluginBase):
    """Attaches CBH skill mapping + triage advisory to a skyX report."""

    def init(self) -> None:
        return None

    def enrich_report(self, payload: Any) -> Any:
        if not isinstance(payload, dict):
            return payload
        job = payload.get("job")
        report = payload.get("report")
        report_dir = payload.get("report_dir")
        if not isinstance(report, dict):
            return payload
        findings = report.setdefault("findings", [])
        for finding in findings:
            if isinstance(finding, dict):
                finding["cbh_advisory"] = _advisory_for(finding)
        report["cbh_advisory"] = {
            "source": "claude-bughunter skill_map/triage (vendored in racoon plugin)",
            "gate": list(GATE_QUESTIONS),
            "never_submit": [name for name, _ in NEVER_SUBMIT_PATTERNS],
        }
        if report_dir is not None and str(report_dir):
            try:
                _write_sidecar(Path(report_dir), report)
            except OSError:
                pass
        return None
