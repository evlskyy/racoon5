#!/usr/bin/env python3
"""Uniform job report for skyX: one JSON schema + one Markdown summary.

The schema is deliberately small and stable so findings from Nettacker,
recon/nuclei, the skyXSS patch phase, and CVE checks can be compared or
exported without knowing each tool's native format.

Finding shape:
  {
    "id": "stable-12-char",
    "source": "nettacker | recon-nuclei | recon-patch | cve | job",
    "tool": "Nettacker | nuclei | skyXSS patch | CVE-2026-32746",
    "kind": "short machine kind",
    "title": "human title",
    "severity": "critical | high | medium | low | info",
    "target": "...",
    "url": optional,
    "port": optional,
    "description": "...",
    "evidence": optional,
  }
"""
from __future__ import annotations

import hashlib
import json
import os
import re
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Iterable

SCHEMA = "racoon.job-report/v1"
SEVERITIES = ("critical", "high", "medium", "low", "info")


def _sev(value: Any) -> str:
    text = str(value or "info").strip().lower()
    if "critical" in text:
        return "critical"
    if "high" in text:
        return "high"
    if "medium" in text or "moderate" in text:
        return "medium"
    if "low" in text:
        return "low"
    return "info"


def _clean(value: Any, limit: int = 2000) -> str:
    if value is None:
        return ""
    if isinstance(value, (dict, list)):
        try:
            value = json.dumps(value, ensure_ascii=False, default=str)
        except Exception:
            value = str(value)
    return str(value)[:limit]


def _finding_id(source: str, kind: str, target: str, title: str, evidence: str) -> str:
    raw = "\x1f".join((source, kind, target, title, evidence))
    return hashlib.sha1(raw.encode("utf-8", "replace")).hexdigest()[:16]


def _make_finding(
    *,
    source: str,
    tool: str,
    kind: str,
    title: str,
    severity: Any,
    target: Any = "",
    url: Any = "",
    port: Any = "",
    description: Any = "",
    evidence: Any = "",
) -> dict[str, Any]:
    target_s = _clean(target, 500)
    title_s = _clean(title, 500) or "finding"
    evidence_s = _clean(evidence, 2000)
    return {
        "id": _finding_id(source, kind, target_s, title_s, evidence_s),
        "source": source,
        "tool": tool,
        "kind": _clean(kind, 120) or "finding",
        "title": title_s,
        "severity": _sev(severity),
        "target": target_s,
        "url": _clean(url, 1000),
        "port": int(port) if str(port or "").isdigit() else None,
        "description": _clean(description, 2000),
        "evidence": evidence_s,
    }


def _dedupe(findings: Iterable[dict[str, Any]]) -> list[dict[str, Any]]:
    seen: set[str] = set()
    out: list[dict[str, Any]] = []
    for item in findings:
        fid = str(item.get("id") or "")
        if not fid:
            continue
        if fid in seen:
            continue
        seen.add(fid)
        out.append(item)
    return out


def _read_json(path: Path) -> dict[str, Any] | list[Any] | None:
    try:
        data = json.loads(path.read_text(encoding="utf-8", errors="replace"))
    except Exception:
        return None
    return data if isinstance(data, (dict, list)) else None


def _nettacker_findings(job: dict[str, Any], report_dir: Path) -> list[dict[str, Any]]:
    path = job.get("nettacker_findings")
    candidates = [Path(path)] if path else []
    candidates.append(report_dir / "nettacker.findings.json")
    findings: list[dict[str, Any]] = []
    for path in candidates:
        if not path.is_file():
            continue
        data = _read_json(path)
        if not isinstance(data, dict):
            continue
        for item in data.get("findings") or []:
            if not isinstance(item, dict):
                continue
            findings.append(_make_finding(
                source="nettacker",
                tool="Nettacker",
                kind=item.get("module") or "nettacker",
                title=item.get("title") or item.get("module") or "Nettacker finding",
                severity=item.get("severity"),
                target=item.get("target") or job.get("target"),
                url=item.get("url") or "",
                port=item.get("port"),
                description=item.get("description"),
                evidence=item.get("evidence"),
            ))
        break
    return findings


def _recon_findings(job: dict[str, Any], report_dir: Path) -> list[dict[str, Any]]:
    path = job.get("recon_report") or (report_dir / "recon.json")
    if not Path(path).is_file():
        return []
    data = _read_json(Path(path))
    if not isinstance(data, dict):
        return []
    findings: list[dict[str, Any]] = []
    nuclei = data.get("nuclei") or {}
    if isinstance(nuclei, dict):
        for item in nuclei.get("findings") or []:
            if not isinstance(item, dict):
                continue
            findings.append(_make_finding(
                source="recon-nuclei",
                tool="nuclei",
                kind=item.get("template") or "nuclei",
                title=item.get("name") or item.get("template") or "nuclei finding",
                severity=item.get("severity"),
                target=item.get("host") or job.get("target"),
                url=item.get("matched") or "",
                description=item.get("description") or "",
            ))
    patch = data.get("skyxss_patch") or {}
    if isinstance(patch, dict):
        for item in patch.get("reflected") or []:
            if not isinstance(item, dict):
                continue
            findings.append(_make_finding(
                source="recon-patch",
                tool="skyXSS patch",
                kind=item.get("kind") or "reflection",
                title=f"{item.get('kind') or 'reflection'} reflected",
                severity="high" if item.get("kind") in ("reflection", "file-disclosure") else "medium",
                target=patch.get("target") or job.get("target"),
                url=item.get("url") or "",
                description=f"status={item.get('status')} elapsed={item.get('elapsed')}",
                evidence=item.get("payload") or "",
            ))
    return findings


def _cve_findings(job: dict[str, Any], report_dir: Path) -> list[dict[str, Any]]:
    path = job.get("report")
    if not path or not Path(path).is_file():
        path = report_dir / "cve-2026-32746.json"
    data = _read_json(Path(path)) if Path(path).is_file() else None
    if not isinstance(data, dict):
        return []
    verdict = str(data.get("verdict") or "inconclusive")
    target = data.get("target") or job.get("target") or ""
    port = data.get("port") or ""
    severity = {
        "likely-vulnerable": "high",
        "not-confirmed": "info",
        "not-exposed": "info",
        "inconclusive": "info",
    }.get(verdict, "info")
    return [_make_finding(
        source="cve",
        tool="CVE-2026-32746",
        kind="cve",
        title=f"CVE-2026-32746: {verdict}",
        severity=severity,
        target=target,
        port=port,
        description="Telnetd LINEMODE SLC out-of-bounds write detector.",
        evidence=f"baseline={data.get('baseline')} probe={data.get('probe')}",
    )]


def _generic_findings(job: dict[str, Any], report_dir: Path) -> list[dict[str, Any]]:
    path = job.get("report")
    if not path or not Path(path).is_file():
        return []
    data = _read_json(Path(path))
    if not isinstance(data, dict):
        return []
    raw = data.get("findings")
    if not isinstance(raw, list):
        return []
    out: list[dict[str, Any]] = []
    for item in raw:
        if not isinstance(item, dict):
            continue
        out.append(_make_finding(
            source="job",
            tool=job.get("command") or "skyX",
            kind=item.get("kind") or item.get("module") or "finding",
            title=item.get("title") or item.get("name") or "finding",
            severity=item.get("severity"),
            target=item.get("target") or job.get("target"),
            url=item.get("url") or "",
            port=item.get("port"),
            description=item.get("description") or item.get("message") or "",
            evidence=item.get("evidence") or "",
        ))
    return out


def collect_findings(job: dict[str, Any], report_dir: Path) -> list[dict[str, Any]]:
    command = str(job.get("command") or "")
    findings: list[dict[str, Any]] = []
    if command == "nettacker":
        findings.extend(_nettacker_findings(job, report_dir))
    elif command == "recon":
        findings.extend(_recon_findings(job, report_dir))
    elif command == "cve-2026-32746":
        findings.extend(_cve_findings(job, report_dir))
    else:
        findings.extend(_generic_findings(job, report_dir))
    return _dedupe(findings)


def build_report(job: dict[str, Any], report_dir: Path, findings: list[dict[str, Any]] | None = None) -> dict[str, Any]:
    findings = _dedupe(findings if findings is not None else collect_findings(job, report_dir))
    by_severity = {sev: 0 for sev in SEVERITIES}
    by_source: dict[str, int] = {}
    for item in findings:
        by_severity[item["severity"]] = by_severity.get(item["severity"], 0) + 1
        src = item["source"]
        by_source[src] = by_source.get(src, 0) + 1
    return {
        "schema": SCHEMA,
        "generated_at": job.get("finished") or job.get("started") or datetime.now(timezone.utc).isoformat(),
        "job": {
            "id": job.get("id"),
            "command": job.get("command"),
            "target": job.get("target"),
            "status": job.get("status"),
            "started": job.get("started"),
            "finished": job.get("finished"),
            "attempts": job.get("attempts"),
            "exit": job.get("exit"),
            "error": job.get("error"),
        },
        "summary": {
            "total": len(findings),
            "by_severity": by_severity,
            "by_source": by_source,
        },
        "findings": findings,
    }


def _md_cell(value: Any) -> str:
    return _clean(value, 300).replace("|", "\\|").replace("\n", " ")


def render_markdown(report: dict[str, Any]) -> str:
    job = report.get("job") or {}
    summary = report.get("summary") or {}
    lines = [
        f"# skyX report — {job.get('id') or 'unknown'}",
        "",
        f"- Status: **{job.get('status') or '—'}**",
        f"- Command: `{job.get('command') or '—'}`",
        f"- Target: `{job.get('target') or '—'}`",
        f"- Finished: {job.get('finished') or '—'}",
        f"- Findings: **{summary.get('total', 0)}**",
        "",
        "## Ringkasan severity",
        "",
        "| Severity | Count |",
        "|---|---:|",
    ]
    for sev in SEVERITIES:
        lines.append(f"| {sev} | {summary.get('by_severity', {}).get(sev, 0)} |")
    lines += ["", "## Ringkasan sumber", "", "| Source | Count |", "|---|---:|"]
    by_source = summary.get("by_source") or {}
    for src in sorted(by_source):
        lines.append(f"| {_md_cell(src)} | {by_source[src]} |")
    lines += ["", "## Temuan", ""]
    findings = report.get("findings") or []
    if not findings:
        lines.append("_Tidak ada temuan normalisasi._")
        lines.append("")
    else:
        lines += [
            "| # | Severity | Source | Kind | Target | Title |",
            "|---:|---|---|---|---|---|",
        ]
        for idx, item in enumerate(findings, 1):
            lines.append(
                f"| {idx} | {item.get('severity')} | {item.get('source')} | "
                f"{_md_cell(item.get('kind'))} | {_md_cell(item.get('target'))} | "
                f"{_md_cell(item.get('title'))} |"
            )
        lines += ["", "## Detail", ""]
        for idx, item in enumerate(findings, 1):
            lines.append(f"### {idx}. {item.get('title')}")
            lines.append("")
            lines.append(f"- Source: `{item.get('source')}` / `{item.get('tool')}`")
            lines.append(f"- Kind: `{item.get('kind')}`")
            lines.append(f"- Target: `{item.get('target') or '—'}`")
            if item.get("url"):
                lines.append(f"- URL: `{item.get('url')}`")
            if item.get("port") is not None:
                lines.append(f"- Port: `{item.get('port')}`")
            if item.get("description"):
                lines.append(f"- Description: {_md_cell(item.get('description'))}")
            if item.get("evidence"):
                lines.append(f"- Evidence: `{_md_cell(item.get('evidence'))}`")
            lines.append("")
    return "\n".join(lines).rstrip() + "\n"


def _fire_cbh_report_enrichment(
    job: dict[str, Any],
    report: dict[str, Any],
    report_dir: Path,
) -> None:
    """Fire the ``skyx.report.enrich`` plugin hook (host=skyx).

    Advisory-only: enrichment failures must never break report writing.
    Looks for the plugin runtime at $RACOON_PLUGIN_DIR/runtime.py or the
    repo copies (plugins-src/runtime.py / plugins/runtime.py).
    """
    try:
        import importlib.util
        import sys

        runtime_path = None
        env_dir = os.environ.get("RACOON_PLUGIN_DIR")
        if env_dir:
            cand = Path(env_dir) / "runtime.py"
            if cand.is_file():
                runtime_path = cand
        if runtime_path is None:
            here = Path(__file__).resolve()
            repo = here.parents[1]
            for cand in (
                repo / "plugins-src" / "runtime.py",
                repo / "racoon-data" / "plugins" / "runtime.py",
                repo / "plugins" / "runtime.py",
            ):
                if cand.is_file():
                    runtime_path = cand
                    break
        if runtime_path is None:
            return
        spec = importlib.util.spec_from_file_location(
            "racoon_runtime_for_skyx_report", runtime_path
        )
        if spec is None or spec.loader is None:
            return
        module = importlib.util.module_from_spec(spec)
        sys.modules[spec.name] = module
        spec.loader.exec_module(module)
        host = module.PluginHost(runtime_path.parent)
        payload = {"job": job, "report": report, "report_dir": report_dir}
        host.fire_sync("skyx.report.enrich", payload, host="skyx")
    except Exception:
        pass


def write_job_reports(
    job: dict[str, Any],
    report_dir: Path,
    findings: list[dict[str, Any]] | None = None,
) -> dict[str, Any]:
    report_dir = Path(report_dir)
    report_dir.mkdir(parents=True, exist_ok=True)
    findings = _dedupe(findings if findings is not None else collect_findings(job, report_dir))
    report = build_report(job, report_dir, findings)
    _fire_cbh_report_enrichment(job, report, report_dir)
    json_path = report_dir / "job-report.json"
    md_path = report_dir / "job-report.md"
    json_path.write_text(json.dumps(report, indent=2, ensure_ascii=False), encoding="utf-8")
    md_path.write_text(render_markdown(report), encoding="utf-8")
    job["report_json"] = str(json_path)
    job["report_markdown"] = str(md_path)
    job["findings_count"] = len(findings)
    return report


def _share_with_web(path: Path) -> None:
    """Beri akses baca web (www-data) ke artefak worker lewat grup/ACL.

    Worker bisa berjalan di host sebagai user lain sementara web membaca
    mount yang sama sebagai www-data. Mode 0600 dari tool eksternal membuat
    unduhan gagal walau path-nya benar; normalisasi ke 0660/0770.
    """
    try:
        if path.is_dir():
            os.chmod(path, 0o770)
            for entry in path.rglob("*"):
                os.chmod(entry, 0o770 if entry.is_dir() else 0o660)
        elif path.exists():
            os.chmod(path, 0o660)
    except OSError:
        pass


def finalize_job_report(job: dict[str, Any], report_dir: Path, status: str | None = None) -> dict[str, Any] | None:
    """Write uniform reports for a finished job and attach paths to the job."""
    if not report_dir or not Path(report_dir).is_dir():
        return None
    if status is not None:
        job["status"] = status
    report = write_job_reports(job, report_dir)
    _share_with_web(Path(report_dir))
    log = str(job.get("log") or "")
    if log:
        _share_with_web(Path(log))
    return report